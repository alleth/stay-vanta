<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Finance\Collections;
use App\Model\Finance\DepositRefusedException;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Reservation Types phase 3: the Direct Booking type, no automatic
 * downpayment, deposits (take, apply, cancel at 90/10, Manager refund), what
 * they refuse, and the money they pin.
 *
 * A two-night stay at 1000 a night: quoted 2000.
 */
class DirectBookingDepositsApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private string $adminToken;
    private string $deskToken;
    private int $roomId;
    private int $guestId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Direct Deposit Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "dd-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "dd-desk-$tag@example.test");
        $this->roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'DD-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => null, 'base_rate' => 1000]);
        $this->insertRow('BookingSources', ['property_id' => $this->propertyId, 'name' => 'Agoda', 'code' => 'agoda']);
        $this->guestId = $this->insertRow('Guests', [
            'property_id' => $this->propertyId, 'full_name' => 'Dina Cruz', 'guest_type' => 'local',
        ]);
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

    private function booklets(string ...$types): void
    {
        foreach ($types ?: ['invoice', 'official_receipt'] as $type) {
            $this->insertRow('ReceiptSeries', [
                'property_id' => $this->propertyId, 'type' => $type, 'prefix' => 'X-',
                'start_number' => 1, 'end_number' => 100, 'next_number' => 1, 'pad_length' => 4, 'is_active' => true,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function book(array $extra = []): int
    {
        $this->callAs($this->deskToken, 'POST', '/api/reservations', $extra + [
            'room_id' => $this->roomId, 'guest_id' => $this->guestId, 'source' => 'direct',
            'check_in' => $this->day(0), 'check_out' => $this->day(2), 'total_guests' => 1,
        ]);

        return (int)($this->responseJson()['reservation']['id'] ?? 0);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function deposit(float $amount = 1000, array $extra = []): array
    {
        return $extra + ['amount' => $amount, 'method' => 'cash', 'deposit_key' => uniqid('k', true)];
    }

    private function take(int $id, float $amount = 1000, array $extra = [], string $token = ''): void
    {
        $this->callAs(
            $token ?: $this->deskToken,
            'POST',
            "/api/reservations/$id/deposits",
            $this->deposit($amount, $extra),
        );
    }

    private function rows(string $table): int
    {
        return $this->getTableLocator()->get($table)->find()->where(['property_id' => $this->propertyId])->count();
    }

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    /**
     * @return array<string, mixed>
     */
    private function figures(int $offset = 0): array
    {
        return (new Collections($this->propertyId))->figuresOn($this->day($offset));
    }

    private function chargeInvoice(int $reservationId): int
    {
        return (int)$this->getTableLocator()->get('InvoiceLines')->find('active')
            ->where(['source_type' => 'reservation', 'source_id' => $reservationId])->firstOrFail()->invoice_id;
    }

    public function testADirectBookingCollectsNothingByItselfAndKeepsItsType(): void
    {
        $id = $this->book([
            'check_in' => $this->day(3), 'check_out' => $this->day(5),
            'booking_reference' => 'X-1', 'sold_rate' => 900, 'channel_discount_type' => 'percent',
            'channel_discount_value' => 10,
        ]);
        $this->assertResponseCode(201, $this->body());
        $row = $this->getTableLocator()->get('Reservations')->get($id);
        $this->assertSame('direct', $row->source);
        $this->assertSame('booked', $row->status);
        $this->assertNull($row->booking_reference);
        $this->assertNull($row->sold_rate);
        $this->assertNull($row->channel_discount_type);
        $this->assertEquals(0, (float)$row->downpayment);
        $this->assertSame(0, $this->rows('Invoices'));
        $this->assertSame(0, $this->rows('Deposits'));

        foreach (['agoda', 'walk_in'] as $source) {
            $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['source' => $source]);
            $this->assertResponseCode(400, "no change to $source");
        }
        $this->assertSame('direct', $this->getTableLocator()->get('Reservations')->get($id)->source);

        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/booking-reference", [
            'booking_reference' => 'X-2',
        ]);
        $this->assertResponseCode(400);

        $this->callAs($this->adminToken, 'POST', '/api/promo-rates', [
            'source_name' => 'Direct', 'multiplier' => 1.1,
        ]);
        $this->assertResponseCode(400, '"Direct" is not a booking source name');
        $this->assertSame(1, $this->rows('BookingSources'));
    }

    public function testADepositNeedsBookletsAReferenceForWalletsAndFitsTheTotal(): void
    {
        $id = $this->book();
        $this->take($id);
        $this->assertResponseCode(400, 'no booklets');
        $this->booklets('invoice');
        $this->take($id);
        $this->assertResponseCode(400, 'no Official Receipt booklet');
        $this->booklets('official_receipt');

        $this->take($id, 1000, ['method' => 'gcash']);
        $this->assertResponseCode(400, 'a wallet needs a reference');
        $this->take($id, 2001);
        $this->assertResponseCode(400, 'more than the total');
        $this->take($id, 1000, ['received_at' => $this->day(-1)]);
        $this->assertResponseCode(400, 'a received date is not accepted');
        $this->take($id, 1000, ['deposit_key' => '']);
        $this->assertResponseCode(400);
        $this->assertSame(0, $this->rows('Deposits'));
        $this->assertSame(0, $this->rows('DepositEvents'));

        $body = $this->deposit(1500, ['method' => 'gcash', 'transaction_reference' => 'GC-1']);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/deposits", $body);
        $this->assertResponseCode(201, $this->body());
        $answer = $this->responseJson()['reservation'];
        $this->assertEquals(1500, $answer['deposit_total']);
        $this->assertEquals(1500, $answer['deposits'][0]['refundable']);
        $this->assertArrayNotHasKey('duplicate_request_key', $answer['deposits'][0]);

        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/deposits", $body);
        $this->assertResponseCode(409, 'the same request again');
        $this->take($id, 501);
        $this->assertResponseCode(400, 'counting what is already held');
        $this->assertSame(1, $this->rows('Deposits'));
        $this->assertSame(1, $this->rows('DepositEvents'));

        $event = $this->getTableLocator()->get('DepositEvents')->find()
            ->where(['property_id' => $this->propertyId])->firstOrFail();
        $this->assertEquals(0.5, $event->changes['policy']['default_rate']);
        $this->assertEquals(0.1, $event->changes['policy']['retention_rate']);
        $this->assertEquals(1500, $this->figures()['collected']['total']);

        $this->callAs($this->adminToken, 'GET', '/api/operations/activity');
        $this->assertStringContainsString('"type": "deposit"', $this->body());
        $this->callAs($this->adminToken, 'GET', "/api/reservations/$id/history");
        $this->assertStringContainsString('"source": "deposit"', $this->body());
    }

    public function testADepositWithTheBookingIsOneActionAndRepeatsAreRefused(): void
    {
        $dated = ['check_in' => $this->day(3), 'check_out' => $this->day(5)];
        $this->book($dated + ['deposit' => $this->deposit()]);
        $this->assertResponseCode(400, 'no booklets: no booking either');
        $this->assertSame(0, $this->rows('Reservations'));

        $this->booklets();
        $deposit = $this->deposit();
        $this->book($dated + ['deposit' => $deposit]);
        $this->assertResponseCode(201, $this->body());
        $this->book($dated + ['deposit' => $deposit]);
        $this->assertResponseCode(409);
        $this->assertSame(1, $this->rows('Reservations'));
        $this->assertSame(1, $this->rows('Deposits'));

        // An Online Booking's pre-filled zero takes nothing.
        $this->book(['source' => 'agoda', 'check_in' => $this->day(7), 'check_out' => $this->day(8),
            'deposit' => ['amount' => 0]]);
        $this->assertResponseCode(201, $this->body());
        $this->assertSame(1, $this->rows('Deposits'));
    }

    public function testNoDepositOnAWalkInWithoutAGuestOrOnAFinishedStay(): void
    {
        $this->booklets();
        $walkIn = $this->book(['source' => 'walk_in']);
        $this->take($walkIn);
        $this->assertResponseCode(400, 'walk-in');
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$walkIn/check-out");
        $this->assertResponseOk($this->body());

        $noGuest = $this->book(['guest_id' => null, 'check_in' => $this->day(3), 'check_out' => $this->day(4)]);
        $this->take($noGuest);
        $this->assertResponseCode(400, 'no guest');

        $cancelled = $this->book(['check_in' => $this->day(6), 'check_out' => $this->day(7)]);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$cancelled/cancel");
        $this->assertResponseOk($this->body());
        $this->take($cancelled);
        $this->assertResponseCode(400, 'cancelled');
        $this->assertSame(0, $this->rows('Deposits'));
    }

    public function testAnotherPropertyCannotTakeOrRefundIt(): void
    {
        $this->booklets();
        $id = $this->book();
        $this->take($id);
        $this->assertResponseCode(201, $this->body());
        $depositId = (int)$this->responseJson()['reservation']['deposits'][0]['id'];

        $other = $this->createProperty('Other Deposit Inn');
        $stranger = $this->makeUser($other, 'admin', 'dd-other-' . uniqid() . '@example.test');
        $this->take($id, 10, [], $stranger);
        $this->assertResponseCode(404);
        $this->callAs($stranger, 'POST', "/api/deposits/$depositId/refund", [
            'amount' => 1000, 'method' => 'cash', 'reason' => 'x', 'refund_key' => 'r-other',
        ]);
        $this->assertResponseCode(404);
        $this->assertSame(1, $this->rows('DepositEvents'));
    }

    public function testPostingAppliesItAndSettlingCollectsTheBalance(): void
    {
        $this->booklets();
        $id = $this->book();
        $this->take($id);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/post-room-charge");
        $this->assertResponseOk($this->body());
        $invoiceId = $this->chargeInvoice($id);
        $this->take($id, 100);
        $this->assertResponseCode(400, 'once the charge is posted, settle instead');

        $this->callAs($this->deskToken, 'GET', "/api/invoices/$invoiceId");
        $invoice = $this->responseJson()['invoice'];
        $this->assertEquals(2000, $invoice['total']);
        $this->assertEquals(1000, $invoice['deposits_applied']);
        $this->assertEquals(1000, $invoice['balance_due']);
        $this->assertCount(1, $invoice['deposits']);
        $this->assertEquals(1000, (new Collections($this->propertyId))->outstanding()['total']);

        $this->callAs($this->deskToken, 'POST', "/api/invoices/$invoiceId/settle");
        $this->assertResponseOk($this->body());
        $today = $this->figures();
        $this->assertEquals(1000, $today['collected']['deposits']['total']);
        $this->assertEquals(1000, $today['collected']['invoices']['total']);
        $this->assertEquals(2000, $today['net']);
    }

    public function testARefundOnASettledInvoiceMayGiveBackTheDeposits(): void
    {
        $this->booklets();
        $id = $this->book();
        $this->take($id, 2000);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/post-room-charge");
        $this->assertResponseOk($this->body());
        $invoiceId = $this->chargeInvoice($id);
        $this->callAs($this->deskToken, 'POST', "/api/invoices/$invoiceId/settle");
        $this->assertResponseOk($this->body());
        $this->callAs($this->adminToken, 'GET', "/api/invoices/$invoiceId");
        $this->assertEquals(0, $this->responseJson()['invoice']['balance_due']);
        $this->assertEquals(2000, $this->responseJson()['invoice']['refundable'], 'paid wholly by deposit');

        $refund = ['amount' => 500, 'method' => 'cash', 'reason' => 'Left early', 'refund_key' => 'inv-r-1'];
        $this->callAs($this->deskToken, 'POST', "/api/invoices/$invoiceId/refund", $refund);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$invoiceId/refund", ['amount' => 2001] + $refund);
        $this->assertResponseCode(400, 'never more than was paid');
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$invoiceId/refund", $refund);
        $this->assertResponseOk($this->body());
        $this->assertEquals(1500, $this->responseJson()['invoice']['refundable']);
        $events = $this->rows('InvoiceEvents');
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$invoiceId/refund", $refund);
        $this->assertResponseCode(409);
        $this->assertSame($events, $this->rows('InvoiceEvents'));

        $rest = ['amount' => 1500, 'refund_key' => 'inv-r-2'] + $refund;
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$invoiceId/refund", $rest);
        $this->assertResponseOk($this->body());
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$invoiceId/refund", ['amount' => 1, 'refund_key' => 'inv-r-3'] + $refund);
        $this->assertResponseCode(400, 'nothing left');

        $today = $this->figures();
        $this->assertEquals(2000, $today['collected']['total'], 'the deposit stays collected');
        $this->assertEquals(2000, $today['refunded']['total']);
        $this->assertEquals(0, $today['net']);
    }

    public function testANegativeLineMayNotUndercutAppliedDeposits(): void
    {
        $this->booklets();
        $id = $this->book();
        $this->take($id, 1500);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/post-room-charge");
        $this->assertResponseOk($this->body());
        /** @var \App\Model\Table\InvoicesTable $invoices */
        $invoices = $this->getTableLocator()->get('Invoices');
        $invoice = $invoices->get($this->chargeInvoice($id));
        $lines = $this->getTableLocator()->get('InvoiceLines')->find()->where(['invoice_id' => $invoice->id]);
        $before = $lines->count();
        $events = $this->rows('InvoiceEvents');
        $context = EventContext::system($this->propertyId, 'test');

        try {
            $invoices->addLine($context, $invoice, 'Too big a credit', -600.0, 'reservation', $id);
            $this->fail('accepted');
        } catch (DepositRefusedException $e) {
            $this->assertStringContainsString('Deposits of 1,500.00', $e->getMessage());
        }
        $this->assertSame($before, $lines->count());
        $this->assertSame($events, $this->rows('InvoiceEvents'));
        $this->assertEquals(2000, (float)$invoices->get($invoice->id)->total);

        $invoices->addLine($context, $invoice, 'A credit that still covers them', -500.0, 'reservation', $id);
        $this->assertEquals(1500, (float)$invoices->get($invoice->id)->total);
    }

    public function testNothingMayLeaveAnInvoiceWorthLessThanItsDeposits(): void
    {
        $this->booklets();
        $id = $this->book();
        $this->take($id, 1500);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$id/post-room-charge");
        $this->assertResponseOk($this->body());
        $invoiceId = $this->chargeInvoice($id);
        $line = $this->getTableLocator()->get('InvoiceLines')->find()
            ->where(['invoice_id' => $invoiceId, 'source_type' => 'reservation'])->firstOrFail();
        $events = $this->rows('InvoiceEvents');

        $this->callAs($this->adminToken, 'POST', "/api/invoices/$invoiceId/lines/{$line->id}/reverse", [
            'reason' => 'Test',
        ]);
        $this->assertResponseCode(400, 'one line');
        $this->callAs($this->adminToken, 'POST', "/api/reservations/$id/reverse-room-charge", ['reason' => 'Test']);
        $this->assertResponseCode(400, 'the room charge');
        $this->assertSame($events, $this->rows('InvoiceEvents'));

        // Settling an invoice that is somehow worth less than its deposits takes no number.
        $this->getTableLocator()->get('Invoices')->updateAll(['total' => 1000], ['id' => $invoiceId]);
        $this->callAs($this->deskToken, 'POST', "/api/invoices/$invoiceId/settle", [
            'use_invoice' => true, 'use_or' => true,
        ]);
        $this->assertResponseCode(400, 'settle');
        $this->assertSame('open', $this->getTableLocator()->get('Invoices')->get($invoiceId)->status);
        $this->assertSame(2, $this->getTableLocator()->get('ReceiptSeries')->find()
            ->where(['property_id' => $this->propertyId, 'next_number' => 1])->count());
    }

    public function testCancellingGivesBackNinetyPercentAndKeepsTen(): void
    {
        $this->booklets();
        $held = $this->book(['check_in' => $this->day(3), 'check_out' => $this->day(5)]);
        $this->take($held);
        $applied = $this->book();
        $this->take($applied);
        $this->callAs($this->deskToken, 'POST', "/api/reservations/$applied/post-room-charge");
        $this->assertResponseOk($this->body());
        $invoiceId = $this->chargeInvoice($applied);

        foreach ([$held, $applied] as $id) {
            $this->callAs($this->adminToken, 'POST', "/api/reservations/$id/cancel", ['reason' => 'Plans changed']);
            $this->assertResponseCode(400, 'how the refund was paid is required');
            $this->callAs($this->adminToken, 'POST', "/api/reservations/$id/cancel", [
                'reason' => 'Plans changed', 'refund_method' => 'maya',
            ]);
            $this->assertResponseCode(400, 'a wallet refund needs its reference');
            $cancel = ['reason' => 'Plans changed', 'refund_method' => 'maya', 'refund_reference' => "M-$id"];
            $this->callAs($this->adminToken, 'POST', "/api/reservations/$id/cancel", $cancel);
            $this->assertResponseOk($this->body());
            $this->callAs($this->adminToken, 'POST', "/api/reservations/$id/cancel", $cancel);
            $this->assertResponseCode(400, 'cancelled once');
        }

        $this->assertEquals(0, (float)$this->getTableLocator()->get('Invoices')->get($invoiceId)->total);
        $today = $this->figures();
        $this->assertEqualsWithDelta(2000, $today['collected']['total'], 0.001);
        $this->assertEqualsWithDelta(1800, $today['refunded']['total'], 0.001);
        $this->assertEqualsWithDelta(200, $today['net'], 0.001);
        $this->assertEquals(0, (new Collections($this->propertyId))->outstanding()['total']);
        $this->assertSame(
            2,
            $this->getTableLocator()->get('Deposits')->find()
                ->where(['property_id' => $this->propertyId, 'state' => 'retained'])->count(),
        );

        $this->callAs($this->adminToken, 'GET', '/api/finance/collections');
        $collections = $this->body();
        $this->assertStringContainsString('"kind": "deposit"', $collections);
        $this->assertStringContainsString('Dina Cruz', $collections);
    }

    public function testAManagerRefundsAMistakenDepositOnce(): void
    {
        $this->booklets();
        $id = $this->book();
        $this->take($id);
        $depositId = (int)$this->responseJson()['reservation']['deposits'][0]['id'];
        $url = "/api/deposits/$depositId/refund";
        $body = ['amount' => 1000, 'method' => 'cash', 'reason' => 'Entered twice', 'refund_key' => 'r-1'];

        $this->callAs($this->deskToken, 'POST', $url, $body);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', $url, ['reason' => ''] + $body);
        $this->assertResponseCode(400, 'a reason');
        $this->callAs($this->adminToken, 'POST', $url, ['amount' => 500] + $body);
        $this->assertResponseCode(400, 'a held deposit goes back in full');
        $this->callAs($this->adminToken, 'POST', $url, ['method' => 'gcash'] + $body);
        $this->assertResponseCode(400, 'a wallet reference');
        $this->assertSame(1, $this->rows('DepositEvents'));

        $this->callAs($this->adminToken, 'POST', $url, $body);
        $this->assertResponseOk($this->body());
        $this->assertSame('refunded', $this->responseJson()['deposit']['state']);
        $this->callAs($this->adminToken, 'POST', $url, $body);
        $this->assertResponseCode(409);
        $this->assertSame(2, $this->rows('DepositEvents'));
        $this->assertEquals(0, $this->figures()['net']);
    }

    public function testAnEditAndADeleteRespectTheDeposit(): void
    {
        $this->booklets();
        $id = $this->book(['check_in' => $this->day(3), 'check_out' => $this->day(5)]);
        $this->take($id, 1500);

        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['check_out' => $this->day(4)]);
        $this->assertResponseCode(400, 'one night costs less than the deposit');
        $this->assertSame(
            $this->day(5),
            $this->getTableLocator()->get('Reservations')->get($id)->check_out->format('Y-m-d'),
        );
        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['check_out' => $this->day(6)]);
        $this->assertResponseOk($this->body());
        $this->callAs($this->adminToken, 'DELETE', "/api/reservations/$id", ['reason' => 'Test']);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('deposit', $this->body());
    }
}
