<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Subscription;
use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Overtime filing OT2 (contract specs/overtime-filing-design-review.md sections 13 and 14): a
 * person files hours for a hotel day, an approver decides, every step is an overtime_events row,
 * nobody decides their own request or one they filed for someone, a submitted or approved period
 * is frozen, and nobody reaches another property's or another person's requests. Nobody holds the
 * permissions yet (OT4), so the people here hold them through custom roles.
 */
class OvertimeApiTest extends TestCase
{
    use ApiScenarioTrait;
    use HoldsALockTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private Connection $connection;
    private int $propertyId;
    private int $otherPropertyId;
    private string $tag;
    private string $platformToken;
    private string $deskToken;
    private string $staffToken;
    private string $peerToken;
    private string $viewerToken;
    private string $managerToken;
    private string $secondToken;
    private string $otherToken;
    private int $staffId;
    private int $peerId;
    private int $managerId;
    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Overtime Filing Inn');
        $this->otherPropertyId = $this->createProperty('Other Overtime Filing Inn');
        $this->platformToken = $this->makeUser(null, 'owner', "otf-platform-{$this->tag}@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "otf-desk-{$this->tag}@example.test");
        $own = [Permissions::STAFF_OVERTIME_FILE, Permissions::STAFF_OVERTIME_VIEW];
        $approver = [
            ...$own,
            Permissions::STAFF_OVERTIME_VIEW_ALL,
            Permissions::STAFF_OVERTIME_APPROVE,
            Permissions::STAFF_OVERTIME_FILE_ON_BEHALF,
        ];
        $this->staffToken = $this->holder($this->propertyId, 'staff', $own);
        $this->peerToken = $this->holder($this->propertyId, 'peer', $own);
        $this->viewerToken = $this->holder($this->propertyId, 'viewer', [Permissions::STAFF_OVERTIME_VIEW]);
        $this->managerToken = $this->holder($this->propertyId, 'manager', $approver);
        $this->secondToken = $this->holder($this->propertyId, 'second', $approver);
        $this->otherToken = $this->holder($this->otherPropertyId, 'other', $approver);
        $this->staffId = $this->userIdFor($this->staffToken);
        $this->peerId = $this->userIdFor($this->peerToken);
        $this->managerId = $this->userIdFor($this->managerToken);
        // Everyone was on the staff for weeks.
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['started_at' => DateTime::now()->subDays(60)->format('Y-m-d H:i:s')],
            ['property_id IN' => [$this->propertyId, $this->otherPropertyId]],
        );
        $this->day = $this->daysAgo(1);
        // The staff member worked 10 hours yesterday: 8 to 6.
        $this->worked($this->staffId, $this->day, 8, 18);
        $this->insertRow('OvertimeSettings', [
            'property_id' => $this->propertyId, 'filing_days' => 3, 'threshold_hours' => 8,
            'requires_approval' => true, 'version' => 1,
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
     * @param list<string> $permissions
     */
    private function holder(int $propertyId, string $who, array $permissions): string
    {
        $context = new EventContext(
            $this->userIdFor($this->platformToken),
            'owner',
            null,
            'test-' . uniqid(),
            reason: 'Test role',
        );
        $role = (new RoleDefinitions($this->connection))->createCustom(
            $context,
            "OTF $who {$this->tag}",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($propertyId, 'receptionist', "otf-$who-{$this->tag}@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    private function daysAgo(int $days): string
    {
        return BusinessTime::today()->subDays($days)->format('Y-m-d');
    }

    /**
     * A closed entry from `$from` to `$to` o'clock (hotel time) on a hotel day.
     */
    private function worked(int $userId, string $day, int $from, int $to): void
    {
        $in = BusinessTime::midnightOf($day)->addHours($from);
        $out = BusinessTime::midnightOf($day)->addHours($to);
        $this->insertRow('TimeEntries', [
            'property_id' => $this->propertyId,
            'user_id' => $userId,
            'business_date' => $day,
            'clocked_in_at' => $in->setTimezone('UTC')->format('Y-m-d H:i:s'),
            'clocked_out_at' => $out->setTimezone('UTC')->format('Y-m-d H:i:s'),
            'status' => 'closed',
            'origin' => 'clock',
            'version' => 1,
        ]);
    }

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function call(string $token, string $method, string $url, array $body = []): array
    {
        $this->callAs($token, $method, $url, $body);

        return json_decode($this->body(), true) ?? [];
    }

    /**
     * File for yourself and expect it to work.
     *
     * @param array<string, mixed> $more
     * @return array<string, mixed> The row.
     */
    private function file(string $token, float $hours = 2.0, ?string $day = null, array $more = []): array
    {
        $r = $this->call($token, 'POST', '/api/overtime', [
            'work_date' => $day ?? $this->day, 'hours' => $hours,
        ] + $more);
        $this->assertResponseCode(201, $this->body());

        return $r['overtime'];
    }

    /**
     * @return list<string>
     */
    private function eventTypes(int $requestId): array
    {
        return array_map(
            fn($e) => $e->event_type,
            $this->getTableLocator()->get('OvertimeEvents')->find()
                ->where(['overtime_request_id' => $requestId])->orderBy(['id' => 'ASC'])->all()->toList(),
        );
    }

    public function testPeopleWithoutThePermissionsAreRefusedEverywhere(): void
    {
        // Someone who clocks but holds no overtime permission (a custom role).
        $nobody = $this->holder($this->propertyId, 'nobody', [Permissions::STAFF_TIME_VIEW]);
        $this->call($nobody, 'GET', '/api/overtime');
        $this->assertResponseCode(403);
        $this->call($nobody, 'GET', "/api/overtime/day?date={$this->day}");
        $this->assertResponseCode(403);
        $this->call($nobody, 'POST', '/api/overtime', ['work_date' => $this->day, 'hours' => 1]);
        $this->assertResponseCode(403);
        // A person who may only view cannot file, and one who files cannot decide.
        $this->call($this->viewerToken, 'POST', '/api/overtime', ['work_date' => $this->day, 'hours' => 1]);
        $this->assertResponseCode(403);
        $row = $this->file($this->staffToken);
        $this->call($this->staffToken, 'POST', "/api/overtime/{$row['id']}/approve", ['version' => 1]);
        $this->assertResponseCode(403);
        $this->call($this->staffToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->peerId, 'work_date' => $this->day, 'hours' => 1, 'reason' => 'Forgot to file',
        ]);
        $this->assertResponseCode(403);
        $this->assertSame(['pending'], [$this->getTableLocator()->get('OvertimeRequests')->get($row['id'])->status]);
    }

    public function testAPersonFilesOwnHoursAndTheLedgerRecordsIt(): void
    {
        $row = $this->file($this->staffToken, 2.0, null, ['note' => 'Late checkout rush']);
        $this->assertSame('pending', $row['status']);
        $this->assertEquals([$this->staffId, 2.0, 'worked', 'Late checkout rush', 1], [
            $row['staff']['id'], $row['hours'], $row['kind'], $row['note'], $row['version'],
        ]);
        $this->assertEquals([10.0, 2.0], [$row['worked_hours'], $row['over_threshold_hours']]);
        $this->assertNull($row['filed_by'], 'filed by the person themselves');
        $this->assertTrue($row['can_withdraw']);
        $this->assertFalse($row['can_approve']);
        $this->assertSame(['filed'], $this->eventTypes($row['id']));
        $event = $this->getTableLocator()->get('OvertimeEvents')->find()->where(['overtime_request_id' => $row['id']])->firstOrFail();
        $this->assertEquals([$this->staffId, 2.0], [(int)$event->staff_id, (float)$event->hours]);
        $this->assertSame($this->staffId, (int)$event->actor_id);
    }

    public function testADayHoldsOneActiveRequest(): void
    {
        $first = $this->file($this->staffToken);
        $this->call($this->staffToken, 'POST', '/api/overtime', ['work_date' => $this->day, 'hours' => 1]);
        $this->assertResponseCode(409);
        $json = $this->responseJson();
        $this->assertSame([409, $first['id']], [$json['code'], $json['existing_id']]);
        $this->assertSame(1, $this->getTableLocator()->get('OvertimeRequests')->find()->where(['staff_id' => $this->staffId])->count());
        $this->assertSame(['filed'], $this->eventTypes($first['id']));
    }

    public function testHoursDayAndWindowRulesAreEnforced(): void
    {
        $bad = [
            [['hours' => 0], 422], [['hours' => 13], 422], [['hours' => 1.1], 422], [['hours' => 'x'], 422],
            [['work_date' => 'yesterday'], 422], [['kind' => 'later'], 422],
            // Over what was worked above the threshold of 8 (10 worked).
            [['hours' => 2.25], 400],
            // A day that hasn't happened, and one past the 3-day window.
            [['work_date' => BusinessTime::today()->addDays(1)->format('Y-m-d')], 400],
            [['work_date' => $this->daysAgo(4)], 400],
            // Planned: today or tomorrow only.
            [['kind' => 'planned', 'work_date' => $this->daysAgo(1)], 400],
        ];
        foreach ($bad as [$override, $code]) {
            $this->call($this->staffToken, 'POST', '/api/overtime', $override + ['work_date' => $this->day, 'hours' => 2]);
            $this->assertResponseCode($code, json_encode($override) . ' ' . $this->body());
        }
        $this->assertSame(0, $this->getTableLocator()->get('OvertimeRequests')->find()->where(['staff_id' => $this->staffId])->count());

        // A day with no time over the threshold, and a planned request with no cap.
        $this->worked($this->staffId, $this->daysAgo(2), 9, 15);
        $this->call($this->staffToken, 'POST', '/api/overtime', ['work_date' => $this->daysAgo(2), 'hours' => 1]);
        $this->assertResponseCode(400, $this->body());
        $planned = $this->file($this->staffToken, 3.0, BusinessTime::todayString(), ['kind' => 'planned']);
        $this->assertSame('planned', $planned['kind']);
        $this->file($this->staffToken, 2.0);
    }

    public function testWithoutAThresholdAnyHoursUpToTheWorkedTimeAreAccepted(): void
    {
        $this->getTableLocator()->get('OvertimeSettings')->updateAll(['threshold_hours' => null], ['property_id' => $this->propertyId]);
        $row = $this->file($this->staffToken, 10.0);
        $this->assertNull($row['over_threshold_hours']);
        $this->call($this->peerToken, 'POST', '/api/overtime', ['work_date' => $this->day, 'hours' => 1]);
        $this->assertResponseCode(400, 'the peer worked nothing that day');
    }

    public function testAnApproverDecidesAndNeverTheirOwnRequestOrOneTheyFiledForSomeone(): void
    {
        $row = $this->file($this->staffToken);
        $id = $row['id'];
        $this->call($this->managerToken, 'POST', "/api/overtime/$id/approve", ['version' => 7]);
        $this->assertResponseCode(409, 'stale');
        $this->assertArrayNotHasKey('existing_id', $this->responseJson(), 'a stale version is not a duplicate day');
        $approved = $this->call($this->managerToken, 'POST', "/api/overtime/$id/approve", ['version' => 1])['overtime'];
        $this->assertResponseOk($this->body());
        $this->assertSame(['approved', 2, $this->managerId], [$approved['status'], $approved['version'], $approved['decided_by']['id']]);
        $this->assertFalse($approved['can_approve']);
        $this->assertTrue($approved['can_revoke']);
        $this->call($this->secondToken, 'POST', "/api/overtime/$id/approve", ['version' => 2]);
        $this->assertResponseCode(400, 'no longer waiting');
        $this->assertSame(['filed', 'approved'], $this->eventTypes($id));

        // Their own: an approver files for themselves and cannot decide it.
        $this->worked($this->managerId, $this->day, 8, 18);
        $mine = $this->file($this->managerToken);
        $this->assertTrue(!$mine['can_approve'] && str_contains((string)$mine['blocked_reason'], 'own'));
        foreach (['approve' => [], 'decline' => ['reason' => 'Not needed'], 'revoke' => ['reason' => 'Not needed']] as $action => $more) {
            $this->call($this->managerToken, 'POST', "/api/overtime/{$mine['id']}/$action", ['version' => 1] + $more);
            $this->assertResponseCode(403, $action);
        }
        $this->call($this->secondToken, 'POST', "/api/overtime/{$mine['id']}/approve", ['version' => 1]);
        $this->assertResponseOk($this->body());

        // Filed on someone's behalf: the filer never decides it.
        $this->worked($this->peerId, $this->day, 8, 18);
        $behalf = $this->call($this->managerToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->peerId, 'work_date' => $this->day, 'hours' => 2, 'reason' => 'Peer forgot to file',
        ]);
        $this->assertResponseCode(201, $this->body());
        $behalfId = $behalf['overtime']['id'];
        $this->assertSame($this->managerId, $behalf['overtime']['filed_by']['id']);
        $this->assertFalse($behalf['overtime']['can_approve']);
        $this->call($this->managerToken, 'POST', "/api/overtime/$behalfId/approve", ['version' => 1]);
        $this->assertResponseCode(403);
        $this->call($this->secondToken, 'POST', "/api/overtime/$behalfId/decline", ['version' => 1]);
        $this->assertResponseCode(400, 'a reason is required');
        $declined = $this->call($this->secondToken, 'POST', "/api/overtime/$behalfId/decline", ['version' => 1, 'reason' => 'Not worked']);
        $this->assertResponseOk($this->body());
        $this->assertSame(['declined', 'Not worked'], [$declined['overtime']['status'], $declined['overtime']['decision_reason']]);
        $this->assertSame(['filed_on_behalf', 'declined'], $this->eventTypes($behalfId));
    }

    public function testFilingOnBehalfNeedsAReasonAndNeverForYourself(): void
    {
        $this->call($this->managerToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->managerId, 'work_date' => $this->day, 'hours' => 1, 'reason' => 'For myself',
        ]);
        $this->assertResponseCode(403);
        $this->call($this->managerToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->staffId, 'work_date' => $this->day, 'hours' => 1,
        ]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->call($this->managerToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->userIdFor($this->otherToken), 'work_date' => $this->day, 'hours' => 1, 'reason' => 'Other hotel',
        ]);
        $this->assertResponseCode(404, 'another property\'s person');
        $this->assertSame(0, $this->getTableLocator()->get('OvertimeRequests')->find()->where(['property_id' => $this->propertyId])->count());
    }

    public function testADeclinedRequestCanBeFiledAgainAndARevokedOneIsKept(): void
    {
        $first = $this->file($this->staffToken);
        $this->call($this->managerToken, 'POST', "/api/overtime/{$first['id']}/decline", ['version' => 1, 'reason' => 'Too many hours']);
        $again = $this->file($this->staffToken, 1.0, null, ['refiled_from_id' => $first['id']]);
        $this->assertSame($first['id'], $again['refiled_from_id']);
        $this->call($this->peerToken, 'POST', '/api/overtime', [
            'work_date' => $this->daysAgo(2), 'hours' => 1, 'refiled_from_id' => $first['id'],
        ]);
        $this->assertResponseCode(400, 'not the peer\'s own declined request');

        $this->call($this->managerToken, 'POST', "/api/overtime/{$again['id']}/approve", ['version' => 1]);
        $this->call($this->managerToken, 'POST', "/api/overtime/{$again['id']}/revoke", ['version' => 2]);
        $this->assertResponseCode(400, 'a reason is required');
        $revoked = $this->call($this->managerToken, 'POST', "/api/overtime/{$again['id']}/revoke", [
            'version' => 2, 'reason' => 'Worked less than filed',
        ])['overtime'];
        $this->assertSame('revoked', $revoked['status']);
        $this->assertSame(['filed', 'approved', 'revoked'], $this->eventTypes($again['id']));
        // The day is free again.
        $this->file($this->staffToken, 1.0);
    }

    public function testAPersonWithdrawsOnlyTheirOwnPendingRequest(): void
    {
        $row = $this->file($this->staffToken);
        $this->call($this->peerToken, 'POST', "/api/overtime/{$row['id']}/withdraw", ['version' => 1]);
        $this->assertResponseCode(403);
        $this->call($this->staffToken, 'POST', "/api/overtime/{$row['id']}/withdraw", ['version' => 3]);
        $this->assertResponseCode(409);
        $done = $this->call($this->staffToken, 'POST', "/api/overtime/{$row['id']}/withdraw", ['version' => 1])['overtime'];
        $this->assertSame('withdrawn', $done['status']);
        $this->call($this->staffToken, 'POST', "/api/overtime/{$row['id']}/withdraw", ['version' => 2]);
        $this->assertResponseCode(400, 'a second identical request is refused');
        $this->assertSame(['filed', 'withdrawn'], $this->eventTypes($row['id']));
    }

    public function testASubmittedOrApprovedPeriodIsFrozen(): void
    {
        $pending = $this->file($this->staffToken, 1.0);
        $this->insertRow('Timesheets', [
            'property_id' => $this->propertyId, 'user_id' => $this->staffId,
            'period_start' => $this->daysAgo(5), 'period_end' => BusinessTime::todayString(),
            'status' => 'submitted', 'submitted_at' => DateTime::now(), 'submitted_by' => $this->staffId, 'version' => 1,
        ]);
        $this->worked($this->staffId, $this->daysAgo(2), 8, 18);
        $this->call($this->staffToken, 'POST', '/api/overtime', ['work_date' => $this->daysAgo(2), 'hours' => 1]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('Ask a manager', $this->body());
        $this->call($this->managerToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->staffId, 'work_date' => $this->daysAgo(2), 'hours' => 1, 'reason' => 'Forgot to file',
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('Reopen the timesheet', $this->body());
        $this->call($this->managerToken, 'POST', "/api/overtime/{$pending['id']}/approve", ['version' => 1]);
        $this->assertResponseCode(400);
        $day = $this->call($this->staffToken, 'GET', "/api/overtime/day?date={$this->day}")['period_locked'] ?? null;
        $this->assertTrue($day);
        $row = $this->call($this->managerToken, 'GET', '/api/overtime?status=pending')['overtime'][0];
        $this->assertFalse($row['can_approve']);
        $this->assertNotNull($row['blocked_reason']);
        $this->assertSame(['filed'], $this->eventTypes($pending['id']));
    }

    public function testWithApprovalSwitchedOffTheSystemApprovesAndNamesTheFiler(): void
    {
        $this->getTableLocator()->get('OvertimeSettings')->updateAll(['requires_approval' => false], ['property_id' => $this->propertyId]);
        $row = $this->file($this->staffToken);
        $this->assertSame(['approved', true], [$row['status'], $row['auto_approved']]);
        $this->assertNull($row['decided_by']);
        $this->assertSame(['filed', 'approved_automatically'], $this->eventTypes($row['id']));
        $events = $this->getTableLocator()->get('OvertimeEvents')->find()->where(['overtime_request_id' => $row['id']])->orderBy(['id' => 'ASC'])->all()->toList();
        $this->assertSame(['web', 'system', null], [$events[0]->source, $events[1]->source, $events[1]->actor_id]);
        $this->assertSame($this->staffId, $events[1]->changes['responsible']);
        $this->assertSame(1, $this->getTableLocator()->get('ActivityIndex')->find()->where(['event_table' => 'overtime_events', 'subject_id' => $row['id']])->count());

        // A pending request keeps waiting when the switch turns off later; and an approver's own is flagged too.
        $this->worked($this->managerId, $this->day, 8, 18);
        $mine = $this->file($this->managerToken);
        $this->assertTrue($mine['auto_approved']);
    }

    public function testTheDayLookupAndCrossStaffIsolation(): void
    {
        $own = $this->call($this->staffToken, 'GET', "/api/overtime/day?date={$this->day}");
        $this->assertResponseOk($this->body());
        $this->assertEquals(
            [BusinessTime::todayString(), 3, true, $this->daysAgo(3), 10.0, 8.0, 2.0, false, null],
            [
                $own['today'], $own['filing_days'], $own['requires_approval'], $own['earliest_date'], $own['worked_hours'],
                $own['threshold_hours'], $own['over_threshold_hours'], $own['period_locked'], $own['filed'],
            ],
        );
        $row = $this->file($this->staffToken);
        $filed = $this->call($this->staffToken, 'GET', "/api/overtime/day?date={$this->day}")['filed'];
        $this->assertEquals([$row['id'], 'pending', 2.0], [$filed['id'], $filed['status'], $filed['hours']]);

        // Another person's day: file_on_behalf or view_all only; view never reaches another person.
        foreach ([$this->peerToken, $this->viewerToken] as $token) {
            $this->call($token, 'GET', "/api/overtime/day?date={$this->day}&staff_id={$this->staffId}");
            $this->assertResponseCode(403);
        }
        $seen = $this->call($this->managerToken, 'GET', "/api/overtime/day?date={$this->day}&staff_id={$this->staffId}");
        $this->assertResponseOk($this->body());
        $this->assertEquals(10.0, $seen['worked_hours']);
        $this->call($this->otherToken, 'GET', "/api/overtime/day?date={$this->day}&staff_id={$this->staffId}");
        $this->assertResponseCode(404, 'another property\'s person');
        $this->call($this->managerToken, 'GET', '/api/overtime/day?date=nope');
        $this->assertResponseCode(400);
    }

    public function testTheListShowsOwnOrEveryoneAndNeverAnotherProperty(): void
    {
        $this->worked($this->peerId, $this->day, 8, 18);
        $mine = $this->file($this->staffToken);
        $theirs = $this->file($this->peerToken, 1.0);
        $this->call($this->managerToken, 'POST', "/api/overtime/{$theirs['id']}/approve", ['version' => 1]);

        $ownList = $this->call($this->staffToken, 'GET', '/api/overtime');
        $this->assertSame([$mine['id']], array_column($ownList['overtime'], 'id'));
        $this->call($this->staffToken, 'GET', "/api/overtime?staff_id={$this->peerId}");
        $this->assertResponseCode(403);
        $this->assertSame([], $this->call($this->viewerToken, 'GET', '/api/overtime')['overtime']);

        $all = $this->call($this->managerToken, 'GET', '/api/overtime');
        $this->assertEqualsCanonicalizing([$mine['id'], $theirs['id']], array_column($all['overtime'], 'id'));
        $this->assertSame([1, 1, 0], [$all['counts_by_status']['pending'], $all['counts_by_status']['approved'], $all['counts_by_status']['declined']]);
        $this->assertSame(['filing_days' => 3, 'requires_approval' => true, 'today' => BusinessTime::todayString()], $all['filing']);
        $pending = $this->call($this->managerToken, 'GET', '/api/overtime?status=pending');
        $this->assertSame([$mine['id']], array_column($pending['overtime'], 'id'));
        $this->assertSame(1, $pending['counts_by_status']['approved'], 'counts ignore the status filter');
        $this->assertTrue($pending['overtime'][0]['can_approve']);
        $one = $this->call($this->managerToken, 'GET', "/api/overtime?staff_id={$this->peerId}");
        $this->assertSame([$theirs['id']], array_column($one['overtime'], 'id'));
        $this->call($this->managerToken, 'GET', '/api/overtime?status=maybe');
        $this->assertResponseCode(400);

        $other = $this->call($this->otherToken, 'GET', '/api/overtime');
        $this->assertSame([], $other['overtime']);
        $this->assertSame(0, array_sum($other['counts_by_status']));
    }

    public function testAnotherPropertyCannotReachARequest(): void
    {
        $row = $this->file($this->staffToken);
        foreach (['approve' => [], 'decline' => ['reason' => 'Not mine'], 'revoke' => ['reason' => 'Not mine'], 'withdraw' => []] as $action => $more) {
            $this->call($this->otherToken, 'POST', "/api/overtime/{$row['id']}/$action", ['version' => 1] + $more);
            $this->assertResponseCode(404, $action);
        }
        $this->call($this->otherToken, 'GET', "/api/overtime/{$row['id']}/history");
        $this->assertResponseCode(404);
        $this->assertSame('pending', $this->getTableLocator()->get('OvertimeRequests')->get($row['id'])->status);
    }

    public function testHistoryIsForTheOwnerOrAnyoneWithViewAll(): void
    {
        $row = $this->file($this->staffToken);
        $this->call($this->managerToken, 'POST', "/api/overtime/{$row['id']}/approve", ['version' => 1]);
        $mine = $this->call($this->staffToken, 'GET', "/api/overtime/{$row['id']}/history")['history'];
        $this->assertSame(['approved', 'filed'], array_column($mine, 'event'));
        $this->assertSame($this->managerId, $mine[0]['actor_id']);
        $this->call($this->peerToken, 'GET', "/api/overtime/{$row['id']}/history");
        $this->assertResponseCode(403);
        $this->call($this->managerToken, 'GET', "/api/overtime/{$row['id']}/history");
        $this->assertResponseOk($this->body());
    }

    public function testInAReadOnlyHotelPeopleCanReadButNotFileOrDecide(): void
    {
        $row = $this->file($this->staffToken);
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );
        $this->call($this->staffToken, 'GET', '/api/overtime');
        $this->assertResponseOk($this->body());
        $this->call($this->staffToken, 'POST', "/api/overtime/{$row['id']}/withdraw", ['version' => 1]);
        $this->assertResponseCode(403);
        $this->call($this->managerToken, 'POST', "/api/overtime/{$row['id']}/approve", ['version' => 1]);
        $this->assertResponseCode(403);
        $this->call($this->staffToken, 'POST', '/api/overtime', ['work_date' => $this->daysAgo(2), 'hours' => 1]);
        $this->assertResponseCode(403);
        $this->call($this->managerToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->staffId, 'work_date' => $this->daysAgo(2), 'hours' => 1, 'reason' => 'Forgot to file',
        ]);
        $this->assertResponseCode(403);
        $this->assertSame('pending', $this->getTableLocator()->get('OvertimeRequests')->get($row['id'])->status);
        $this->assertSame(1, $this->getTableLocator()->get('OvertimeRequests')->find()->where(['property_id' => $this->propertyId])->count());
    }

    public function testASupportSessionIsReadOnly(): void
    {
        $this->callAs($this->platformToken, 'POST', '/api/platform/support-sessions', [
            'property_id' => $this->propertyId, 'reason' => 'Checking an overtime question',
        ]);
        $this->assertResponseCode(201);
        $this->call($this->platformToken, 'POST', '/api/overtime', ['work_date' => $this->day, 'hours' => 1]);
        $this->assertResponseCode(403);
        $this->call($this->platformToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->staffId, 'work_date' => $this->day, 'hours' => 1, 'reason' => 'Checking',
        ]);
        $this->assertResponseCode(403);
        $this->assertSame(0, $this->getTableLocator()->get('OvertimeRequests')->find()->where(['property_id' => $this->propertyId])->count());
    }

