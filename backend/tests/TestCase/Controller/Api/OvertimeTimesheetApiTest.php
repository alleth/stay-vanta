<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Time\OvertimeExpiry;
use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Overtime filing OT3 (contract specs/overtime-filing-design-review.md sections 7 and 14): the
 * timesheet's `overtime` block, a submit that is refused while overtime waits and snapshots the
 * approved hours when it goes through, the system's expiry of requests nobody decided, and the
 * Operations feed line and "overtime waiting" count.
 */
class OvertimeTimesheetApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private const START = '2026-10-31';
    private const END = '2026-11-15';
    private const DAY = '2026-11-03';

    private Connection $connection;
    private int $propertyId;
    private string $tag;
    private string $adminToken;
    private string $admin2Token;
    private string $deskToken;
    private int $adminId;
    private int $deskId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Overtime Sheet Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "ots-admin-{$this->tag}@example.test");
        $this->admin2Token = $this->makeUser($this->propertyId, 'admin', "ots-admin2-{$this->tag}@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "ots-desk-{$this->tag}@example.test");
        $this->adminId = $this->userIdFor($this->adminToken);
        $this->deskId = $this->userIdFor($this->deskToken);
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['started_at' => '2026-10-01 00:00:00'],
            ['property_id' => $this->propertyId],
        );
        $this->insertRow('PayPeriodSchedules', [
            'property_id' => $this->propertyId, 'period_type' => 'semi_monthly', 'cutoff_1' => 15, 'cutoff_2' => 30,
            'created_by' => $this->adminId,
        ]);
        $this->insertRow('OvertimeSettings', [
            'property_id' => $this->propertyId, 'filing_days' => 3, 'threshold_hours' => 8,
            'requires_approval' => true, 'version' => 1,
        ]);
        // The desk person worked 10 hours on the 3rd of November.
        $this->worked(self::DAY, 0, 10);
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

    private function worked(string $day, int $from, int $to): void
    {
        $in = BusinessTime::midnightOf($day)->addHours($from);
        $out = BusinessTime::midnightOf($day)->addHours($to);
        $this->insertRow('TimeEntries', [
            'property_id' => $this->propertyId,
            'user_id' => $this->deskId,
            'business_date' => $day,
            'clocked_in_at' => $in->setTimezone('UTC')->format('Y-m-d H:i:s'),
            'clocked_out_at' => $out->setTimezone('UTC')->format('Y-m-d H:i:s'),
            'status' => 'closed',
            'origin' => 'clock',
            'version' => 1,
        ]);
    }

    private function request(string $status, float $hours, string $day = self::DAY, array $more = []): int
    {
        return $this->insertRow('OvertimeRequests', $more + [
            'property_id' => $this->propertyId,
            'staff_id' => $this->deskId,
            'work_date' => $day,
            'hours' => $hours,
            'kind' => 'worked',
            'status' => $status,
            'filed_by' => $this->deskId,
            'auto_approved' => false,
            'version' => 1,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function call(string $token, string $method, string $url, array $body = []): array
    {
        $this->callAs($token, $method, $url, $body);

        return json_decode((string)$this->_response->getBody(), true) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function overtime(): array
    {
        $r = $this->call($this->adminToken, 'GET', "/api/timesheets/{$this->deskId}/" . self::START);
        $this->assertResponseOk((string)$this->_response->getBody());

        return $r['timesheet']['overtime'];
    }

    public function testTheBlockIsLiveUntilSubmitAndCountsEachKindOfRequest(): void
    {
        $o = $this->overtime();
        $this->assertSame(0, $o['pending_count']);
        $this->assertFalse($o['snapshot']);
        // 10 hours worked against a threshold of 8: 2 hours possible overtime, none filed.
        $this->assertEquals(2, $o['unfiled_hint_hours']);
        $this->assertSame(self::DAY, $o['by_day'][0]['date']);

        $pending = $this->request('pending', 1.5);
        $o = $this->overtime();
        $this->assertSame(1, $o['pending_count']);
        $this->assertEquals(1.5, $o['pending_hours']);
        $this->assertEquals(0.5, $o['unfiled_hint_hours']);
        $this->assertTrue($o['submit_blocked_by_overtime']);

        $this->getTableLocator()->get('OvertimeRequests')->updateAll(
            ['status' => 'approved', 'auto_approved' => true],
            ['id' => $pending],
        );
        $this->request('declined', 1.0, '2026-11-04');
        $o = $this->overtime();
        $this->assertEquals(1.5, $o['approved_hours']);
        $this->assertEquals(1.5, $o['auto_approved_hours']);
        $this->assertEquals(1.0, $o['declined_hours']);
        $this->assertSame(0, $o['pending_count']);
        $this->assertFalse($o['submit_blocked_by_overtime']);
        $day = $o['by_day'][0];
        $this->assertTrue($day['auto_approved']);
        $this->assertFalse($day['below_approved_overtime']);
    }

    public function testADayWorkedBelowItsApprovedOvertimeIsFlaggedNotChanged(): void
    {
        $this->request('approved', 3.0);
        $o = $this->overtime();
        // Only 2 hours were over the threshold: a warning, the approval stands.
        $this->assertTrue($o['by_day'][0]['below_approved_overtime']);
        $this->assertEquals(3, $o['approved_hours']);
    }

    public function testSubmitIsRefusedWhileOvertimeWaitsAndSnapshotsApprovedHoursWhenItGoesThrough(): void
    {
        $pending = $this->request('pending', 1.0);
        $before = $this->getTableLocator()->get('Timesheets')->find()->where(['property_id' => $this->propertyId])->count();
        $this->call($this->deskToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseCode(400);
        $this->assertStringContainsString('overtime waiting', (string)$this->_response->getBody());
        // A manager submitting for them gets the same refusal, and nothing was written.
        $this->call($this->adminToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseCode(400);
        $this->assertSame($before, $this->getTableLocator()->get('Timesheets')->find()->where(['property_id' => $this->propertyId])->count());
        $this->assertSame(0, $this->getTableLocator()->get('TimesheetOvertimeSnapshots')->find()->where(['property_id' => $this->propertyId])->count());

        $this->getTableLocator()->get('OvertimeRequests')->updateAll(['status' => 'approved'], ['id' => $pending]);
        $this->call($this->deskToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseOk((string)$this->_response->getBody());
        $snapshots = $this->getTableLocator()->get('TimesheetOvertimeSnapshots')->find()
            ->where(['property_id' => $this->propertyId])->all()->toList();
        $this->assertCount(1, $snapshots);
        $this->assertSame(1, (int)$snapshots[0]->submission_no);
        $this->assertEquals(1.0, (float)$snapshots[0]->hours);
        $this->assertSame($pending, (int)$snapshots[0]->overtime_request_id);

        // Frozen: the block reads the snapshot.
        $o = $this->overtime();
        $this->assertTrue($o['snapshot']);
        $this->assertEquals(1.0, $o['approved_hours']);
    }

    public function testAResubmitAfterAReopenWritesTheNextSubmissionAndKeepsTheOldRows(): void
    {
        $id = $this->request('approved', 2.0);
        $this->call($this->deskToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseOk((string)$this->_response->getBody());
        $version = $this->call($this->adminToken, 'GET', "/api/timesheets/{$this->deskId}/" . self::START)['timesheet']['version'];
        $this->call($this->adminToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/reopen', [
            'reason' => 'Fix a day', 'version' => $version,
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        // While open again the block is live: the approval is revoked meanwhile.
        $this->getTableLocator()->get('OvertimeRequests')->updateAll(['status' => 'revoked'], ['id' => $id]);
        $o = $this->overtime();
        $this->assertFalse($o['snapshot']);
        $this->assertEquals(0, $o['approved_hours']);

        $this->call($this->deskToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseOk((string)$this->_response->getBody());
        $rows = $this->getTableLocator()->get('TimesheetOvertimeSnapshots')->find()
            ->where(['property_id' => $this->propertyId])->all()->toList();
        // The first submission's row stays as history; the second wrote none, and is what the sheet reads.
        $this->assertCount(1, $rows);
        $this->assertSame(1, (int)$rows[0]->submission_no);
        $o = $this->overtime();
        $this->assertTrue($o['snapshot']);
        $this->assertEquals(0, $o['approved_hours']);
    }

    public function testExpiryEndsOnlyPendingRequestsPastTheWindowAndIsIdempotent(): void
    {
        $old = $this->request('pending', 1.0, $this->day(10), ['created' => $this->stamp(10)]);
        $recent = $this->request('pending', 1.0, $this->day(1), ['created' => $this->stamp(1)]);
        $approved = $this->request('approved', 1.0, $this->day(12), ['created' => $this->stamp(12)]);
        // A planned request for a coming day is not due: the window starts from that day.
        $planned = $this->request('pending', 1.0, $this->day(-1), ['created' => $this->stamp(9), 'kind' => 'planned']);

        $dry = OvertimeExpiry::run($this->propertyId, true);
        $this->assertSame(1, $dry['expired']);
        $this->assertSame('pending', $this->statusOf($old));

        $this->assertSame(1, OvertimeExpiry::run($this->propertyId)['expired']);
        $this->assertSame('expired', $this->statusOf($old));
        $this->assertSame('pending', $this->statusOf($recent));
        $this->assertSame('approved', $this->statusOf($approved));
        $this->assertSame('pending', $this->statusOf($planned));
        $events = $this->getTableLocator()->get('OvertimeEvents')->find()
            ->where(['overtime_request_id' => $old])->all()->toList();
        $this->assertCount(1, $events);
        $this->assertSame('expired', $events[0]->event_type);
        $this->assertSame('system', $events[0]->source);
        $this->assertNull($events[0]->actor_id);

        // A second run finds nothing more.
        $this->assertSame(0, OvertimeExpiry::run($this->propertyId)['expired']);
        $this->assertSame(1, $this->getTableLocator()->get('OvertimeEvents')->find()
            ->where(['overtime_request_id' => $old])->count());
        // An expired request is not in the way of the day any more.
        $this->assertNotContains($this->statusOf($old), ['pending', 'approved']);
    }

    public function testTheFeedShowsTheFiveExceptionsAndNotTheRoutineSteps(): void
    {
        $id = $this->request('pending', 1.0);
        $row = $this->getTableLocator()->get('OvertimeRequests')->get($id);
        $events = $this->getTableLocator()->get('OvertimeEvents');
        $context = new EventContext($this->adminId, 'admin', $this->propertyId, 'test-' . uniqid(), reason: 'Covered a no-show');
        $system = EventContext::system($this->propertyId, 'test');
        $columns = ['staff_id' => $this->deskId, 'work_date' => self::DAY, 'hours' => 1.0];
        $snapshot = ['staff_name' => 'Desk Person'];
        $events->getConnection()->transactional(function () use ($events, $context, $system, $row, $columns, $snapshot): void {
            foreach (['filed', 'filed_on_behalf', 'approved', 'declined', 'withdrawn', 'revoked'] as $type) {
                $events->record($context, $type, $row, ['columns' => $columns, 'snapshot' => $snapshot]);
            }
            $events->record(
                $system,
                'approved_automatically',
                $row,
                ['columns' => $columns, 'changes' => ['responsible' => $this->deskId], 'snapshot' => $snapshot],
            );
            $events->record($system, 'expired', $row, ['columns' => $columns, 'snapshot' => $snapshot]);
        });

        $r = $this->call($this->adminToken, 'GET', '/api/operations/activity');
        $this->assertResponseOk((string)$this->_response->getBody());
        $lines = array_values(array_filter($r['activity'], fn($l) => $l['type'] === 'overtime'));
        $byEvent = array_column($lines, null, 'event');
        $this->assertCount(5, $lines);
        $this->assertSame(
            ['approved', 'approved_automatically', 'declined', 'filed_on_behalf', 'revoked'],
            $this->sorted(array_keys($byEvent)),
        );
        $this->assertSame('Desk Person', $byEvent['declined']['staff']);
        $this->assertSame(self::DAY, $byEvent['declined']['work_date']);
        $this->assertEquals(1.0, $byEvent['declined']['hours']);
        $this->assertSame('Covered a no-show', $byEvent['declined']['reason']);
        $this->assertTrue($byEvent['approved_automatically']['auto']);
        $this->assertNull($byEvent['approved_automatically']['actor']);
        $this->assertNotNull($byEvent['approved_automatically']['responsible']);
        $this->assertFalse($byEvent['approved']['auto']);
    }

    public function testOvertimeWaitingCountsForApproversOnlyAndNamesTheOldestAge(): void
    {
        $this->request('pending', 1.0, $this->day(2), ['created' => $this->stamp(2)]);
        $this->request('pending', 1.0, $this->day(1), ['created' => $this->stamp(1)]);
        $this->request('declined', 1.0, $this->day(1));
        $approver = $this->holder([
            Permissions::OPERATIONS_TODAY_VIEW,
            Permissions::STAFF_OVERTIME_APPROVE,
            Permissions::STAFF_OVERTIME_VIEW_ALL,
        ]);

        $a = $this->call($approver, 'GET', '/api/operations/today')['operations']['attention'];
        $this->assertSame(2, $a['overtime_waiting']['count']);
        $this->assertSame(2, $a['overtime_waiting']['oldest_days']);
        // A Manager decides overtime too; Front Desk Staff does not: null, not zero.
        $m = $this->call($this->adminToken, 'GET', '/api/operations/today')['operations']['attention']['overtime_waiting'];
        $this->assertSame(2, $m['count']);
        $this->assertNull($this->call($this->deskToken, 'GET', '/api/operations/today')['operations']['attention']['overtime_waiting']);
    }

    public function testAResubmitWithTheSameApprovedRequestWritesTheNextSubmissionAndApproveReadsIt(): void
    {
        $id = $this->request('approved', 2.0);
        $this->call($this->deskToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseOk((string)$this->_response->getBody());
        $version = $this->call($this->adminToken, 'GET', "/api/timesheets/{$this->deskId}/" . self::START)['timesheet']['version'];
        $this->call($this->adminToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/reopen', [
            'reason' => 'Fix a day', 'version' => $version,
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->call($this->deskToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseOk((string)$this->_response->getBody());

        $rows = $this->getTableLocator()->get('TimesheetOvertimeSnapshots')->find()
            ->where(['property_id' => $this->propertyId])->orderBy(['submission_no' => 'ASC'])->all()->toList();
        $this->assertCount(2, $rows);
        $this->assertSame([1, 2], array_map(fn($r) => (int)$r->submission_no, $rows));
        $this->assertSame([$id, $id], array_map(fn($r) => (int)$r->overtime_request_id, $rows));

        $version = $this->call($this->adminToken, 'GET', "/api/timesheets/{$this->deskId}/" . self::START)['timesheet']['version'];
        $approved = $this->call($this->adminToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/approve', [
            'version' => $version,
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertTrue($approved['timesheet']['overtime']['snapshot']);
        $this->assertEquals(2.0, $approved['timesheet']['overtime']['approved_hours']);
        $this->assertEquals($approved['timesheet']['overtime'], $this->overtime());
    }

    public function testAPlannedApprovalCountsOnlyWhatWasWorkedAboveTheThreshold(): void
    {
        // Pre-cleared 3 hours on a day with 2 hours over the threshold, and 2 on a day nobody worked.
        $this->request('approved', 3.0, self::DAY, ['kind' => 'planned']);
        $this->request('approved', 2.0, '2026-11-05', ['kind' => 'planned']);

        $o = $this->overtime();
        $this->assertEquals(2.0, $o['approved_hours']);
        $this->assertCount(1, array_filter($o['by_day'], fn($d) => $d['approved_hours'] > 0));
        $this->assertFalse($o['by_day'][0]['below_approved_overtime']);

        $this->call($this->deskToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/submit');
        $this->assertResponseOk((string)$this->_response->getBody());
        $rows = $this->getTableLocator()->get('TimesheetOvertimeSnapshots')->find()
            ->where(['property_id' => $this->propertyId])->all()->toList();
        $this->assertCount(1, $rows);
        $this->assertEquals(2.0, (float)$rows[0]->hours);

        $version = $this->call($this->adminToken, 'GET', "/api/timesheets/{$this->deskId}/" . self::START)['timesheet']['version'];
        $approved = $this->call($this->adminToken, 'POST', "/api/timesheets/{$this->deskId}/" . self::START . '/approve', [
            'version' => $version,
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertEquals(2.0, $approved['timesheet']['overtime']['approved_hours']);
        $this->assertTrue($approved['timesheet']['overtime']['snapshot']);
    }

    public function testExpiryLeavesOverduePendingRequestsInASubmittedPeriodAlone(): void
    {
        // The period is submitted (the sheet is written directly: a pending request could not coexist with a submit).
        $this->insertRow('Timesheets', [
            'property_id' => $this->propertyId, 'user_id' => $this->deskId, 'period_start' => self::START,
            'period_end' => self::END, 'status' => 'submitted', 'worked_minutes' => 600, 'paid_break_minutes' => 0,
            'unpaid_break_minutes' => 0, 'entry_count' => 1, 'submitted_at' => '2026-11-16 00:00:00',
            'submitted_by' => $this->deskId, 'version' => 1,
        ]);
        $id = $this->request('pending', 1.0, self::DAY, ['created' => $this->stamp(30)]);

        $this->assertSame(0, OvertimeExpiry::run($this->propertyId, true)['expired']);
        $this->assertSame(0, OvertimeExpiry::run($this->propertyId)['expired']);
        $this->assertSame('pending', $this->statusOf($id));
        $this->assertSame(0, $this->getTableLocator()->get('OvertimeEvents')->find()
            ->where(['overtime_request_id' => $id])->count());

        // Reopened: nothing holds it any more, so it expires.
        $this->getTableLocator()->get('Timesheets')->updateAll(['status' => 'reopened'], ['property_id' => $this->propertyId]);
        $this->assertSame(1, OvertimeExpiry::run($this->propertyId)['expired']);
        $this->assertSame('expired', $this->statusOf($id));
    }

    /**
     * @param list<string> $permissions
     */
    private function holder(array $permissions): string
    {
        $platform = $this->makeUser(null, 'owner', "ots-platform-{$this->tag}@example.test");
        $context = new EventContext($this->userIdFor($platform), 'owner', null, 'test-' . uniqid(), reason: 'Test role');
        $role = (new RoleDefinitions($this->connection))->createCustom(
            $context,
            "OTS approver {$this->tag}",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($this->propertyId, 'receptionist', "ots-approver-{$this->tag}@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id, 'started_at' => '2026-10-01 00:00:00'],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    private function statusOf(int $id): string
    {
        return (string)$this->getTableLocator()->get('OvertimeRequests')->get($id)->status;
    }

    private function day(int $daysAgo): string
    {
        return BusinessTime::today()->subDays($daysAgo)->format('Y-m-d');
    }

    private function stamp(int $daysAgo): string
    {
        return DateTime::now()->subDays($daysAgo)->format('Y-m-d H:i:s');
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
