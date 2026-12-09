<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;

/**
 * Time keeping ledger (Time keeping T1, contract: specs/timekeeping-t1-contract.md):
 * every clock-in, break and clock-out, with who, when and the request. Subject
 * `time_entry_id`; `staff_id` is the person the entry is about (a real column,
 * so a person's history can be listed). Written under a lock on the person's
 * `users` row, then the entry. Clock noise stays out of the Activity feed; the
 * Time screens show it.
 */
class TimeEntryEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** A person started an entry; the time is the server's. */
    public const CLOCKED_IN = 'clocked_in';
    /** A break began (`changes.break_id`). */
    public const BREAK_STARTED = 'break_started';
    /** A break ended (`changes.break_id`). */
    public const BREAK_ENDED = 'break_ended';
    /** An entry was closed at the server's time. */
    public const CLOCKED_OUT = 'clocked_out';

    public const TYPES = [
        self::CLOCKED_IN,
        self::BREAK_STARTED,
        self::BREAK_ENDED,
        self::CLOCKED_OUT,
    ];

    public const REQUIRES_REASON = [];

    public const REASON_GRACE = [];

    /** Clock events are not Activity feed lines. */
    public const FEED_TYPES = [];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('time_entry_events');
        $this->addBehavior('EventLedger', [
            'subjectKey' => 'time_entry_id',
            'subjectType' => 'time_entry',
            'indexTypes' => self::FEED_TYPES,
        ]);
    }

    /**
     * The entry as it stood: ids and the hotel day (the person's name is added by the caller).
     *
     * @param \Cake\Datasource\EntityInterface $entry A time entry.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $entry): array
    {
        $day = $entry->get('business_date');

        return [
            'time_entry_id' => (int)$entry->get('id'),
            'staff_id' => (int)$entry->get('user_id'),
            'business_date' => $day instanceof \DateTimeInterface ? $day->format('Y-m-d') : $day,
        ];
    }
}
