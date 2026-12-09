<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use App\Event\EventContext;
use Cake\Database\Connection;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Rooms R3 (contract specs/rooms-housekeeping-contract.md, section 8):
 * Operations shows the counts of rooms to clean and inspect and of open and
 * urgent work orders (display only, null without the view permission), and
 * Activity hears only the exceptions.
 */
class RoomsOperationsApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private Connection $connection;
    private int $propertyId;
    private int $otherPropertyId;
    private string $ownerToken;
    private string $adminToken;
    private string $managerToken;
    private string $opsOnlyToken;
    private string $otherToken;
    private int $roomA;
    private int $roomB;
    private int $roomC;
    private int $roomD;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Rooms Ops Inn');
        $this->otherPropertyId = $this->createProperty('Other Rooms Ops Inn');
        $this->ownerToken = $this->makeUser(null, 'owner', "ro-owner-$tag@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "ro-admin-$tag@example.test");

        $ops = [Permissions::OPERATIONS_TODAY_VIEW, Permissions::OPERATIONS_STAFF_VIEW];
        $this->managerToken = $this->holder($this->propertyId, 'manager', array_merge($ops, [
            Permissions::ROOMS_HOUSEKEEPING_VIEW, Permissions::ROOMS_HOUSEKEEPING_SEND_BACK,
            Permissions::ROOMS_HOUSEKEEPING_VOID,
            Permissions::ROOMS_WORKORDER_VIEW, Permissions::ROOMS_WORKORDER_REPORT,
            Permissions::ROOMS_WORKORDER_UPDATE, Permissions::ROOMS_WORKORDER_VOID,
            Permissions::ROOMS_ROOM_UPDATE_STATUS,
        ]), $tag);
        $this->opsOnlyToken = $this->holder($this->propertyId, 'opsonly', $ops, $tag);
        $this->otherToken = $this->holder($this->otherPropertyId, 'other', array_merge($ops, [
            Permissions::ROOMS_HOUSEKEEPING_VIEW, Permissions::ROOMS_WORKORDER_VIEW,
        ]), $tag);

        foreach (['roomA' => 'R-1', 'roomB' => 'R-2', 'roomC' => 'R-3', 'roomD' => 'R-4'] as $field => $number) {
            $this->{$field} = $this->insertRow('Rooms', [
                'property_id' => $this->propertyId, 'room_number' => $number, 'room_type' => 'Deluxe', 'status' => 'available',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        $custom = $this->connection->execute("SELECT id FROM roles WHERE kind = 'custom'")->fetchAll('assoc');
        foreach (array_column($custom, 'id') as $id) {
            $this->connection->delete('role_events', ['role_id' => $id]);
            $this->connection->delete('role_permissions', ['role_id' => $id]);
            $this->connection->delete('roles', ['id' => $id]);
        }
        parent::tearDown();
    }

    /**
     * @param list<string> $permissions
     */
    private function holder(int $propertyId, string $who, array $permissions, string $tag): string
    {
        $context = new EventContext(
            $this->userIdFor($this->ownerToken),
            'owner',
            null,
            'test-' . uniqid(),
            reason: 'Test role',
        );
        $role = (new RoleDefinitions($this->connection))->createCustom(
            $context,
            "RO $who $tag",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($propertyId, 'receptionist', "ro-$who-$tag@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    /**
     * A task as a check-out and cleaning would have left it.
     */
    private function task(int $roomId, string $status, bool $waived = false, ?int $propertyId = null): int
    {
        $open = $status !== 'inspected' && $status !== 'void' && !$waived;

        return $this->insertRow('HousekeepingTasks', [
            'property_id' => $propertyId ?? $this->propertyId, 'room_id' => $roomId, 'kind' => 'checkout',
            'status' => $status, 'open_room_id' => $open ? $roomId : null, 'inspection_waived' => $waived,
            'version' => 1,
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function report(array $extra = []): array
    {
        $this->callAs($this->managerToken, 'POST', '/api/work-orders', $extra + [
            'room_id' => $this->roomA, 'title' => 'Leaking tap',
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());

        return $this->responseJson()['work_order'];
    }

    /**
     * @return array<string, mixed>
     */
    private function attention(string $token): array
    {
        $this->callAs($token, 'GET', '/api/operations/today');
        $this->assertResponseOk((string)$this->_response->getBody());

        return $this->responseJson()['operations']['attention'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function feed(): array
    {
        $this->callAs($this->managerToken, 'GET', '/api/operations/activity');
        $this->assertResponseOk((string)$this->_response->getBody());

        return $this->responseJson()['activity'];
    }

    public function testTheCountsAreNullWithoutTheViewPermissionAndZeroWhenNothingIsOpen(): void
    {
        // The Manager holds the view permissions since the starter roles migration.
        $manager = $this->attention($this->adminToken);
        foreach (['rooms_to_clean', 'rooms_to_inspect', 'open_work_orders', 'urgent_work_orders'] as $key) {
            $this->assertIsInt($manager[$key], $key);
        }
        foreach ([$this->opsOnlyToken] as $token) {
            $a = $this->attention($token);
            foreach (['rooms_to_clean', 'rooms_to_inspect', 'open_work_orders', 'urgent_work_orders'] as $key) {
                $this->assertArrayHasKey($key, $a);
                $this->assertNull($a[$key], "$key is hidden without the permission");
            }
        }
        $a = $this->attention($this->managerToken);
        foreach (['rooms_to_clean', 'rooms_to_inspect', 'open_work_orders', 'urgent_work_orders'] as $key) {
            $this->assertSame(0, $a[$key], $key);
        }
    }

    public function testRoomsToCleanAndToInspectCountOpenTasksOnlyAndNeverWaivedOnes(): void
    {
        $this->task($this->roomA, 'dirty');
        $this->task($this->roomB, 'in_progress');
        $this->task($this->roomC, 'cleaned');
        $this->task($this->roomD, 'cleaned', true);
        // History: finished, void and another hotel's tasks are not counted.
        $this->task($this->roomA, 'inspected');
        $this->task($this->roomB, 'void');
        $otherRoom = $this->insertRow('Rooms', [
            'property_id' => $this->otherPropertyId, 'room_number' => 'X-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->task($otherRoom, 'dirty', false, $this->otherPropertyId);

        $a = $this->attention($this->managerToken);
        $this->assertSame(2, $a['rooms_to_clean'], 'dirty and cleaning');
        $this->assertSame(1, $a['rooms_to_inspect'], 'cleaned and waiting, not waived');

        $other = $this->attention($this->otherToken);
        $this->assertSame(1, $other['rooms_to_clean']);
        $this->assertSame(0, $other['rooms_to_inspect']);
    }

    public function testOpenAndUrgentWorkOrdersCountActiveOnes(): void
    {
        $this->report(['title' => 'Squeaky door', 'priority' => 'low']);
        $this->report(['title' => 'Dim lamp']);
        $urgent = $this->report(['title' => 'Pump failed', 'room_id' => null, 'location' => 'Pool', 'priority' => 'urgent']);
        $done = $this->report(['title' => 'Old job', 'priority' => 'urgent']);
        $this->callAs($this->managerToken, 'POST', '/api/work-orders/' . $done['id'] . '/complete', ['version' => 1]);
        $this->assertResponseOk((string)$this->_response->getBody());

        $a = $this->attention($this->managerToken);
        $this->assertSame(3, $a['open_work_orders'], 'open and in progress, not done');
        $this->assertSame(1, $a['urgent_work_orders']);

        $this->callAs($this->managerToken, 'POST', '/api/work-orders/' . $urgent['id'] . '/void', [
            'version' => 1, 'reason' => 'Wrong pool',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $a = $this->attention($this->managerToken);
        $this->assertSame(2, $a['open_work_orders']);
        $this->assertSame(0, $a['urgent_work_orders']);

        $this->assertSame(0, $this->attention($this->otherToken)['open_work_orders'], 'another hotel counts its own');
    }

    public function testActivityHearsOnlyTheRoomExceptions(): void
    {
        // Routine: a task done and passed, an ordinary and a low work order.
        $routine = $this->task($this->roomA, 'cleaned');
        $this->callAs($this->managerToken, 'POST', "/api/housekeeping/tasks/$routine/void", [
            'version' => 1, 'reason' => 'Guest extended',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->report(['title' => 'Dim lamp']);
        $this->report(['title' => 'Squeaky door', 'priority' => 'low']);
        $this->assertSame([], array_filter(
            $this->feed(),
            fn($l) => $l['type'] === 'work_order',
        ), 'ordinary reports stay out of Activity');

        $sent = $this->task($this->roomB, 'cleaned');
        $this->callAs($this->managerToken, 'POST', "/api/housekeeping/tasks/$sent/send-back", [
            'version' => 1, 'reason' => 'Dust under the bed',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());

        $urgent = $this->report(['title' => 'Ceiling is coming down', 'room_id' => $this->roomC, 'priority' => 'urgent']);
        $this->callAs($this->managerToken, 'POST', '/api/work-orders/' . $urgent['id'] . '/link-service', [
            'version' => 1, 'service_status' => 'maintenance', 'reason' => 'Plasterer coming',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->callAs($this->managerToken, 'POST', '/api/work-orders/' . $urgent['id'] . '/void', [
            'version' => 2, 'reason' => 'Fixed by the guest',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->callAs($this->managerToken, 'POST', '/api/work-orders/' . $urgent['id'] . '/reopen', [
            'version' => 3, 'reason' => 'It came back',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        // Routine steps of that order never reach the feed.
        $this->callAs($this->managerToken, 'POST', '/api/work-orders/' . $urgent['id'] . '/start', ['version' => 4]);
        $this->assertResponseOk((string)$this->_response->getBody());

        $lines = $this->feed();
        $rooms = array_values(array_filter($lines, fn($l) => in_array($l['type'], ['housekeeping', 'work_order'], true)));
        $summary = array_map(fn($l) => $l['type'] . ':' . $l['event'], $rooms);
        sort($summary);
        $this->assertSame([
            'housekeeping:sent_back',
            'housekeeping:voided',
            'work_order:reopened',
            'work_order:reported_urgent',
            'work_order:room_linked',
            'work_order:voided',
        ], $summary);

        $byEvent = [];
        foreach ($rooms as $line) {
            $byEvent[$line['type'] . ':' . $line['event']] = $line;
        }
        $back = $byEvent['housekeeping:sent_back'];
        $this->assertSame('R-2', $back['room']);
        $this->assertSame('Dust under the bed', $back['reason']);
        $this->assertNotNull($back['actor']);
        $this->assertNotNull($back['at']);
        $this->assertSame($sent, $back['task_id']);
        $reported = $byEvent['work_order:reported_urgent'];
        $this->assertSame('R-3', $reported['room']);
        $this->assertSame('Ceiling is coming down', $reported['title']);
        $this->assertSame('urgent', $reported['priority']);
        $this->assertSame((int)$urgent['id'], $reported['work_order_id']);
        $this->assertSame('Fixed by the guest', $byEvent['work_order:voided']['reason']);
        $this->assertSame('It came back', $byEvent['work_order:reopened']['reason']);
        $this->assertStringNotContainsString('guest_name', json_encode($rooms));
    }

    public function testActivityShowsOnlyThisHotelsRoomLines(): void
    {
        $id = $this->task($this->roomA, 'cleaned');
        $this->callAs($this->managerToken, 'POST', "/api/housekeeping/tasks/$id/send-back", [
            'version' => 1, 'reason' => 'Dust',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());

        $this->callAs($this->otherToken, 'GET', '/api/operations/activity');
        $this->assertResponseOk();
        $this->assertSame([], array_filter(
            $this->responseJson()['activity'],
            fn($l) => in_array($l['type'], ['housekeeping', 'work_order'], true),
        ));
    }
}
