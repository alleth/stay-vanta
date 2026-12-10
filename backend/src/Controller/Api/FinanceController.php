<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Model\BusinessTime;
use App\Model\Finance\Collections;
use App\Model\Table\ReservationsTable;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\Date;

/**
 * Finance: money the property has collected and is still owed.
 *
 * GET /api/finance/collections, /api/finance/summary, /api/finance/seasonality.
 * Every figure comes from App\Model\Finance\Collections, the one definition
 * of Collected and Outstanding (build step 7a).
 */
class FinanceController extends AppController
{
    /**
     * GET /api/finance/summary  (Manager only, own property)
     *
     * Net Collected by period (week / month / year to date / all time, on
     * the hotel's calendar), each period's cash in / cash out / net under
     * `cash`, and what's outstanding right now.
     */
    public function summary(): void
    {
        $this->authorize(Permissions::FINANCE_ANALYTICS_VIEW, 'Only a Manager can view revenue by period.');
        $propertyId = (int)$this->effectivePropertyId();

        $money = $this->money($propertyId);
        $periods = $money->figuresByPeriod();
        $this->set('summary', [
            // The headline: Net Collected per period (same keys as before 7c-2).
            'collected' => array_map(fn(array $f) => $f['net'], $periods),
            'cash' => array_map(fn(array $f) => [
                'collected' => $f['collected']['total'],
                'refunded' => $f['refunded']['total'],
                'net' => $f['net'],
            ], $periods),
            'outstanding' => $money->outstanding(),
            'model' => Collections::MODEL_CASH,
        ]);
        $this->viewBuilder()->setOption('serialize', ['summary']);
    }

