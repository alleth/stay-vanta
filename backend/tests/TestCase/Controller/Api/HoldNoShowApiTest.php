<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use App\Model\Finance\Collections;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Reservation Types phase 4: hold-until (a flag once passed, nothing
 * released) and No-show (from the check-in date, deposit kept in full).
 *
 * A two-night stay at 1000 a night: quoted 2000.
 */
class HoldNoShowApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private string $adminToken;
    private string $deskToken;
    private string $otherToken;
    private int $roomId;
    private int $guestId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Hold Inn');
        $other = $this->createProperty('Other Hold Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "hold-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "hold-desk-$tag@example.test");
        $this->otherToken = $this->makeUser($other, 'admin', "hold-other-$tag@example.test");
        $this->roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'H-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => null, 'base_rate' => 1000]);
        $this->guestId = $this->insertRow('Guests', [
            'property_id' => $this->propertyId, 'full_name' => 'Hana Reyes', 'guest_type' => 'local',
        ]);
        foreach (['invoice', 'official_receipt'] as $type) {
            $this->insertRow('ReceiptSeries', [
                'property_id' => $this->propertyId, 'type' => $type, 'prefix' => 'H-',
                'start_number' => 1, 'end_number' => 100, 'next_number' => 1, 'pad_length' => 4, 'is_active' => true,
            ]);
        }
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

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function booking(int $from, array $extra = []): array
    {
        return $extra + [
            'room_id' => $this->roomId, 'guest_id' => $this->guestId, 'source' => 'direct',
            'check_in' => $this->day($from), 'check_out' => $this->day($from + 2), 'total_guests' => 1,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function book(int $from, array $extra = []): int
    {
        $this->callAs($this->deskToken, 'POST', '/api/reservations', $this->booking($from, $extra));
        $this->assertResponseCode(201, $this->body());

        return (int)$this->responseJson()['reservation']['id'];
    }

    /**
     * A reservation as it would stand after days have passed.
     *
     * @param array<string, mixed> $extra
     */
    private function standing(int $from, array $extra = []): int
    {
        return $this->insertRow('Reservations', $extra + [
            'property_id' => $this->propertyId, 'room_id' => $this->roomId, 'guest_id' => $this->guestId,
            'status' => 'booked', 'source' => 'direct', 'payment_status' => 'unpaid', 'total_guests' => 1,
            'check_in' => $this->day($from), 'check_out' => $this->day($from + 2),
        ]);
    }

    private function row(int $id): object
    {
        return $this->getTableLocator()->get('Reservations')->get($id);
    }

    private function take(int $id, float $amount): int
    {
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/deposits", [
            'amount' => $amount, 'method' => 'cash', 'deposit_key' => uniqid('k', true),
        ]);
        $this->assertResponseCode(201, $this->body());

        return (int)$this->responseJson()['reservation']['deposits'][0]['id'];
    }

    private function noShow(int $id, array $body = [], ?string $token = null): void
    {
        $this->callAs($token ?? $this->deskToken, 'POST', "/api/reservations/$id/no-show", $body);
    }

    private function events(): int
    {
        $count = 0;
        foreach (['ReservationEvents', 'InvoiceEvents', 'DepositEvents', 'ActivityIndex'] as $table) {
            $count += $this->getTableLocator()->get($table)->find()
                ->where(['property_id' => $this->propertyId])->count();
        }

        return $count;
    }

    /**
     * @return list<int>
     */
    private function listed(string $query): array
    {
        $this->callAs($this->deskToken, 'GET', "/api/reservations?$query");
        $this->assertResponseOk($this->body());

        return array_column($this->responseJson()['reservations'], 'id');
    }

    public function testAHoldIsEnteredInHotelTimeAndKeptWithinItsLimit(): void
    {
        $url = '/api/reservations';
        foreach ([$this->day(-1) . ' 12:00', $this->day(4) . ' 12:00', 'tomorrow'] as $refused) {
            $this->callAs($this->deskToken, 'POST', $url, $this->booking(3, ['hold_until' => $refused]));
            $this->assertResponseCode(400, $refused);
        }

        $id = $this->book(3, ['hold_until' => $this->day(2) . ' 18:00']);
        $stored = $this->row($id)->hold_until;
        $this->assertSame(
            $this->day(2) . ' 18:00',
            $stored->setTimezone(BusinessTime::timezone())->format('Y-m-d H:i'),
        );
        $this->assertFalse($this->responseJson()['reservation']['hold_expired']);

        $this->callAs($this->deskToken, 'PATCH', "$url/$id", ['hold_until' => $this->day(3) . ' 23:59']);
        $this->assertResponseOk($this->body());
        $event = $this->getTableLocator()->get('ReservationEvents')->find()
            ->where(['reservation_id' => $id, 'event_type' => 'edited'])->firstOrFail();
        $this->assertArrayHasKey('hold_until', (array)$event->changes);

        $this->callAs($this->deskToken, 'PATCH', "$url/$id", ['hold_until' => '']);
        $this->assertResponseOk($this->body());
        $this->assertNull($this->row($id)->hold_until);

        $this->callAs($this->deskToken, 'POST', $url, [
            'source' => 'walk_in', 'check_in' => $this->day(0), 'check_out' => $this->day(1),
            'hold_until' => $this->day(0) . ' 23:59',
        ] + $this->booking(0));
        $this->assertResponseCode(201, $this->body());
        $this->assertNull($this->responseJson()['reservation']['hold_until']);
    }

    public function testAPassedHoldIsOnlyFlagged(): void
    {
        $passed = $this->standing(1, ['hold_until' => new DateTime('-1 minute')]);
        $running = $this->standing(5, ['hold_until' => new DateTime('+1 day')]);

        $this->assertSame([$passed], $this->listed('hold=expired'));
        $this->assertSame('booked', $this->row($passed)->status);
        $this->assertTrue($this->row($passed)->hold_expired);
        $this->assertFalse($this->row($running)->hold_expired);

        $this->callAs($this->adminToken, 'GET', '/api/operations/today');
        $this->assertResponseOk($this->body());
        $this->assertSame(1, $this->responseJson()['operations']['attention']['holds_expired']);

        $this->callAs($this->deskToken, 'PATCH', "/api/reservations/$passed", ['total_guests' => 2]);
        $this->assertResponseOk('a passed hold never blocks another edit: ' . $this->body());
        $this->callAs($this->deskToken, 'GET', '/api/reservations?hold=soon');
        $this->assertResponseCode(400);
    }

    public function testTheLimitIsEachPropertysAndOnlyAManagerChangesIt(): void
    {
        $url = '/api/reservation-rules';
        $saved = $this->book(3, ['hold_until' => $this->day(3) . ' 12:00']);
        $change = ['hold_latest_days_before' => 1, 'hold_latest_time' => '18:00', 'reason' => 'Busy season'];

        $this->callAs($this->deskToken, 'GET', $url);
        $this->assertSame('23:59', $this->responseJson()['reservation_rules']['hold_latest_time']);
        $this->callAs($this->deskToken, 'PATCH', $url, $change);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'PATCH', $url, ['reason' => ''] + $change);
        $this->assertResponseCode(400);
        $this->callAs($this->adminToken, 'PATCH', $url, ['hold_latest_days_before' => 31] + $change);
        $this->assertResponseCode(400);
        $this->callAs($this->adminToken, 'PATCH', $url, ['hold_latest_time' => '24:00'] + $change);
        $this->assertResponseCode(400);

        $this->callAs($this->adminToken, 'PATCH', $url, $change);
        $this->assertResponseOk($this->body());
        $this->callAs($this->adminToken, 'PATCH', $url, $change);
        $this->assertResponseCode(400, 'unchanged');
        $this->assertTrue($this->getTableLocator()->get('ConfigChanges')
            ->exists(['property_id' => $this->propertyId, 'entity_type' => 'reservation_rule']));
        $this->callAs($this->otherToken, 'GET', $url);
        $this->assertSame(0, $this->responseJson()['reservation_rules']['hold_latest_days_before']);

        $this->callAs($this->deskToken, 'PATCH', "/api/reservations/$saved", ['total_guests' => 2]);
        $this->assertResponseOk('a tightened limit leaves a saved hold alone: ' . $this->body());
        $this->callAs($this->deskToken, 'PATCH', "/api/reservations/$saved", ['hold_until' => $this->day(2) . ' 19:00']);
        $this->assertResponseCode(400);
        $this->callAs($this->deskToken, 'PATCH', "/api/reservations/$saved", ['hold_until' => $this->day(2) . ' 18:00']);
        $this->assertResponseOk($this->body());
    }

    public function testANoShowIsOnlyFromTheCheckInDateAndOnlyOnce(): void
    {
        $future = $this->book(3);
        $this->noShow($future);
        $this->assertResponseCode(400);
        $this->assertResponseContains('cancellation');

        $inHouse = $this->standing(-3, ['status' => 'checked_in']);
        $this->getTableLocator()->get('Rooms')->updateAll(['status' => 'occupied'], ['id' => $this->roomId]);
        $this->noShow($inHouse);
        $this->assertResponseCode(400);

        $id = $this->standing(-1);
        $this->noShow($id, [], $this->otherToken);
        $this->assertResponseCode(404);
        $this->callAs($this->otherToken, 'GET', "/api/reservations/$id/no-show");
        $this->assertResponseCode(404);

        $this->noShow($id);
        $this->assertResponseOk($this->body());
        $this->assertSame('no_show', $this->responseJson()['reservation']['status']);
        $this->assertNotNull($this->row($id)->no_show_at);
        $this->assertSame('occupied', $this->getTableLocator()->get('Rooms')->get($this->roomId)->status);
        $this->assertSame(0, $this->getTableLocator()->get('Invoices')->find()
            ->where(['property_id' => $this->propertyId])->count(), 'nothing to bill');

        $events = $this->events();
        $this->noShow($id);
        $this->assertResponseCode(400);
        $this->assertResponseContains('Cannot mark a reservation that is no_show');
        $this->assertSame($events, $this->events(), 'a repeat records nothing');

        foreach (['check-in', 'cancel', 'post-room-charge', 'deposits', 'booking-reference'] as $action) {
            $this->callAs($this->adminToken, 'POST', "/api/reservations/$id/$action", [
                'amount' => 100, 'method' => 'cash', 'deposit_key' => uniqid(), 'booking_reference' => 'X1',
                'reason' => 'Late',
            ]);
            $this->assertResponseCode(400, $action);
        }
        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['total_guests' => 2, 'reason' => 'Late']);
        $this->assertResponseCode(400);

        $this->assertNotContains($id, $this->listed('on_date=' . $this->day(0)));
        $this->assertContains($id, $this->listed('since=' . $this->day(0)));
        $this->assertNotContains($id, $this->listed('since=' . $this->day(1)));
        $this->callAs($this->deskToken, 'GET', '/api/reservations/stats');
        $this->assertSame(1, $this->responseJson()['no_shows_today']);
    }

    public function testAHeldDepositIsKeptInFullAndAManagerMayGiveItBack(): void
    {
        $id = $this->book(0);
        $depositId = $this->take($id, 800);
        $money = new Collections($this->propertyId);

        $this->callAs($this->deskToken, 'GET', "/api/reservations/$id/no-show");
        $preview = $this->responseJson()['no_show'];
        $this->assertTrue($preview['allowed']);
        $this->assertFalse($preview['reason_required']);
        $this->assertEquals(800, $preview['deposit_kept']);

        $this->noShow($id);
        $this->assertResponseOk($this->body());
        $this->assertSame('retained', $this->responseJson()['reservation']['deposits'][0]['state']);
        $event = $this->getTableLocator()->get('DepositEvents')->find()
            ->where(['property_id' => $this->propertyId, 'event_type' => 'retained'])->firstOrFail();
        $this->assertEquals(800, (float)$event->amount);
        $this->assertSame('no_show', ((array)$event->changes)['policy']['rule']);
        $today = $money->figuresOn($this->day(0));
        $this->assertEqualsWithDelta(800, $today['collected']['total'], 0.001);
        $this->assertEqualsWithDelta(0, $today['refunded']['total'], 0.001);

        $url = "/api/deposits/$depositId/refund";
        $refund = ['amount' => 300, 'method' => 'cash', 'reason' => 'Flight cancelled', 'refund_key' => 'ns-1'];
        $this->callAs($this->deskToken, 'POST', $url, $refund);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', $url, $refund);
        $this->assertResponseOk($this->body());
        $this->callAs($this->adminToken, 'POST', $url, ['amount' => 600, 'refund_key' => 'ns-2'] + $refund);
        $this->assertResponseCode(400, 'never more than is left');
        $this->assertEqualsWithDelta(300, $money->figuresOn($this->day(0))['refunded']['total'], 0.001);
    }

    public function testPostedChargesAreReversedWithAReason(): void
    {
        $id = $this->book(0);
        $this->take($id, 800);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/post-room-charge");
        $this->assertResponseOk($this->body());
        $invoiceId = (int)$this->getTableLocator()->get('InvoiceLines')->find('active')
            ->where(['source_type' => 'reservation', 'source_id' => $id])->firstOrFail()->invoice_id;

        $events = $this->events();
        $this->noShow($id);
        $this->assertResponseCode(400, 'a reason');
        $this->assertSame($events, $this->events());
        $this->assertSame('booked', $this->row($id)->status);

        $this->noShow($id, ['reason' => 'Never arrived']);
        $this->assertResponseOk($this->body());
        $this->assertEquals(0, (float)$this->getTableLocator()->get('Invoices')->get($invoiceId)->total);
        $deposit = $this->getTableLocator()->get('Deposits')->find()->where(['reservation_id' => $id])->firstOrFail();
        $this->assertSame('retained', $deposit->state);
        $this->assertNull($deposit->applied_invoice_id);
        $marked = $this->getTableLocator()->get('ReservationEvents')->find()
            ->where(['reservation_id' => $id, 'event_type' => 'marked_no_show'])->firstOrFail();
        $this->assertSame('Never arrived', $marked->reason);
        $this->assertEquals(0, (new Collections($this->propertyId))->outstanding()['total']);
    }

    public function testANoShowIsNotAStayInReportsAndExportsAndTheFeedSaysSo(): void
    {
        $today = $this->day(0);
        $id = $this->standing(0);
        $count = function () use ($today): int {
            $this->callAs($this->adminToken, 'GET', '/api/finance/seasonality?year=' . substr($today, 0, 4));
            $this->assertResponseOk($this->body());

            return $this->responseJson()['report']['months'][(int)substr($today, 5, 2) - 1]['count'];
        };
        $this->assertSame(1, $count());

        $this->noShow($id);
        $this->assertResponseOk($this->body());
        $this->assertSame(0, $count());

        $this->callAs($this->adminToken, 'GET', '/api/operations/activity');
        $this->assertResponseOk($this->body());
        $lines = array_filter(
            $this->responseJson()['activity'],
            fn(array $line): bool => ($line['event'] ?? null) === 'marked_no_show',
        );
        $this->assertSame([$id], array_values(array_column($lines, 'reservation_id')));

        $range = "from=$today&to=$today";
        $this->callAs($this->adminToken, 'GET', "/api/guests/export?$range");
        $this->assertResponseOk($this->body());
        $guest = array_values(array_filter(
            array_map(fn(string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim($this->body()))),
            fn(array $row): bool => $row[0] === 'Hana Reyes',
        ))[0];
        $this->assertSame(['0', '', ''], array_map('trim', array_slice($guest, 6, 3)), 'not a stay');
        $this->callAs($this->adminToken, 'GET', "/api/reservations/export?$range");
        $this->assertResponseOk($this->body());
        $this->assertStringContainsString(',no_show,', $this->body());
    }
}
