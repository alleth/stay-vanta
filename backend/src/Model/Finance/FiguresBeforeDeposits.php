<?php
declare(strict_types=1);

namespace App\Model\Finance;

use App\Model\Table\FoodOrderEventsTable;
use App\Model\Table\InvoiceEventsTable;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;

/**
 * Collected, Refunded and Outstanding as the shared calculation worked them
 * out before the deposit foundation (Reservation Types phase 2, 2026-12-03),
 * kept apart and unchanged so `bin/cake deposit_figures` can show, on real
 * data, that the new calculation gives the same numbers for every past day.
 *
 * Read-only and used by that comparison only: never by a screen. Deposits
 * make the two differ on purpose, so once phase 3 records the first one this
 * comparison stops being a proof (it then lists the days a deposit explains);
 * until then any difference is a mistake.
 */
final class FiguresBeforeDeposits
{
    use LocatorAwareTrait;

    /**
     * @param int $propertyId The property.
     */
    public function __construct(private int $propertyId)
    {
    }

    /**
     * Cash movement in `[from, to)`, shaped like Collections::cashMovement()
     * without the deposits.
     *
     * @param string|null $from Stored-timezone lower bound, inclusive; null for no bound.
     * @param string|null $to Stored-timezone upper bound, exclusive; null for no bound.
     * @return array{collected: array<string, mixed>, refunded: array<string, mixed>, net: float}
     */
    public function figures(?string $from, ?string $to): array
    {
        $money = new Collections($this->propertyId);
        $invoices = $money->settledInvoices($from, $to);
        $addBack = $this->total($this->window($this->legacyLines(), 'Invoices.settled_at', $from, $to), 'InvoiceLines.amount');
        $invoices['total'] = round($invoices['total'] - $addBack['total'], 2);
        $pos = $money->paidSales($from, $to);
        $in = ['invoices' => $invoices, 'pos' => $pos, 'total' => round($invoices['total'] + $pos['total'], 2)];

        $legacy = $this->total($this->window($this->legacyLines(), 'InvoiceLines.created', $from, $to), 'InvoiceLines.amount');
        $events = $this->total($this->window(
            $this->fetchTable('InvoiceEvents')->find()->where([
                'property_id' => $this->propertyId,
                'event_type IN' => InvoiceEventsTable::REFUND_TYPES,
            ]),
            'occurred_at',
            $from,
            $to,
        ), 'amount');
        $sales = $this->total($this->window(
            $this->fetchTable('FoodOrderEvents')->find()->where([
                'property_id' => $this->propertyId,
                'event_type' => FoodOrderEventsTable::REFUNDED,
            ]),
            'occurred_at',
            $from,
            $to,
        ), 'amount');
        $refundedInvoices = [
            'total' => round(-($legacy['total'] + $events['total']), 2),
            'count' => $legacy['count'] + $events['count'],
        ];
        $refundedPos = ['total' => round(-$sales['total'], 2), 'count' => $sales['count']];
        $out = [
            'invoices' => $refundedInvoices,
            'pos' => $refundedPos,
            'total' => round($refundedInvoices['total'] + $refundedPos['total'], 2),
        ];

        return ['collected' => $in, 'refunded' => $out, 'net' => round($in['total'] - $out['total'], 2)];
    }

    /**
     * Open invoices right now.
     *
     * @return array{total: float, count: int}
     */
    public function outstanding(): array
    {
        $query = $this->fetchTable('Invoices')->find()
            ->where(['property_id' => $this->propertyId, 'status' => 'open']);
        $row = $query->select(['s' => $query->func()->sum('total'), 'c' => $query->func()->count('*')])
            ->disableHydration()->first();

        return ['total' => round((float)($row['s'] ?? 0), 2), 'count' => (int)($row['c'] ?? 0)];
    }

    /**
     * The pre-7c downpayment refund lines on settled invoices.
     */
    private function legacyLines(): SelectQuery
    {
        return $this->fetchTable('InvoiceLines')->find()->innerJoinWith('Invoices')->where([
            'Invoices.property_id' => $this->propertyId,
            'Invoices.status' => 'settled',
            'InvoiceLines.source_type' => Collections::LEGACY_REFUND_LINE,
        ]);
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery $query The query.
     * @param string $column The dated column.
     * @param string|null $from Inclusive lower bound.
     * @param string|null $to Exclusive upper bound.
     * @return \Cake\ORM\Query\SelectQuery
     */
    private function window(SelectQuery $query, string $column, ?string $from, ?string $to): SelectQuery
    {
        if ($from !== null) {
            $query->where([$column . ' >=' => $from]);
        }
        if ($to !== null) {
            $query->where([$column . ' <' => $to]);
        }

        return $query;
    }

    /**
     * @return array{total: float, count: int}
     */
    private function total(SelectQuery $query, string $column): array
    {
        $row = $query->select(['s' => $query->func()->sum($column), 'c' => $query->func()->count('*')])
            ->disableHydration()->first();

        return ['total' => round((float)($row['s'] ?? 0), 2), 'count' => (int)($row['c'] ?? 0)];
    }
}
