<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use App\Model\Subscription;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Time keeping T1, slice 3: a Manager's changes to entries, and timesheets
 * (contract: specs/timekeeping-t1-contract.md). A submitted period is frozen
 * until reopened; nobody approves their own timesheet or one they prepared;
 * leavers stay in the period they belonged to; another property sees nothing.
 */
class TimesheetsApiTest extends TestCase
{
    use ApiScenarioTrait;
    use HoldsALockTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    /** A finished pay period (semi-monthly 15/30): 31 October-15 November 2026 (the 31st starts the next period). */
    private const START = '2026-10-31';
    private const END = '2026-11-15';
    private const LATER = '2026-11-16';

    private int $propertyId;
    private int $otherPropertyId;
    private string $adminToken;
    private string $admin2Token;
    private string $deskToken;
    private string $desk2Token;
    private string $otherToken;
    private int $adminId;
    private int $admin2Id;
    private int $deskId;
    private int $desk2Id;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Sheet Inn');
        $this->otherPropertyId = $this->createProperty('Other Sheet Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "sheet-admin-$tag@example.test");
        $this->admin2Token = $this->makeUser($this->propertyId, 'admin', "sheet-admin2-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "sheet-desk-$tag@example.test");
        $this->desk2Token = $this->makeUser($this->propertyId, 'receptionist', "sheet-desk2-$tag@example.test");
        $this->otherToken = $this->makeUser($this->otherPropertyId, 'admin', "sheet-other-$tag@example.test");
        $this->adminId = $this->userIdFor($this->adminToken);
        $this->admin2Id = $this->userIdFor($this->admin2Token);
        $this->deskId = $this->userIdFor($this->deskToken);
        $this->desk2Id = $this->userIdFor($this->desk2Token);
        // Everyone has been here since before the periods under test.
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['started_at' => '2026-10-01 00:00:00'],
            ['property_id' => $this->propertyId],
        );
        $this->insertRow('PayPeriodSchedules', [
            'property_id' => $this->propertyId, 'period_type' => 'semi_monthly', 'cutoff_1' => 15, 'cutoff_2' => 30,
            'created_by' => $this->adminId,
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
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

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    /**
     * A Manager adds an 8-hour entry for someone on a day of November.
     *
     * @return array<string, mixed> The entry.
     */
    private function add(string $token, int $userId, string $day = '2026-11-03', string $from = '01:00', string $to = '09:00'): array
    {
        $entry = $this->call($token, 'POST', '/api/time-entries', [
            'user_id' => $userId,
            'clocked_in_at' => "{$day}T{$from}:00Z",
            'clocked_out_at' => "{$day}T{$to}:00Z",
            'reason' => 'Forgot to clock',
        ]);
        $this->assertResponseCode(201, $this->body());

        return $entry['time_entry'];
    }

    private function sheetUrl(int $userId, string $start = self::START, string $action = ''): string
    {
        return "/api/timesheets/$userId/$start" . ($action === '' ? '' : "/$action");
    }

    /**
     * @return array<string, mixed>
     */
    private function sheet(string $token, int $userId, string $start = self::START): array
    {
        return $this->call($token, 'GET', $this->sheetUrl($userId, $start))['timesheet'];
    }

    /**
     * @return array<string, mixed>
     */
    private function submit(string $token, int $userId, string $start = self::START): array
    {
        $r = $this->call($token, 'POST', $this->sheetUrl($userId, $start, 'submit'));
        $this->assertResponseOk($this->body());

        return $r['timesheet'];
    }

    private function written(): int
    {
        return $this->getTableLocator()->get('TimeEntryEvents')->find()->where(['property_id' => $this->propertyId])->count()
            + $this->getTableLocator()->get('TimesheetEvents')->find()->where(['property_id' => $this->propertyId])->count()
            + $this->getTableLocator()->get('Timesheets')->find()->where(['property_id' => $this->propertyId])->count();
    }

    /**
     * @return list<\Cake\Datasource\EntityInterface>
     */
    private function sheetEvents(?string $type = null): array
    {
        $q = $this->getTableLocator()->get('TimesheetEvents')->find()
            ->where(['property_id' => $this->propertyId])->orderBy(['id' => 'ASC']);
        if ($type !== null) {
            $q->where(['event_type' => $type]);
        }

        return $q->all()->toList();
    }

    // Manager's changes -----------------------------------------------------------------

    public function testAManagerAddsAMissedEntryWithAReasonAndItIsRecorded(): void
    {
        $entry = $this->add($this->adminToken, $this->deskId);
        $this->assertSame('manager', $entry['origin']);
        $this->assertSame('closed', $entry['status']);
        $this->assertSame('2026-11-03', $entry['business_date']);
        $this->assertSame(480, $entry['minutes']['worked']);

        $events = $this->getTableLocator()->get('TimeEntryEvents')->find()
            ->where(['property_id' => $this->propertyId, 'event_type' => 'entry_added_by_manager'])->all()->toList();
        $this->assertCount(1, $events);
        $this->assertSame($this->adminId, (int)$events[0]->actor_id);
        $this->assertSame($this->deskId, (int)$events[0]->staff_id);
        $this->assertSame('Forgot to clock', $events[0]->reason);
        $this->assertSame(1, $this->getTableLocator()->get('ActivityIndex')->find()
            ->where(['property_id' => $this->propertyId, 'event_table' => 'time_entry_events'])->count());
    }

    public function testAddIsRefusedWithoutAReasonForYourselfForFrontDeskAndForOtherPropertiesPeople(): void
    {
        $body = [
            'user_id' => $this->deskId, 'clocked_in_at' => '2026-11-03T01:00:00Z', 'clocked_out_at' => '2026-11-03T09:00:00Z',
        ];
        $before = $this->written();
        $this->callAs($this->adminToken, 'POST', '/api/time-entries', $body);
        $this->assertResponseCode(400, 'a reason is required');
        $this->callAs($this->adminToken, 'POST', '/api/time-entries', ['user_id' => $this->adminId, 'reason' => 'Mine'] + $body);
        $this->assertResponseCode(403, 'never your own');
        $this->callAs($this->deskToken, 'POST', '/api/time-entries', ['reason' => 'Me'] + $body);
        $this->assertResponseCode(403, 'Front Desk Staff');
        $this->callAs($this->otherToken, 'POST', '/api/time-entries', ['reason' => 'Not ours'] + $body);
        $this->assertResponseCode(404, "another property's person");
        $this->assertSame($before, $this->written());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function badAdds(): array
    {
        return [
            'not an ISO time' => [['clocked_in_at' => 'yesterday'], 422],
            'no end' => [['clocked_out_at' => null], 422],
            'end before start' => [['clocked_out_at' => '2026-11-03T00:00:00Z'], 400],
            'future' => [['clocked_in_at' => '2999-01-01T01:00:00Z', 'clocked_out_at' => '2999-01-01T09:00:00Z'], 400],
            'over 24 hours' => [['clocked_out_at' => '2026-11-04T02:00:00Z'], 400],
            'before they belonged' => [['clocked_in_at' => '2026-09-03T01:00:00Z', 'clocked_out_at' => '2026-09-03T09:00:00Z'], 400],
            'a break outside it' => [['breaks' => [['started_at' => '2026-11-03T10:00:00Z', 'ended_at' => '2026-11-03T10:30:00Z']]], 400],
            'overlapping breaks' => [['breaks' => [
                ['started_at' => '2026-11-03T03:00:00Z', 'ended_at' => '2026-11-03T04:00:00Z'],
                ['started_at' => '2026-11-03T03:30:00Z', 'ended_at' => '2026-11-03T04:30:00Z'],
            ]], 400],
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('badAdds')]
    public function testBadAddsAreRefusedAndRecordNothing(array $override, int $code): void
    {
        $before = $this->written();
        $this->callAs($this->adminToken, 'POST', '/api/time-entries', $override + [
            'user_id' => $this->deskId, 'clocked_in_at' => '2026-11-03T01:00:00Z',
            'clocked_out_at' => '2026-11-03T09:00:00Z', 'reason' => 'Test',
        ]);
        $this->assertResponseCode($code, $this->body());
        $this->assertSame($before, $this->written());
    }

    public function testAnEntryCannotOverlapAnotherOfTheSamePerson(): void
    {
        $this->add($this->adminToken, $this->deskId);
        $before = $this->written();
        $this->callAs($this->adminToken, 'POST', '/api/time-entries', [
            'user_id' => $this->deskId, 'clocked_in_at' => '2026-11-03T08:00:00Z',
            'clocked_out_at' => '2026-11-03T12:00:00Z', 'reason' => 'Overlap',
        ]);
        $this->assertResponseCode(400);
        $this->assertSame($before, $this->written());
    }

    public function testAddedBreaksKeepThePaidSettingAndCountAgainstWorkedTime(): void
    {
        $entry = $this->call($this->adminToken, 'POST', '/api/time-entries', [
            'user_id' => $this->deskId, 'clocked_in_at' => '2026-11-03T01:00:00Z', 'clocked_out_at' => '2026-11-03T09:00:00Z',
            'breaks' => [['started_at' => '2026-11-03T04:00:00Z', 'ended_at' => '2026-11-03T05:00:00Z']],
            'reason' => 'With a break',
        ])['time_entry'];
        $this->assertResponseCode(201, $this->body());
        $this->assertFalse($entry['breaks'][0]['paid']);
        $this->assertSame(60, $entry['minutes']['unpaid_break']);
        $this->assertSame(420, $entry['minutes']['worked']);
    }

    public function testACorrectionChangesTimesWithAVersionAndRecordsBeforeAndAfter(): void
    {
        $entry = $this->add($this->adminToken, $this->deskId);
        $id = $entry['id'];
        $fixed = $this->call($this->adminToken, 'PATCH', "/api/time-entries/$id", [
            'clocked_out_at' => '2026-11-03T10:00:00Z', 'reason' => 'Left later', 'version' => $entry['version'],
        ])['time_entry'];
        $this->assertResponseOk($this->body());
        $this->assertSame(540, $fixed['minutes']['worked']);
        $this->assertSame($entry['version'] + 1, $fixed['version']);
        $event = $this->getTableLocator()->get('TimeEntryEvents')->find()
            ->where(['time_entry_id' => $id, 'event_type' => 'entry_corrected'])->firstOrFail();
        $this->assertSame('2026-11-03T09:00:00Z', $event->changes['clocked_out_at'][0]);
        $this->assertSame('2026-11-03T10:00:00Z', $event->changes['clocked_out_at'][1]);
        $this->assertSame('Left later', $event->reason);

        $before = $this->written();
        $this->callAs($this->adminToken, 'PATCH', "/api/time-entries/$id", [
            'clocked_out_at' => '2026-11-03T11:00:00Z', 'reason' => 'Stale', 'version' => $entry['version'],
        ]);
        $this->assertResponseCode(409);
        $this->callAs($this->adminToken, 'PATCH', "/api/time-entries/$id", [
            'clocked_out_at' => '2026-11-03T10:00:00Z', 'reason' => 'Same', 'version' => $fixed['version'],
        ]);
        $this->assertResponseCode(400, 'no change at all');
        $this->callAs($this->adminToken, 'PATCH', "/api/time-entries/$id", [
            'clocked_out_at' => '2026-11-03T11:00:00Z', 'version' => $fixed['version'],
        ]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->assertSame($before, $this->written());
    }

    public function testBreaksCanBeAddedChangedAndVoidedByACorrection(): void
    {
        $entry = $this->call($this->adminToken, 'POST', '/api/time-entries', [
            'user_id' => $this->deskId, 'clocked_in_at' => '2026-11-03T01:00:00Z', 'clocked_out_at' => '2026-11-03T09:00:00Z',
            'breaks' => [['started_at' => '2026-11-03T04:00:00Z', 'ended_at' => '2026-11-03T05:00:00Z']], 'reason' => 'Setup',
        ])['time_entry'];
        $breakId = $entry['breaks'][0]['id'];

        $one = $this->call($this->adminToken, 'PATCH', '/api/time-entries/' . $entry['id'], [
            'breaks' => [['id' => $breakId, 'ended_at' => '2026-11-03T04:30:00Z']],
            'reason' => 'Shorter break', 'version' => $entry['version'],
        ])['time_entry'];
        $this->assertResponseOk($this->body());
        $this->assertSame(30, $one['minutes']['unpaid_break']);

        $two = $this->call($this->adminToken, 'PATCH', '/api/time-entries/' . $entry['id'], [
            'breaks' => [['id' => $breakId, 'void' => true]], 'reason' => 'No break', 'version' => $one['version'],
        ])['time_entry'];
        $this->assertSame(0, $two['minutes']['unpaid_break']);
        $this->assertTrue($two['breaks'][0]['voided']);
    }

    public function testAManagerClosesAForgottenOpenEntryAndItsOpenBreakEndsWithIt(): void
    {
        $this->insertRow('TimeSettings', [
            'property_id' => $this->propertyId, 'breaks_enabled' => true, 'breaks_paid' => false, 'version' => 1,
        ]);
        $id = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $this->call($this->deskToken, 'POST', '/api/time/break-start');
        $in = DateTime::now()->subHours(20);
        $this->getTableLocator()->get('TimeEntries')->updateAll([
            'clocked_in_at' => $in->format('Y-m-d H:i:s'),
            'business_date' => $in->setTimezone(BusinessTime::timezone())->format('Y-m-d'),
        ], ['id' => $id]);
        $this->getTableLocator()->get('TimeBreaks')->updateAll(['started_at' => $in->addHours(5)->format('Y-m-d H:i:s')], ['time_entry_id' => $id]);
        $version = $this->call($this->adminToken, 'GET', "/api/time-entries/$id")['time_entry']['version'];

        $closed = $this->call($this->adminToken, 'PATCH', "/api/time-entries/$id", [
            'clocked_out_at' => $in->addHours(9)->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Left at 5pm', 'version' => $version,
        ])['time_entry'];
        $this->assertResponseOk($this->body());
        $this->assertSame('closed', $closed['status']);
        $this->assertSame($closed['clocked_out_at'], $closed['breaks'][0]['ended_at']);
        $types = array_map(fn($e) => $e->event_type, $this->getTableLocator()->get('TimeEntryEvents')->find()
            ->where(['time_entry_id' => $id])->orderBy(['id' => 'ASC'])->all()->toList());
        $this->assertSame(['clocked_in', 'break_started', 'break_ended', 'entry_corrected'], $types);
    }

    public function testInAReadOnlyHotelAManagerMayOnlyCloseAnOpenEntryAndNeverTheirOwn(): void
    {
        $id = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $this->call($this->adminToken, 'POST', '/api/time/clock-in');
        $adminEntry = $this->call($this->adminToken, 'GET', '/api/time-entries?status=open&user_id=' . $this->adminId)['time_entries'][0];
        $in = DateTime::now()->subHours(20);
        $this->getTableLocator()->get('TimeEntries')->updateAll(
            ['clocked_in_at' => $in->format('Y-m-d H:i:s'), 'business_date' => $in->setTimezone(BusinessTime::timezone())->format('Y-m-d')],
            ['property_id' => $this->propertyId],
        );
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );
        $out = $in->addHours(8)->format('Y-m-d\TH:i:s\Z');

        $before = $this->written();
        $this->callAs($this->adminToken, 'PATCH', "/api/time-entries/$id", [
            'clocked_in_at' => $in->addHours(1)->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Start moved', 'version' => 1,
        ]);
        $this->assertResponseCode(403, 'any other correction is refused');
        $this->callAs($this->adminToken, 'POST', '/api/time-entries', [
            'user_id' => $this->deskId, 'clocked_in_at' => '2026-11-03T01:00:00Z', 'clocked_out_at' => '2026-11-03T09:00:00Z', 'reason' => 'Add',
        ]);
        $this->assertResponseCode(403, 'no add');
        $this->callAs($this->adminToken, 'POST', "/api/time-entries/$id/void", ['reason' => 'Void', 'version' => 1]);
        $this->assertResponseCode(403, 'no void');
        $this->callAs($this->adminToken, 'PATCH', '/api/time-entries/' . $adminEntry['id'], [
            'clocked_out_at' => $out, 'reason' => 'My own', 'version' => 1,
        ]);
        $this->assertResponseCode(403, 'never your own, even in read-only');
        $this->assertSame($before, $this->written());

        $this->callAs($this->adminToken, 'PATCH', "/api/time-entries/$id", ['clocked_out_at' => $out, 'version' => 1]);
        $this->assertResponseCode(400, 'a reason is still required');
        $closed = $this->call($this->adminToken, 'PATCH', "/api/time-entries/$id", [
            'clocked_out_at' => $out, 'reason' => 'Forgot to clock out', 'version' => 1,
        ])['time_entry'];
        $this->assertResponseOk($this->body());
        $this->assertSame('closed', $closed['status']);
    }

    public function testVoidKeepsTheEntryOutOfTotalsAndIsRefusedForYourOwnAndTwice(): void
    {
        $keep = $this->add($this->adminToken, $this->deskId, '2026-11-03');
        $drop = $this->add($this->adminToken, $this->deskId, '2026-11-04');
        $mine = $this->add($this->admin2Token, $this->adminId, '2026-11-05');

        $before = $this->written();
        $this->callAs($this->adminToken, 'POST', '/api/time-entries/' . $mine['id'] . '/void', ['reason' => 'Mine', 'version' => 1]);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', '/api/time-entries/' . $drop['id'] . '/void', ['version' => 1]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->assertSame($before, $this->written());

        $voided = $this->call($this->adminToken, 'POST', '/api/time-entries/' . $drop['id'] . '/void', [
            'reason' => 'Entered twice', 'version' => 1,
        ])['time_entry'];
        $this->assertSame('voided', $voided['status']);
        $this->callAs($this->adminToken, 'POST', '/api/time-entries/' . $drop['id'] . '/void', ['reason' => 'Again', 'version' => $voided['version']]);
        $this->assertResponseCode(400);
        $this->callAs($this->adminToken, 'PATCH', '/api/time-entries/' . $drop['id'], [
            'clocked_out_at' => '2026-11-04T10:00:00Z', 'reason' => 'Voided', 'version' => $voided['version'],
        ]);
        $this->assertResponseCode(400);

        $listed = $this->call($this->adminToken, 'GET', '/api/time-entries?from=2026-11-01&to=2026-11-30&user_id=' . $this->deskId);
        $this->assertSame([$keep['id']], array_column($listed['time_entries'], 'id'));
        $all = $this->call($this->adminToken, 'GET', '/api/time-entries?status=all&from=2026-11-01&to=2026-11-30&user_id=' . $this->deskId);
        $this->assertCount(2, $all['time_entries']);

        $this->add($this->adminToken, $this->desk2Id, '2026-11-03');
        $sheet = $this->sheet($this->adminToken, $this->deskId);
        $this->assertSame(480, $sheet['worked_minutes'], 'the voided entry is out of totals');
        $this->assertSame(1, $sheet['entry_count']);
    }

    // Timesheets ------------------------------------------------------------------------

    public function testNoPayPeriodMeansNoTimesheets(): void
    {
        $this->getTableLocator()->get('PayPeriodSchedules')->deleteAll(['property_id' => $this->propertyId]);
        $this->callAs($this->adminToken, 'GET', '/api/timesheets');
        $this->assertResponseCode(400);
        $this->assertStringContainsString('pay period isn', $this->body());
        $this->callAs($this->adminToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'submit'));
        $this->assertResponseCode(400);
    }

    public function testSubmitFreezesThePeriodSnapshotsTheTotalsAndShowsInTheList(): void
    {
        $this->add($this->adminToken, $this->deskId, '2026-11-03');
        $this->add($this->adminToken, $this->deskId, '2026-11-04', '01:00', '05:00');

        $open = $this->sheet($this->deskToken, $this->deskId);
        $this->assertSame('open', $open['status']);
        $this->assertSame(720, $open['worked_minutes']);
        $this->assertNull($open['version']);

        $sheet = $this->submit($this->deskToken, $this->deskId);
        $this->assertSame('submitted', $sheet['status']);
        $this->assertSame(720, $sheet['worked_minutes']);
        $this->assertSame(2, $sheet['entry_count']);
        $this->assertSame($this->deskId, $sheet['submitted_by']['user_id']);
        $this->assertFalse($sheet['submitted_on_behalf']);

        $events = $this->sheetEvents();
        $this->assertSame(['submitted'], array_map(fn($e) => $e->event_type, $events));
        $this->assertSame($this->deskId, (int)$events[0]->staff_id);
        $this->assertSame($this->deskId, (int)$events[0]->actor_id);
        $this->assertSame(1, $this->getTableLocator()->get('ActivityIndex')->find()
            ->where(['property_id' => $this->propertyId, 'event_table' => 'timesheet_events'])->count());

        // Frozen: nothing changes in the period.
        $entryId = $this->call($this->adminToken, 'GET', '/api/time-entries?user_id=' . $this->deskId . '&from=2026-11-03&to=2026-11-03')['time_entries'][0];
        $this->assertSame('submitted', $entryId['timesheet_status']);
        $before = $this->written();
        $this->callAs($this->adminToken, 'PATCH', '/api/time-entries/' . $entryId['id'], [
            'clocked_out_at' => '2026-11-03T10:00:00Z', 'reason' => 'Frozen', 'version' => $entryId['version'],
        ]);
        $this->assertResponseCode(400);
        $this->callAs($this->adminToken, 'POST', '/api/time-entries/' . $entryId['id'] . '/void', ['reason' => 'Frozen', 'version' => $entryId['version']]);
        $this->assertResponseCode(400);
        $this->callAs($this->adminToken, 'POST', '/api/time-entries', [
            'user_id' => $this->deskId, 'clocked_in_at' => '2026-11-06T01:00:00Z', 'clocked_out_at' => '2026-11-06T05:00:00Z', 'reason' => 'Frozen',
        ]);
        $this->assertResponseCode(400);
        // Another period of the same person is not frozen.
        $this->add($this->adminToken, $this->deskId, '2026-11-20');
        $this->assertSame($before + 1, $this->written());
    }

    public function testASecondSubmitIsRefusedAndRecordsNothing(): void
    {
        $this->add($this->adminToken, $this->deskId);
        $this->submit($this->deskToken, $this->deskId);
        $before = $this->written();
        $this->callAs($this->deskToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'submit'));
        $this->assertResponseCode(400);
        $this->assertStringContainsString('already submitted', $this->body());
        $this->assertSame($before, $this->written());
    }

    public function testTheSecondOfTwoSubmitsAtTheSameMomentIsRefused(): void
    {
        $this->add($this->adminToken, $this->deskId);
        $before = $this->written();
        $this->whileAnotherHolds([
            ['SELECT id FROM users WHERE id = ? FOR UPDATE', [$this->deskId]],
            [
                'INSERT INTO timesheets (property_id, user_id, period_start, period_end, status, worked_minutes,'
                . ' paid_break_minutes, unpaid_break_minutes, entry_count, submitted_at, submitted_by, version, created, modified)'
                . " VALUES (?, ?, '2026-10-31', '2026-11-15', 'submitted', 480, 0, 0, 1, UTC_TIMESTAMP(), ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [$this->propertyId, $this->deskId, $this->deskId],
            ],
        ], function (): void {
            $this->callAs($this->deskToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'submit'));
        });

        $this->assertResponseCode(400);
        $this->assertSame($before + 1, $this->written(), 'only the other request wrote');
    }

    public function testACorrectionWaitsForASubmitInProgressAndThenSeesTheFrozenPeriod(): void
    {
        $entry = $this->add($this->adminToken, $this->deskId);
        $before = $this->written();
        $this->whileAnotherHolds([
            ['SELECT id FROM users WHERE id = ? FOR UPDATE', [$this->deskId]],
            [
                'INSERT INTO timesheets (property_id, user_id, period_start, period_end, status, worked_minutes,'
                . ' paid_break_minutes, unpaid_break_minutes, entry_count, submitted_at, submitted_by, version, created, modified)'
                . " VALUES (?, ?, '2026-10-31', '2026-11-15', 'submitted', 480, 0, 0, 1, UTC_TIMESTAMP(), ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [$this->propertyId, $this->deskId, $this->deskId],
            ],
        ], function () use ($entry): void {
            $this->callAs($this->adminToken, 'PATCH', '/api/time-entries/' . $entry['id'], [
                'clocked_out_at' => '2026-11-03T10:00:00Z', 'reason' => 'Late fix', 'version' => $entry['version'],
            ]);
        });

        $this->assertResponseCode(400);
        $this->assertSame($before + 1, $this->written(), 'the correction wrote nothing');
    }

    public function testSubmitIsRefusedForAnUnfinishedPeriodAnOpenEntryAndAnEmptyOne(): void
    {
        $today = BusinessTime::todayString();
        $current = $this->call($this->adminToken, 'GET', '/api/pay-periods')['periods'][0];
        $this->callAs($this->adminToken, 'POST', $this->sheetUrl($this->deskId, $current['start'], 'submit'));
        $this->assertResponseCode(400);
        $this->assertStringContainsString('ended yet', $this->body());
        $this->assertGreaterThanOrEqual($today, $current['end']);

        $this->callAs($this->deskToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'submit'));
        $this->assertResponseCode(400);
        $this->assertStringContainsString('no time to submit', $this->body());

        $id = $this->call($this->desk2Token, 'POST', '/api/time/clock-in')['entry']['id'];
        $this->getTableLocator()->get('TimeEntries')->updateAll(
            ['clocked_in_at' => '2026-11-03 01:00:00', 'business_date' => '2026-11-03'],
            ['id' => $id],
        );
        $before = $this->written();
        $this->callAs($this->desk2Token, 'POST', $this->sheetUrl($this->desk2Id, self::START, 'submit'));
        $this->assertResponseCode(400);
        $this->assertStringContainsString('still open', $this->body());
        $this->assertSame($before, $this->written());
    }

    public function testFrontDeskSubmitsOnlyTheirOwnAndAManagerMaySubmitForThemRecordingBoth(): void
    {
        $this->add($this->adminToken, $this->deskId);
        $this->add($this->adminToken, $this->desk2Id);
        $this->callAs($this->deskToken, 'POST', $this->sheetUrl($this->desk2Id, self::START, 'submit'));
        $this->assertResponseCode(403);

        $sheet = $this->submit($this->adminToken, $this->desk2Id);
        $this->assertTrue($sheet['submitted_on_behalf']);
        $this->assertSame($this->adminId, $sheet['submitted_by']['user_id']);
        $event = $this->sheetEvents('submitted')[0];
        $this->assertSame($this->adminId, (int)$event->actor_id);
        $this->assertSame($this->desk2Id, (int)$event->staff_id);
        $this->assertTrue($event->changes['on_behalf']);
    }

    public function testNobodyApprovesTheirOwnTimesheetOrOneTheyPrepared(): void
    {
        $this->add($this->admin2Token, $this->adminId);
        $this->add($this->adminToken, $this->deskId);
        $this->submit($this->adminToken, $this->adminId);
        $this->submit($this->adminToken, $this->deskId);
        $own = $this->sheet($this->admin2Token, $this->adminId);
        $theirs = $this->sheet($this->admin2Token, $this->deskId);

        $before = $this->written();
        $this->callAs($this->adminToken, 'POST', $this->sheetUrl($this->adminId, self::START, 'approve'), ['version' => $own['version']]);
        $this->assertResponseCode(403, 'K1: not your own');
        // The Manager who prepared the desk's timesheet cannot approve it either.
        $this->callAs($this->adminToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), ['version' => $theirs['version']]);
        $this->assertResponseCode(403, 'the approver is never the preparer');
        $this->callAs($this->deskToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), ['version' => $theirs['version']]);
        $this->assertResponseCode(403, 'Front Desk cannot approve');
        $this->assertSame($before, $this->written());
        $this->assertSame('submitted', $this->sheet($this->admin2Token, $this->adminId)['status'], 'a sole Manager waits for another approver');