    public function testBadDatesAndTypesAreRefusedNotCrashed(): void
    {
        foreach (['/api/overtime?from=2026-02-31', '/api/overtime?to=2026-13-01', '/api/overtime/day?date=2026-02-31'] as $url) {
            $this->call($this->managerToken, 'GET', $url);
            $this->assertResponseCode(400, $url);
        }
        foreach ([['work_date' => ['2026-12-01']], ['kind' => ['worked']], ['hours' => [1]], ['note' => ['x']], ['work_date' => '2026-02-31']] as $override) {
            $this->call($this->staffToken, 'POST', '/api/overtime', $override + ['work_date' => $this->day, 'hours' => 1]);
            $this->assertResponseCode(422, json_encode($override));
        }
    }

    public function testTheListFiltersByDayRange(): void
    {
        $older = $this->daysAgo(2);
        $this->worked($this->staffId, $older, 8, 18);
        $a = $this->file($this->staffToken);
        $b = $this->file($this->staffToken, 1.0, $older);
        $this->call($this->managerToken, 'POST', "/api/overtime/{$b['id']}/decline", ['version' => 1, 'reason' => 'Not needed']);
        $one = $this->call($this->managerToken, 'GET', "/api/overtime?from={$this->day}&to={$this->day}");
        $this->assertSame([$a['id']], array_column($one['overtime'], 'id'));
        $this->assertSame([1, 0], [$one['counts_by_status']['pending'], $one['counts_by_status']['declined']]);
        $two = $this->call($this->managerToken, 'GET', "/api/overtime?from=$older&to=$older");
        $this->assertSame([$b['id']], array_column($two['overtime'], 'id'));
        $this->assertSame([0, 1], [$two['counts_by_status']['pending'], $two['counts_by_status']['declined']]);
        $both = $this->call($this->managerToken, 'GET', "/api/overtime?from=$older&to={$this->day}");
        $this->assertSame([$a['id'], $b['id']], array_column($both['overtime'], 'id'));
        $this->assertSame([], $this->call($this->managerToken, 'GET', '/api/overtime?from=' . BusinessTime::todayString())['overtime']);
    }

