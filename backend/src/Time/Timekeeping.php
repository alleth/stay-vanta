<?php
declare(strict_types=1);

namespace App\Time;

use App\Model\BusinessTime;
use App\Model\Table\TimeEntriesTable;
use App\Model\Table\TimesheetsTable;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Throwable;

/**
 * Rules the time-keeping writes share (Time keeping T1; contract:
 * specs/timekeeping-t1-contract.md): who belongs to a property on which days,
 * which periods are frozen, whether two entries overlap, and a timesheet's
 * totals. Everything here reads; the callers hold the locks (the person's
 * `users` row first, then the entry or timesheet).
 */
final class Timekeeping
{
    /** No single entry is longer than this (Q5). */
    public const MAX_ENTRY_MINUTES = 24 * 60;

    /**
     * Take the lock every time-keeping write takes first: the person's own
     * `users` row (lock order, contract 2a).
     */
    public static function lockPerson(int $userId): void
    {
        TableRegistry::getTableLocator()->get('Users')->find()->select(['Users.id'])
            ->where(['Users.id' => $userId])->epilog('FOR UPDATE')->firstOrFail();
    }

    /**
     * A time sent by a client: ISO 8601 with a timezone (`Z` or an offset),
     * as a UTC DateTime; null when it isn't one.
     */
    public static function parseMoment(mixed $value): ?DateTime
    {
        if (
            !is_string($value)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})\z/', $value)
        ) {
            return null;
        }
        try {
            return DateTime::parse($value)->setTimezone('UTC');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether the person has a membership at the property covering the hotel
     * day (a leaver's last days still count, contract 2a).
     */
    public static function memberOn(int $propertyId, int $userId, string $day): bool
    {
        return self::memberDuring($propertyId, $userId, $day, $day);
    }

    /**
     * Whether any membership of the person at the property overlaps the days
     * `$start`..`$end` (hotel days, inclusive).
     */
    public static function memberDuring(int $propertyId, int $userId, string $start, string $end): bool
    {
        return in_array($userId, self::membersDuring($propertyId, $start, $end, $userId), true);
    }

    /**
     * Ids of the people with a membership at the property overlapping the
     * hotel days `$start`..`$end`, leavers included.
     *
     * @return list<int>
     */
    public static function membersDuring(int $propertyId, string $start, string $end, ?int $userId = null): array
    {
        $query = TableRegistry::getTableLocator()->get('PropertyMemberships')->find()
            ->select(['user_id'])
            ->where([
                'property_id' => $propertyId,
                'started_at <' => BusinessTime::endOf($end),
                'OR' => [
                    'ended_at IS' => null,
                    'ended_at >=' => BusinessTime::startOf($start),
                ],
            ]);
        if ($userId !== null) {
            $query->where(['user_id' => $userId]);
        }

        return array_values(array_unique(
            $query->all()->map(fn($m) => (int)$m->user_id)->toList(),
        ));
    }

    /**
     * The submitted or approved timesheet holding a day for the person, if
     * any: it freezes that day's entries. `$lock` takes the row `FOR UPDATE`.
     */
    public static function frozenBy(int $propertyId, int $userId, string $day, bool $lock = false): ?EntityInterface
    {
        $query = TableRegistry::getTableLocator()->get('Timesheets')->find()->where([
            'property_id' => $propertyId,
            'user_id' => $userId,
            'status IN' => TimesheetsTable::FROZEN,
            'period_start <=' => $day,
            'period_end >=' => $day,
        ]);
        if ($lock) {
            $query->epilog('FOR UPDATE');
        }

        return $query->first();
    }

    /**
     * Whether the person has another live entry (any property) overlapping
     * `[$in, $out)`; an open entry runs on without end. `$out` null: the
     * candidate itself is open.
     */
    public static function overlaps(int $userId, DateTime $in, ?DateTime $out, ?int $exceptEntryId = null): bool
    {
        $query = TableRegistry::getTableLocator()->get('TimeEntries')->find()
            ->select(['id'])
            ->where([
                'user_id' => $userId,
                'status !=' => TimeEntriesTable::VOIDED,
                'OR' => [
                    'clocked_out_at IS' => null,
                    'clocked_out_at >' => $in->format('Y-m-d H:i:s'),
                ],
            ]);
        if ($out !== null) {
            $query->where(['clocked_in_at <' => $out->format('Y-m-d H:i:s')]);
        }
        if ($exceptEntryId !== null) {
            $query->where(['id !=' => $exceptEntryId]);
        }

        return $query->first() !== null;
    }

    /**
     * The timesheet status holding each entry's day: entry id => submitted |
     * approved | reopened, or null when its period has no timesheet row.
     *
     * @param list<\Cake\Datasource\EntityInterface> $entries Entries of one property.
     * @return array<int, string|null>
     */
    public static function statusesOf(array $entries): array
    {
        $map = [];
        if ($entries === []) {
            return $map;
        }
        $days = array_map(fn($e) => $e->get('business_date')->format('Y-m-d'), $entries);
        $sheets = TableRegistry::getTableLocator()->get('Timesheets')->find()->where([
            'property_id' => $entries[0]->get('property_id'),
            'user_id IN' => array_values(array_unique(array_map(fn($e) => (int)$e->get('user_id'), $entries))),
            'period_start <=' => max($days),
            'period_end >=' => min($days),
        ])->all()->toList();
        foreach ($entries as $i => $entry) {
            $day = $days[$i];
            $map[(int)$entry->get('id')] = null;
            foreach ($sheets as $sheet) {
                if (
                    (int)$sheet->get('user_id') === (int)$entry->get('user_id')
                    && $sheet->get('period_start')->format('Y-m-d') <= $day
                    && $sheet->get('period_end')->format('Y-m-d') >= $day
                ) {
                    $map[(int)$entry->get('id')] = (string)$sheet->get('status');
                }
            }
        }

        return $map;
    }

    /**
     * The totals of a set of entries (voided ones are skipped): worked minutes
     * (an open entry counts to `$now`), paid and unpaid break minutes, the
     * entry count and how many are still open.
     *
     * @param iterable<\Cake\Datasource\EntityInterface> $entries Entries with their `breaks`.
     * @return array{worked: int, paid_break: int, unpaid_break: int, count: int, open: int}
     */
    public static function totals(iterable $entries, DateTime $now): array
    {
        $totals = ['worked' => 0, 'paid_break' => 0, 'unpaid_break' => 0, 'count' => 0, 'open' => 0];
        foreach ($entries as $entry) {
            if ($entry->get('status') === TimeEntriesTable::VOIDED) {
                continue;
            }
            $shape = TimeEntriesTable::present($entry, null, $now);
            $totals['count']++;
            $totals['open'] += $entry->get('status') === TimeEntriesTable::OPEN ? 1 : 0;
            $totals['worked'] += $shape['minutes']['worked'];
            $totals['unpaid_break'] += $shape['minutes']['unpaid_break'];
            foreach ((array)$entry->get('breaks') as $break) {
                if ($break->get('voided_at') !== null || !$break->get('paid')) {
                    continue;
                }
                $started = TimeEntriesTable::moment($break->get('started_at'));
                $ended = TimeEntriesTable::moment($break->get('ended_at')) ?? $now;
                $totals['paid_break'] += TimeEntriesTable::minutesBetween($started, $ended);
            }
        }

        return $totals;
    }
}
