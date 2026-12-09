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
 * Rooms R2 (contract specs/rooms-housekeeping-contract.md): work orders, who
 * may do what to them, that completing one never touches a room's service
 * status while link-service does (through the room's own ledger), and that
 * nothing is granted to the presets.
 *
 * No built-in role holds the new permissions, so the people who act here hold
 * test-made custom roles.
 */
class WorkOrdersApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private const VIEW = Permissions::ROOMS_WORKORDER_VIEW;

    private Connection $connection;
    private int $propertyId;
    private int $otherPropertyId;
    private string $ownerToken;
    private string $adminToken;
    private string $deskToken;
    private string $managerToken;
    private string $reporterToken;
    private string $fixerToken;
    private string $fixer2Token;
    private string $otherToken;
    private int $managerId;
    private int $reporterId;
    private int $fixerId;
    private int $fixer2Id;
    private int $roomA;
    private int $roomB;
    private int $otherRoom;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Work Order Inn');
        $this->otherPropertyId = $this->createProperty('Other Work Order Inn');
        $this->ownerToken = $this->makeUser(null, 'owner', "wo-owner-$tag@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "wo-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "wo-desk-$tag@example.test");

        $all = [
            self::VIEW, Permissions::ROOMS_WORKORDER_VIEW_HISTORY, Permissions::ROOMS_WORKORDER_REPORT,
            Permissions::ROOMS_WORKORDER_UPDATE, Permissions::ROOMS_WORKORDER_VOID,
            Permissions::ROOMS_ROOM_UPDATE_STATUS, Permissions::ROOMS_ROOM_REMOVE_FROM_SERVICE,
        ];
        $this->managerToken = $this->holder($this->propertyId, 'manager', $all, $tag);
        $this->reporterToken = $this->holder($this->propertyId, 'reporter', [self::VIEW, Permissions::ROOMS_WORKORDER_REPORT], $tag);
        // Can work orders and set maintenance, but not take a room out of service.
        $this->fixerToken = $this->holder($this->propertyId, 'fixer', [
            self::VIEW, Permissions::ROOMS_WORKORDER_UPDATE, Permissions::ROOMS_ROOM_UPDATE_STATUS,
        ], $tag);
        $this->fixer2Token = $this->holder($this->propertyId, 'fixer2', [self::VIEW, Permissions::ROOMS_WORKORDER_UPDATE], $tag);
        $this->otherToken = $this->holder($this->otherPropertyId, 'other', $all, $tag);
        $this->managerId = $this->userIdFor($this->managerToken);
        $this->reporterId = $this->userIdFor($this->reporterToken);
        $this->fixerId = $this->userIdFor($this->fixerToken);
        $this->fixer2Id = $this->userIdFor($this->fixer2Token);

        $this->roomA = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'W-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->roomB = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'W-2', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->otherRoom = $this->insertRow('Rooms', [
            'property_id' => $this->otherPropertyId, 'room_number' => 'X-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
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
     * An account at the property whose role is a custom one holding exactly `$permissions`.
     *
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
            "WO $who $tag",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($propertyId, 'receptionist', "wo-$who-$tag@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed> The new work order.
     */
    private function report(array $extra = [], ?string $token = null): array
    {
        $this->callAs($token ?? $this->reporterToken, 'POST', '/api/work-orders', $extra + [
            'room_id' => $this->roomA, 'title' => 'Leaking tap', 'priority' => 'normal',
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());

        return $this->responseJson()['work_order'];
    }

    /**
     * @return array<string, mixed>
     */
    private function order(int $id, ?string $token = null): array
    {
        $this->callAs($token ?? $this->managerToken, 'GET', "/api/work-orders/$id");
        $this->assertResponseOk((string)$this->_response->getBody());

        return $this->responseJson()['work_order'];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function act(string $token, int $id, string $action, array $extra = []): void
    {
        $version = $extra['version'] ?? $this->order($id)['version'];
        $this->callAs($token, 'POST', "/api/work-orders/$id/$action", ['version' => $version] + $extra);
    }

    /**
     * @return list<\Cake\Datasource\EntityInterface>
     */
    private function events(int $id): array
    {
        return $this->getTableLocator()->get('WorkOrderEvents')->find()
            ->where(['work_order_id' => $id])->orderBy(['id' => 'ASC'])->all()->toList();
    }

    private function eventCount(): int
    {
        return $this->getTableLocator()->get('WorkOrderEvents')->find()
            ->where(['property_id' => $this->propertyId])->count();
    }

    private function serviceOf(int $roomId): string
    {
        return (string)$this->getTableLocator()->get('Rooms')->get($roomId)->service_status;
    }

    public function testTheBuiltInRolesHoldWhatTheCatalogGrants(): void
    {
        foreach ([$this->adminToken, $this->deskToken] as $token) {
            $this->callAs($token, 'GET', '/api/work-orders');
            $this->assertResponseOk();
        }
        $this->callAs($this->adminToken, 'GET', '/api/work-orders/assignees');
        $this->assertResponseOk();
        // Front Desk Staff reports and reads; fixing, voiding and the history are not theirs.
        $this->callAs($this->deskToken, 'GET', '/api/work-orders/assignees');
        $this->assertResponseCode(403);
        $this->callAs($this->deskToken, 'POST', '/api/work-orders', ['title' => 'Light out', 'location' => 'Lobby']);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $held = Permissions::ROLE_GRANTS['receptionist'];
        foreach (
            [
                Permissions::ROOMS_WORKORDER_UPDATE, Permissions::ROOMS_WORKORDER_VOID,
                Permissions::ROOMS_WORKORDER_VIEW_HISTORY,
            ] as $permission
        ) {
            $this->assertNotContains($permission, $held);
            $this->assertContains($permission, Permissions::ROLE_GRANTS['admin']);
        }
    }

    public function testNoBuiltInRoleHoldsTheNewPermissionsSoEverythingIsLockedByDefault(): void
    {
        foreach ([$this->adminToken, $this->deskToken] as $token) {
            foreach (['/api/work-orders', '/api/work-orders/assignees'] as $url) {
                $this->callAs($token, 'GET', $url);
                $this->assertResponseCode(403, $url);
            }
            $this->callAs($token, 'POST', '/api/work-orders', ['title' => 'x', 'location' => 'Lobby']);
            $this->assertResponseCode(403);
        }
        foreach (Permissions::ROLE_GRANTS as $role => $grants) {
            foreach ($grants as $permission) {
                $this->assertStringStartsNotWith('rooms.workorder.', $permission, "$role must not hold it yet");
            }
        }
    }

    public function testReportingForARoomOrACommonAreaAndWhatItRecords(): void
    {
        $order = $this->report(['description' => 'Drips all night']);
        $this->assertSame('open', $order['status']);
        $this->assertSame('normal', $order['priority']);
        $this->assertSame($this->roomA, $order['room_id']);
        $this->assertSame('W-1', $order['room_number']);
        $this->assertNull($order['location']);
        $this->assertSame($this->reporterId, $order['reported_by']['id']);
        $this->assertNull($order['assigned_to']);
        $this->assertSame(1, $order['version']);

        $events = $this->events((int)$order['id']);
        $this->assertSame(['reported'], array_map(fn($e) => $e->event_type, $events));
        $this->assertSame($this->reporterId, (int)$events[0]->actor_id);
        $this->assertNotSame('', (string)$events[0]->correlation_id);
        $this->assertSame($this->roomA, (int)$events[0]->room_id);
        $this->assertSame('W-1', $events[0]->snapshot['room_number']);

        // A common area: no room, a place instead.
        $lobby = $this->report(['room_id' => null, 'location' => 'Lobby', 'title' => 'Broken sofa', 'priority' => 'low']);
        $this->assertNull($lobby['room_id']);
        $this->assertNull($lobby['room_number']);
        $this->assertSame('Lobby', $lobby['location']);
        $this->assertSame('low', $lobby['priority']);

        // A room named wins over a place typed in.
        $both = $this->report(['location' => 'Ignored']);
        $this->assertNull($both['location']);
    }

    public function testReportingNeedsARoomOrAPlaceATitleAndASaneInput(): void
    {
        $before = $this->eventCount();
        $bad = [
            ['room_id' => null, 'location' => null],
            ['title' => ''],
            ['title' => str_repeat('x', 151)],
            ['priority' => 'whenever'],
            ['room_id' => 'abc'],
            ['description' => ['no']],
            ['room_id' => null, 'location' => str_repeat('y', 101)],
        ];
        foreach ($bad as $i => $extra) {
            $this->callAs($this->reporterToken, 'POST', '/api/work-orders', $extra + [
                'room_id' => $this->roomA, 'title' => 'Fine',
            ]);
            $this->assertResponseCode(400, "case $i");
        }
        // Another hotel's room is never revealed.
        $this->callAs($this->reporterToken, 'POST', '/api/work-orders', ['room_id' => $this->otherRoom, 'title' => 'Sneaky']);
        $this->assertResponseCode(404);
        $this->assertSame($before, $this->eventCount());
        $this->assertSame(0, $this->getTableLocator()->get('WorkOrders')->find()
            ->where(['property_id' => $this->propertyId])->count());
    }

    public function testAnUrgentReportIsItsOwnEventTypeAndTheFeedHearsOnlyTheExceptions(): void
    {
        $normal = $this->report();
        $urgent = $this->report(['room_id' => $this->roomB, 'title' => 'Ceiling is coming down', 'priority' => 'urgent']);
        $this->assertSame(['reported_urgent'], array_map(fn($e) => $e->event_type, $this->events((int)$urgent['id'])));

        $id = (int)$normal['id'];
        $this->act($this->fixerToken, $id, 'start');
        $this->act($this->fixerToken, $id, 'complete');
        $this->act($this->managerToken, (int)$urgent['id'], 'void', ['reason' => 'Fixed by the guest']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->act($this->managerToken, (int)$urgent['id'], 'reopen', ['reason' => 'It came back']);
        $this->assertResponseOk((string)$this->_response->getBody());

        $types = $this->getTableLocator()->get('ActivityIndex')->find()
            ->where(['property_id' => $this->propertyId, 'event_table' => 'work_order_events'])
            ->orderBy(['id' => 'ASC'])->all()->extract('event_type')->toList();
        $this->assertSame(['reported_urgent', 'voided', 'reopened'], $types);
    }

    public function testTheWorkIsStartedEditedCompletedAndNeverRepeated(): void
    {
        $id = (int)$this->report()['id'];

        $this->act($this->fixerToken, $id, 'start');
        $this->assertResponseOk((string)$this->_response->getBody());
        $order = $this->responseJson()['work_order'];
        $this->assertSame('in_progress', $order['status']);
        $this->assertSame($this->fixerId, $order['assigned_to']['id'], 'starting takes an unassigned order');
        $this->assertNotNull($order['started_at']);

        $this->act($this->fixerToken, $id, 'start');
        $this->assertResponseCode(400, 'already started');

        $this->callAs($this->fixerToken, 'PATCH', "/api/work-orders/$id", [
            'title' => 'Leaking tap, hot side', 'priority' => 'urgent', 'version' => $order['version'],
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $edited = $this->responseJson()['work_order'];
        $this->assertSame('Leaking tap, hot side', $edited['title']);
        $this->assertSame('urgent', $edited['priority']);
        $updated = $this->events($id)[2];
        $this->assertSame('updated', $updated->event_type);
        $this->assertSame(['Leaking tap', 'Leaking tap, hot side'], $updated->changes['title']);
        $this->assertSame(['normal', 'urgent'], $updated->changes['priority']);

        $this->callAs($this->fixerToken, 'PATCH', "/api/work-orders/$id", [
            'title' => 'Leaking tap, hot side', 'version' => $edited['version'],
        ]);
        $this->assertResponseCode(400, 'nothing changed');
        $this->callAs($this->fixerToken, 'PATCH', "/api/work-orders/$id", ['version' => $edited['version']]);
        $this->assertResponseCode(400, 'nothing sent');
        $this->callAs($this->fixerToken, 'PATCH', "/api/work-orders/$id", [
            'title' => 'Stale', 'version' => 1,
        ]);
        $this->assertResponseCode(409);
        $this->callAs($this->fixerToken, 'PATCH', "/api/work-orders/$id", ['title' => 'No version']);
        $this->assertResponseCode(400);

        $before = $this->eventCount();
        $this->act($this->fixerToken, $id, 'complete');
        $this->assertResponseOk((string)$this->_response->getBody());
        $done = $this->responseJson()['work_order'];
        $this->assertSame('done', $done['status']);
        $this->assertSame($this->fixerId, $done['completed_by']['id']);
        $this->assertNotNull($done['completed_at']);
        $this->assertSame($before + 1, $this->eventCount());

        $this->act($this->fixerToken, $id, 'complete', ['version' => $edited['version']]);
        $this->assertResponseCode(409, 'the second of two identical requests is refused');
        $this->act($this->fixerToken, $id, 'complete');
        $this->assertResponseCode(400, 'already done');
        $this->callAs($this->fixerToken, 'PATCH', "/api/work-orders/$id", ['title' => 'Late', 'version' => $this->order($id)['version']]);
        $this->assertResponseCode(400, 'a done order is not edited');
        $this->assertSame($before + 1, $this->eventCount(), 'refused requests record nothing');
        $this->assertSame(
            ['reported', 'started', 'updated', 'completed'],
            array_map(fn($e) => $e->event_type, $this->events($id)),
        );
    }

    public function testCompletingNeverChangesTheRoomsServiceStatus(): void
    {
        $id = (int)$this->report()['id'];
        $this->act($this->managerToken, $id, 'link-service', ['service_status' => 'maintenance', 'reason' => 'Plumber coming']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('maintenance', $this->serviceOf($this->roomA));

        $this->act($this->managerToken, $id, 'complete');
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('maintenance', $this->serviceOf($this->roomA), 'completing is not returning the room to service');
    }

    public function testAnAssigneeMustBeSomeoneHoldingTheUpdatePermission(): void
    {
        $id = (int)$this->report()['id'];
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->reporterId]);
        $this->assertResponseCode(400, 'a reporter cannot be given work');
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => 999999999]);
        $this->assertResponseCode(400);
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => 'abc']);
        $this->assertResponseCode(400);
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->userIdFor($this->otherToken)]);
        $this->assertResponseCode(400, 'nobody from another hotel');

        $this->callAs($this->fixerToken, 'GET', '/api/work-orders/assignees');
        $this->assertResponseOk();
        $ids = array_column($this->responseJson()['assignees'], 'id');
        $this->assertContains($this->fixerId, $ids);
        $this->assertContains($this->fixer2Id, $ids);
        $this->assertContains($this->managerId, $ids);
        $this->assertNotContains($this->reporterId, $ids);
        $this->assertNotContains($this->userIdFor($this->otherToken), $ids);
        $this->callAs($this->reporterToken, 'GET', '/api/work-orders/assignees');
        $this->assertResponseCode(403);

        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->fixerId]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame($this->fixerId, $this->responseJson()['work_order']['assigned_to']['id']);
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->fixerId]);
        $this->assertResponseCode(400, 'already assigned');
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->fixer2Id]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $change = $this->events($id)[2];
        $this->assertSame([$this->fixerId, $this->fixer2Id], $change->changes['assigned_to']);
    }

    public function testVoidingAndReopeningNeedAReasonAndAManager(): void
    {
        $id = (int)$this->report()['id'];
        $this->act($this->fixerToken, $id, 'void', ['reason' => 'Not mine to void']);
        $this->assertResponseCode(403);
        $this->act($this->managerToken, $id, 'void');
        $this->assertResponseCode(400, 'a reason is required');
        $this->act($this->managerToken, $id, 'reopen', ['reason' => 'Not done yet']);
        $this->assertResponseCode(400, 'an open order is not reopened');

        $this->act($this->managerToken, $id, 'void', ['reason' => 'Duplicate of another report']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('void', $this->responseJson()['work_order']['status']);
        $this->act($this->managerToken, $id, 'void', ['reason' => 'Again']);
        $this->assertResponseCode(400, 'already void');
        $this->act($this->fixerToken, $id, 'start');
        $this->assertResponseCode(400, 'a void order is not started');
        $this->act($this->fixerToken, $id, 'complete');
        $this->assertResponseCode(400);

        $this->act($this->fixerToken, $id, 'reopen', ['reason' => 'Mine to reopen?']);
        $this->assertResponseCode(403);
        $this->act($this->managerToken, $id, 'reopen');
        $this->assertResponseCode(400, 'a reason is required');
        $this->act($this->managerToken, $id, 'reopen', ['reason' => 'Still leaking']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $reopened = $this->responseJson()['work_order'];
        $this->assertSame('open', $reopened['status']);
        $this->assertNull($reopened['completed_by']);

        $events = $this->events($id);
        $this->assertSame(['reported', 'voided', 'reopened'], array_map(fn($e) => $e->event_type, $events));
        $this->assertSame('Duplicate of another report', $events[1]->reason);
        $this->assertSame('Still leaking', $events[2]->reason);

        // A finished one can be reopened too, and who did it stays out of the open order.
        $this->act($this->fixerToken, $id, 'complete');
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->act($this->managerToken, $id, 'reopen', ['reason' => 'Came back']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertNull($this->responseJson()['work_order']['completed_at']);
    }

    public function testLinkServiceChangesTheRoomThroughItsOwnLedgerAndKeepsAPointer(): void
    {
        $id = (int)$this->report()['id'];

        $this->act($this->fixerToken, $id, 'link-service', ['service_status' => 'maintenance']);
        $this->assertResponseCode(400, 'maintenance needs a reason, as everywhere');
        $this->assertSame('in_service', $this->serviceOf($this->roomA));
        $this->act($this->fixerToken, $id, 'link-service', ['service_status' => 'sideways', 'reason' => 'x']);
        $this->assertResponseCode(400);

        $this->act($this->fixerToken, $id, 'link-service', ['service_status' => 'maintenance', 'reason' => 'Plumber coming']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $order = $this->responseJson()['work_order'];
        $this->assertSame('maintenance', $this->serviceOf($this->roomA));
        $roomEvent = $this->getTableLocator()->get('RoomEvents')->find()
            ->where(['room_id' => $this->roomA])->orderBy(['id' => 'DESC'])->firstOrFail();
        $this->assertSame((int)$roomEvent->id, $order['room_event_id']);
        $this->assertSame('Plumber coming', $roomEvent->reason);
        $this->assertSame($this->fixerId, (int)$roomEvent->actor_id);
        $this->assertSame('in_service', $roomEvent->service_before);
        $this->assertSame('maintenance', $roomEvent->service_after);

        $linked = $this->events($id)[1];
        $this->assertSame('room_linked', $linked->event_type);
        $this->assertSame((int)$roomEvent->id, $linked->changes['room_event_id'][1]);
        $this->assertSame(['in_service', 'maintenance'], $linked->changes['service_status']);

        // The status it already has is refused and records nothing.
        $events = $this->eventCount();
        $this->act($this->fixerToken, $id, 'link-service', ['service_status' => 'maintenance', 'reason' => 'Again']);
        $this->assertResponseCode(400);
        $this->assertSame($events, $this->eventCount());

        // Out of service, and back from it, needs the Manager's permission.
        $this->act($this->fixerToken, $id, 'link-service', ['service_status' => 'out_of_service', 'reason' => 'Flooded']);
        $this->assertResponseCode(403);
        $this->assertSame('maintenance', $this->serviceOf($this->roomA));
        $this->act($this->managerToken, $id, 'link-service', ['service_status' => 'out_of_service', 'reason' => 'Flooded']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->act($this->fixerToken, $id, 'link-service', ['service_status' => 'in_service']);
        $this->assertResponseCode(403, 'returning from out of service is the Manager\'s');
        $this->act($this->managerToken, $id, 'link-service', ['service_status' => 'in_service', 'reason' => 'Dried and checked']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('in_service', $this->serviceOf($this->roomA));
    }

    public function testLinkServiceNeedsTheServicePermissionAndARoom(): void
    {
        $id = (int)$this->report()['id'];
        // fixer2 may update work orders but holds no permission to change a room's service.
        $this->act($this->fixer2Token, $id, 'link-service', ['service_status' => 'maintenance', 'reason' => 'x']);
        $this->assertResponseCode(403);
        $this->assertSame('in_service', $this->serviceOf($this->roomA));

        $lobby = (int)$this->report(['room_id' => null, 'location' => 'Lobby', 'title' => 'Broken sofa'])['id'];
        $this->act($this->managerToken, $lobby, 'link-service', ['service_status' => 'maintenance', 'reason' => 'x']);
        $this->assertResponseCode(400, 'a common area has no room');

        $this->act($this->managerToken, $id, 'void', ['reason' => 'Not needed']);
        $this->act($this->managerToken, $id, 'link-service', ['service_status' => 'maintenance', 'reason' => 'x']);
        $this->assertResponseCode(400, 'a void order does not change a room');
        $this->assertSame('in_service', $this->serviceOf($this->roomA));
    }

    public function testTheListFiltersOrdersAndCounts(): void
    {
        $low = (int)$this->report(['title' => 'Squeaky door', 'priority' => 'low'])['id'];
        $normal = (int)$this->report(['room_id' => $this->roomB, 'title' => 'Dim lamp'])['id'];
        $urgent = (int)$this->report(['room_id' => null, 'location' => 'Pool', 'title' => 'Pump failed', 'priority' => 'urgent'])['id'];
        $done = (int)$this->report(['title' => 'Old job'])['id'];
        $this->act($this->fixerToken, $done, 'complete');
        $this->act($this->fixerToken, $normal, 'start');

        $this->callAs($this->reporterToken, 'GET', '/api/work-orders');
        $this->assertResponseOk();
        $json = $this->responseJson();
        $this->assertSame([$urgent, $normal, $low], array_column($json['work_orders'], 'id'), 'urgent first, then the oldest');
        $this->assertSame(3, $json['total']);
        $this->assertSame(['open' => 2, 'in_progress' => 1, 'done' => 1, 'void' => 0], $json['counts']);

        $this->callAs($this->reporterToken, 'GET', '/api/work-orders?status=done');
        $this->assertSame([$done], array_column($this->responseJson()['work_orders'], 'id'));
        $this->callAs($this->reporterToken, 'GET', '/api/work-orders?status=all');
        $this->assertCount(4, $this->responseJson()['work_orders']);
        $this->callAs($this->reporterToken, 'GET', '/api/work-orders?priority=low');
        $this->assertSame([$low], array_column($this->responseJson()['work_orders'], 'id'));
        $this->callAs($this->reporterToken, 'GET', '/api/work-orders?room_id=' . $this->roomB);
        $this->assertSame([$normal], array_column($this->responseJson()['work_orders'], 'id'));
        $this->callAs($this->fixerToken, 'GET', '/api/work-orders?assigned_to=me');
        $this->assertSame([$normal], array_column($this->responseJson()['work_orders'], 'id'));
        $this->callAs($this->fixerToken, 'GET', '/api/work-orders?assigned_to=unassigned');
        $this->assertSame([$urgent, $low], array_column($this->responseJson()['work_orders'], 'id'));
        foreach (['status=bogus', 'priority=whenever', 'assigned_to=x', 'room_id=x', 'page=0'] as $query) {
            $this->callAs($this->reporterToken, 'GET', "/api/work-orders?$query");
            $this->assertResponseCode(400, $query);
        }
    }

    public function testHistoryListsEveryStepWithWhoAndTheRequest(): void
    {
        $id = (int)$this->report()['id'];
        $this->act($this->fixerToken, $id, 'start');
        $this->act($this->managerToken, $id, 'void', ['reason' => 'Wrong room']);
        $request = $this->_response->getHeaderLine('X-Request-Id');

        $this->callAs($this->managerToken, 'GET', "/api/work-orders/$id/history");
        $this->assertResponseOk();
        $history = $this->responseJson()['history'];
        $this->assertSame(['voided', 'started', 'reported'], array_column($history, 'event'));
        $this->assertSame('Wrong room', $history[0]['reason']);
        $this->assertSame($request, $history[0]['request_id']);
        $this->assertSame($this->managerId, $history[0]['actor_id']);

        $this->callAs($this->fixerToken, 'GET', "/api/work-orders/$id/history");
        $this->assertResponseCode(403, 'history is for Managers');
    }

    public function testAnotherPropertySeesNothingOfOurWorkOrdersAndCannotChangeThem(): void
    {
        $id = (int)$this->report()['id'];
        foreach (["/api/work-orders/$id", "/api/work-orders/$id/history"] as $url) {
            $this->callAs($this->otherToken, 'GET', $url);
            $this->assertResponseCode(404, $url);
        }
        $events = $this->eventCount();
        foreach (['start', 'complete', 'assign', 'link-service'] as $action) {
            $this->callAs($this->otherToken, 'POST', "/api/work-orders/$id/$action", [
                'version' => 1, 'assigned_to' => 1, 'service_status' => 'maintenance', 'reason' => 'x',
            ]);
            $this->assertResponseCode(404, $action);
        }
        foreach (['void', 'reopen'] as $action) {
            $this->callAs($this->otherToken, 'POST', "/api/work-orders/$id/$action", ['version' => 1, 'reason' => 'x']);
            $this->assertResponseCode(404, $action);
        }
        $this->callAs($this->otherToken, 'PATCH', "/api/work-orders/$id", ['title' => 'Mine now', 'version' => 1]);
        $this->assertResponseCode(404);
        $this->assertSame($events, $this->eventCount());
        $this->assertSame('in_service', $this->serviceOf($this->roomA));

        $this->callAs($this->otherToken, 'GET', '/api/work-orders');
        $this->assertResponseOk();
        $this->assertSame([], $this->responseJson()['work_orders']);
        $this->assertSame(0, $this->responseJson()['counts']['open']);
    }
}