    /**
     * GET /api/finance/collections/export?from=YYYY-MM-DD&to=YYYY-MM-DD → CSV
     *
     * Collected, Refunded and Net Collected for each hotel day in the range
     * (step 10c, Manager), from the one calculation every report uses
     * (Collections::figuresOn()), so the file matches Finance to the
     * centavo. Outstanding is a figure of today only (open invoices now), so
     * it isn't a column. Recorded as `data_exported`.
     */
    public function exportCollections(): Response
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::FINANCE_COLLECTIONS_EXPORT, 'Only Managers can export collections.');
        $range = $this->exportRange();
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }
        $money = $this->money($propertyId);

        $cells = [];
        $day = new Date($range[0]);
        $last = new Date($range[1]);
        while ($day <= $last) {
            $ymd = $day->format('Y-m-d');
            $f = $money->figuresOn($ymd);
            $late = $money->lateDeposits(BusinessTime::startOf($ymd), BusinessTime::endOf($ymd));
            // Void & Reissue (V9): receipts cancelled that day stay visible in the file.
            $voided = $this->fetchTable('Invoices')->find()->where([
                'property_id' => $propertyId,
                'voided_at >=' => BusinessTime::startOf($ymd),
                'voided_at <' => BusinessTime::endOf($ymd),
            ]);
            $orsCancelled = (clone $voided)->where(['or_cancelled_at IS NOT' => null])->count();
            $cells[] = [
                $day->format('Y-m-d'),
                round((float)$f['collected']['invoices']['total'], 2),
                round((float)$f['collected']['pos']['total'], 2),
                round((float)$f['collected']['deposits']['total'], 2),
                round((float)$f['collected']['total'], 2),
                round((float)$f['refunded']['total'], 2),
                round((float)$f['net'], 2),
                round((float)array_sum(array_column($late['recorded_later'], 'amount')), 2),
                round((float)array_sum(array_column($late['voided_later'], 'amount')), 2),
                $voided->count(),
                $orsCancelled,
            ];
            $day = $day->addDays(1);
        }

        return $this->respondWithCsv('collections', $range, [
            'Day', 'Collected (invoices)', 'Collected (POS)', 'Collected (deposits)', 'Collected', 'Refunded',
            'Net collected', 'Deposits recorded later', 'Deposits voided later', 'Invoices voided',
            'Official receipts cancelled',
        ], $cells);
    }

    /**
     * The property's money figures (Collected, Outstanding): one definition
     * for every report.
     */
    private function money(int $propertyId): Collections
    {
        return new Collections($propertyId);
    }

    /**
     * GET /api/finance/collections[?date=YYYY-MM-DD | ?month=&year= | ?from=&to=]  (old path /api/reports/daily-collection)
     *
     * Money collected in the window: settled invoices (by settled_at — room
     * charges, downpayments net of refunds, charged food) + paid standalone
     * food orders. Defaults to today. The month+year and from/to forms are
     * owner/admin only — a receptionist may only view a single day's
     * collection.
     */
    public function collections(): void
    {
        $this->authorize(Permissions::FINANCE_COLLECTIONS_VIEW);
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        $rangeFrom = $this->request->getQuery('from');
        $rangeTo = $this->request->getQuery('to');
        $month = $this->request->getQuery('month');
        $year = $this->request->getQuery('year');
        $isWideWindow = $rangeFrom !== null || $rangeTo !== null || $month !== null || $year !== null;

        if ($isWideWindow && !$this->can(Permissions::FINANCE_COLLECTIONS_VIEW_RANGE)) {
            throw new ForbiddenException("Front Desk Staff can view one day's collection only.");
        }

        if ($rangeFrom !== null || $rangeTo !== null) {
            $rangeFrom = $this->assertDateFormat($rangeFrom, 'from');
            $rangeTo = $this->assertDateFormat($rangeTo, 'to');
            if ($rangeTo < $rangeFrom) {
                throw new BadRequestException('to must be on or after from.');
            }
            $from = BusinessTime::startOf($rangeFrom);
            $to = BusinessTime::endOf($rangeTo);
            $scope = 'range';
            $label = $rangeFrom . ' – ' . $rangeTo;
        } elseif ($month !== null || $year !== null) {
            if (!is_numeric($month) || !is_numeric($year) || (int)$month < 1 || (int)$month > 12) {
                throw new BadRequestException('Provide a valid month (1-12) and year.');
            }
            [$from, $to] = $this->monthBounds((int)$year, (int)$month);
            $scope = 'month';
            $label = sprintf('%04d-%02d', (int)$year, (int)$month);
        } else {
            $date = $this->assertDateFormat(
                $this->request->getQuery('date') ?: BusinessTime::todayString(),
                'date',
            );
            $from = BusinessTime::startOf($date);
            $to = BusinessTime::endOf($date);
            $scope = 'day';
            $label = $date;
        }

        $money = $this->money($propertyId);
        $figures = $money->figures($from, $to);
        $refunds = $this->describeRefunds($money->refunds($from, $to));
        $late = array_map([$this, 'describeLateDeposits'], $money->lateDeposits($from, $to));

        $this->set('collection', [
            'scope' => $scope,
            'label' => $label,
            // Cash in, by part (the pre-7c-2 keys).
            'invoices' => $figures['collected']['invoices'],
            'food_orders' => $figures['collected']['pos'],
            'deposits' => $figures['collected']['deposits'],
            // Net Collected: cash in less cash out (step 7c).
            'total' => $figures['net'],
            'collected' => $figures['collected'],
            'refunded' => $figures['refunded'] + ['by_method' => Collections::byMethod($refunds)],
            'net' => $figures['net'],
            'refunds' => $refunds,
            // Why a past day changed after it ended (G6).
            'recorded_later' => $this->lateSummary($late['recorded_later']),
            'voided_later' => $this->lateSummary($late['voided_later']),
            // Not part of the window: what's still owed right now.
            'outstanding' => $money->outstanding(),
            'model' => Collections::MODEL_CASH,
        ]);
        $this->viewBuilder()->setOption('serialize', ['collection']);
    }

    /**
     * Refunds as the Refunds list shows them: the guest (invoices) and the
     * name of whoever recorded each, looked up now.
     *
     * @param list<array<string, mixed>> $refunds From Collections::refunds().
     * @return list<array<string, mixed>>
     */
    private function describeRefunds(array $refunds): array
    {
        if ($refunds === []) {
            return [];
        }
        $actorIds = array_values(array_unique(array_filter(array_column($refunds, 'actor_id'))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();
        $invoiceIds = array_values(array_unique(array_filter(array_column($refunds, 'invoice_id'))));
        $guests = $invoiceIds === [] ? [] : $this->fetchTable('Invoices')->find()
            ->contain(['Guests' => ['fields' => ['id', 'full_name']]])
            ->where(['Invoices.id IN' => $invoiceIds])->all()
            ->combine('id', fn($i) => $i->guest?->full_name)->toArray();

        $depositIds = array_values(array_unique(array_filter(array_column($refunds, 'deposit_id'))));
        $depositors = $this->depositGuests($depositIds);

        return array_map(function (array $r) use ($names, $guests, $depositors): array {
            $r['actor'] = $r['actor_id'] !== null ? ($names[$r['actor_id']] ?? null) : null;
            $r['guest'] = isset($r['deposit_id'])
                ? ($depositors[$r['deposit_id']] ?? null)
                : ($r['invoice_id'] !== null ? ($guests[$r['invoice_id']] ?? null) : null);
            unset($r['actor_id']);

            return $r;
        }, $refunds);
    }

    /**
     * Late deposit entries with the guest and the name of whoever did it.
     *
     * @param list<array<string, mixed>> $items From Collections::lateDeposits().
     * @return list<array<string, mixed>>
     */
    private function describeLateDeposits(array $items): array
    {
        if ($items === []) {
            return [];
        }
        $actorIds = array_values(array_unique(array_filter(array_column($items, 'actor_id'))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();
        $guests = $this->depositGuests(array_column($items, 'deposit_id'));

        return array_map(function (array $item) use ($names, $guests): array {
            $item['actor'] = $item['actor_id'] !== null ? ($names[$item['actor_id']] ?? null) : null;
            $item['guest'] = $guests[$item['deposit_id']] ?? null;
            unset($item['actor_id']);

            return $item;
        }, $items);
    }

    /**
     * @param list<array<string, mixed>> $deposits Described late entries.
     * @return array{count: int, total: float, deposits: list<array<string, mixed>>}
     */
    private function lateSummary(array $deposits): array
    {
        return [
            'count' => count($deposits),
            'total' => round((float)array_sum(array_column($deposits, 'amount')), 2),
            'deposits' => $deposits,
        ];
    }

    /**
     * @param list<int> $depositIds Deposits of this property.
     * @return array<int, string> Guest name per deposit id.
     */
    private function depositGuests(array $depositIds): array
    {
        return $depositIds === [] ? [] : $this->fetchTable('Deposits')->find()
            ->select(['Deposits.id', 'Guests.full_name'])
            ->innerJoin(['Guests' => 'guests'], ['Guests.id = Deposits.guest_id'])
            ->where(['Deposits.id IN' => $depositIds])->disableHydration()->all()
            ->combine('id', fn($d) => $d['Guests']['full_name'])->toArray();
    }

    /**
     * A calendar month on the hotel's clock, as stored-timezone bounds
     * `[first moment, first moment of the next month)`.
     *
     * @return array{0: string, 1: string}
     */
    private function monthBounds(int $year, int $month): array
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $next = $month === 12 ? sprintf('%04d-01-01', $year + 1) : sprintf('%04d-%02d-01', $year, $month + 1);

        return [BusinessTime::startOf($first), BusinessTime::startOf($next)];
    }

    /**
     * Validate a YYYY-MM-DD query param shared by dailyCollection()'s three
     * window forms, returning it as a plain string once confirmed valid.
     */
    private function assertDateFormat(mixed $value, string $field): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$value)) {
            throw new BadRequestException(sprintf('%s must be YYYY-MM-DD.', $field));
        }

        return (string)$value;
    }

    private const MONTH_LABELS = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun',
        7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec',
    ];

    /**
     * GET /api/finance/seasonality[?year=YYYY]  (Manager only; old path /api/reports/monthly-summary)
     *
     * Seasonality, two ways, one year at a time (defaults to current year):
     * - `count` — non-cancelled reservations by the month of their check-in
     *   date (how busy the property was).
     * - `revenue` — collected in the month (Collections, the same definition
     *   as every other report).
     * One query per bucket per month (rather than a `GROUP BY MONTH(...)`)
     * to sidestep the ONLY_FULL_GROUP_BY divergence between local MariaDB and
     * prod MySQL 8 (see CLAUDE.md) — the same pattern adminDashboard() uses.
     */
    public function seasonality(): void
    {
        $this->authorize(Permissions::FINANCE_ANALYTICS_VIEW, 'Only a Manager can view seasonality.');
        $propertyId = (int)$this->effectivePropertyId();

        $year = (string)($this->request->getQuery('year') ?: BusinessTime::now()->format('Y'));
        if (!preg_match('/^\d{4}$/', $year)) {
            throw new BadRequestException('year must be a 4-digit number.');
        }
        $year = (int)$year;

        $reservations = $this->fetchTable('Reservations');
        $money = $this->money($propertyId);
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            [$from, $to] = $this->monthBounds($year, $m);

            // check_in is already a local date, so it's bucketed by the plain
            // calendar month; only the timestamp columns below need converting.
            $firstDay = sprintf('%04d-%02d-01', $year, $m);
            $nextFirstDay = $m === 12 ? sprintf('%04d-01-01', $year + 1) : sprintf('%04d-%02d-01', $year, $m + 1);
            $count = $reservations->find()
                ->where([
                    'property_id' => $propertyId,
                    'status NOT IN' => ReservationsTable::NEVER_STAYED,
                    'check_in >=' => $firstDay,
                    'check_in <' => $nextFirstDay,
                ])
                ->count();

            $figures = $money->figures($from, $to);
            $months[] = [
                'month' => $m,
                'label' => self::MONTH_LABELS[$m],
                'count' => $count,
                // Net Collected (cash in less cash out), with its parts.
                'revenue' => $figures['net'],
                'collected' => $figures['collected']['total'],
                'refunded' => $figures['refunded']['total'],
            ];
        }

        $this->set('report', ['year' => $year, 'months' => $months]);
        $this->viewBuilder()->setOption('serialize', ['report']);
    }
}
