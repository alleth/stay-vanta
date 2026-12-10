<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;

/**
 * Deposit ledger (Reservation Types phase 2): who received, applied, refunded,
 * retained or moved each deposit, recorded by DepositsTable in the same
 * transaction as the change, with its lock taken first (catalog:
 * docs/EVENTS.md).
 *
 * `amount` is signed like invoice_events: positive when money came in or a
 * held amount was kept, applied or moved; negative when money went back.
 * Only `received` is cash in and only the refund types are cash out
 * (Collections); applying, retaining and transferring move no money.
 */
class DepositEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** Money taken: cash in, on the day it was received. */
    public const RECEIVED = 'received';
    /** Put against the guest's invoice when the room charge posts; no money moves. */
    public const APPLIED = 'applied';
    /** The share given back when the reservation is cancelled: cash out. */
    public const REFUNDED_ON_CANCEL = 'refunded_on_cancel';
    /** The share kept after a cancellation; no money moves. */
    public const RETAINED = 'retained';
    /** Moved to another reservation (Rebook); no money moves. */
    public const TRANSFERRED = 'transferred';
    /** A Manager gave money back (a retained deposit, or one recorded by mistake): cash out. */
    public const REFUNDED = 'refunded';

    /** A wrong entry cancelled by a Manager (G8): it counts on no day, and no money moved. */
    public const VOIDED = 'voided';

    /** An applied deposit moved from a voided invoice to its replacement (Void & Reissue): no money moves. */
    public const REAPPLIED = 'reapplied';

    /** Cash out: what Collections counts as Refunded. */
    public const REFUND_TYPES = [self::REFUNDED_ON_CANCEL, self::REFUNDED];

    public const TYPES = [
        self::RECEIVED,
        self::APPLIED,
        self::REFUNDED_ON_CANCEL,
        self::RETAINED,
        self::TRANSFERRED,
        self::REAPPLIED,
        self::REFUNDED,
        self::VOIDED,
    ];

    public const REQUIRES_REASON = [self::REFUNDED, self::VOIDED];

    public const REASON_GRACE = [];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('deposit_events');
        $this->addBehavior('EventLedger', ['subjectKey' => 'deposit_id', 'subjectType' => 'deposit']);
    }

    /**
     * The deposit as it stood: amount, state, reservation, and the guest by id
     * and display name only (no contact details).
     *
     * @param \Cake\Datasource\EntityInterface $deposit A deposit.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $deposit): array
    {
        $guest = null;
        if ($deposit->get('guest_id')) {
            $guest = TableRegistry::getTableLocator()->get('Guests')->find()->select(['full_name'])
                ->where(['id' => $deposit->get('guest_id')])->first();
        }

        return [
            'guest_id' => $deposit->get('guest_id'),
            'guest_name' => $guest?->get('full_name'),
            'reservation_id' => $deposit->get('reservation_id'),
            'state' => $deposit->get('state'),
            'amount' => round((float)$deposit->get('amount'), 2),
            'method' => $deposit->get('method'),
        ];
    }
}
