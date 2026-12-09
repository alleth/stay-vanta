<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use App\Model\Subscription;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Time keeping T1, slice 2: clock in and out, breaks, and who sees which
 * entries (contract: specs/timekeeping-t1-contract.md). Every time comes from
 * the server, a person has one open entry anywhere, clock-out and break end
 * survive a lapsed subscription, and another property's people see nothing.
 */
class TimeClockApiTest extends TestCase
{
    use ApiScenarioTrait;
    use HoldsALockTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private int $otherPropertyId;
    private string $adminToken;
    private string $deskToken;
    private string $desk2Token;
    private string $otherToken;
    private int $deskId;
    private int $desk2Id;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Clock Inn');
        $this->otherPropertyId = $this->createProperty('Other Clock Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "clock-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "clock-desk-$tag@example.test");
        $this->desk2Token = $this->makeUser($this->propertyId, 'receptionist', "clock-desk2-$tag@example.test");
        $this->otherToken = $this->makeUser($this->otherPropertyId, 'admin', "clock-other-$tag@example.test");
        $this->deskId = $this->userIdFor($this->deskToken);
        $this->desk2Id = $this->userIdFor($this->desk2Token);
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

    private function breaksOn(bool $paid = false): void
    {
        $this->insertRow('TimeSettings', [
            'property_id' => $this->propertyId, 'breaks_enabled' => true, 'breaks_paid' => $paid, 'version' => 1,
        ]);
    }

    private function lapse(): void
    {
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );
    }

    /**
     * @return list<\Cake\Datasource\EntityInterface>
     */
    private function events(int $propertyId, ?string $type = null): array
    {
        $query = $this->getTableLocator()->get('TimeEntryEvents')->find()
            ->where(['property_id' => $propertyId])->orderBy(['id' => 'ASC']);
        if ($type !== null) {
            $query->where(['event_type' => $type]);
        }

        return $query->all()->toList();
    }

    private function written(): int
    {
        return count($this->events($this->propertyId))
            + $this->getTableLocator()->get('TimeEntries')->find()->where(['property_id' => $this->propertyId])->count()
            + $this->getTableLocator()->get('TimeBreaks')->find()->where(['property_id' => $this->propertyId])->count();
    }

    /**
     * Move an entry's start back, as if it had been open for `$hours`.
     */
    private function openFor(int $entryId, int $hours): void
    {
        $this->getTableLocator()->get('TimeEntries')->updateAll(
            ['clocked_in_at' => DateTime::now()->subHours($hours)->format('Y-m-d H:i:s')],
            ['id' => $entryId],
        );
    }

    public function testClockingInOutRecordsTheServersTimeAndWhoDidIt(): void
    {
        $in = $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $this->assertResponseCode(201);
        $entry = $in['entry'];
        $this->assertSame('open', $entry['status']);
        $this->assertSame('clock', $entry['origin']);
        $this->assertSame($this->deskId, $entry['user_id']);
        $this->assertNull($entry['clocked_out_at']);
        $this->assertSame(BusinessTime::todayString(), $entry['business_date']);
        $this->assertFalse($entry['open_past_day']);

        $status = $this->call($this->deskToken, 'GET', '/api/time/status')['status'];
        $this->assertSame($entry['id'], $status['entry']['id']);
        $this->assertFalse($status['on_break']);
        $this->assertSame(BusinessTime::timezone(), $status['timezone']);

        $out = $this->call($this->deskToken, 'POST', '/api/time/clock-out')['entry'];
        $this->assertResponseOk();
        $this->assertSame('closed', $out['status']);
        $this->assertNotNull($out['clocked_out_at']);
        $this->assertNull($this->call($this->deskToken, 'GET', '/api/time/status')['status']['entry']);

        $events = $this->events($this->propertyId);
        $this->assertSame(['clocked_in', 'clocked_out'], array_map(fn($e) => $e->event_type, $events));
        $this->assertSame($this->deskId, (int)$events[0]->actor_id);
        $this->assertSame($this->deskId, (int)$events[0]->staff_id);
        $this->assertNotSame('', (string)$events[0]->correlation_id);
        $this->assertSame(0, $this->getTableLocator()->get('ActivityIndex')->find()
            ->where(['property_id' => $this->propertyId, 'event_table' => 'time_entry_events'])->count(), 'clock noise stays out of the feed');
    }