        // A second Manager approves both; the totals are the snapshot.
        $approved = $this->call($this->admin2Token, 'POST', $this->sheetUrl($this->adminId, self::START, 'approve'), ['version' => $own['version']])['timesheet'];
        $this->assertResponseOk($this->body());
        $this->assertSame('approved', $approved['status']);
        $this->assertSame($own['worked_minutes'], $approved['worked_minutes']);
        $this->assertSame($this->admin2Id, $approved['approved_by']['user_id']);
        $this->assertSame($this->adminId, $this->sheetEvents('approved')[0]->staff_id);
    }

    public function testAPropertyOwnerApprovesTheSoleManagersTimesheet(): void
    {
        // Starter roles (contract section 9): with a single Manager nobody else of their rank can approve
        // their sheet, so the Property Owner, who holds the Manager's rights and more, does.
        $ownerToken = $this->makeUser($this->propertyId, 'property_owner', 'sheet-po-' . uniqid() . '@example.test');
        $ownerId = $this->userIdFor($ownerToken);
        // The other Manager has left: the property has one Manager and a Property Owner.
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['ended_at' => gmdate('Y-m-d H:i:s')],
            ['user_id' => $this->admin2Id],
        );
        $this->add($ownerToken, $this->adminId);
        $this->submit($this->adminToken, $this->adminId);
        $sheet = $this->sheet($ownerToken, $this->adminId);
        $this->assertSame('submitted', $sheet['status']);

        $this->callAs($this->adminToken, 'POST', $this->sheetUrl($this->adminId, self::START, 'approve'), ['version' => $sheet['version']]);
        $this->assertResponseCode(403, 'still not your own');

        $approved = $this->call($ownerToken, 'POST', $this->sheetUrl($this->adminId, self::START, 'approve'), ['version' => $sheet['version']])['timesheet'];
        $this->assertResponseOk($this->body());
        $this->assertSame('approved', $approved['status']);
        $this->assertSame($ownerId, $approved['approved_by']['user_id']);
        $this->assertSame($this->adminId, $this->sheetEvents('approved')[0]->staff_id);
        $this->assertSame($ownerId, (int)$this->sheetEvents('approved')[0]->actor_id);
    }

    public function testApproveNeedsASubmittedTimesheetAndTheCurrentVersion(): void
    {
        $this->add($this->adminToken, $this->deskId);
        $this->callAs($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), ['version' => 1]);
        $this->assertResponseCode(400, 'never submitted');

        $sheet = $this->submit($this->deskToken, $this->deskId);
        $this->callAs($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), ['version' => $sheet['version'] + 5]);
        $this->assertResponseCode(409);
        $this->call($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), ['version' => $sheet['version']]);
        $this->assertResponseOk();
        $before = $this->written();
        $this->callAs($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), ['version' => $sheet['version'] + 1]);
        $this->assertResponseCode(400, 'the second approval');
        $this->assertSame($before, $this->written());
    }

    public function testReopenNeedsAReasonAndASubmittedPeriodAndUnfreezesTheEntries(): void
    {
        $entry = $this->add($this->adminToken, $this->deskId);
        $sheet = $this->submit($this->deskToken, $this->deskId);

        $this->callAs($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'reopen'), ['version' => $sheet['version']]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->callAs($this->deskToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'reopen'), ['reason' => 'Mine', 'version' => $sheet['version']]);
        $this->assertResponseCode(403, 'Front Desk cannot reopen');
        $this->callAs($this->admin2Token, 'POST', $this->sheetUrl($this->desk2Id, self::START, 'reopen'), ['reason' => 'Never submitted', 'version' => 1]);
        $this->assertResponseCode(400);

        $reopened = $this->call($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'reopen'), [
            'reason' => 'Wrong end time', 'version' => $sheet['version'],
        ])['timesheet'];
        $this->assertResponseOk($this->body());
        $this->assertSame('reopened', $reopened['status']);
        $this->assertSame('Wrong end time', $this->sheetEvents('reopened')[0]->reason);
        $this->callAs($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'reopen'), ['reason' => 'Again', 'version' => $reopened['version']]);
        $this->assertResponseCode(400, 'only a submitted or approved period reopens');

        // Editable again, and submit again.
        $this->call($this->adminToken, 'PATCH', '/api/time-entries/' . $entry['id'], [
            'clocked_out_at' => '2026-11-03T10:00:00Z', 'reason' => 'Fix', 'version' => $entry['version'],
        ]);
        $this->assertResponseOk($this->body());
        $again = $this->submit($this->deskToken, $this->deskId);
        $this->assertSame(540, $again['worked_minutes']);
        $this->assertSame($reopened['version'] + 1, $again['version']);

        $history = $this->call($this->deskToken, 'GET', $this->sheetUrl($this->deskId, self::START, 'history'))['history'];
        $this->assertSame(['submitted', 'reopened', 'submitted'], array_reverse(array_column($history, 'event')));
    }

    public function testALeaverStaysInTheListForThePeriodTheyBelongedTo(): void
    {
        $this->add($this->adminToken, $this->desk2Id, '2026-11-03');
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['ended_at' => '2026-11-10 00:00:00'],
            ['user_id' => $this->desk2Id, 'property_id' => $this->propertyId],
        );

        $names = fn(string $from, string $to) => array_column(
            $this->call($this->adminToken, 'GET', "/api/timesheets?from=$from&to=$to")['timesheets'],
            'user_id',
        );
        $this->assertContains($this->desk2Id, $names(self::START, self::END), 'their last period lists them');
        $this->assertNotContains($this->desk2Id, $names(self::LATER, '2026-11-30'), 'a later period does not');
        // Their last entry and timesheet can still be handled.
        $this->submit($this->adminToken, $this->desk2Id);
        $this->call($this->admin2Token, 'POST', $this->sheetUrl($this->desk2Id, self::START, 'approve'), ['version' => 1]);
        $this->assertResponseOk($this->body());
    }

    public function testLeaversEntryAfterTheyLeftIsRefused(): void
    {
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['ended_at' => '2026-11-10 00:00:00'],
            ['user_id' => $this->desk2Id, 'property_id' => $this->propertyId],
        );
        $before = $this->written();
        $this->callAs($this->adminToken, 'POST', '/api/time-entries', [
            'user_id' => $this->desk2Id, 'clocked_in_at' => '2026-11-20T01:00:00Z', 'clocked_out_at' => '2026-11-20T09:00:00Z', 'reason' => 'After',
        ]);
        $this->assertResponseCode(400);
        $this->assertSame($before, $this->written());
    }

    public function testTheListCountsAndFiltersByStatusAndShowsOnlyYourOwnToFrontDesk(): void
    {
        $this->add($this->adminToken, $this->deskId);
        $this->add($this->adminToken, $this->desk2Id);
        $this->submit($this->deskToken, $this->deskId);

        $all = $this->call($this->adminToken, 'GET', '/api/timesheets?from=2026-11-01&to=2026-11-15');
        $this->assertSame(1, $all['counts']['submitted']);
        $this->assertSame(4, $all['counts']['open'] + $all['counts']['submitted'], 'four people at the property');
        $filtered = $this->call($this->adminToken, 'GET', '/api/timesheets?from=2026-11-01&to=2026-11-15&status=submitted');
        $this->assertSame(1, $filtered['total']);
        $this->assertSame($all['counts'], $filtered['counts'], 'counts ignore the filter');
        $this->callAs($this->adminToken, 'GET', '/api/timesheets?status=nonsense');
        $this->assertResponseCode(400);

        $mine = $this->call($this->deskToken, 'GET', '/api/timesheets?from=2026-11-01&to=2026-11-15');
        $this->assertSame([$this->deskId], array_column($mine['timesheets'], 'user_id'));
        $this->callAs($this->deskToken, 'GET', '/api/timesheets?user_id=' . $this->desk2Id);
        $this->assertResponseCode(403);
        $this->callAs($this->deskToken, 'GET', $this->sheetUrl($this->desk2Id));
        $this->assertResponseCode(403);
        $this->callAs($this->deskToken, 'GET', $this->sheetUrl($this->desk2Id, self::START, 'history'));
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'GET', $this->sheetUrl($this->deskId, '2026-11-02'));
        $this->assertResponseCode(404, 'not the first day of a period');
    }

    public function testOperationsCountsTimesheetsWaitingForApprovalForManagersOnly(): void
    {
        $this->add($this->adminToken, $this->deskId);
        $this->submit($this->deskToken, $this->deskId);

        $ops = $this->call($this->adminToken, 'GET', '/api/operations/today')['operations'];
        $this->assertSame(1, $ops['attention']['timesheets_to_approve']);
        $desk = $this->call($this->deskToken, 'GET', '/api/operations/today')['operations'];
        $this->assertNull($desk['attention']['timesheets_to_approve']);
    }

    public function testAnotherPropertySeesNothingOfOurTimesheetsOrEntries(): void
    {
        $entry = $this->add($this->adminToken, $this->deskId);
        $this->submit($this->deskToken, $this->deskId);
        $otherId = $this->userIdFor($this->otherToken);
        $this->insertRow('PayPeriodSchedules', [
            'property_id' => $this->otherPropertyId, 'period_type' => 'semi_monthly', 'cutoff_1' => 15, 'cutoff_2' => 30,
            'created_by' => $otherId,
        ]);

        foreach ([$this->sheetUrl($this->deskId), $this->sheetUrl($this->deskId, self::START, 'history')] as $url) {
            $this->callAs($this->otherToken, 'GET', $url);
            $this->assertResponseCode(404, $url);
        }
        $this->callAs($this->otherToken, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), ['version' => 1]);
        $this->assertResponseCode(404);
        $this->callAs($this->otherToken, 'PATCH', '/api/time-entries/' . $entry['id'], ['reason' => 'No', 'version' => 1]);
        $this->assertResponseCode(404);
        $this->callAs($this->otherToken, 'POST', '/api/time-entries/' . $entry['id'] . '/void', ['reason' => 'No', 'version' => 1]);
        $this->assertResponseCode(404);
        $this->callAs($this->adminToken, 'GET', $this->sheetUrl($otherId));
        $this->assertResponseCode(404);
    }

    public function testOperationsActivityShowsEveryManagerChangeAndTimesheetStepButNoClockEvents(): void
    {
        $entry = $this->add($this->adminToken, $this->deskId);
        $this->call($this->adminToken, 'PATCH', '/api/time-entries/' . $entry['id'], [
            'clocked_out_at' => '2026-11-03T10:00:00Z', 'reason' => 'Left later', 'version' => $entry['version'],
        ]);
        $this->assertResponseOk($this->body());
        $second = $this->add($this->adminToken, $this->deskId, '2026-11-04');
        $this->call($this->adminToken, 'POST', '/api/time-entries/' . $second['id'] . '/void', [
            'reason' => 'Duplicate', 'version' => $second['version'],
        ]);
        $this->assertResponseOk($this->body());
        $sheet = $this->submit($this->deskToken, $this->deskId);
        $approved = $this->call($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'approve'), [
            'version' => $sheet['version'],
        ])['timesheet'];
        $this->assertResponseOk($this->body());
        $this->call($this->admin2Token, 'POST', $this->sheetUrl($this->deskId, self::START, 'reopen'), [
            'reason' => 'Wrong end time', 'version' => $approved['version'],
        ]);
        $this->assertResponseOk($this->body());

        $feed = $this->call($this->adminToken, 'GET', '/api/operations/activity')['activity'];
        $lines = array_values(array_filter($feed, fn($l) => in_array($l['type'], ['time_entry', 'timesheet'], true)));
        $events = array_map(fn($l) => $l['type'] . ':' . $l['event'], $lines);
        sort($events);
        $this->assertSame([
            'time_entry:entry_added_by_manager',
            'time_entry:entry_added_by_manager',
            'time_entry:entry_corrected',
            'time_entry:entry_voided',
            'timesheet:approved',
            'timesheet:reopened',
            'timesheet:submitted',
        ], $events);

        $byEvent = [];
        foreach ($lines as $l) {
            $byEvent[$l['event']] = $l;
        }
        $this->assertSame('Left later', $byEvent['entry_corrected']['reason']);
        $this->assertSame('Duplicate', $byEvent['entry_voided']['reason']);
        $this->assertNotEmpty($byEvent['entry_corrected']['actor']);
        $this->assertNotEmpty($byEvent['entry_corrected']['person']);
        $this->assertNotSame($byEvent['entry_corrected']['actor'], $byEvent['entry_corrected']['person']);
        $this->assertSame(self::START, $byEvent['submitted']['period_start']);
        $this->assertFalse($byEvent['submitted']['on_behalf']);
        $this->assertSame('Wrong end time', $byEvent['reopened']['reason']);
        $this->assertNotNull($byEvent['approved']['at']);

        // Front Desk never sees the feed, and another hotel sees none of it.
        $this->callAs($this->deskToken, 'GET', '/api/operations/activity');
        $this->assertResponseCode(403);
        $other = $this->call($this->otherToken, 'GET', '/api/operations/activity')['activity'];
        $this->assertSame([], array_filter($other, fn($l) => in_array($l['type'], ['time_entry', 'timesheet'], true)));
    }
}
