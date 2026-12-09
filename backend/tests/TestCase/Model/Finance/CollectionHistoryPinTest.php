<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Finance;

use App\Model\BusinessTime;
use App\Model\Finance\Collections;
use App\Test\TestCase\Controller\Api\ApiScenarioTrait;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Pins the money figures of a representative history, day by day, so the
 * deposit foundation (Reservation Types phase 2) can't move a past figure.
 *
 * Written before that change and green on the code as it was: Collected,
 * Refunded and Outstanding for settled invoices, a downpayment settled on
 * creation, a downpayment from before 7c with its refund line, refund
 * events (`refunded`, `refunded_on_cancel`), paid, cancelled-paid, charged
 * and unpaid POS sales, a POS refund, an open invoice with a reversed line,
 * and another property whose rows must never count.
 *
 * Several hotel days (Asia/Manila), with rows one second either side of a
 * day boundary so a shift of a day would change a figure.
 */
class CollectionHistoryPinTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private const DAYS = ['2026-03-01', '2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05'];

    private int $propertyId;
    private int $otherId;
    private string $adminToken;

    /** A moment on the hotel's clock, as stored. */
    private function at(string $day, int $hour): DateTime
    {
        return (new DateTime(BusinessTime::startOf($day)))->addHours($hour);
    }

    /** The first second of a hotel day, as stored. */
    private function startOfDay(string $day): DateTime
    {
        return new DateTime(BusinessTime::startOf($day));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('History Pin Inn');
        $this->otherId = $this->createProperty('History Pin Other Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "pin-admin-$tag@example.test");
        $deskId = $this->userIdFor($this->makeUser($this->propertyId, 'receptionist', "pin-desk-$tag@example.test"));
        $p = $this->propertyId;

        $invoice = fn(float $total, string $status, ?DateTime $settledAt, int $property = 0) => $this->insertRow(
            'Invoices',
            [
                'property_id' => $property ?: $p, 'total' => $total, 'status' => $status, 'settled_at' => $settledAt,
            ],
        );
        $line = fn(int $invoiceId, string $description, float $amount, string $source, int $sourceId, DateTime $created, ?int $reverses = null) => $this->insertRow(
            'InvoiceLines',
            [
                'invoice_id' => $invoiceId, 'description' => $description, 'amount' => $amount,
                'source_type' => $source, 'source_id' => $sourceId, 'reverses_line_id' => $reverses,
                'created' => $created,
            ],
        );
        $order = fn(float $total, string $status, string $payment, DateTime $created, int $property = 0) => $this->insertRow(
            'FoodOrders',
            [
                'property_id' => $property ?: $p, 'receptionist_id' => $deskId, 'status' => $status,
                'payment_status' => $payment, 'payment_method' => $payment === 'paid' ? 'cash' : null,
                'total' => $total, 'total_diners' => 1, 'created' => $created, 'modified' => $created,
            ],
        );

        // 1 March: a settled invoice, a downpayment settled on creation, a paid sale.
        $inv1 = $invoice(1000, 'settled', $this->at('2026-03-01', 10));
        $inv2 = $invoice(500, 'settled', $this->at('2026-03-01', 11));
        $order(250, 'served', 'paid', $this->at('2026-03-01', 12));

        // 2 March: one second before the next hotel day; a downpayment from
        // before 7c (its refund line is written on 4 March); a paid sale
        // cancelled later (stays collected); a charged and an unpaid sale.
        $invoice(400, 'settled', $this->startOfDay('2026-03-03')->subSeconds(1));
        $legacy = $invoice(100, 'settled', $this->at('2026-03-02', 9));
        $line($legacy, 'Downpayment (50%)', 1000, 'downpayment', 1, $this->at('2026-03-02', 9));
        $line($legacy, 'Downpayment refund on cancellation', -900, 'downpayment_refund', 1, $this->at('2026-03-04', 9));
        $cancelledPaid = $order(70, 'cancelled', 'paid', $this->at('2026-03-02', 13));
        $order(80, 'served', 'charge_to_room', $this->at('2026-03-02', 14));
        $order(60, 'served', 'unpaid', $this->at('2026-03-02', 15));

        // 3 March: exactly the first second of the day; a refund on cancel of the downpayment.
        $invoice(600, 'settled', $this->startOfDay('2026-03-03'));

        // Refund events, one second either side of the 4/5 March boundary.
        $connection = $this->getTableLocator()->get('Invoices')->getConnection();
        $event = fn(DateTime $at, int $property = 0) => [
            'property_id' => $property ?: $p, 'actor_id' => null, 'actor_role' => null, 'source' => 'system',
            'reason' => 'Pinned history', 'correlation_id' => 'pin-' . $tag,
            'occurred_at' => BusinessTime::stored($at), 'created' => BusinessTime::stored($at),
        ];
        $connection->insert('invoice_events', $event($this->at('2026-03-03', 10)) + [
            'invoice_id' => $inv2, 'event_type' => 'refunded_on_cancel', 'amount' => '-450.00', 'method' => 'cash',
        ]);
        $connection->insert('invoice_events', $event($this->at('2026-03-04', 14)) + [
            'invoice_id' => $inv1, 'event_type' => 'refunded', 'amount' => '-100.00', 'method' => 'gcash',
        ]);
        $connection->insert('invoice_events', $event($this->startOfDay('2026-03-05')->subSeconds(1)) + [
            'invoice_id' => $inv1, 'event_type' => 'refunded', 'amount' => '-5.00', 'method' => 'cash',
        ]);
        $connection->insert('invoice_events', $event($this->startOfDay('2026-03-05')) + [
            'invoice_id' => $inv1, 'event_type' => 'refunded', 'amount' => '-10.00', 'method' => 'cash',
        ]);
        $connection->insert('food_order_events', $event($this->at('2026-03-04', 15)) + [
            'food_order_id' => $cancelledPaid, 'event_type' => 'refunded', 'amount' => '-70.00', 'method' => 'cash',
        ]);

        // Open invoices: two with charges, one whose only charge was reversed (total 0).
        $invoice(300, 'open', null);
        $invoice(150, 'open', null);
        $reversed = $invoice(0, 'open', null);
        $charge = $line($reversed, 'Room charge', 200, 'reservation', 1, $this->at('2026-03-03', 8));
        $line($reversed, 'Reversed: Room charge', -200, 'reversal', $charge, $this->at('2026-03-03', 9), $charge);

        // Another property's money never counts here.
        $invoice(9999, 'settled', $this->at('2026-03-01', 10), $this->otherId);
        $invoice(777, 'open', null, $this->otherId);
        $connection->insert('invoice_events', $event($this->at('2026-03-04', 10), $this->otherId) + [
            'invoice_id' => $inv1, 'event_type' => 'refunded', 'amount' => '-1234.00', 'method' => 'cash',
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed> The day's figures, reduced to what is pinned.
     */
    private function day(string $day): array
    {
        return $this->reduce((new Collections($this->propertyId))->figuresOn($day));
    }

    /**
     * @param array<string, mixed> $figures From Collections::figures().
     * @return array<string, mixed>
     */
    private function reduce(array $figures): array
    {
        return [
            'in' => [
                'invoices' => $figures['collected']['invoices'],
                'pos' => $figures['collected']['pos'],
                'total' => $figures['collected']['total'],
            ],
            'out' => [
                'invoices' => $figures['refunded']['invoices'],
                'pos' => $figures['refunded']['pos'],
                'total' => $figures['refunded']['total'],
            ],
            'net' => $figures['net'],
        ];
    }

    private function figures(float $inInvoices, int $inInvoiceCount, float $inPos, int $inPosCount, float $outInvoices, int $outInvoiceCount, float $outPos, int $outPosCount): array
    {
        $in = round($inInvoices + $inPos, 2);
        $out = round($outInvoices + $outPos, 2);

        return [
            'in' => [
                'invoices' => ['total' => $inInvoices, 'count' => $inInvoiceCount],
                'pos' => ['total' => $inPos, 'count' => $inPosCount],
                'total' => $in,
            ],
            'out' => [
                'invoices' => ['total' => $outInvoices, 'count' => $outInvoiceCount],
                'pos' => ['total' => $outPos, 'count' => $outPosCount],
                'total' => $out,
            ],
            'net' => round($in - $out, 2),
        ];
    }

    public function testEveryDayOfTheHistory(): void
    {
        // The pre-7c downpayment adds its refund back on the day collected (100 + 900).
        $this->assertSame($this->figures(1500, 2, 250, 1, 0, 0, 0, 0), $this->day('2026-03-01'));
        $this->assertSame($this->figures(1400, 2, 70, 1, 0, 0, 0, 0), $this->day('2026-03-02'));
        $this->assertSame($this->figures(600, 1, 0, 0, 450, 1, 0, 0), $this->day('2026-03-03'));
        // 900 (the old refund line) + 100 + 5 (one second before the day ends); the POS refund.
        $this->assertSame($this->figures(0, 0, 0, 0, 1005, 3, 70, 1), $this->day('2026-03-04'));
        $this->assertSame($this->figures(0, 0, 0, 0, 10, 1, 0, 0), $this->day('2026-03-05'));
        $this->assertSame($this->figures(0, 0, 0, 0, 0, 0, 0, 0), $this->day('2026-02-28'));
        $this->assertSame($this->figures(0, 0, 0, 0, 0, 0, 0, 0), $this->day('2026-03-06'));
    }

    public function testPeriodsAndTheWholeHistory(): void
    {
        $money = new Collections($this->propertyId);
        $all = $this->figures(3500, 5, 320, 2, 1465, 5, 70, 1);
        $this->assertSame($all, $this->reduce($money->figures(null, null)));
        $this->assertSame($all, $this->reduce($money->figures(
            BusinessTime::startOf('2026-03-01'),
            BusinessTime::startOf('2026-04-01'),
        )));
        $this->assertSame($all, $this->reduce($money->figures(BusinessTime::startOf('2026-03-01'), BusinessTime::endOf('2026-03-05'))));
        // A window across a boundary: 2 to 3 March only.
        $this->assertSame(
            $this->figures(2000, 3, 70, 1, 450, 1, 0, 0),
            $this->reduce($money->figures(BusinessTime::startOf('2026-03-02'), BusinessTime::endOf('2026-03-03'))),
        );
        // The days add up to the whole.
        $sum = ['in' => 0.0, 'out' => 0.0, 'net' => 0.0];
        foreach (self::DAYS as $day) {
            $d = $this->day($day);
            $sum['in'] += $d['in']['total'];
            $sum['out'] += $d['out']['total'];
            $sum['net'] += $d['net'];
        }
        $this->assertSame(['in' => 3820.0, 'out' => 1535.0, 'net' => 2285.0], $sum);
    }

    public function testOutstandingIsOpenInvoicesNow(): void
    {
        $this->assertSame(['total' => 450.0, 'count' => 3], (new Collections($this->propertyId))->outstanding());
        $this->assertSame(['total' => 777.0, 'count' => 1], (new Collections($this->otherId))->outstanding());
    }

    public function testTheReportsShowTheSameFigures(): void
    {
        foreach (
            [
                '2026-03-01' => [1750, 0, 1750],
                '2026-03-02' => [1470, 0, 1470],
                '2026-03-03' => [600, 450, 150],
                '2026-03-04' => [0, 1075, -1075],
                '2026-03-05' => [0, 10, -10],
            ] as $day => [$in, $out, $net]
        ) {
            $this->callAs($this->adminToken, 'GET', "/api/finance/collections?date=$day");
            $this->assertResponseOk();
            $c = $this->responseJson()['collection'];
            $this->assertEquals($in, $c['collected']['total'], "Collected on $day");
            $this->assertEquals($out, $c['refunded']['total'], "Refunded on $day");
            $this->assertEquals($net, $c['net'], "Net Collected on $day");
            $this->assertEquals(450, $c['outstanding']['total'], "Outstanding on $day");
            $this->assertSame(3, $c['outstanding']['count']);
        }

        $this->callAs($this->adminToken, 'GET', '/api/finance/collections?from=2026-03-01&to=2026-03-05');
        $this->assertResponseOk();
        $c = $this->responseJson()['collection'];
        $this->assertEquals(3820, $c['collected']['total']);
        $this->assertEquals(1535, $c['refunded']['total']);
        $this->assertEquals(2285, $c['net']);

        $this->callAs($this->adminToken, 'GET', '/api/finance/summary');
        $this->assertResponseOk();
        $summary = $this->responseJson()['summary'];
        $this->assertEquals(2285, $summary['collected']['all_time']);
        $this->assertEquals(3820, $summary['cash']['all_time']['collected']);
        $this->assertEquals(1535, $summary['cash']['all_time']['refunded']);
        $this->assertEquals(450, $summary['outstanding']['total']);
    }
}