    public function testATimeInTheBodyIsRefusedAndNothingIsRecorded(): void
    {
        $before = $this->written();
        foreach (['clocked_in_at', 'clocked_out_at', 'started_at', 'ended_at'] as $field) {
            $this->callAs($this->deskToken, 'POST', '/api/time/clock-in', [$field => '2020-01-01T00:00:00Z']);
            $this->assertResponseCode(422, $field);
        }
        $this->assertSame($before, $this->written());

        $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $this->breaksOn();
        $before = $this->written();
        foreach (['/api/time/clock-out', '/api/time/break-start', '/api/time/break-end'] as $url) {
            $this->callAs($this->deskToken, 'POST', $url, ['clocked_out_at' => '2020-01-01T00:00:00Z']);
            $this->assertResponseCode(422, $url);
        }
        $this->assertSame($before, $this->written());
    }

    public function testASecondClockInIsRefusedAndRecordsNothing(): void
    {
        $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $before = $this->written();

        $this->callAs($this->deskToken, 'POST', '/api/time/clock-in');
        $this->assertResponseCode(400);
        $this->assertStringContainsString('already clocked in', $this->body());
        $this->assertSame($before, $this->written());
    }

    public function testTheSecondOfTwoClockInsAtTheSameMomentIsRefused(): void
    {
        $before = $this->written();
        // The other request holds this person's lock, clocks in, and commits.
        $this->whileAnotherHolds([
            ['SELECT id FROM users WHERE id = ? FOR UPDATE', [$this->deskId]],
            [
                'INSERT INTO time_entries (property_id, user_id, business_date, clocked_in_at, status, origin, version, created, modified)'
                . " VALUES (?, ?, CURDATE(), UTC_TIMESTAMP(), 'open', 'clock', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [$this->propertyId, $this->deskId],
            ],
        ], function (): void {
            $this->callAs($this->deskToken, 'POST', '/api/time/clock-in');
        });

        $this->assertResponseCode(400);
        $this->assertSame($before + 1, $this->written(), 'only the other request wrote');
    }

