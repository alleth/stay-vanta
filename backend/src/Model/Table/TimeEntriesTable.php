<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\BusinessTime;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Table;

/**
 * A person's worked stretch at a property (Time keeping T1, Staff): clock-in
 * to clock-out, with its breaks. One writer: the time controllers, each change
 * under a lock on the person's `users` row and then the entry, with a
 * `time_entry_events` row in the same transaction. Entries are never deleted.
 */
class TimeEntriesTable extends Table
{
    public const OPEN = 'open';
    public const CLOSED = 'closed';
    public const VOIDED = 'voided';

    public const ORIGIN_CLOCK = 'clock';
    public const ORIGIN_MANAGER = 'manager';

    /** An open entry is flagged once it has been open this many minutes (K5). */
    public const OPEN_PAST_DAY_MINUTES = 16 * 60;

    /** A person may clock out their own entry until it has been open this long (Q-B). */
    public const SELF_CLOSE_MINUTES = 24 * 60;

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('time_entries');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->hasMany('Breaks', [
            'className' => 'TimeBreaks',
            'foreignKey' => 'time_entry_id',
            'sort' => ['Breaks.started_at' => 'ASC', 'Breaks.id' => 'ASC'],
        ]);
    }

    /**
     * The hotel's day of a moment (K6: an entry belongs to its clock-in's day).
     */
    public static function businessDateOf(DateTime $moment): string
    {
        return $moment->setTimezone(BusinessTime::timezone())->format('Y-m-d');
    }

    /**
     * Whole minutes from `$from` to `$to`, never negative.
     */
    public static function minutesBetween(DateTime $from, DateTime $to): int
    {
        return max(0, intdiv($to->getTimestamp() - $from->getTimestamp(), 60));
    }

    /**
     * A stored datetime value as a DateTime (null stays null).
     */
    public static function moment(mixed $value): ?DateTime
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof DateTime ? $value : DateTime::parse((string)$value);
    }

    /**
     * A moment as the API writes it: UTC, ISO 8601.
     */
    public static function iso(?DateTime $moment): ?string
    {
        return $moment?->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The entry as the API answers it (contract section 5). An open entry or
     * break counts up to `$now`; `worked` is the elapsed time less the breaks
     * taken unpaid. `$entry` has its `breaks` loaded.
     *
     * @param \Cake\Datasource\EntityInterface $entry A time entry with `breaks`.
     * @param string|null $userName The person's name.
     * @param \Cake\I18n\DateTime $now The moment open stretches are counted to.
     * @param string|null $timesheetStatus The status of the timesheet holding its day (null: none).
     * @return array<string, mixed>
     */
    public static function present(
        EntityInterface $entry,
        ?string $userName,
        DateTime $now,
        ?string $timesheetStatus = null,
    ): array {
        $in = self::moment($entry->get('clocked_in_at')) ?? $now;
        $out = self::moment($entry->get('clocked_out_at'));
        $end = $out ?? $now;
        $elapsed = self::minutesBetween($in, $end);
        $unpaid = 0;
        $breaks = [];
        foreach ((array)$entry->get('breaks') as $break) {
            $voided = $break->get('voided_at') !== null;
            $started = self::moment($break->get('started_at')) ?? $now;
            $ended = self::moment($break->get('ended_at'));
            if (!$voided && !$break->get('paid')) {
                $unpaid += self::minutesBetween($started, $ended ?? $end);
            }
            $breaks[] = [
                'id' => (int)$break->get('id'),
                'started_at' => self::iso($started),
                'ended_at' => self::iso($ended),
                'paid' => (bool)$break->get('paid'),
                'voided' => $voided,
            ];
        }
        $status = (string)$entry->get('status');

        return [
            'id' => (int)$entry->get('id'),
            'user_id' => (int)$entry->get('user_id'),
            'user_name' => $userName,
            'business_date' => $entry->get('business_date')->format('Y-m-d'),
            'clocked_in_at' => self::iso($in),
            'clocked_out_at' => self::iso($out),
            'status' => $status,
            'origin' => $entry->get('origin'),
            'version' => (int)$entry->get('version'),
            'minutes' => ['elapsed' => $elapsed, 'unpaid_break' => $unpaid, 'worked' => max(0, $elapsed - $unpaid)],
            'open_past_day' => $status === self::OPEN && $elapsed >= self::OPEN_PAST_DAY_MINUTES,
            'breaks' => $breaks,
            'timesheet_status' => $timesheetStatus,
        ];
    }
}
