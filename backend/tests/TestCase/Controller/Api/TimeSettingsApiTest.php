<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Subscription;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use LogicException;

/**
 * Time keeping T1, slice 1: a property's break settings and pay-period
 * schedule (contract: specs/timekeeping-t1-contract.md). A Manager changes
 * them with a reason, every change is a config_changes row, a schedule change
 * starts with the next period, and nobody else sees or sets another property's.
 */
class TimeSettingsApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private const SEMI = ['type' => 'semi_monthly', 'cutoff_1' => 15, 'cutoff_2' => 30];

    private int $propertyId;
    private int $otherPropertyId;
    private string $adminToken;
    private string $deskToken;
    private string $otherToken;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Time Inn');
        $this->otherPropertyId = $this->createProperty('Other Time Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "time-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "time-desk-$tag@example.test");
        $this->otherToken = $this->makeUser($this->otherPropertyId, 'admin', "time-other-$tag@example.test");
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

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function save(string $token, array $body): array
    {
        $this->callAs($token, 'PUT', '/api/time-settings', $body);

        return json_decode($this->body(), true) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(?string $token = null): array
    {
        $this->callAs($token ?? $this->adminToken, 'GET', '/api/time-settings');
        $this->assertResponseOk($this->body());

        return $this->responseJson()['time_settings'];
    }

    /**
     * @return list<object>
     */
    private function changes(int $propertyId, string $entity): array
    {
        return $this->getTableLocator()->get('ConfigChanges')->find()
            ->where(['property_id' => $propertyId, 'entity_type' => $entity])->orderBy(['id' => 'ASC'])->all()->toList();
    }

    public function testNothingIsSetUntilAManagerSetsIt(): void
    {
        $settings = $this->settings();
        $this->assertFalse($settings['breaks_enabled']);
        $this->assertFalse($settings['breaks_paid']);
        $this->assertNull($settings['version']);
        $this->assertNull($settings['pay_period'], 'no default schedule');
        $this->assertNull($settings['pending_pay_period']);
        $this->assertSame(BusinessTime::timezone(), $settings['timezone']);

        $this->callAs($this->deskToken, 'GET', '/api/pay-periods');
        $this->assertResponseOk();
        $this->assertFalse($this->responseJson()['configured']);
        $this->assertSame([], $this->responseJson()['periods']);
    }

    public function testFrontDeskStaffCannotSeeOrChangeThem(): void
    {
        $this->callAs($this->deskToken, 'GET', '/api/time-settings');
        $this->assertResponseCode(403);
        $this->save($this->deskToken, ['breaks_enabled' => true, 'reason' => 'Nope']);
        $this->assertResponseCode(403);
        $this->assertSame([], $this->changes($this->propertyId, 'time_settings'));
    }

    public function testBreakSettingsChangeAtOnceWithAReasonAndAVersion(): void
    {
        $this->save($this->adminToken, ['breaks_enabled' => true]);
        $this->assertResponseCode(400, 'a reason is required');

        $first = $this->save($this->adminToken, ['breaks_enabled' => true, 'breaks_paid' => false, 'reason' => 'Lunch hour']);
        $this->assertResponseOk($this->body());
        $this->assertTrue($first['time_settings']['breaks_enabled']);
        $this->assertSame(1, $first['time_settings']['version']);

        $this->save($this->adminToken, ['breaks_paid' => true, 'reason' => 'Without a version']);
        $this->assertResponseCode(409);
        $second = $this->save($this->adminToken, ['breaks_paid' => true, 'version' => 1, 'reason' => 'Paid breaks']);
        $this->assertResponseOk($this->body());
        $this->assertSame([true, true, 2], [
            $second['time_settings']['breaks_enabled'], $second['time_settings']['breaks_paid'],
            $second['time_settings']['version'],
        ]);
        $this->save($this->adminToken, ['breaks_paid' => true, 'version' => 1, 'reason' => 'Stale']);
        $this->assertResponseCode(409);
        $this->save($this->adminToken, ['breaks_paid' => true, 'version' => 2, 'reason' => 'Same again']);
        $this->assertResponseCode(400, 'unchanged');

        $rows = $this->changes($this->propertyId, 'time_settings');
        $this->assertCount(2, $rows);
        $this->assertSame(['Lunch hour', 'Paid breaks'], array_map(fn($r) => $r->reason, $rows));
    }

    public function testTheFirstSaveTakesNoVersion(): void
    {
        $this->save($this->adminToken, ['breaks_enabled' => true, 'version' => 1, 'reason' => 'Guessing']);
        $this->assertResponseCode(409);
        $this->assertSame([], $this->changes($this->propertyId, 'time_settings'));
        $this->assertSame(0, $this->getTableLocator()->get('TimeSettings')->find()
            ->where(['property_id' => $this->propertyId])->count());
    }

    public function testNothingToSendIsRefused(): void
    {
        $this->save($this->adminToken, ['reason' => 'Nothing']);
        $this->assertResponseCode(400);
        $this->save($this->adminToken, ['breaks_enabled' => false, 'reason' => 'Already off']);
        $this->assertResponseCode(400, 'off is how it already reads');
        $this->save($this->adminToken, ['breaks_enabled' => 'maybe', 'reason' => 'Bad value']);
        $this->assertResponseCode(422);
    }

    public function testTheFirstScheduleAppliesFromTheBeginning(): void
    {
        $result = $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'Cut-offs on the 15th and 30th']);
        $this->assertResponseOk($this->body());
        $period = $result['time_settings']['pay_period'];
        $this->assertSame(['semi_monthly', 15, 30, null], [
            $period['type'], $period['cutoff_1'], $period['cutoff_2'], $period['effective_from'],
        ]);
        $this->assertNull($result['time_settings']['pending_pay_period']);
        $this->assertNull($result['time_settings']['version'], 'no settings row was needed');

        $rows = $this->changes($this->propertyId, 'pay_period');
        $this->assertCount(1, $rows);
        $this->assertSame('Cut-offs on the 15th and 30th', $rows[0]->reason);

        $today = BusinessTime::todayString();
        $this->callAs($this->deskToken, 'GET', "/api/pay-periods?from=$today&to=$today");
        $this->assertResponseOk($this->body());
        $json = $this->responseJson();
        $this->assertTrue($json['configured']);
        $this->assertCount(1, $json['periods']);
        $this->assertLessThanOrEqual($today, $json['periods'][0]['start']);
        $this->assertGreaterThanOrEqual($today, $json['periods'][0]['end']);

        $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'The same']);
        $this->assertResponseCode(400, 'the same schedule is refused');
        $this->assertCount(1, $this->changes($this->propertyId, 'pay_period'));
    }

    public function testAChangeStartsWithTheNextPeriodAndAnotherReplacesIt(): void
    {
        $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'First']);
        $this->save($this->adminToken, [
            'pay_period' => ['type' => 'monthly', 'cutoff_1' => 31], 'reason' => 'Monthly instead',
        ]);
        $this->assertResponseOk($this->body());
        $settings = $this->responseJson()['time_settings'];
        $this->assertSame('semi_monthly', $settings['pay_period']['type'], 'today is still cut the old way');
        $pending = $settings['pending_pay_period'];
        $this->assertSame('monthly', $pending['type']);
        $today = BusinessTime::todayString();
        $this->assertGreaterThan($today, $pending['effective_from']);

        $this->callAs($this->adminToken, 'GET', "/api/pay-periods?from=$today&to=" . $pending['effective_from']);
        $periods = $this->responseJson()['periods'];
        $this->assertSame($pending['effective_from'], end($periods)['start'], 'the new schedule starts a period');

        $this->save($this->adminToken, [
            'pay_period' => ['type' => 'monthly', 'cutoff_1' => 31], 'reason' => 'Same as pending',
        ]);
        $this->assertResponseCode(400, 'compared with the schedule that will apply');

        $this->save($this->adminToken, [
            'pay_period' => ['type' => 'weekly', 'week_start' => 1], 'reason' => 'Weekly after all',
        ]);
        $this->assertResponseOk($this->body());
        $after = $this->responseJson()['time_settings'];
        $this->assertSame('weekly', $after['pending_pay_period']['type'], 'the later change replaces the pending one');
        $this->assertSame($pending['effective_from'], $after['pending_pay_period']['effective_from']);
        $this->assertCount(3, $this->changes($this->propertyId, 'pay_period'), 'the replaced row stays in the history');
    }

    public function testASchedulesFieldsAreChecked(): void
    {
        $bad = [
            'not an object' => 'weekly',
            'unknown type' => ['type' => 'custom'],
            'cut-offs out of order' => ['type' => 'semi_monthly', 'cutoff_1' => 30, 'cutoff_2' => 15],
            'cut-off out of range' => ['type' => 'monthly', 'cutoff_1' => 32],
            'no week start' => ['type' => 'weekly'],
            'week start out of range' => ['type' => 'weekly', 'week_start' => 7],
            'anchor not a date' => ['type' => 'biweekly', 'anchor_date' => '2027-2-30'],
        ];
        foreach ($bad as $label => $schedule) {
            $this->save($this->adminToken, ['pay_period' => $schedule, 'reason' => 'Checking']);
            $this->assertResponseCode(422, $label);
        }
        $this->assertSame([], $this->changes($this->propertyId, 'pay_period'));
    }

    public function testPayPeriodListsAreBounded(): void
    {
        $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'First']);
        $this->callAs($this->deskToken, 'GET', '/api/pay-periods?from=2027-01-01&to=2029-01-01');
        $this->assertResponseCode(400);
        $this->callAs($this->deskToken, 'GET', '/api/pay-periods?from=2027-1-1');
        $this->assertResponseCode(400);
        $this->callAs($this->deskToken, 'GET', '/api/pay-periods?from=2027-02-01&to=2027-01-01');
        $this->assertResponseCode(400);
    }

    public function testAnotherPropertyNeverSeesOrChangesOurs(): void
    {
        $this->save($this->adminToken, [
            'breaks_enabled' => true, 'pay_period' => self::SEMI, 'reason' => 'Ours',
        ]);
        $this->assertResponseOk($this->body());

        $theirs = $this->settings($this->otherToken);
        $this->assertFalse($theirs['breaks_enabled']);
        $this->assertNull($theirs['pay_period']);
        $this->callAs($this->otherToken, 'GET', '/api/time-settings?property_id=' . $this->propertyId);
        $this->assertFalse($this->responseJson()['time_settings']['breaks_enabled'], 'a property_id parameter widens nothing');
        $this->save($this->otherToken, [
            'property_id' => $this->propertyId, 'breaks_paid' => true, 'reason' => 'Reaching over',
        ]);
        $this->assertResponseOk($this->body());
        $this->assertFalse($this->settings()['breaks_paid'], 'ours is untouched');
        $this->assertSame([], $this->changes($this->otherPropertyId, 'pay_period'));
    }

    public function testAReadOnlyHotelKeepsViewingButCannotChange(): void
    {
        $this->save($this->adminToken, ['breaks_enabled' => true, 'reason' => 'Before the lapse']);
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );

        $this->assertTrue($this->settings()['breaks_enabled']);
        $this->callAs($this->adminToken, 'GET', '/api/pay-periods');
        $this->assertResponseOk();
        $this->save($this->adminToken, ['breaks_paid' => true, 'version' => 1, 'reason' => 'Too late']);
        $this->assertResponseCode(403);
        $this->assertCount(1, $this->changes($this->propertyId, 'time_settings'));
    }

    public function testASupportSessionReadsButCannotChange(): void
    {
        $this->save($this->adminToken, ['breaks_enabled' => true, 'reason' => 'Ours']);
        $ownerToken = $this->makeUser(null, 'owner', 'time-owner-' . uniqid() . '@example.test');
        $this->callAs($ownerToken, 'POST', '/api/platform/support-sessions', [
            'property_id' => $this->propertyId, 'reason' => 'Checking the time settings',
        ]);
        $this->assertResponseCode(201);

        $this->assertTrue($this->settings($ownerToken)['breaks_enabled']);
        $this->callAs($ownerToken, 'GET', '/api/pay-periods');
        $this->assertResponseOk();
        $this->save($ownerToken, ['breaks_paid' => true, 'version' => 1, 'reason' => 'Support must not']);
        $this->assertResponseCode(403);
        $this->assertCount(1, $this->changes($this->propertyId, 'time_settings'));
    }

    public function testAChangeBackToTheScheduleInForceShowsNoPendingChange(): void
    {
        $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'First schedule']);
        $this->save($this->adminToken, ['pay_period' => ['type' => 'monthly', 'cutoff_1' => 31], 'reason' => 'Monthly instead']);
        $this->assertSame('monthly', $this->settings()['pending_pay_period']['type']);

        $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'Changed our mind']);
        $this->assertResponseOk();
        $settings = $this->settings();
        $this->assertSame('semi_monthly', $settings['pay_period']['type']);
        $this->assertNull($settings['pending_pay_period'], 'a pending schedule equal to the one in force is not shown');

        // It still reads as no change to save it again.
        $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'Again']);
        $this->assertResponseCode(400);
    }

    public function testAScheduleRowIsNeverUpdatedOrDeleted(): void
    {
        $this->save($this->adminToken, ['pay_period' => self::SEMI, 'reason' => 'First schedule']);
        $schedules = $this->getTableLocator()->get('PayPeriodSchedules');
        $row = $schedules->find()->where(['property_id' => $this->propertyId])->firstOrFail();

        $row->set('period_type', 'monthly');
        try {
            $schedules->save($row, ['eventContext' => EventContext::system($this->propertyId, 'test')]);
            $this->fail('an existing schedule row was updated');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        try {
            $schedules->delete($row, ['eventContext' => EventContext::system($this->propertyId, 'test')]);
            $this->fail('a schedule row was deleted');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        $this->assertSame('semi_monthly', $schedules->get($row->id)->period_type);
    }
}