    public function testThePreparerNeverDeclinesOrRevokesWhatTheyFiledForSomeone(): void
    {
        $this->worked($this->peerId, $this->day, 8, 18);
        $first = $this->call($this->managerToken, 'POST', '/api/overtime/file-on-behalf', [
            'staff_id' => $this->peerId, 'work_date' => $this->day, 'hours' => 1, 'reason' => 'Peer forgot to file',
        ])['overtime'];
        $this->call($this->managerToken, 'POST', "/api/overtime/{$first['id']}/decline", ['version' => 1, 'reason' => 'Changed my mind']);
        $this->assertResponseCode(403);
        $this->call($this->secondToken, 'POST', "/api/overtime/{$first['id']}/approve", ['version' => 1]);
        $this->assertResponseOk($this->body());
        $this->call($this->managerToken, 'POST', "/api/overtime/{$first['id']}/revoke", ['version' => 2, 'reason' => 'Changed my mind']);
        $this->assertResponseCode(403);
        $row = $this->getTableLocator()->get('OvertimeRequests')->get($first['id']);
        $this->assertSame(['approved', 2], [$row->status, (int)$row->version]);
        $this->assertSame(['filed_on_behalf', 'approved'], $this->eventTypes($first['id']));
    }

    public function testTwoApprovalsOfOneRequestApproveOnce(): void
    {
        $row = $this->file($this->staffToken);
        $this->whileAnotherHolds(
            [
                ['SELECT id FROM overtime_requests WHERE id = ? FOR UPDATE', [$row['id']]],
                ["UPDATE overtime_requests SET status = 'approved', version = 2, decided_by = ?, decided_at = NOW() WHERE id = ?", [$this->userIdFor($this->secondToken), $row['id']]],
            ],
            function () use ($row): void {
                $this->call($this->managerToken, 'POST', "/api/overtime/{$row['id']}/approve", ['version' => 1]);
            },
        );
        $this->assertResponseCode(409);
        $this->assertArrayNotHasKey('existing_id', $this->responseJson());
        $this->assertSame(['filed'], $this->eventTypes($row['id']), 'the loser recorded nothing');
        $this->assertSame($this->userIdFor($this->secondToken), (int)$this->getTableLocator()->get('OvertimeRequests')->get($row['id'])->decided_by);
    }

