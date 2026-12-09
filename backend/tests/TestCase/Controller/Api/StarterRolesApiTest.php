<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * The starter roles (Phase 3, approved by Alleth, HAG-14 item 6): what a
 * person holding each one can reach, and what they can never see. The access
 * matrix checks every route for every role against the catalog; this adds the
 * working rules a floor role depends on.
 */
class StarterRolesApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    /**
     * @var array<string, string> Bearer token per role.
     */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Starter Roles Inn');
        foreach (['admin', 'property_owner', 'housekeeping', 'maintenance'] as $role) {
            $this->tokens[$role] = $this->makeUser($this->propertyId, $role, "starter-$role-$tag@example.test");
        }
        $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'S-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    public function testAHousekeeperReachesRoomsAndNothingWithGuestsOrMoney(): void
    {
        $token = $this->tokens['housekeeping'];
        foreach (['/api/housekeeping/board', '/api/housekeeping/tasks', '/api/work-orders', '/api/rooms'] as $url) {
            $this->callAs($token, 'GET', $url);
            $this->assertResponseOk($url);
        }
        // The rooms list carries no guest data.
        $rooms = $this->responseJson()['rooms'];
        $this->assertNotEmpty($rooms);
        foreach ($rooms as $room) {
            foreach (['guest', 'guest_name', 'reservation', 'current_guest', 'reservations'] as $key) {
                $this->assertArrayNotHasKey($key, $room, "a room carries no $key");
            }
        }
        foreach (
            [
                '/api/reservations', '/api/guests', '/api/invoices', '/api/operations/today',
                '/api/finance/collections', '/api/inventory-items', '/api/users',
            ] as $url
        ) {
            $this->callAs($token, 'GET', $url);
            $this->assertResponseCode(403, $url);
        }
        // They report a problem; fixing it is Maintenance's.
        $this->callAs($token, 'POST', '/api/work-orders', ['title' => 'Leaking tap', 'location' => 'Hall']);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->callAs($token, 'GET', '/api/work-orders/assignees');
        $this->assertResponseCode(403);
    }

    public function testMaintenanceFixesAndCannotTakeARoomOutOfService(): void
    {
        $token = $this->tokens['maintenance'];
        $this->callAs($token, 'POST', '/api/work-orders', ['title' => 'Broken lock', 'location' => 'Hall']);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->callAs($token, 'GET', '/api/work-orders/assignees');
        $this->assertResponseOk();
        $this->callAs($token, 'GET', '/api/reservations');
        $this->assertResponseCode(403);
        $this->assertNotContains(Permissions::ROOMS_ROOM_REMOVE_FROM_SERVICE, Permissions::ROLE_GRANTS['maintenance']);
        $this->assertNotContains(Permissions::ROOMS_WORKORDER_VOID, Permissions::ROLE_GRANTS['maintenance']);
    }

    public function testOnlyThePropertyOwnerHoldsTheTierMarker(): void
    {
        foreach (['admin', 'property_owner', 'housekeeping', 'maintenance'] as $role) {
            $this->callAs($this->tokens[$role], 'GET', '/api/auth/me');
            $this->assertResponseOk();
            $held = in_array(Permissions::STAFF_MANAGER_OVERSEE, $this->responseJson()['user']['permissions'], true);
            $this->assertSame($role === 'property_owner', $held, "$role and the tier marker");
        }
    }
}
