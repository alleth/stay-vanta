<?php
declare(strict_types=1);

namespace App\Model\Finance;

use App\Model\BusinessTime;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\Date;
use Cake\I18n\DateTime;

/**
 * Read-only comparison for the deposit foundation: for one property, every
 * hotel day's Collected, Refunded and Net Collected from the shared
 * calculation (Collections) against the calculation before deposits
 * (FiguresBeforeDeposits), the all-time figures, and Outstanding now. It
 * writes nothing. Run by `bin/cake deposit_figures`, on staging and later on
 * production, by whoever may reach those databases (agents never do).
 *
 * Until phase 3 records a deposit, the two must agree to the cent for every
 * day; a day that differs is listed with both figures.
 */
final class DepositFiguresCheck
{
    /**
     * The tables whose rows put money on a day, with the column that dates it.
     * (The deposit ledger is included so a day with only a deposit is listed.)
     */
    private const DATED = [
        ['invoices', 'settled_at', 'property_id = ?'],
        ['food_orders', 'created', 'property_id = ?'],
        ['invoice_events', 'occurred_at', 'property_id = ?'],
        ['food_order_events', 'occurred_at', 'property_id = ?'],
        // Lines carry no property: through their invoice.
        ['invoice_lines', 'created', 'invoice_id IN (SELECT id FROM invoices WHERE property_id = ?)'],
        ['deposit_events', 'occurred_at', 'property_id = ?'],
        ['deposits', 'received_at', 'property_id = ?'],
    ];

    /**
     * @param int $propertyId The property.
     */
    public function __construct(private int $propertyId)
    {
    }

    /**
     * @return array{
     *   days_compared: int,
     *   days: list<array<string, mixed>>,
     *   differences: int,
     *   all_time: array<string, mixed>,
     *   outstanding: array<string, mixed>,
     *   holds: bool
     * }
     */
    public function report(): array
    {
        $new = new Collections($this->propertyId);
        $old = new FiguresBeforeDeposits($this->propertyId);

        $rows = [];
        $differences = 0;
        $compared = 0;
        [$first, $last] = $this->range();
        if ($first !== null && $last !== null) {
            for ($day = $first; $day <= $last; $day = $day->addDays(1)) {
                $ymd = $day->format('Y-m-d');
                $from = BusinessTime::startOf($ymd);
                $to = BusinessTime::endOf($ymd);
                $row = $this->compare($ymd, $old->figures($from, $to), $new->figures($from, $to));
                $compared++;
                $differences += $row['differs'] ? 1 : 0;
                // Quiet days (no money either way) aren't listed.
                if ($row['differs'] || $row['old']['collected'] != 0 || $row['old']['refunded'] != 0 || $row['new']['collected'] != 0 || $row['new']['refunded'] != 0) {
                    $rows[] = $row;
                }
            }
        }

        $all = $this->compare('all time', $old->figures(null, null), $new->figures(null, null));
        $outstandingOld = $old->outstanding();
        $outstandingNew = $new->outstanding();
        $outstanding = [
            'old' => $outstandingOld,
            'new' => $outstandingNew,
            'differs' => $outstandingOld != $outstandingNew,
        ];

        return [
            'days_compared' => $compared,
            'days' => $rows,
            'differences' => $differences,
            'all_time' => $all,
            'outstanding' => $outstanding,
            'holds' => $differences === 0 && !$all['differs'] && !$outstanding['differs'],
        ];
    }

    /**
     * @param array<string, mixed> $old Figures before deposits.
     * @param array<string, mixed> $new Figures now.
     * @return array<string, mixed>
     */
    private function compare(string $period, array $old, array $new): array
    {
        $shape = fn(array $f): array => [
            'collected' => $f['collected']['total'],
            'refunded' => $f['refunded']['total'],
            'net' => $f['net'],
            'invoices_in' => $f['collected']['invoices'],
            'pos_in' => $f['collected']['pos'],
            'invoices_out' => $f['refunded']['invoices'],
            'pos_out' => $f['refunded']['pos'],
        ];
        $o = $shape($old);
        $n = $shape($new);

        return [
            'period' => $period,
            'old' => $o,
            'new' => $n,
            'deposits' => [
                'in' => $new['collected']['deposits']['total'] ?? 0.0,
                'out' => $new['refunded']['deposits']['total'] ?? 0.0,
            ],
            'differs' => $o != $n,
        ];
    }

    /**
     * The first and last hotel day with any money row, or nulls.
     *
     * @return array{0: \Cake\I18n\Date|null, 1: \Cake\I18n\Date|null}
     */
    private function range(): array
    {
        $connection = ConnectionManager::get('default');
        $min = null;
        $max = null;
        foreach (self::DATED as [$table, $column, $scope]) {
            $row = $connection->execute(
                "SELECT MIN($column) AS lo, MAX($column) AS hi FROM $table WHERE $scope",
                [$this->propertyId],
            )->fetch('assoc');
            if (!$row || $row['lo'] === null) {
                continue;
            }
            $min = $min === null || $row['lo'] < $min ? $row['lo'] : $min;
            $max = $max === null || $row['hi'] > $max ? $row['hi'] : $max;
        }
        if ($min === null || $max === null) {
            return [null, null];
        }
        $day = fn(string $stored): Date => new Date(
            (new DateTime($stored))->setTimezone(BusinessTime::timezone())->format('Y-m-d'),
        );

        return [$day($min), $day($max)];
    }
}