    public function testTwoFilingsOfOneDayFileOnce(): void
    {
        $this->whileAnotherHolds(
            [
                ['SELECT id FROM users WHERE id = ? FOR UPDATE', [$this->staffId]],
                [
                    "INSERT INTO overtime_requests (property_id, staff_id, work_date, hours, kind, status, filed_by, version, auto_approved, created, modified) VALUES (?, ?, ?, 2, 'worked', 'pending', ?, 1, 0, NOW(), NOW())",
                    [$this->propertyId, $this->staffId, $this->day, $this->staffId],
                ],
            ],
            function (): void {
                $this->call($this->staffToken, 'POST', '/api/overtime', ['work_date' => $this->day, 'hours' => 2]);
            },
        );
        $this->assertResponseCode(409);
        $existing = $this->getTableLocator()->get('OvertimeRequests')->find()->where(['staff_id' => $this->staffId])->all()->toList();
        $this->assertCount(1, $existing);
        $this->assertSame((int)$existing[0]->id, $this->responseJson()['existing_id']);
        $this->assertSame([], $this->eventTypes((int)$existing[0]->id), 'the loser recorded nothing');
    }

    public function testFilingAndApprovingRaceASubmittedTimesheet(): void
    {
        $pending = $this->file($this->staffToken, 1.0);
        $this->worked($this->staffId, $this->daysAgo(2), 8, 18);
        $sheet = "INSERT INTO timesheets (property_id, user_id, period_start, period_end, status, submitted_at, submitted_by, version, created, modified) VALUES (?, ?, ?, ?, 'submitted', NOW(), ?, 1, NOW(), NOW())";
        $params = [$this->propertyId, $this->staffId, $this->daysAgo(5), BusinessTime::todayString(), $this->staffId];
        $this->whileAnotherHolds(
            [['SELECT id FROM users WHERE id = ? FOR UPDATE', [$this->staffId]], [$sheet, $params]],
            function (): void {
                $this->call($this->staffToken, 'POST', '/api/overtime', ['work_date' => $this->daysAgo(2), 'hours' => 1]);
            },
        );
        $this->assertResponseCode(400);
        $this->assertStringContainsString('reopen the timesheet', $this->body());
        $this->assertSame(1, $this->getTableLocator()->get('OvertimeRequests')->find()->where(['staff_id' => $this->staffId])->count());
        // The sheet is in now: the pending request cannot be approved inside it.
        $this->call($this->managerToken, 'POST', "/api/overtime/{$pending['id']}/approve", ['version' => 1]);
        $this->assertResponseCode(400);
        $this->assertSame(['filed'], $this->eventTypes($pending['id']));
    }
}