    public function testAPersonWithTwoMembershipsHasOneOpenEntryAcrossBoth(): void
    {
        $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $this->assertResponseCode(201);
        $roleId = $this->getTableLocator()->get('Roles')->idFor('receptionist');
        $this->insertRow('PropertyMemberships', [
            'user_id' => $this->deskId, 'property_id' => $this->otherPropertyId, 'role_id' => $roleId,
            'started_at' => new DateTime(),
        ]);
        // The first membership ends, so the person now acts at the other property,
        // with the first entry still open.
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['ended_at' => DateTime::now()->subMinutes(1)->format('Y-m-d H:i:s')],
            ['user_id' => $this->deskId, 'property_id' => $this->propertyId],
        );
        $this->callAs($this->deskToken, 'POST', '/api/time/clock-in');
        $this->assertResponseCode(400);
        $this->assertStringContainsString('already clocked in', $this->body());
        $this->assertStringNotContainsString('Clock Inn', $this->body(), 'the other property is not named');
        $this->assertSame(0, $this->getTableLocator()->get('TimeEntries')->find()
            ->where(['property_id' => $this->otherPropertyId])->count());
    }

    public function testAPersonWhoseMembershipEndedCannotClockIn(): void
    {
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['ended_at' => DateTime::now()->subMinutes(1)->format('Y-m-d H:i:s')],
            ['user_id' => $this->deskId, 'property_id' => $this->propertyId],
        );
        $before = $this->written();

        $this->callAs($this->deskToken, 'POST', '/api/time/clock-in');
        $this->assertResponseCode(403);
        $this->assertSame($before, $this->written());
    }

    public function testClockOutNeedsAnOpenEntryAndOnlyLastsA24HourWindow(): void
    {
        $this->callAs($this->deskToken, 'POST', '/api/time/clock-out');
        $this->assertResponseCode(400);

        $id = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $this->openFor($id, 17);
        $entry = $this->call($this->deskToken, 'GET', "/api/time-entries/$id")['time_entry'];
        $this->assertTrue($entry['open_past_day']);

        $this->openFor($id, 25);
        $before = $this->written();
        $this->callAs($this->deskToken, 'POST', '/api/time/clock-out');
        $this->assertResponseCode(400);
        $this->assertStringContainsString('open over 24 hours', $this->body());
        $this->assertSame($before, $this->written());

        $this->openFor($id, 23);
        $this->callAs($this->deskToken, 'POST', '/api/time/clock-out');
        $this->assertResponseOk();
    }

    public function testBreaksAreRefusedUntilAManagerTurnsThemOn(): void
    {
        $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $before = $this->written();
        $this->callAs($this->deskToken, 'POST', '/api/time/break-start');
        $this->assertResponseCode(400);
        $this->assertStringContainsString('turned on at this property', $this->body());
        $this->assertSame($before, $this->written());
    }

    public function testABreakKeepsTheSettingItWasTakenUnderAndCountsAgainstWorkedTime(): void
    {
        $this->breaksOn(false);
        $id = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $this->callAs($this->deskToken, 'POST', '/api/time/break-end');
        $this->assertResponseCode(400, 'not on a break');

        $started = $this->call($this->deskToken, 'POST', '/api/time/break-start')['entry'];
        $this->assertFalse($started['breaks'][0]['paid']);
        $this->assertTrue($this->call($this->deskToken, 'GET', '/api/time/status')['status']['on_break']);
        $this->callAs($this->deskToken, 'POST', '/api/time/break-start');
        $this->assertResponseCode(400, 'already on a break');
        $this->callAs($this->deskToken, 'POST', '/api/time/clock-out');
        $this->assertResponseCode(400, 'end the break first');
        $this->assertStringContainsString('End your break first', $this->body());

        // The break was taken unpaid; the policy changes afterwards.
        $this->getTableLocator()->get('TimeSettings')->updateAll(['breaks_paid' => true], ['property_id' => $this->propertyId]);
        $this->getTableLocator()->get('TimeBreaks')->updateAll(
            ['started_at' => DateTime::now()->subMinutes(30)->format('Y-m-d H:i:s')],
            ['time_entry_id' => $id],
        );
        $this->getTableLocator()->get('TimeEntries')->updateAll(
            ['clocked_in_at' => DateTime::now()->subMinutes(120)->format('Y-m-d H:i:s')],
            ['id' => $id],
        );
        $ended = $this->call($this->deskToken, 'POST', '/api/time/break-end')['entry'];
        $this->assertFalse($ended['breaks'][0]['paid'], 'the paid flag it was taken under');
        $this->assertSame(30, $ended['minutes']['unpaid_break']);
        $this->assertSame(120, $ended['minutes']['elapsed']);
        $this->assertSame(90, $ended['minutes']['worked']);

        // A second break, taken after the change, is paid and not deducted.
        $second = $this->call($this->deskToken, 'POST', '/api/time/break-start')['entry'];
        $this->assertTrue($second['breaks'][1]['paid']);
        $out = $this->call($this->deskToken, 'POST', '/api/time/break-end')['entry'];
        $this->assertSame(30, $out['minutes']['unpaid_break']);

        $types = array_map(fn($e) => $e->event_type, $this->events($this->propertyId));
        $this->assertSame(
            ['clocked_in', 'break_started', 'break_ended', 'break_started', 'break_ended'],
            $types,
        );
        $this->assertArrayHasKey('break_id', $this->events($this->propertyId, 'break_started')[0]->changes);
    }

    public function testAShiftPastMidnightBelongsToTheDayItStarted(): void
    {
        $id = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $yesterday = BusinessTime::today()->subDays(1)->format('Y-m-d');
        $this->getTableLocator()->get('TimeEntries')->updateAll(
            ['business_date' => $yesterday, 'clocked_in_at' => DateTime::now()->subHours(6)->format('Y-m-d H:i:s')],
            ['id' => $id],
        );
        $this->call($this->deskToken, 'POST', '/api/time/clock-out');
        $entry = $this->call($this->deskToken, 'GET', "/api/time-entries/$id")['time_entry'];
        $this->assertSame($yesterday, $entry['business_date']);
        $this->assertSame('closed', $entry['status']);
    }

    public function testAPersonSeesOnlyTheirOwnEntriesAndAManagerSeesEveryone(): void
    {
        $mine = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $theirs = $this->call($this->desk2Token, 'POST', '/api/time/clock-in')['entry']['id'];

        $list = $this->call($this->deskToken, 'GET', '/api/time-entries');
        $this->assertSame([$mine], array_column($list['time_entries'], 'id'));
        $this->call($this->deskToken, 'GET', '/api/time-entries?user_id=' . $this->desk2Id);
        $this->assertResponseCode(403);
        $this->call($this->deskToken, 'GET', "/api/time-entries/$theirs");
        $this->assertResponseCode(403);
        $this->call($this->deskToken, 'GET', "/api/time-entries/$theirs/history");
        $this->assertResponseCode(403);

        $all = $this->call($this->adminToken, 'GET', '/api/time-entries');
        $this->assertEqualsCanonicalizing([$mine, $theirs], array_column($all['time_entries'], 'id'));
        $this->assertSame(2, $all['total']);
        $one = $this->call($this->adminToken, 'GET', '/api/time-entries?user_id=' . $this->desk2Id);
        $this->assertSame([$theirs], array_column($one['time_entries'], 'id'));
        $open = $this->call($this->adminToken, 'GET', '/api/time-entries?status=open');
        $this->assertCount(2, $open['time_entries']);
        $this->call($this->adminToken, 'GET', '/api/time-entries?status=nonsense');
        $this->assertResponseCode(400);
        $this->call($this->adminToken, 'GET', '/api/time-entries?from=2026-02-30');
        $this->assertResponseCode(400);

        $history = $this->call($this->deskToken, 'GET', "/api/time-entries/$mine/history")['history'];
        $this->assertSame('clocked_in', $history[0]['event']);
        $this->assertSame($this->deskId, $history[0]['actor_id']);
    }

    public function testAnotherPropertysPeopleAndEntriesAreNotFound(): void
    {
        $id = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $otherAdminId = $this->userIdFor($this->otherToken);

        $this->callAs($this->otherToken, 'GET', "/api/time-entries/$id");
        $this->assertResponseCode(404);
        $this->callAs($this->otherToken, 'GET', "/api/time-entries/$id/history");
        $this->assertResponseCode(404);
        $this->callAs($this->otherToken, 'GET', '/api/time-entries?user_id=' . $this->deskId);
        $this->assertResponseCode(404);
        $this->callAs($this->adminToken, 'GET', '/api/time-entries?user_id=' . $otherAdminId);
        $this->assertResponseCode(404);
        $this->assertSame([], $this->call($this->otherToken, 'GET', '/api/time-entries')['time_entries']);
        // A property id in the request places or reads nothing of another property's.
        $this->assertSame([], $this->call($this->otherToken, 'GET', '/api/time-entries?property_id=' . $this->propertyId)['time_entries']);
        $this->callAs($this->otherToken, 'POST', '/api/time/clock-in', ['property_id' => $this->propertyId]);
        $this->assertResponseCode(201);
        $this->assertSame(0, $this->getTableLocator()->get('TimeEntries')->find()
            ->where(['property_id' => $this->propertyId, 'user_id' => $otherAdminId])->count());
    }

    public function testALapsedSubscriptionRefusesClockInAndBreakStartButNotClockOutOrBreakEnd(): void
    {
        $this->breaksOn();
        $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $this->call($this->desk2Token, 'POST', '/api/time/clock-in');
        $this->call($this->desk2Token, 'POST', '/api/time/break-start');
        $this->call($this->deskToken, 'POST', '/api/time/break-start');
        $this->call($this->deskToken, 'POST', '/api/time/break-end');
        $this->lapse();

        $before = $this->written();
        $this->callAs($this->deskToken, 'POST', '/api/time/break-start');
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', '/api/time/clock-in');
        $this->assertResponseCode(403);
        $this->assertStringContainsString('read-only', $this->body());
        $this->assertSame($before, $this->written());

        $this->callAs($this->deskToken, 'POST', '/api/time/clock-out');
        $this->assertResponseOk();
        // A person left on a break clocks out: the break ends with the same moment.
        $out = $this->call($this->desk2Token, 'POST', '/api/time/clock-out')['entry'];
        $this->assertResponseOk();
        $this->assertNotNull($out['breaks'][0]['ended_at']);
        $this->assertSame($out['clocked_out_at'], $out['breaks'][0]['ended_at']);
        $ended = $this->events($this->propertyId, 'break_ended');
        $this->assertTrue((bool)$ended[count($ended) - 1]->changes['closed_by_clock_out']);
        // Reading still works.
        $this->callAs($this->deskToken, 'GET', '/api/time/status');
        $this->assertResponseOk();
    }

    public function testBreakEndSurvivesALapsedSubscription(): void
    {
        $this->breaksOn();
        $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $this->call($this->deskToken, 'POST', '/api/time/break-start');
        $this->lapse();

        $this->callAs($this->deskToken, 'POST', '/api/time/break-end');
        $this->assertResponseOk();
    }

    public function testASupportSessionReadsButCannotClock(): void
    {
        $this->call($this->deskToken, 'POST', '/api/time/clock-in');
        $ownerToken = $this->makeUser(null, 'owner', 'clock-owner-' . uniqid() . '@example.test');
        $this->callAs($ownerToken, 'POST', '/api/platform/support-sessions', [
            'property_id' => $this->propertyId, 'reason' => 'Checking the time entries',
        ]);
        $this->assertResponseCode(201);

        $this->assertCount(1, $this->call($ownerToken, 'GET', '/api/time-entries')['time_entries']);
        $before = $this->written();
        $this->callAs($ownerToken, 'POST', '/api/time/clock-in');
        $this->assertResponseCode(403);
        $this->callAs($ownerToken, 'POST', '/api/time/clock-out');
        $this->assertResponseCode(403);
        $this->assertSame($before, $this->written());
    }

    public function testOperationsShowsWhoIsOnShiftAndOpenPastClockoutsToManagersOnly(): void
    {
        $this->breaksOn();
        $stale = $this->call($this->deskToken, 'POST', '/api/time/clock-in')['entry']['id'];
        $this->call($this->desk2Token, 'POST', '/api/time/clock-in');
        $this->call($this->desk2Token, 'POST', '/api/time/break-start');
        $this->openFor($stale, 17);

        $ops = $this->call($this->adminToken, 'GET', '/api/operations/today')['operations'];
        $this->assertSame(2, $ops['on_shift']['count']);
        $byId = array_column($ops['on_shift']['people'], null, 'user_id');
        $this->assertFalse($byId[$this->deskId]['on_break']);
        $this->assertTrue($byId[$this->desk2Id]['on_break']);
        $this->assertSame(1, $ops['attention']['open_past_clockouts']);

        $desk = $this->call($this->deskToken, 'GET', '/api/operations/today')['operations'];
        $this->assertNull($desk['on_shift']);
        $this->assertNull($desk['attention']['open_past_clockouts']);
    }
}
