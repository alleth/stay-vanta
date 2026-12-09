<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;

/**
 * Housekeeping ledger (Rooms R1, contract specs/rooms-housekeeping-contract.md):
 * every step of a cleaning task, with who, when and (for a send-back or a
 * void) why. Only the exceptions reach Operations → Activity; the routine
 * steps are in the task's history.
 */
class HousekeepingEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** A check-out opened a Dirty task. */
    public const TASK_CREATED = 'task_created';
    /** The task was given to someone (or taken). */
    public const ASSIGNED = 'assigned';
    /** Cleaning began (an optional step). */
    public const STARTED = 'started';
    /** The room was cleaned. */
    public const MARKED_CLEAN = 'marked_clean';
    /** Someone other than the cleaner passed the room. */
    public const INSPECTED = 'inspected';
    /** A failed inspection: back to Dirty, with the reason. */
    public const SENT_BACK = 'sent_back';
    /** The task no longer applies. */
    public const VOIDED = 'voided';

    /** A guest stayed and checked out again: a Cleaned or In progress task is Dirty again. */
    public const RESET_BY_CHECKOUT = 'reset_by_checkout';

    public const TYPES = [
        self::TASK_CREATED,
        self::ASSIGNED,
        self::STARTED,
        self::MARKED_CLEAN,
        self::INSPECTED,
        self::SENT_BACK,
        self::VOIDED,
        self::RESET_BY_CHECKOUT,
    ];

    public const REQUIRES_REASON = [self::SENT_BACK, self::VOIDED];

    public const REASON_GRACE = [];

    /** Exceptions only: routine steps stay out of the Activity feed. */
    public const FEED_TYPES = [self::SENT_BACK, self::VOIDED];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('housekeeping_events');
        $this->addBehavior('EventLedger', [
            'subjectKey' => 'task_id',
            'subjectType' => 'housekeeping_task',
            'indexTypes' => self::FEED_TYPES,
        ]);
    }

    /**
     * The task as it stood: ids and the room's number.
     *
     * @param \Cake\Datasource\EntityInterface $task A housekeeping task.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $task): array
    {
        $room = TableRegistry::getTableLocator()->get('Rooms')->find()->select(['room_number'])
            ->where(['id' => $task->get('room_id')])->first();

        return [
            'task_id' => (int)$task->get('id'),
            'room_id' => (int)$task->get('room_id'),
            'room_number' => $room?->get('room_number'),
        ];
    }
}
