<?php
declare(strict_types=1);

namespace App\Time;

use Cake\ORM\TableRegistry;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A property's pay periods (Time keeping T1, K2/K3): computed from its
 * schedule rows, never stored. A schedule is one of
 * - semi_monthly: periods end on `cutoff_1` and `cutoff_2` (1-31; a cut-off past
 *   the month's length is the month's last day) and begin the day after the
 *   previous cut-off;
 * - monthly: ends on `cutoff_1`;
 * - weekly: starts on `week_start` (0 Sunday to 6);
 * - biweekly: 14-day periods counted from `anchor_date`.
 * A row applies from its `effective_from` (null = from the beginning); where
 * several rows share the latest `effective_from` the highest id wins. A new
 * schedule starts at the next period, so periods are clipped at the change.
 * All dates are hotel days, written Y-m-d.
 */
final class PayPeriods
{
    /**
     * @param list<array<string, mixed>> $schedules Rows: id, period_type, cutoff_1, cutoff_2, week_start,
     *   anchor_date, effective_from (dates as Y-m-d or null).
     */
    public function __construct(private array $schedules)
    {
    }

    /**
     * The property's schedules.
     */
    public static function of(int $propertyId): self
    {
        $rows = TableRegistry::getTableLocator()->get('PayPeriodSchedules')->find()
            ->where(['property_id' => $propertyId])->orderBy(['id' => 'ASC'])->all();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => (int)$row->id,
                'period_type' => (string)$row->period_type,
                'cutoff_1' => $row->cutoff_1 === null ? null : (int)$row->cutoff_1,
                'cutoff_2' => $row->cutoff_2 === null ? null : (int)$row->cutoff_2,
                'week_start' => $row->week_start === null ? null : (int)$row->week_start,
                'anchor_date' => $row->anchor_date?->format('Y-m-d'),
                'effective_from' => $row->effective_from?->format('Y-m-d'),
            ];
        }

        return new self($list);
    }

    /**
     * Whether any schedule has been set.
     */
    public function configured(): bool
    {
        return $this->schedules !== [];
    }

    /**
     * The schedule that cuts a day: the latest `effective_from` on or before
     * it, the highest id among equals.
     *
     * @return array<string, mixed>|null
     */
    public function inForce(string $day): ?array
    {
        $best = null;
        foreach ($this->schedules as $row) {
            $from = $row['effective_from'] ?? null;
            if ($from !== null && $from > $day) {
                continue;
            }
            if ($best === null || $this->after($row, $best)) {
                $best = $row;
            }
        }

        return $best;
    }

    /**
     * The schedule that starts after today (the latest one added), or null.
     *
     * @return array<string, mixed>|null
     */
    public function pending(string $today): ?array
    {
        $best = null;
        foreach ($this->schedules as $row) {
            $from = $row['effective_from'] ?? null;
            if ($from !== null && $from > $today && ($best === null || $row['id'] > $best['id'])) {
                $best = $row;
            }
        }

        return $best;
    }

    /**
     * The first day a schedule saved today applies from: the day after the end
     * of the period that holds today. Null when no schedule exists yet (the
     * first one applies from the beginning).
     */
    public function nextStart(string $today): ?string
    {
        $period = $this->periodContaining($today);

        return $period === null ? null : self::shift($period['end'], 1);
    }

    /**
     * The period that holds a day, or null when no schedule applies to it.
     *
     * @return array{start: string, end: string, schedule_effective_from: string|null}|null
     */
    public function periodContaining(string $day): ?array
    {
        $schedule = $this->inForce($day);
        if ($schedule === null) {
            return null;
        }
        [$start, $end] = self::cut($schedule, $day);
        $from = $schedule['effective_from'] ?? null;
        if ($from !== null && $start < $from) {
            $start = $from;
        }
        foreach ($this->schedules as $row) {
            $next = $row['effective_from'] ?? null;
            if ($next !== null && $next > $day && self::shift($next, -1) < $end) {
                $end = self::shift($next, -1);
            }
        }

        return ['start' => $start, 'end' => $end, 'schedule_effective_from' => $from];
    }

    /**
     * Every period that overlaps a range, oldest first.
     *
     * @return list<array{start: string, end: string, schedule_effective_from: string|null}>
     */
    public function between(string $from, string $to, int $limit = 24): array
    {
        $periods = [];
        $day = $from;
        while ($day <= $to) {
            $period = $this->periodContaining($day);
            if ($period === null) {
                break;
            }
            $periods[] = $period;
            if (count($periods) > $limit) {
                break;
            }
            $day = self::shift($period['end'], 1);
        }

        return $periods;
    }

    /**
     * Whether two schedules cut periods the same way.
     *
     * @param array<string, mixed> $a A schedule.
     * @param array<string, mixed> $b Another.
     */
    public static function same(array $a, array $b): bool
    {
        return self::shape($a) === self::shape($b);
    }

    /**
     * The fields that matter for a type, the rest null.
     *
     * @param array<string, mixed> $schedule A schedule.
     * @return array<string, mixed>
     */
    public static function shape(array $schedule): array
    {
        $type = $schedule['period_type'];

        return [
            'period_type' => $type,
            'cutoff_1' => in_array($type, ['semi_monthly', 'monthly'], true) ? ($schedule['cutoff_1'] ?? null) : null,
            'cutoff_2' => $type === 'semi_monthly' ? ($schedule['cutoff_2'] ?? null) : null,
            'week_start' => $type === 'weekly' ? ($schedule['week_start'] ?? null) : null,
            'anchor_date' => $type === 'biweekly' ? ($schedule['anchor_date'] ?? null) : null,
        ];
    }

    /**
     * The day's period by the schedule alone (no clipping).
     *
     * @param array<string, mixed> $s A schedule.
     * @return array{0: string, 1: string} Start and end.
     */
    private static function cut(array $s, string $day): array
    {
        switch ($s['period_type']) {
            case 'weekly':
                $offset = (self::weekday($day) - (int)$s['week_start'] + 7) % 7;
                $start = self::shift($day, -$offset);

                return [$start, self::shift($start, 6)];
            case 'biweekly':
                $gap = self::days($day) - self::days((string)$s['anchor_date']);
                $start = self::shift((string)$s['anchor_date'], (int)floor($gap / 14) * 14);

                return [$start, self::shift($start, 13)];
        }

        $cutoffs = $s['period_type'] === 'monthly' ? [(int)$s['cutoff_1']] : [(int)$s['cutoff_1'], (int)$s['cutoff_2']];
        $dates = [];
        foreach ([-1, 0, 1] as $step) {
            $month = self::monthOf($day, $step);
            foreach ($cutoffs as $cutoff) {
                $dates[] = self::clamped($month, $cutoff);
            }
        }
        sort($dates);
        $dates = array_values(array_unique($dates));
        $end = null;
        $previous = null;
        foreach ($dates as $date) {
            if ($date >= $day) {
                $end = $date;
                break;
            }
            $previous = $date;
        }

        return [self::shift((string)$previous, 1), (string)$end];
    }

    /**
     * Whether a row was added after another (later start, else higher id).
     *
     * @param array<string, mixed> $row A row.
     * @param array<string, mixed> $other Another.
     */
    private function after(array $row, array $other): bool
    {
        $a = $row['effective_from'] ?? '';
        $b = $other['effective_from'] ?? '';

        return $a > $b || ($a === $b && $row['id'] > $other['id']);
    }

    /**
     * "Y-m" of the month `$step` months from a day's.
     */
    private static function monthOf(string $day, int $step): string
    {
        return self::date($day)->modify('first day of this month')->modify(sprintf('%+d months', $step))->format('Y-m');
    }

    /**
     * The `$cutoff`th of a month, or its last day when it is shorter.
     */
    private static function clamped(string $month, int $cutoff): string
    {
        $last = (int)(new DateTimeImmutable($month . '-01', new DateTimeZone('UTC')))->format('t');

        return sprintf('%s-%02d', $month, min($cutoff, $last));
    }

    /**
     * A hotel day as a date in UTC (plain calendar arithmetic).
     */
    private static function date(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day, new DateTimeZone('UTC'));
    }

    /**
     * The day `$days` days after (or, negative, before) another.
     */
    private static function shift(string $day, int $days): string
    {
        return self::date($day)->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * 0 (Sunday) to 6 for a day.
     */
    private static function weekday(string $day): int
    {
        return (int)self::date($day)->format('w');
    }

    /**
     * A day as a count of days since 1970-01-01.
     */
    private static function days(string $day): int
    {
        return intdiv(self::date($day)->getTimestamp(), 86400);
    }
}
