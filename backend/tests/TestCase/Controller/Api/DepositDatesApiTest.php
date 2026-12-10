<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use App\Model\Finance\Collections;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Reservation Types phase 3, received dates (G1-G10): entering a deposit for
 * an earlier day, voiding a wrong entry, the property's two limits, and what
 * a changed day says about itself.
 *
 * "Yesterday" is always open under the default limits (on the 1st it is the
 * previous month, still open until the 3rd); eight days back never is.
 */
class DepositDatesApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private string $adminToken;
    private string $deskToken;
    private int $reservationId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Late Deposit Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "ld-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "ld-desk-$tag@example.test");
        $roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'LD-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => null, 'base_rate' => 1000]);
        $guestId = $this->insertRow('Guests', [
            'property_id' => $this->propertyId, 'full_name' => 'Lara Diaz', 'guest_type' => 'local',
        ]);
        foreach (['invoice', 'official_receipt'] as $type) {
            $this->insertRow('ReceiptSeries', [
                'property_id' => $this->propertyId, 'type' => $type, 'prefix' => 'L-',
                'start_number' => 1, 'end_number' => 100, 'next_number' => 1, 'pad_length' => 4, 'is_active' => true,
            ]);
        }
        $this->callAs($this->deskToken, 'POST', '/api/reservations', [
            'room_id' => $roomId, 'guest_id' => $guestId, 'source' => 'direct',
            'check_in' => $this->day(0), 'check_out' => $this->day(2), 'total_guests' => 1,
        ]);
        $this->reservationId = (int)$this->responseJson()['reservation']['id'];
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function day(int $offset): string
    {
        return BusinessTime::today()->addDays($offset)->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function take(string $token, array $extra = []): void
    {
        $this->callAs($token, 'POST', "/api/reservations/{$this->reservationId}/deposits", $extra + [
            'amount' => 500, 'method' => 'cash', 'deposit_key' => uniqid('k', true),
        ]);
    }

    private function lastDepositId(): int
    {
        return (int)$this->getTableLocator()->get('Deposits')->find()
            ->where(['property_id' => $this->propertyId])->orderBy(['id' => 'DESC'])->firstOrFail()->id;
    }

    private function rows(string $table): int
    {
        return $this->getTableLocator()->get($table)->find()->where(['property_id' => $this->propertyId])->count();
    }

    private function collected(int $offset): float
    {
        return (float)(new Collections($this->propertyId))->figuresOn($this->day($offset))['collected']['total'];
    }

    /**
     * @return array<string, mixed>
     */
    private function collection(int $offset): array
    {
        $this->callAs($this->adminToken, 'GET', '/api/finance/collections?date=' . $this->day($offset));

        return $this->responseJson()['collection'];
    }

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    public function testOnlyAManagerWithAReasonWithinTheLimitsEntersAnEarlierDay(): void
    {
        $yesterday = ['received_date' => $this->day(-1), 'received_reason' => 'Paid last night'];
        $this->take($this->deskToken, $yesterday);
        $this->assertResponseCode(403, $this->body());
        $this->take($this->adminToken, ['received_date' => $this->day(-1)]);
        $this->assertResponseCode(400, 'no reason');
        $this->take($this->adminToken, ['received_date' => $this->day(-8)] + $yesterday);
        $this->assertResponseCode(400, 'too far back');
        $this->take($this->adminToken, ['received_date' => $this->day(1)] + $yesterday);
        $this->assertResponseCode(400, 'the future');
        $this->take($this->adminToken, ['received_date' => 'yesterday'] + $yesterday);
        $this->assertResponseCode(400);
        $this->assertSame(0, $this->rows('Deposits'));
        $this->assertSame(0, $this->rows('DepositEvents'));

        // Today needs neither the permission nor a reason.
        $this->take($this->deskToken, ['received_date' => $this->day(0), 'amount' => 100]);
        $this->assertResponseCode(201, $this->body());

        $request = $yesterday + ['deposit_key' => 'late-1'];
        $this->take($this->adminToken, $request);
        $this->assertResponseCode(201, $this->body());
        $deposit = $this->responseJson()['reservation']['deposits'][1];
        $this->assertSame($this->day(-1), $deposit['received_on']);
        $this->assertTrue($deposit['backdated']);
        $this->assertTrue($deposit['voidable']);
        $this->assertSame('Paid last night', $deposit['received_reason']);
        $this->take($this->adminToken, $request);
        $this->assertResponseCode(409, 'the same request again');
        $this->assertSame(2, $this->rows('Deposits'));

        $event = $this->getTableLocator()->get('DepositEvents')->find()
            ->where(['deposit_id' => $this->lastDepositId()])->firstOrFail();
        $this->assertSame('Paid last night', $event->reason);
        $this->assertSame($this->day(-1), $event->changes['received_on']);
        $this->assertSame(
            $this->day(0),
            $event->occurred_at->setTimezone(BusinessTime::timezone())->format('Y-m-d'),
            'when it was recorded is kept',
        );

        // Only the received day changes, and it says why.
        $this->assertSame(500.0, $this->collected(-1));
        $this->assertSame(100.0, $this->collected(0));
        $past = $this->collection(-1);
        $this->assertSame(1, $past['recorded_later']['count']);
        $this->assertEquals(500, $past['recorded_later']['total']);
        $this->assertSame('Paid last night', $past['recorded_later']['deposits'][0]['reason']);
        $this->assertSame('Lara Diaz', $past['recorded_later']['deposits'][0]['guest']);
        $this->assertNotEmpty($past['recorded_later']['deposits'][0]['actor']);
        $this->assertSame(0, $this->collection(0)['recorded_later']['count']);
    }

    public function testABookingCanCarryAnEarlierDeposit(): void
    {
        $roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'LD-2', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $booking = [
            'room_id' => $roomId, 'source' => 'direct', 'check_in' => $this->day(3), 'check_out' => $this->day(4),
            'total_guests' => 1,
            'guest_id' => (int)$this->getTableLocator()->get('Guests')->find()
                ->where(['property_id' => $this->propertyId])->firstOrFail()->id,
            'deposit' => [
                'amount' => 300, 'method' => 'cash', 'deposit_key' => 'with-booking',
                'received_date' => $this->day(-1), 'received_reason' => 'Paid before booking was typed in',
            ],
        ];
        $this->callAs($this->deskToken, 'POST', '/api/reservations', $booking);
        $this->assertResponseCode(403);
        $this->assertSame(1, $this->rows('Reservations'), 'nothing booked');
        $this->callAs($this->adminToken, 'POST', '/api/reservations', $booking);
        $this->assertResponseCode(201, $this->body());
        $this->assertSame(300.0, $this->collected(-1));
    }

    public function testAnEarlierDayAlreadyExportedIsPointedOut(): void
    {
        $url = '/api/deposit-date-check?date=' . $this->day(-1);
        $this->callAs($this->adminToken, 'GET', $url);
        $this->assertResponseOk();
        $this->assertTrue($this->responseJson()['deposit_date']['allowed']);
        $this->assertSame([], $this->responseJson()['deposit_date']['exports']);

        // A file made today covering yesterday.
        $this->callAs($this->adminToken, 'GET', sprintf(
            '/api/finance/collections/export?from=%s&to=%s',
            $this->day(-1),
            $this->day(0),
        ));
        $this->assertResponseOk();
        $this->callAs($this->adminToken, 'GET', $url);
        $exports = $this->responseJson()['deposit_date']['exports'];
        $this->assertCount(1, $exports);
        $this->assertSame($this->day(-1), $exports[0]['from']);

        $this->callAs($this->deskToken, 'GET', $url);
        $check = $this->responseJson()['deposit_date'];
        $this->assertFalse($check['allowed']);
        $this->assertSame([], $check['exports']);

        $this->take($this->adminToken, ['received_date' => $this->day(-1), 'received_reason' => 'Late']);
        $this->callAs($this->adminToken, 'GET', sprintf(
            '/api/finance/collections/export?from=%s&to=%s',
            $this->day(-1),
            $this->day(-1),
        ));
        $lines = explode("\n", trim($this->body()));
        $this->assertStringContainsString('Deposits recorded later', $lines[0]);
        $this->assertSame($this->day(-1) . ',0,0,500,500,0,500,500,0,0,0', trim($lines[1]));
    }

    public function testTheEventNotesAnExportThatHadAlreadyCoveredTheDay(): void
    {
        $this->take($this->adminToken, ['received_date' => $this->day(-1), 'received_reason' => 'Late']);
        $first = $this->lastDepositId();
        $this->assertArrayNotHasKey('exported_before', $this->changesOf($first, 'received'));

        $this->callAs($this->adminToken, 'GET', sprintf(
            '/api/finance/collections/export?from=%s&to=%s',
            $this->day(-1),
            $this->day(0),
        ));
        $this->assertResponseOk();

        $this->take($this->adminToken, ['received_date' => $this->day(-1), 'received_reason' => 'Later still']);
        $noted = $this->changesOf($this->lastDepositId(), 'received')['exported_before'];
        $this->assertCount(1, $noted);
        $this->assertSame($this->day(-1), $noted[0]['from']);
        $this->assertSame($this->day(0), $noted[0]['to']);
        $this->assertNotEmpty($noted[0]['exported_by']);

        $this->callAs($this->adminToken, 'POST', "/api/deposits/$first/void", ['reason' => 'Wrong']);
        $this->assertResponseOk($this->body());
        $this->assertCount(1, $this->changesOf($first, 'voided')['exported_before']);

        // A file covering today is pointed out too, asked either way.
        $this->callAs($this->adminToken, 'GET', '/api/deposit-date-check?date=' . $this->day(0));
        $this->assertCount(1, $this->responseJson()['deposit_date']['exports']);
        $url = '/api/deposit-date-check?date=' . $this->day(0) . '&for=void';
        $this->callAs($this->adminToken, 'GET', $url);
        $this->assertResponseOk($this->body());
        $this->assertCount(1, $this->responseJson()['deposit_date']['exports']);
        $this->callAs($this->deskToken, 'GET', $url);
        $this->assertResponseCode(403);
    }

    /**
     * @return array<string, mixed>
     */
    private function changesOf(int $depositId, string $type): array
    {
        return (array)$this->getTableLocator()->get('DepositEvents')->find()
            ->where(['deposit_id' => $depositId, 'event_type' => $type])->firstOrFail()->get('changes');
    }

    public function testAManagerVoidsAWrongEntryOnceAndItCountsNowhere(): void
    {
        $this->take($this->adminToken, ['received_date' => $this->day(-1), 'received_reason' => 'Late']);
        $id = $this->lastDepositId();

        $this->callAs($this->deskToken, 'POST', "/api/deposits/$id/void", ['reason' => 'Wrong amount']);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', "/api/deposits/$id/void");
        $this->assertResponseCode(400, 'no reason');
        $this->assertSame(500.0, $this->collected(-1));

        $this->callAs($this->adminToken, 'POST', "/api/deposits/$id/void", ['reason' => 'Wrong amount']);
        $this->assertResponseOk($this->body());
        $this->assertSame('voided', $this->responseJson()['deposit']['state']);
        $this->assertEquals(0, $this->responseJson()['deposit']['refundable']);
        $this->assertSame(0.0, $this->collected(-1));
        $this->assertSame(0.0, $this->collected(0), 'no money went back');
        $past = $this->collection(-1);
        $this->assertSame(0, $past['recorded_later']['count']);
        $this->assertSame(1, $past['voided_later']['count']);
        $this->assertSame('Wrong amount', $past['voided_later']['deposits'][0]['reason']);

        $events = $this->rows('DepositEvents');
        $this->callAs($this->adminToken, 'POST', "/api/deposits/$id/void", ['reason' => 'Again']);
        $this->assertResponseCode(409);
        $this->callAs($this->adminToken, 'POST', "/api/deposits/$id/refund", [
            'amount' => 500, 'method' => 'cash', 'reason' => 'No', 'refund_key' => 'r-1',
        ]);
        $this->assertResponseCode(400);
        $this->assertSame($events, $this->rows('DepositEvents'));

        // The whole total is free again, and a same-day void leaves no note.
        $this->take($this->deskToken, ['amount' => 2000]);
        $this->assertResponseCode(201, $this->body());
        $again = $this->lastDepositId();
        $this->callAs($this->adminToken, 'POST', "/api/deposits/$again/void", ['reason' => 'Typed twice']);
        $this->assertResponseOk();
        $this->assertSame(0, $this->collection(0)['voided_later']['count']);
    }

    public function testNoVoidOnceAppliedOrOutsideTheLimits(): void
    {
        $this->take($this->adminToken, ['received_date' => $this->day(-1), 'received_reason' => 'Late']);
        $late = $this->lastDepositId();
        $this->callAs($this->adminToken, 'PATCH', '/api/deposit-date-rules', [
            'max_days_back' => 0, 'previous_month_until_day' => 0, 'reason' => 'Close past days',
        ]);
        $this->assertResponseOk($this->body());
        $this->callAs($this->adminToken, 'POST', "/api/deposits/$late/void", ['reason' => 'Wrong']);
        $this->assertResponseCode(400);
        $this->take($this->adminToken, ['received_date' => $this->day(-1), 'received_reason' => 'Late']);
        $this->assertResponseCode(400, 'the property closed past days');

        $this->take($this->deskToken);
        $today = $this->lastDepositId();
        $this->callAs($this->deskToken, 'POST', "/api/reservations/{$this->reservationId}/post-room-charge");
        $this->assertResponseOk($this->body());
        $this->callAs($this->adminToken, 'POST', "/api/deposits/$today/void", ['reason' => 'Wrong']);
        $this->assertResponseCode(400, 'applied to the invoice');
        $this->assertSame(500.0, $this->collected(-1));
        $this->assertSame(500.0, $this->collected(0));
    }

    public function testTheLimitsAreThePropertysOwnAndEveryChangeIsRecorded(): void
    {
        $this->callAs($this->deskToken, 'GET', '/api/deposit-date-rules');
        $rules = $this->responseJson()['deposit_date_rules'];
        $this->assertSame(7, $rules['max_days_back']);
        $this->assertSame(3, $rules['previous_month_until_day']);
        $this->assertSame($this->day(0), $rules['today']);

        $change = ['max_days_back' => 14, 'previous_month_until_day' => 5, 'reason' => 'Month-end habit'];
        $this->callAs($this->deskToken, 'PATCH', '/api/deposit-date-rules', $change);
        $this->assertResponseCode(403);
        foreach (
            [
                ['reason' => ''],
                ['max_days_back' => 32],
                ['previous_month_until_day' => 29],
                ['max_days_back' => -1],
                ['max_days_back' => 'ten'],
                ['max_days_back' => 7, 'previous_month_until_day' => 3],
            ] as $bad
        ) {
            $this->callAs($this->adminToken, 'PATCH', '/api/deposit-date-rules', $bad + $change);
            $this->assertResponseCode(400, json_encode($bad) ?: '');
        }
        $this->assertSame(0, $this->rows('DepositDateRules'));

        $this->callAs($this->adminToken, 'PATCH', '/api/deposit-date-rules', $change);
        $this->assertResponseOk($this->body());
        $this->assertSame(14, $this->responseJson()['deposit_date_rules']['max_days_back']);
        $this->callAs($this->adminToken, 'PATCH', '/api/deposit-date-rules', $change);
        $this->assertResponseCode(400, 'unchanged');
        $this->callAs($this->adminToken, 'GET', '/api/config-changes?entity_type=deposit_date_rule');
        $changes = $this->responseJson()['changes'];
        $this->assertCount(1, $changes);
        $this->assertSame('Month-end habit', $changes[0]['reason']);

        // Another property keeps the defaults and can't touch this one's deposit.
        $other = $this->createProperty('Next Door Inn');
        $otherToken = $this->makeUser($other, 'admin', 'ld-other-' . uniqid() . '@example.test');
        $this->callAs($otherToken, 'GET', '/api/deposit-date-rules');
        $this->assertSame(7, $this->responseJson()['deposit_date_rules']['max_days_back']);
        $this->take($this->deskToken);
        $this->callAs($otherToken, 'POST', '/api/deposits/' . $this->lastDepositId() . '/void', ['reason' => 'Not mine']);
        $this->assertResponseCode(404);
        $this->take($otherToken);
        $this->assertResponseCode(404);
    }
}
