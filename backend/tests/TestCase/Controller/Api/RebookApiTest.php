<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use App\Model\Finance\Collections;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Reservation Types phase 5: after a deposit, a shorter stay or cheaper room
 * goes through Rebook, which moves the deposit and changes no money figure.
 *
 * Room R-1 is 1000 a night, room R-2 500. A two-night Direct Booking: 2000.
 */
class RebookApiTest extends TestCase
{
    use ApiScenarioTrait;
    use HoldsALockTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private string $adminToken;
    private string $deskToken;
    private string $otherToken;
    private int $roomId;
    private int $cheapRoomId;
    private int $guestId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Rebook Inn');
        $other = $this->createProperty('Other Rebook Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "rebook-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "rebook-desk-$tag@example.test");
        $this->otherToken = $this->makeUser($other, 'admin', "rebook-other-$tag@example.test");
        $this->roomId = $this->room('R-1', 1000);
        $this->cheapRoomId = $this->room('R-2', 500);
        $this->guestId = $this->insertRow('Guests', [
            'property_id' => $this->propertyId, 'full_name' => 'Ren Bautista', 'guest_type' => 'local',
        ]);
        foreach (['invoice', 'official_receipt'] as $type) {
            $this->insertRow('ReceiptSeries', [
                'property_id' => $this->propertyId, 'type' => $type, 'prefix' => 'R-',
                'start_number' => 1, 'end_number' => 100, 'next_number' => 1, 'pad_length' => 4, 'is_active' => true,
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function room(string $number, int $rate): int
    {
        $id = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => $number, 'room_type' => 'Deluxe',
            'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => $id, 'base_rate' => $rate]);

        return $id;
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
    private function stay(int $nights, array $extra = []): array
    {
        return $extra + [
            'room_id' => $this->roomId, 'source' => 'direct', 'total_guests' => 1,
            'check_in' => $this->day(3), 'check_out' => $this->day(3 + $nights),
        ];
    }

    private function booked(float $deposit = 800, int $from = 3): int
    {
        $this->callAs($this->deskToken, 'POST', '/api/reservations', $this->stay(2, [
            'guest_id' => $this->guestId, 'check_in' => $this->day($from), 'check_out' => $this->day($from + 2),
        ]));
        $this->assertResponseCode(201, $this->body());
        $id = (int)$this->responseJson()['reservation']['id'];
        if ($deposit > 0) {
            $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/deposits", [
                'amount' => $deposit, 'method' => 'cash', 'deposit_key' => uniqid('k', true),
            ]);
            $this->assertResponseCode(201, $this->body());
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function rebook(int $id, array $body, ?string $token = null): void
    {
        $this->callAs($token ?? $this->deskToken, 'POST', "/api/reservations/$id/rebook", $body);
    }

    /**
     * @return list<int>
     */
    private function written(): array
    {
        return array_map(
            fn(string $table): int => $this->getTableLocator()->get($table)->find()
                ->where(['property_id' => $this->propertyId])->count(),
            ['Reservations', 'ReservationEvents', 'DepositEvents', 'InvoiceEvents', 'ActivityIndex'],
        );
    }

    private function row(string $table, int $id): object
    {
        return $this->getTableLocator()->get($table)->get($id);
    }

    public function testAfterADepositASmallerStayIsNotAnEdit(): void
    {
        $id = $this->booked();
        $url = "/api/reservations/$id";
        $smaller = [['check_out' => $this->day(4)], ['room_id' => $this->cheapRoomId]];
        foreach ($smaller as $change) {
            $this->callAs($this->adminToken, 'PATCH', $url, $change);
            $this->assertResponseCode(400);
            $this->assertResponseContains('use Rebook');
        }
        $this->callAs($this->deskToken, 'PATCH', $url, ['check_in' => $this->day(5), 'check_out' => $this->day(8)]);
        $this->assertResponseOk($this->body());
        $reservation = $this->responseJson()['reservation'];
        $this->assertEquals(1500, $reservation['expected_deposit']);
        $this->assertEquals(800, $reservation['deposit_received']);

        $plain = $this->booked(0, 20);
        $this->callAs($this->deskToken, 'PATCH', "/api/reservations/$plain", ['check_out' => $this->day(21)]);
        $this->assertResponseOk('without a deposit nothing changed: ' . $this->body());
    }

    public function testAStayDateIsOnlyTakenAsYearMonthDay(): void
    {
        $year = (int)substr($this->day(0), 0, 4) + 1;
        $from = (int)round((strtotime("$year-01-03 UTC") - strtotime($this->day(0) . ' UTC')) / 86400);
        $id = $this->booked(800, $from);
        $before = $this->written();

        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['check_out' => "$year-1-4"]);
        $this->assertResponseCode(422, $this->body());
        $this->callAs($this->deskToken, 'POST', '/api/reservations', $this->stay(2, [
            'guest_id' => $this->guestId, 'check_in' => '2020-1-5', 'check_out' => '2020-1-7',
        ]));
        $this->assertResponseCode(422, $this->body());
        $this->rebook($id, $this->stay(2, [
            'check_in' => "$year-2-1", 'check_out' => "$year-2-3", 'reason' => 'New dates',
        ]));
        $this->assertResponseCode(422, $this->body());

        $this->assertSame($before, $this->written());
        $this->assertSame("$year-01-05", $this->row('Reservations', $id)->check_out->format('Y-m-d'));
        $this->assertSame('booked', $this->row('Reservations', $id)->status);
    }

    public function testRebookReplacesTheBookingAndMovesTheMoneyOnce(): void
    {
        $id = $this->booked();
        $money = new Collections($this->propertyId);
        $figures = $money->figuresOn($this->day(0));
        $shorter = $this->stay(1, ['reason' => 'Leaving early']);

        $this->rebook($id, $shorter);
        $this->assertResponseCode(201, $this->body());
        $json = $this->responseJson();
        $new = (int)$json['reservation']['id'];
        $this->assertSame('booked', $json['reservation']['status']);
        $this->assertSame($id, $json['reservation']['rebooked_from_id']);
        $this->assertSame($new, $json['previous']['rebooked_to_id']);
        $this->assertSame('cancelled', $json['previous']['status']);
        $this->assertSame($this->guestId, $json['reservation']['guest_id']);
        $this->assertEquals(800, $json['reservation']['deposit_received']);
        $this->assertEquals(0, $json['previous']['deposit_received']);
        $this->assertSame($figures, $money->figuresOn($this->day(0)));
        $events = $this->getTableLocator()->get('ReservationEvents')->find()
            ->where(['event_type' => 'rebooked', 'reservation_id IN' => [$id, $new]])->all()->toList();
        $this->assertCount(2, $events);
        $this->assertSame(['Leaving early'], array_values(array_unique(array_map(fn($e) => $e->reason, $events))));

        $written = $this->written();
        $this->rebook($id, $shorter);
        $this->assertResponseCode(400);
        $this->assertResponseContains('Cannot rebook a reservation that is cancelled');
        $this->assertSame($written, $this->written(), 'a repeat records nothing');

        $this->callAs($this->adminToken, 'DELETE', "/api/reservations/$id", ['reason' => 'Tidy up']);
        $this->assertResponseCode(400);
        $this->callAs($this->deskToken, 'GET', "/api/reservations/$id/history");
        $this->assertContains('transferred', array_column($this->responseJson()['history'], 'event'));
        $this->callAs($this->deskToken, 'GET', '/api/reservations/stats');
        $this->assertSame(0, $this->responseJson()['cancelled_today']);
        $this->callAs($this->adminToken, 'GET', '/api/operations/activity');
        $lines = array_filter($this->responseJson()['activity'], fn($l) => ($l['event'] ?? null) === 'rebooked');
        $this->assertCount(2, $lines);
    }

    public function testARebookAddsNothingToNewBookings(): void
    {
        $id = $this->booked();
        $newBookings = function (): int {
            $this->callAs($this->adminToken, 'GET', '/api/operations/today');
            $this->assertResponseOk($this->body());

            return $this->responseJson()['operations']['attention']['new_bookings'];
        };
        $this->assertSame(1, $newBookings());

        $this->rebook($id, $this->stay(1, ['reason' => 'Leaving early']));
        $this->assertResponseCode(201, $this->body());
        $this->assertSame(1, $newBookings());
    }

    public function testARefusedRebookLeavesEverythingAsItWas(): void
    {
        $id = $this->booked();
        $bare = $this->booked(0, 20);
        $good = $this->stay(1, ['reason' => 'Change of plans']);
        $written = $this->written();

        $refused = [
            'no reason' => ['reason' => ''] + $good,
            'walk-in' => ['source' => 'walk_in'] + $good,
            'past' => ['check_in' => $this->day(-1)] + $good,
            'a guest' => ['guest_id' => $this->guestId] + $good,
            'a deposit' => ['deposit' => ['amount' => 1]] + $good,
            'costs less than the deposit' => ['room_id' => $this->cheapRoomId] + $good,
        ];
        foreach ($refused as $label => $body) {
            $this->rebook($id, $body);
            $this->assertResponseCode(400, "$label: " . $this->body());
        }
        $this->rebook($bare, $good);
        $this->assertResponseCode(400);
        $this->assertResponseContains('holds no deposit');
        $this->rebook($id, $good, $this->otherToken);
        $this->assertResponseCode(404);
        $this->rebook($id, ['check_out' => $this->day(2)] + $good);
        $this->assertResponseCode(422, 'check-out before check-in');

        $this->assertSame($written, $this->written());
        $this->assertSame('booked', $this->row('Reservations', $id)->status);
    }

    public function testAnAppliedDepositIsReleasedAndAppliesAgain(): void
    {
        $id = $this->booked();
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/post-room-charge");
        $this->assertResponseOk($this->body());
        $deposit = $this->getTableLocator()->get('Deposits')->find()->where(['reservation_id' => $id])->firstOrFail();
        $invoiceId = (int)$deposit->applied_invoice_id;

        $this->rebook($id, $this->stay(1, ['reason' => 'Leaving early']));
        $this->assertResponseCode(201, $this->body());
        $new = (int)$this->responseJson()['reservation']['id'];
        $moved = $this->row('Deposits', (int)$deposit->id);
        $this->assertSame(['held', null, $new], [$moved->state, $moved->applied_invoice_id, (int)$moved->reservation_id]);
        $this->assertEquals(0, (float)$this->row('Invoices', $invoiceId)->total);

        $this->callAs($this->deskToken, 'POST', "/api/reservations/$new/post-room-charge");
        $this->assertResponseOk($this->body());
        $this->assertSame('applied', $this->row('Deposits', (int)$deposit->id)->state);
        $this->assertEqualsWithDelta(200, (new Collections($this->propertyId))->outstanding()['total'], 0.001);
    }

    public function testARebookBehindAnotherOneIsRefused(): void
    {
        $id = $this->booked();
        $written = $this->written();
        $this->whileAnotherHolds([
            ['SELECT id FROM reservations WHERE id = ? FOR UPDATE', [$id]],
            ["UPDATE reservations SET status = 'cancelled' WHERE id = ?", [$id]],
        ], function () use ($id): void {
            $this->rebook($id, $this->stay(1, ['reason' => 'Second tab']));
        });

        $this->assertResponseCode(400, $this->body());
        $this->assertSame($written, $this->written());
    }

    public function testAStartedStayIsNotShortenedByACorrectionEither(): void
    {
        $id = $this->booked(800, 0);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/check-in");
        $this->assertResponseOk($this->body());
        $written = $this->written();

        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", [
            'check_out' => $this->day(1), 'reason' => 'Wrong nights',
        ]);
        $this->assertResponseCode(400, $this->body());
        $this->assertResponseContains('use Rebook');
        $this->assertSame($written, $this->written());
    }

    public function testACancelBehindARebookIsRefused(): void
    {
        $id = $this->booked();
        $written = $this->written();
        $this->whileAnotherHolds([
            ['SELECT id FROM reservations WHERE id = ? FOR UPDATE', [$id]],
            ["UPDATE reservations SET status = 'cancelled' WHERE id = ?", [$id]],
        ], function () use ($id): void {
            $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/cancel", [
                'reason' => 'Second tab', 'refund_method' => 'cash',
            ]);
        });

        $this->assertResponseCode(400, $this->body());
        $this->assertSame($written, $this->written());
    }

    public function testADepositTakenAtTheSameMomentMovesToo(): void
    {
        $id = $this->booked();
        $this->whileAnotherHolds([
            ['SELECT id FROM reservations WHERE id = ? FOR UPDATE', [$id]],
            [
                'INSERT INTO deposits (property_id, reservation_id, guest_id, amount, method, received_at, state,'
                    . " created, modified) VALUES (?, ?, ?, 100, 'cash', UTC_TIMESTAMP(), 'held',"
                    . ' UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [$this->propertyId, $id, $this->guestId],
            ],
        ], function () use ($id): void {
            $this->rebook($id, $this->stay(1, ['reason' => 'Leaving early']));
        });

        $this->assertResponseCode(201, $this->body());
        $this->assertEquals(900, $this->responseJson()['reservation']['deposit_received']);
    }
}
