<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use App\Event\EventContext;
use App\Model\BusinessTime;
use Cake\Database\Connection;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Rooms R1 (contract specs/rooms-housekeeping-contract.md): the cleaning task a
 * check-out opens, who may do what to it, the inspection rule, the setting that
 * switches inspection off, and that nothing is granted to the presets.
 *
 * No built-in role holds the new permissions, so the people who act here hold
 * test-made custom roles.
 */
class HousekeepingApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private const VIEW = Permissions::ROOMS_HOUSEKEEPING_VIEW;
    private const HISTORY = Permissions::ROOMS_HOUSEKEEPING_VIEW_HISTORY;

    private Connection $connection;
    private int $propertyId;
    private int $otherPropertyId;
    private string $ownerToken;
    private string $adminToken;
    private string $deskToken;
    private string $managerToken;
    private string $cleanerToken;
    private string $cleaner2Token;
    private string $inspectorToken;
    private string $otherToken;
    private int $managerId;
    private int $cleanerId;
    private int $cleaner2Id;
    private int $inspectorId;
    private int $roomA;
    private int $roomB;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Housekeeping Inn');
        $this->otherPropertyId = $this->createProperty('Other Housekeeping Inn');
        $this->ownerToken = $this->makeUser(null, 'owner', "hk-owner-$tag@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "hk-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "hk-desk-$tag@example.test");

        $all = [
            self::VIEW, self::HISTORY,
            Permissions::ROOMS_HOUSEKEEPING_CLEAN, Permissions::ROOMS_HOUSEKEEPING_ASSIGN,
            Permissions::ROOMS_HOUSEKEEPING_INSPECT, Permissions::ROOMS_HOUSEKEEPING_SEND_BACK,
            Permissions::ROOMS_HOUSEKEEPING_VOID, Permissions::SETTINGS_HOUSEKEEPING_MANAGE,
        ];
        $this->managerToken = $this->holder($this->propertyId, 'manager', $all, $tag);
        $this->cleanerToken = $this->holder($this->propertyId, 'cleaner', [self::VIEW, Permissions::ROOMS_HOUSEKEEPING_CLEAN], $tag);
        $this->cleaner2Token = $this->holder($this->propertyId, 'cleaner2', [self::VIEW, Permissions::ROOMS_HOUSEKEEPING_CLEAN], $tag);
        $this->inspectorToken = $this->holder($this->propertyId, 'inspector', [self::VIEW, Permissions::ROOMS_HOUSEKEEPING_INSPECT], $tag);
        $this->otherToken = $this->holder($this->otherPropertyId, 'other', $all, $tag);
        $this->managerId = $this->userIdFor($this->managerToken);
        $this->cleanerId = $this->userIdFor($this->cleanerToken);
        $this->cleaner2Id = $this->userIdFor($this->cleaner2Token);
        $this->inspectorId = $this->userIdFor($this->inspectorToken);

        $this->roomA = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'H-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->roomB = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'H-2', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => null, 'base_rate' => 1000]);
        $this->insertRow('BookingSources', ['property_id' => $this->propertyId, 'name' => 'Agoda', 'code' => 'agoda']);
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
            "HK $who $tag",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($propertyId, 'receptionist', "hk-$who-$tag@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    private function day(int $offset): string
    {
        return BusinessTime::today()->addDays($offset)->format('Y-m-d');
    }

    /**
     * An online booking for today (no guest named), checked in, then checked out.
     *
     * @return array<string, mixed> The check-out's reservation answer.
     */
    private function stay(int $roomId, bool $checkOut = true): array
    {
        $this->callAs($this->deskToken, 'POST', '/api/reservations', [
            'room_id' => $roomId, 'source' => 'agoda', 'booking_reference' => 'AG-' . uniqid(),
            'check_in' => $this->day(0), 'check_out' => $this->day(2), 'total_guests' => 1,
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $id = (int)$this->responseJson()['reservation']['id'];
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/check-in");
        $this->assertResponseOk((string)$this->_response->getBody());
        if (!$checkOut) {
            return $this->responseJson()['reservation'];
        }
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/check-out");
        $this->assertResponseOk((string)$this->_response->getBody());

        return $this->responseJson()['reservation'];
    }

    /** A Dirty task for the room, made by a real check-out. */
    private function dirtyTask(int $roomId): int
    {
        $taskId = $this->stay($roomId)['housekeeping_task_id'];
        $this->assertNotNull($taskId);

        return (int)$taskId;
    }

    /**
     * @return array<string, mixed>
     */
    private function task(int $id, ?string $token = null): array
    {
        $this->callAs($token ?? $this->managerToken, 'GET', "/api/housekeeping/tasks/$id");
        $this->assertResponseOk((string)$this->_response->getBody());

        return $this->responseJson()['task'];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function act(string $token, int $id, string $action, array $extra = []): void
    {
        $version = $extra['version'] ?? $this->task($id)['version'];
        $this->callAs($token, 'POST', "/api/housekeeping/tasks/$id/$action", ['version' => $version] + $extra);
    }

    private function events(int $taskId): array
    {
        return $this->getTableLocator()->get('HousekeepingEvents')->find()
            ->where(['task_id' => $taskId])->orderBy(['id' => 'ASC'])->all()->toList();
    }

    private function eventCount(): int
    {
        return $this->getTableLocator()->get('HousekeepingEvents')->find()
            ->where(['property_id' => $this->propertyId])->count();
    }

    public function testTheBuiltInRolesHoldWhatTheCatalogGrants(): void
    {
        foreach (['/api/housekeeping/board', '/api/housekeeping/tasks', '/api/housekeeping-settings'] as $url) {
            foreach ([$this->adminToken, $this->deskToken] as $token) {
                $this->callAs($token, 'GET', $url);
                $this->assertResponseOk($url);
            }
        }
        // Inspecting, sending back, voiding and the setting are the Manager's alone.
        foreach (Permissions::ROLE_GRANTS['receptionist'] as $permission) {
            $this->assertNotContains($permission, [
                Permissions::ROOMS_HOUSEKEEPING_ASSIGN, Permissions::ROOMS_HOUSEKEEPING_INSPECT,
                Permissions::ROOMS_HOUSEKEEPING_SEND_BACK, Permissions::ROOMS_HOUSEKEEPING_VOID,
                Permissions::ROOMS_HOUSEKEEPING_VIEW_HISTORY, Permissions::SETTINGS_HOUSEKEEPING_MANAGE,
            ]);
        }
        $this->assertContains(Permissions::ROOMS_HOUSEKEEPING_CLEAN, Permissions::ROLE_GRANTS['receptionist']);
        $this->assertContains(Permissions::SETTINGS_HOUSEKEEPING_MANAGE, Permissions::ROLE_GRANTS['admin']);
    }

    public function testNoBuiltInRoleHoldsTheNewPermissionsSoEverythingIsLockedByDefault(): void
    {
        foreach ([$this->adminToken, $this->deskToken] as $token) {
            foreach (['/api/housekeeping/board', '/api/housekeeping/tasks', '/api/housekeeping/assignees', '/api/housekeeping-settings'] as $url) {
                $this->callAs($token, 'GET', $url);
                $this->assertResponseCode(403, $url);
            }
        }
        foreach (Permissions::ROLE_GRANTS as $role => $grants) {
            foreach ($grants as $permission) {
                $this->assertStringStartsNotWith('rooms.housekeeping.', $permission, "$role must not hold it yet");
                $this->assertNotSame(Permissions::SETTINGS_HOUSEKEEPING_MANAGE, $permission);
            }
        }
    }

    public function testACheckOutOpensOneDirtyTaskInItsOwnTransactionAndASecondOpensNone(): void
    {
        $out = $this->stay($this->roomA);
        $taskId = (int)$out['housekeeping_task_id'];
        $task = $this->task($taskId);
        $this->assertSame('dirty', $task['status']);
        $this->assertSame('dirty', $task['cleanliness']);
        $this->assertSame('checkout', $task['kind']);
        $this->assertSame('H-1', $task['room_number']);
        $this->assertSame((int)$out['id'], (int)$this->getTableLocator()->get('HousekeepingTasks')->get($taskId)->reservation_id);

        $events = $this->events($taskId);
        $this->assertSame(['task_created'], array_map(fn($e) => $e->event_type, $events));
        $this->assertSame('receptionist', $events[0]->actor_role);
        $this->assertNotNull($events[0]->actor_id);
        $this->assertNotSame('', (string)$events[0]->correlation_id);

        // A repeated check-out is refused by the reservation lock and opens no second task.
        $before = $this->eventCount();
        $this->callAs($this->deskToken, 'POST', '/api/reservations/' . $out['id'] . '/check-out');
        $this->assertResponseCode(400);
        $this->assertSame($before, $this->eventCount());
        $this->assertSame(1, $this->getTableLocator()->get('HousekeepingTasks')->find()
            ->where(['room_id' => $this->roomA])->count());
    }

    public function testANormalCheckOutNeverFailsBecauseTheRoomAlreadyHasAnOpenTask(): void
    {
        $first = $this->dirtyTask($this->roomA);
        // A second stay checks out of the same room while the first task is still open.
        $second = $this->stay($this->roomA);
        $this->assertSame($first, (int)$second['housekeeping_task_id'], 'the open task is kept');
        $this->assertSame(1, $this->getTableLocator()->get('HousekeepingTasks')->find()
            ->where(['room_id' => $this->roomA])->count());
        $this->assertCount(1, $this->events($first), 'nothing more is recorded');
    }

    public function testACheckOutOfACleanedOrInProgressRoomPutsItsTaskBackToDirty(): void
    {
        foreach (['clean', 'start'] as $action) {
            $room = $action === 'clean' ? $this->roomA : $this->roomB;
            $id = $this->dirtyTask($room);
            $this->act($this->cleanerToken, $id, $action);
            $this->assertResponseOk((string)$this->_response->getBody());
            $cleaned = $this->task($id);
            $this->assertNotSame('dirty', $cleaned['status']);

            // A guest stays and checks out again: the task never fails the check-out.
            $second = $this->stay($room);
            $this->assertSame($id, (int)$second['housekeeping_task_id']);
            $after = $this->task($id);
            $this->assertSame('dirty', $after['status']);
            $this->assertSame('dirty', $after['cleanliness']);
            $this->assertSame($cleaned['version'] + 1, $after['version']);
            $this->assertSame($cleaned['assigned_to'], $after['assigned_to'], 'assignee kept');
            $this->assertNull($after['cleaned_by']);
            $types = array_map(fn($e) => $e->event_type, $this->events($id));
            $this->assertSame('reset_by_checkout', end($types));
        }
    }

    public function testAPastStayEnteredByAManagerOpensNoTask(): void
    {
        $this->callAs($this->adminToken, 'POST', '/api/reservations', [
            'room_id' => $this->roomB, 'source' => 'walk_in', 'guest_name' => 'Past Guest',
            'check_in' => $this->day(-4), 'check_out' => $this->day(-2), 'reason' => 'Paper log typed in',
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->assertSame(0, $this->getTableLocator()->get('HousekeepingTasks')->find()
            ->where(['room_id' => $this->roomB])->count());
    }

    public function testACleanedRoomWaitsForSomeoneElsesInspectionAndThenReadsReady(): void
    {
        $id = $this->dirtyTask($this->roomA);

        $this->act($this->cleanerToken, $id, 'clean', ['note' => 'Bed changed']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $task = $this->responseJson()['task'];
        $this->assertSame('cleaned', $task['status']);
        $this->assertSame($this->cleanerId, $task['cleaned_by']['id']);
        $this->assertSame('Bed changed', $task['note']);

        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/board');
        $room = $this->roomOnBoard('H-1');
        $this->assertSame('cleaned', $room['cleanliness']);

        // The cleaner may not inspect their own work, even holding the permission (H5).
        $both = $this->holder($this->propertyId, 'both', [
            self::VIEW, Permissions::ROOMS_HOUSEKEEPING_CLEAN, Permissions::ROOMS_HOUSEKEEPING_INSPECT,
        ], uniqid());
        $id2 = $this->dirtyTask($this->roomB);
        $this->act($both, $id2, 'clean');
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->act($both, $id2, 'inspect');
        $this->assertResponseCode(403);
        $this->assertStringContainsString('you cleaned it', (string)$this->_response->getBody());
        $this->assertSame('cleaned', $this->task($id2)['status']);

        $this->act($this->inspectorToken, $id, 'inspect');
        $this->assertResponseOk((string)$this->_response->getBody());
        $done = $this->responseJson()['task'];
        $this->assertSame('inspected', $done['status']);
        $this->assertSame('ready', $done['cleanliness']);
        $this->assertSame($this->inspectorId, $done['inspected_by']['id']);

        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/board');
        $this->assertSame('ready', $this->roomOnBoard('H-1')['cleanliness']);
        $this->assertNull($this->roomOnBoard('H-1')['task']);

        // Ready again: the next check-out opens a new task.
        $next = $this->dirtyTask($this->roomA);
        $this->assertGreaterThan($id, $next);
        $this->assertSame(['task_created', 'marked_clean', 'inspected'], array_map(fn($e) => $e->event_type, $this->events($id)));
    }

    /**
     * @return array<string, mixed>
     */
    private function roomOnBoard(string $number): array
    {
        foreach ($this->responseJson()['rooms'] as $room) {
            if ($room['room_number'] === $number) {
                return $room;
            }
        }
        $this->fail("room $number is not on the board");
    }

    public function testStartIsOptionalAndATaskAssignedToSomeoneElseIsNotYoursToTake(): void
    {
        $id = $this->dirtyTask($this->roomA);
        $this->act($this->cleanerToken, $id, 'start');
        $this->assertResponseOk((string)$this->_response->getBody());
        $task = $this->responseJson()['task'];
        $this->assertSame('in_progress', $task['status']);
        $this->assertSame('cleaning', $task['cleanliness']);
        $this->assertSame($this->cleanerId, $task['assigned_to']['id'], 'starting takes an unassigned task');

        $this->act($this->cleaner2Token, $id, 'clean');
        $this->assertResponseCode(403);
        $this->act($this->cleanerToken, $id, 'start');
        $this->assertResponseCode(400, 'already started');

        // Starting is never required: another task goes straight from Dirty to Cleaned.
        $other = $this->dirtyTask($this->roomB);
        $this->act($this->cleaner2Token, $other, 'clean');
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('cleaned', $this->responseJson()['task']['status']);
        $this->assertSame(['task_created', 'started'], array_map(fn($e) => $e->event_type, $this->events($id)));
    }

    public function testASecondIdenticalRequestIsRefusedAndRecordsNothing(): void
    {
        $id = $this->dirtyTask($this->roomA);
        $version = $this->task($id)['version'];
        $this->act($this->cleanerToken, $id, 'clean', ['version' => $version]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $events = $this->eventCount();

        $this->act($this->cleanerToken, $id, 'clean', ['version' => $version]);
        $this->assertResponseCode(409, 'the same request again: the version moved on');
        $this->act($this->cleanerToken, $id, 'clean');
        $this->assertResponseCode(400, 'even with the new version it is already cleaned');
        $this->act($this->cleanerToken, $id, 'clean', ['version' => 'x']);
        $this->assertResponseCode(400);
        $this->assertSame($events, $this->eventCount());
        $this->assertSame('cleaned', $this->task($id)['status']);
    }

    public function testSendingBackAndVoidingNeedAReasonAndKeepTheAssignee(): void
    {
        $id = $this->dirtyTask($this->roomA);
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->cleanerId]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->act($this->cleanerToken, $id, 'clean');
        $this->assertResponseOk((string)$this->_response->getBody());

        $before = $this->eventCount();
        $this->act($this->managerToken, $id, 'send-back');
        $this->assertResponseCode(400, 'a reason is required');
        $this->assertSame($before, $this->eventCount());
        $this->act($this->cleanerToken, $id, 'send-back', ['reason' => 'Missed the bathroom']);
        $this->assertResponseCode(403, 'a cleaner cannot send back');

        $this->act($this->managerToken, $id, 'send-back', ['reason' => 'Missed the bathroom']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $task = $this->responseJson()['task'];
        $this->assertSame('dirty', $task['status']);
        $this->assertSame($this->cleanerId, $task['assigned_to']['id'], 'the assignee is kept');
        $this->assertNull($task['cleaned_by']);
        $sent = $this->events($id)[3];
        $this->assertSame('sent_back', $sent->event_type);
        $this->assertSame('Missed the bathroom', $sent->reason);

        $this->act($this->managerToken, $id, 'void');
        $this->assertResponseCode(400, 'void needs a reason too');
        $this->act($this->managerToken, $id, 'void', ['reason' => 'Guest extended the stay']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('void', $this->responseJson()['task']['status']);
        $this->act($this->managerToken, $id, 'void', ['reason' => 'Again']);
        $this->assertResponseCode(400, 'already void');

        // Voided: the room has no open task, so the next check-out opens a new one.
        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/board');
        $this->assertNull($this->roomOnBoard('H-1')['cleanliness']);
        $this->assertGreaterThan($id, $this->dirtyTask($this->roomA));
    }

    public function testOnlyExceptionsReachTheActivityFeed(): void
    {
        $id = $this->dirtyTask($this->roomA);
        $this->act($this->cleanerToken, $id, 'start');
        $this->act($this->cleanerToken, $id, 'clean');
        $this->act($this->managerToken, $id, 'send-back', ['reason' => 'Dust']);
        $this->act($this->managerToken, $id, 'void', ['reason' => 'No longer needed']);

        $types = $this->getTableLocator()->get('ActivityIndex')->find()
            ->where(['property_id' => $this->propertyId, 'event_table' => 'housekeeping_events'])
            ->orderBy(['id' => 'ASC'])->all()->extract('event_type')->toList();
        $this->assertSame(['sent_back', 'voided'], $types);
    }

    public function testAnAssigneeMustBeAnActiveMemberHoldingTheCleanPermission(): void
    {
        $id = $this->dirtyTask($this->roomA);
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->inspectorId]);
        $this->assertResponseCode(400, 'an inspector cannot be given cleaning');
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => 999999999]);
        $this->assertResponseCode(400);
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => 'abc']);
        $this->assertResponseCode(400);

        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/assignees');
        $this->assertResponseOk();
        $ids = array_column($this->responseJson()['assignees'], 'id');
        $this->assertContains($this->cleanerId, $ids);
        $this->assertContains($this->cleaner2Id, $ids);
        $this->assertNotContains($this->inspectorId, $ids);
        $this->assertNotContains($this->userIdFor($this->otherToken), $ids, 'nobody from another hotel');

        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->cleanerId]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame($this->cleanerId, $this->responseJson()['task']['assigned_to']['id']);
        $this->act($this->managerToken, $id, 'assign', ['assigned_to' => $this->cleanerId]);
        $this->assertResponseCode(400, 'already assigned');

        // A cleaner may take their own, but not give it to someone else, nor take another's.
        $this->act($this->cleaner2Token, $id, 'assign', ['assigned_to' => $this->cleaner2Id]);
        $this->assertResponseCode(403);
        $other = $this->dirtyTask($this->roomB);
        $this->act($this->cleaner2Token, $other, 'assign', ['assigned_to' => $this->cleaner2Id]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->act($this->cleaner2Token, $other, 'assign', ['assigned_to' => $this->cleanerId]);
        $this->assertResponseCode(403);
    }

    public function testTurningInspectionOffMakesACleanedRoomReadyAtOnceWithNobodyInspecting(): void
    {
        $this->callAs($this->managerToken, 'PUT', '/api/housekeeping-settings', ['inspection_required' => false]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->callAs($this->managerToken, 'PUT', '/api/housekeeping-settings', [
            'inspection_required' => 'maybe', 'reason' => 'Small hotel',
        ]);
        $this->assertResponseCode(422);
        $this->callAs($this->managerToken, 'PUT', '/api/housekeeping-settings', [
            'inspection_required' => true, 'reason' => 'Already so',
        ]);
        $this->assertResponseCode(400, 'unchanged');
        $this->callAs($this->cleanerToken, 'PUT', '/api/housekeeping-settings', [
            'inspection_required' => false, 'reason' => 'Not mine',
        ]);
        $this->assertResponseCode(403);

        $this->callAs($this->managerToken, 'PUT', '/api/housekeeping-settings', [
            'inspection_required' => false, 'reason' => 'Small hotel, one housekeeper',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertFalse($this->responseJson()['housekeeping_settings']['inspection_required']);
        $this->assertSame(1, $this->responseJson()['housekeeping_settings']['version']);
        $change = $this->getTableLocator()->get('ConfigChanges')->find()
            ->where(['property_id' => $this->propertyId, 'entity_type' => 'housekeeping_settings'])->firstOrFail();
        $this->assertSame('Small hotel, one housekeeper', $change->reason);
        $this->callAs($this->managerToken, 'PUT', '/api/housekeeping-settings', [
            'inspection_required' => true, 'reason' => 'Stale', 'version' => 7,
        ]);
        $this->assertResponseCode(409);

        $id = $this->dirtyTask($this->roomA);
        $this->act($this->cleanerToken, $id, 'clean');
        $this->assertResponseOk((string)$this->_response->getBody());
        $task = $this->responseJson()['task'];
        $this->assertSame('cleaned', $task['status'], 'status still only moves through the same states');
        $this->assertTrue($task['inspection_waived']);
        $this->assertSame('ready', $task['cleanliness']);
        $this->assertNull($task['inspected_by']);
        $this->assertNull($task['inspected_at']);
        $this->assertTrue($this->events($id)[1]->changes['inspection_waived']);

        $this->act($this->inspectorToken, $id, 'inspect');
        $this->assertResponseCode(400, 'nothing to inspect');
        $this->act($this->managerToken, $id, 'send-back', ['reason' => 'Too late']);
        $this->assertResponseCode(400);
        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/tasks');
        $this->assertSame([], $this->responseJson()['tasks'], 'a waived task is not in the open list');
        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/tasks?status=cleaned');
        $this->assertSame([], $this->responseJson()['tasks'], 'a waived task is not waiting for inspection');
        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/tasks?status=all');
        $this->assertContains($id, array_column($this->responseJson()['tasks'], 'id'));
        $this->assertSame(1, $this->responseJson()['counts']['waived']);

        $this->callAs($this->managerToken, 'GET', '/api/housekeeping/board');
        $this->assertSame('ready', $this->roomOnBoard('H-1')['cleanliness']);
        $this->assertFalse($this->responseJson()['inspection_required']);
        // The task is done: the next check-out opens a new one.
        $this->assertGreaterThan($id, $this->dirtyTask($this->roomA));

        // Switching it on again does not rewrite the old task.
        $this->callAs($this->managerToken, 'PUT', '/api/housekeeping-settings', [
            'inspection_required' => true, 'reason' => 'A second housekeeper', 'version' => 1,
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertTrue($this->task($id)['inspection_waived']);
    }

    public function testTheBoardAndListShowDatesAndCountsButNeverAGuest(): void
    {
        $id = $this->dirtyTask($this->roomA);
        $second = $this->dirtyTask($this->roomB);
        // A booking arriving today for room B, and one for room A later.
        $this->callAs($this->deskToken, 'POST', '/api/reservations', [
            'room_id' => $this->roomB, 'source' => 'agoda', 'booking_reference' => 'AG-' . uniqid(),
            'check_in' => $this->day(0), 'check_out' => $this->day(1), 'total_guests' => 1,
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->callAs($this->deskToken, 'POST', '/api/reservations', [
            'room_id' => $this->roomA, 'source' => 'agoda', 'booking_reference' => 'AG-' . uniqid(),
            'check_in' => $this->day(3), 'check_out' => $this->day(4), 'total_guests' => 1,
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());

        $this->callAs($this->cleanerToken, 'GET', '/api/housekeeping/board');
        $this->assertResponseOk((string)$this->_response->getBody());
        $body = (string)$this->_response->getBody();
        $this->assertStringNotContainsString('guest', strtolower($body));
        $a = $this->roomOnBoard('H-1');
        $b = $this->roomOnBoard('H-2');
        $this->assertFalse($a['arrival_today']);
        $this->assertSame($this->day(3), $a['next_arrival_date']);
        $this->assertTrue($b['arrival_today']);
        $this->assertSame($this->day(0), $b['next_arrival_date']);
        $this->assertSame(2, $this->responseJson()['counts']['dirty']);
        $this->assertTrue($this->responseJson()['inspection_required']);

        $this->callAs($this->cleanerToken, 'GET', '/api/housekeeping/tasks');
        $this->assertResponseOk();
        $json = $this->responseJson();
        $this->assertStringNotContainsString('guest', strtolower((string)$this->_response->getBody()));
        $this->assertSame([$second, $id], array_column($json['tasks'], 'id'), 'arrival today first, then the oldest');
        $this->assertSame(2, $json['total']);
        $this->assertSame(2, $json['counts']['dirty']);
        $this->assertSame(0, $json['counts']['cleaned']);

        $this->callAs($this->cleanerToken, 'GET', '/api/housekeeping/tasks?status=cleaned');
        $this->assertSame([], $this->responseJson()['tasks']);
        $this->callAs($this->cleanerToken, 'GET', '/api/housekeeping/tasks?status=bogus');
        $this->assertResponseCode(400);
        $this->callAs($this->cleanerToken, 'GET', '/api/housekeeping/tasks?assigned_to=unassigned&room_id=' . $this->roomA);
        $this->assertCount(1, $this->responseJson()['tasks']);
    }

    public function testACheckInIntoARoomNotReadyIsAllowedAndRecordsWhatTheRoomWas(): void
    {
        $this->dirtyTask($this->roomA);
        $this->callAs($this->deskToken, 'POST', '/api/reservations', [
            'room_id' => $this->roomA, 'source' => 'agoda', 'booking_reference' => 'AG-' . uniqid(),
            'check_in' => $this->day(0), 'check_out' => $this->day(1), 'total_guests' => 1,
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $id = (int)$this->responseJson()['reservation']['id'];
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/check-in");
        $this->assertResponseOk((string)$this->_response->getBody());
        $event = $this->getTableLocator()->get('ReservationEvents')->find()
            ->where(['reservation_id' => $id, 'event_type' => 'checked_in'])->firstOrFail();
        $this->assertSame('dirty', $event->changes['room_cleanliness']);
    }

    public function testRoomsCarryCleanlinessOnlyForSomeoneWhoMaySeeHousekeeping(): void
    {
        $this->dirtyTask($this->roomA);
        $this->callAs($this->managerToken, 'GET', '/api/rooms');
        $this->assertResponseCode(403, 'the test role holds no room permission');

        $holder = $this->holder($this->propertyId, 'rooms', [Permissions::ROOMS_ROOM_VIEW, self::VIEW], uniqid());
        $this->callAs($holder, 'GET', '/api/rooms');
        $this->assertResponseOk();
        $byNumber = [];
        foreach ($this->responseJson()['rooms'] as $room) {
            $byNumber[$room['room_number']] = $room;
        }
        $this->assertSame('dirty', $byNumber['H-1']['cleanliness']);
        $this->assertNull($byNumber['H-2']['cleanliness']);

        $this->callAs($this->deskToken, 'GET', '/api/rooms');
        $this->assertResponseOk();
        // Front Desk Staff holds housekeeping view since the starter roles migration.
        $this->assertArrayHasKey('cleanliness', $this->responseJson()['rooms'][0]);
    }

    public function testHistoryListsEveryStepWithWhoAndTheRequest(): void
    {
        $id = $this->dirtyTask($this->roomA);
        $this->act($this->cleanerToken, $id, 'clean');
        $this->act($this->managerToken, $id, 'send-back', ['reason' => 'Dust under the bed']);
        $request = $this->_response->getHeaderLine('X-Request-Id');

        $this->callAs($this->managerToken, 'GET', "/api/housekeeping/tasks/$id/history");
        $this->assertResponseOk();
        $history = $this->responseJson()['history'];
        $this->assertSame(['sent_back', 'marked_clean', 'task_created'], array_column($history, 'event'));
        $this->assertSame('Dust under the bed', $history[0]['reason']);
        $this->assertSame($request, $history[0]['request_id']);
        $this->assertSame($this->managerId, $history[0]['actor_id']);

        $this->callAs($this->cleanerToken, 'GET', "/api/housekeeping/tasks/$id/history");
        $this->assertResponseCode(403, 'history is for Managers');
    }

    public function testAnotherPropertySeesNothingOfOurTasksAndCannotChangeThem(): void
    {
        $id = $this->dirtyTask($this->roomA);
        foreach (['GET' => ["/api/housekeeping/tasks/$id", "/api/housekeeping/tasks/$id/history"]] as $method => $urls) {
            foreach ($urls as $url) {
                $this->callAs($this->otherToken, $method, $url);
                $this->assertResponseCode(404, $url);
            }
        }
        $events = $this->eventCount();
        foreach (['start', 'clean', 'inspect'] as $action) {
            $this->callAs($this->otherToken, 'POST', "/api/housekeeping/tasks/$id/$action", ['version' => 1]);
            $this->assertResponseCode(404, $action);
        }
        $this->callAs($this->otherToken, 'POST', "/api/housekeeping/tasks/$id/void", ['version' => 1, 'reason' => 'x']);
        $this->assertResponseCode(404);
        $this->assertSame($events, $this->eventCount());

        $this->callAs($this->otherToken, 'GET', '/api/housekeeping/tasks');
        $this->assertSame([], $this->responseJson()['tasks']);
        $this->assertSame(0, $this->responseJson()['total']);
        $this->callAs($this->otherToken, 'GET', '/api/housekeeping/board');
        $this->assertSame([], $this->responseJson()['rooms']);
        $this->assertSame('dirty', $this->task($id)['status']);
    }
}
