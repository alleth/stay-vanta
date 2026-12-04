<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Finance;

use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Entity\Deposit;
use App\Model\Finance\Collections;
use App\Model\Finance\DepositFiguresCheck;
use App\Model\Finance\DuplicateDepositException;
use App\Model\Table\DepositEventsTable;
use App\Model\Table\DepositsTable;
use App\Test\TestCase\Controller\Api\ApiScenarioTrait;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The deposit foundation (Reservation Types phase 2): the ledger rules, the
 * duplicate-request refusal, property isolation, and the money: Collected
 * counts a deposit on the day received, an invoice it was applied to is
 * settled for the balance, Refunded counts money given back, Outstanding
 * deducts what's applied. The endpoints are DirectBookingDepositsApiTest's.
 */
class DepositsTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private int $otherId;
    private int $reservationId;
    private int $otherReservationId;
    private int $guestId;
    private DepositsTable $deposits;

    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyId = $this->createProperty('Deposit Inn');
        $this->otherId = $this->createProperty('Deposit Other Inn');
        $this->guestId = $this->insertRow('Guests', ['property_id' => $this->propertyId, 'full_name' => 'Deposit Guest', 'guest_type' => 'local']);
        $this->reservationId = $this->makeReservation($this->propertyId);
        $this->otherReservationId = $this->makeReservation($this->otherId);
        /** @var \App\Model\Table\DepositsTable $deposits */
        $deposits = $this->getTableLocator()->get('Deposits');
        $this->deposits = $deposits;
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function makeReservation(int $propertyId): int
    {
        $roomId = $this->insertRow('Rooms', [
            'property_id' => $propertyId, 'room_number' => 'D' . substr(uniqid(), -6), 'room_type' => 'Deluxe', 'status' => 'available',
        ]);

        return $this->insertRow('Reservations', [
            'property_id' => $propertyId, 'room_id' => $roomId, 'status' => 'booked', 'source' => 'walk_in',
            'payment_status' => 'unpaid', 'check_in' => '2026-04-10', 'check_out' => '2026-04-12', 'total_guests' => 1,
        ]);
    }

    private function context(?DateTime $now = null, ?string $reason = null): EventContext
    {
        return new EventContext(null, null, $this->propertyId, 'test-' . uniqid(), EventContext::SOURCE_SYSTEM, $reason, $now);
    }

    private function at(string $day, int $hour): DateTime
    {
        return (new DateTime(BusinessTime::startOf($day)))->addHours($hour);
    }

    private function events(string $type): int
    {
        return $this->getTableLocator()->get('DepositEvents')->find()->where(['event_type' => $type])->count();
    }

    private function receive(float $amount = 1000.0, ?string $key = null, ?DateTime $when = null): Deposit
    {
        return $this->deposits->receive(
            $this->context($when),
            $this->propertyId,
            $this->reservationId,
            $this->guestId,
            $amount,
            'gcash',
            'REF-123',
            $key,
        );
    }

    public function testReceivingRecordsTheDepositAndOneEvent(): void
    {
        $deposit = $this->receive(1000.0, 'key-1');
        $this->assertSame(DepositsTable::HELD, $deposit->state);
        $this->assertSame(1, $this->events(DepositEventsTable::RECEIVED));
        $event = $this->getTableLocator()->get('DepositEvents')->find()->firstOrFail();
        $this->assertSame('1000.00', $event->amount);
        $this->assertSame($this->reservationId, (int)$event->reservation_id);
        $this->assertSame('REF-123', $event->transaction_reference);
        $this->assertNotEmpty($event->correlation_id);
    }

    public function testASecondIdenticalRequestIsRefusedAndRecordsNothing(): void
    {
        $this->receive(1000.0, 'same-key');
        $this->expectException(DuplicateDepositException::class);
        try {
            $this->receive(1000.0, 'same-key');
        } finally {
            $this->assertSame(1, $this->getTableLocator()->get('Deposits')->find()->count());
            $this->assertSame(1, $this->events(DepositEventsTable::RECEIVED));
        }
    }

    public function testRefusals(): void
    {
        foreach (
            [
                'zero amount' => fn() => $this->receive(0.0),
                'bad method' => fn() => $this->deposits->receive($this->context(), $this->propertyId, $this->reservationId, null, 10.0, 'barter'),
                'long reference' => fn() => $this->deposits->receive($this->context(), $this->propertyId, $this->reservationId, null, 10.0, 'cash', str_repeat('x', 101)),
                'another property reservation' => fn() => $this->deposits->receive($this->context(), $this->propertyId, $this->otherReservationId, null, 10.0, 'cash'),
            ] as $name => $attempt
        ) {
            try {
                $attempt();
                $this->fail("$name should be refused");
            } catch (RuntimeException) {
                $this->assertSame(0, $this->getTableLocator()->get('Deposits')->find()->count(), $name);
            }
        }
        $this->assertSame(0, $this->getTableLocator()->get('DepositEvents')->find()->count());
    }

    public function testAnotherPropertysFiguresNeverCountIt(): void
    {
        $this->receive(1000.0, null, $this->at('2026-04-01', 10));
        $other = (new Collections($this->otherId))->figuresOn('2026-04-01');
        $this->assertSame(0.0, $other['collected']['total']);
        $this->assertSame(1000.0, (new Collections($this->propertyId))->figuresOn('2026-04-01')['collected']['deposits']['total']);
    }

    public function testCollectedCountsADepositOnTheDayItWasReceived(): void
    {
        $this->receive(1000.0, null, $this->at('2026-04-01', 23));
        $money = new Collections($this->propertyId);
        $this->assertSame(1000.0, $money->figuresOn('2026-04-01')['collected']['total']);
        $this->assertSame(0.0, $money->figuresOn('2026-04-02')['collected']['total']);
        $this->assertSame(1000.0, $money->figures(null, null)['net']);
    }

    public function testTheDayReceivedCountsEvenWhenItWasRecordedLater(): void
    {
        $this->receive(1000.0, null, $this->at('2026-04-05', 10));
        // Nothing can enter an earlier date yet, so move it through the connection.
        $this->getTableLocator()->get('Deposits')->updateAll(
            ['received_at' => $this->at('2026-04-02', 10)],
            ['property_id' => $this->propertyId],
        );
        $money = new Collections($this->propertyId);
        $this->assertSame(1000.0, $money->figuresOn('2026-04-02')['collected']['deposits']['total']);
        $this->assertSame(0.0, $money->figuresOn('2026-04-05')['collected']['total']);
        $this->assertSame(1000.0, $money->figures(null, null)['net']);
    }

    public function testTheInvoiceKeepsItsTotalAndTheDepositComesOffTheBalance(): void
    {
        $this->receive(1000.0, null, $this->at('2026-04-01', 10));
        $deposit = $this->getTableLocator()->get('Deposits')->find()->firstOrFail();
        $invoiceId = $this->insertRow('Invoices', [
            'property_id' => $this->propertyId, 'guest_id' => $this->guestId, 'reservation_id' => $this->reservationId,
            'total' => 3000, 'status' => 'open',
        ]);
        $invoice = $this->getTableLocator()->get('Invoices')->get($invoiceId);
        $money = new Collections($this->propertyId);
        $this->assertSame(['total' => 3000.0, 'count' => 1], $money->outstanding());

        $this->deposits->apply($this->context(), $deposit, $invoice);
        $this->assertSame(['total' => 2000.0, 'count' => 1], $money->outstanding());
        $this->assertEquals(3000, $this->getTableLocator()->get('Invoices')->get($invoiceId)->total);

        // A held deposit can't be applied twice.
        try {
            $this->deposits->apply($this->context(), $deposit, $invoice);
            $this->fail('a second apply must be refused');
        } catch (RuntimeException) {
            $this->assertSame(1, $this->events(DepositEventsTable::APPLIED));
        }

        // Settling brings in the balance only: 2000 on the settlement day, 1000 on the day received.
        $invoices = $this->getTableLocator()->get('Invoices');
        $invoices->updateAll(['status' => 'settled', 'settled_at' => $this->at('2026-04-12', 11)], ['id' => $invoiceId]);
        $this->assertSame(1000.0, $money->figuresOn('2026-04-01')['collected']['total']);
        $this->assertSame(2000.0, $money->figuresOn('2026-04-12')['collected']['invoices']['total']);
        $this->assertSame(3000.0, $money->figures(null, null)['collected']['total']);
        $this->assertSame(['total' => 0.0, 'count' => 0], $money->outstanding());
    }

    public function testADepositLargerThanTheInvoiceIsNotApplied(): void
    {
        $this->receive(1000.0);
        $deposit = $this->getTableLocator()->get('Deposits')->find()->firstOrFail();
        $invoiceId = $this->insertRow('Invoices', [
            'property_id' => $this->propertyId, 'guest_id' => $this->guestId, 'total' => 800, 'status' => 'open',
        ]);
        $invoice = $this->getTableLocator()->get('Invoices')->get($invoiceId);
        try {
            $this->deposits->apply($this->context(), $deposit, $invoice);
            $this->fail('an over-large deposit must not be applied');
        } catch (RuntimeException) {
            $this->assertSame(0, $this->events(DepositEventsTable::APPLIED));
            $this->assertSame(DepositsTable::HELD, $this->getTableLocator()->get('Deposits')->get($deposit->id)->state);
            $this->assertSame(1000.0, $this->deposits->refundable($deposit));
        }
    }

    public function testCancellationRefundsOneShareAndRetainsTheRest(): void
    {
        $this->receive(1000.0, null, $this->at('2026-04-01', 10));
        $deposit = $this->getTableLocator()->get('Deposits')->find()->firstOrFail();
        $cancelled = $this->deposits->refundOnCancel($this->context($this->at('2026-04-03', 9)), $deposit, 900.0, 'gcash', 'GC-9');
        $this->assertSame(DepositsTable::RETAINED, $cancelled->state);
        $this->assertSame(1, $this->events(DepositEventsTable::REFUNDED_ON_CANCEL));
        $this->assertSame(1, $this->events(DepositEventsTable::RETAINED));

        $money = new Collections($this->propertyId);
        $this->assertSame(900.0, $money->figuresOn('2026-04-03')['refunded']['total']);
        $this->assertSame(100.0, $money->figures(null, null)['net']);
        $this->assertSame(100.0, $this->deposits->refundable($cancelled));

        // Settling it a second time is refused and records nothing.
        try {
            $this->deposits->refundOnCancel($this->context(), $deposit, 900.0, 'gcash', 'GC-9');
            $this->fail('a second settlement must be refused');
        } catch (RuntimeException) {
            $this->assertSame(1, $this->events(DepositEventsTable::REFUNDED_ON_CANCEL));
        }
    }

    public function testAManagerRefundNeedsAReasonAndStaysWithinWhatIsLeft(): void
    {
        $this->receive(1000.0);
        $deposit = $this->getTableLocator()->get('Deposits')->find()->firstOrFail();
        $this->deposits->refundOnCancel($this->context(), $deposit, 900.0, 'cash');

        try {
            $this->deposits->refund($this->context(), $deposit, 101.0, 'cash');
            $this->fail('more than is left must be refused');
        } catch (RuntimeException) {
            $this->assertSame(0, $this->events(DepositEventsTable::REFUNDED));
        }
        // No reason: the ledger refuses it.
        try {
            $this->deposits->refund($this->context(), $deposit, 100.0, 'cash');
            $this->fail('a refund without a reason must be refused');
        } catch (Throwable) {
            $this->assertSame(0, $this->events(DepositEventsTable::REFUNDED));
        }
        $done = $this->deposits->refund($this->context(null, 'Guest disputed the cancellation'), $deposit, 100.0, 'cash');
        $this->assertSame(DepositsTable::REFUNDED, $done->state);
        $this->assertSame(1, $this->events(DepositEventsTable::REFUNDED));
        $this->assertSame(0.0, $this->deposits->refundable($done));
    }

    public function testTransferMovesTheSameMoneyWithoutAFigureChange(): void
    {
        $this->receive(1000.0, null, $this->at('2026-04-01', 10));
        $deposit = $this->getTableLocator()->get('Deposits')->find()->firstOrFail();
        $second = $this->makeReservation($this->propertyId);
        $this->getTableLocator()->get('Reservations')->updateAll(['guest_id' => $this->guestId], ['id' => $second]);
        $moved = $this->deposits->transfer($this->context(), $deposit, $second);
        $this->assertSame($second, (int)$moved->reservation_id);
        $this->assertSame(1, $this->events(DepositEventsTable::TRANSFERRED));
        $this->assertSame(1000.0, (new Collections($this->propertyId))->figures(null, null)['net']);

        $this->expectException(RuntimeException::class);
        $this->deposits->transfer($this->context(), $deposit, $this->otherReservationId);
    }

    public function testTheEventTableRefusesUpdatesAndDeletes(): void
    {
        $this->receive();
        $events = $this->getTableLocator()->get('DepositEvents');
        $event = $events->find()->firstOrFail();
        $this->expectException(LogicException::class);
        $events->delete($event);
    }

    public function testTheComparisonHoldsWhenNoDepositWasRecorded(): void
    {
        $this->insertRow('Invoices', [
            'property_id' => $this->propertyId, 'total' => 500, 'status' => 'settled', 'settled_at' => $this->at('2026-04-01', 10),
        ]);
        $this->insertRow('Invoices', ['property_id' => $this->propertyId, 'total' => 200, 'status' => 'open']);
        $report = (new DepositFiguresCheck($this->propertyId))->report();
        $this->assertTrue($report['holds']);
        $this->assertSame(0, $report['differences']);
        $this->assertSame(500.0, $report['all_time']['new']['collected']);
    }

    public function testTheComparisonListsTheDaysADepositExplains(): void
    {
        $this->receive(1000.0, null, $this->at('2026-04-01', 10));
        $report = (new DepositFiguresCheck($this->propertyId))->report();
        $this->assertFalse($report['holds']);
        $this->assertSame(1, $report['differences']);
        $this->assertSame(1000.0, $report['days'][0]['deposits']['in']);
    }
}
