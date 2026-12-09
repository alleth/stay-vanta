<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * GET /api/reservations/{id}: one reservation, shaped like a row of the list.
 * (Another property's id is in PropertyIsolationApiTest, the permission in
 * PermissionMatrixApiTest.)
 */
class ReservationViewApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private string $adminToken;
    private string $deskToken;
    private int $roomId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('View Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "view-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "view-desk-$tag@example.test");
        $this->roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'V-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => null, 'base_rate' => 1000]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    private function book(): int
    {
        $today = BusinessTime::today();
        $this->callAs($this->deskToken, 'POST', '/api/reservations', [
            'room_id' => $this->roomId, 'source' => 'direct', 'total_guests' => 1,
            'check_in' => $today->addDays(3)->format('Y-m-d'), 'check_out' => $today->addDays(5)->format('Y-m-d'),
        ]);
        $this->assertResponseCode(201, $this->body());

        return (int)$this->responseJson()['reservation']['id'];
    }

    public function testItIsTheListRowForThatReservation(): void
    {
        $id = $this->book();
        $this->callAs($this->deskToken, 'GET', '/api/reservations');
        $this->assertResponseOk();
        $row = null;
        foreach ($this->responseJson()['reservations'] as $candidate) {
            if ((int)$candidate['id'] === $id) {
                $row = $candidate;
            }
        }
        $this->assertNotNull($row);

        $this->callAs($this->deskToken, 'GET', "/api/reservations/$id");
        $this->assertResponseOk();
        $one = $this->responseJson()['reservation'];
        $this->assertSame('not_billed', $one['billing_state']);
        $this->assertEquals($row, $one);
    }

    public function testADeletedReservationIsGone(): void
    {
        $id = $this->book();
        $this->callAs($this->adminToken, 'DELETE', "/api/reservations/$id", ['reason' => 'Entered by mistake']);
        $this->assertResponseOk($this->body());

        $this->callAs($this->adminToken, 'GET', "/api/reservations/$id");
        $this->assertResponseCode(404);
    }
}
