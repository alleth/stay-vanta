<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;

/**
 * Work order ledger (Rooms R2, contract specs/rooms-housekeeping-contract.md):
 * every step of a repair or problem report, with who, when and (for a void or
 * a reopening) why. Only the exceptions reach Operations → Activity.
 */
class WorkOrderEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** A problem was reported. */
    public const REPORTED = 'reported';
    /** An urgent problem was reported (its own type, so the feed can index by type). */
    public const REPORTED_URGENT = 'reported_urgent';
    /** The work order was given to someone. */
    public const ASSIGNED = 'assigned';
    /** The work began. */
    public const STARTED = 'started';
    /** Title, priority or description changed (before and after). */
    public const UPDATED = 'updated';
    /** The work is done. */
    public const COMPLETED = 'completed';
    /** The work order no longer applies. */
    public const VOIDED = 'voided';
    /** A finished or voided work order is open again. */
    public const REOPENED = 'reopened';
    /** The room's service status was changed from the work order. */
    public const ROOM_LINKED = 'room_linked';

    public const TYPES = [
        self::REPORTED,
        self::REPORTED_URGENT,
        self::ASSIGNED,
        self::STARTED,
        self::UPDATED,
        self::COMPLETED,
        self::VOIDED,
        self::REOPENED,
        self::ROOM_LINKED,
    ];

    public const REQUIRES_REASON = [self::VOIDED, self::REOPENED];

    public const REASON_GRACE = [];

    /** Exceptions only: routine steps stay out of the Activity feed. */
    public const FEED_TYPES = [self::REPORTED_URGENT, self::VOIDED, self::REOPENED, self::ROOM_LINKED];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('work_order_events');
        $this->addBehavior('EventLedger', [
            'subjectKey' => 'work_order_id',
            'subjectType' => 'work_order',
            'indexTypes' => self::FEED_TYPES,
        ]);
    }

    /**
     * The work order as it stood: ids, the room's number, the title.
     *
     * @param \Cake\Datasource\EntityInterface $order A work order.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $order): array
    {
        $number = null;
        if ($order->get('room_id') !== null) {
            $room = TableRegistry::getTableLocator()->get('Rooms')->find()->select(['room_number'])
                ->where(['id' => $order->get('room_id')])->first();
            $number = $room?->get('room_number');
        }

        return [
            'work_order_id' => (int)$order->get('id'),
            'room_id' => $order->get('room_id') !== null ? (int)$order->get('room_id') : null,
            'room_number' => $number,
            'location' => $order->get('location'),
            'title' => $order->get('title'),
            'priority' => $order->get('priority'),
        ];
    }
}
