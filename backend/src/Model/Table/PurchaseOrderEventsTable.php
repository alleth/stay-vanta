<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;

/**
 * Purchase order ledger (Inventory, Purchasing A3, contract
 * specs/purchasing-contract.md draft 2): every step of an order, with who,
 * when and (for a rejection, a cancellation or a short close) why. The
 * decisions and receipts reach Operations → Activity; the routine steps are
 * in the order's history. The stock a receipt brings in is written as
 * ordinary `stock_movements` rows that point back to the order line.
 */
class PurchaseOrderEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** A draft was created (`copied_from` when copied from a rejected order). */
    public const CREATED = 'created';
    /** A draft's supplier, date, note or lines changed. */
    public const EDITED = 'edited';
    /** The draft was handed over for approval. */
    public const SUBMITTED = 'submitted';
    /** The submitter took it back to draft before a decision. */
    public const RECALLED = 'recalled';
    /** The order may now be received; its lines are frozen. */
    public const APPROVED = 'approved';
    /** The approver turned it down. */
    public const REJECTED = 'rejected';
    /** The order was called off before anything arrived. */
    public const CANCELLED = 'cancelled';
    /** Goods arrived and were put into stock. */
    public const RECEIVED = 'received';
    /** The order was ended with some lines short. */
    public const CLOSED_SHORT = 'closed_short';

    public const TYPES = [
        self::CREATED,
        self::EDITED,
        self::SUBMITTED,
        self::RECALLED,
        self::APPROVED,
        self::REJECTED,
        self::CANCELLED,
        self::RECEIVED,
        self::CLOSED_SHORT,
    ];

    public const REQUIRES_REASON = [self::REJECTED, self::CANCELLED, self::CLOSED_SHORT];

    public const REASON_GRACE = [];

    /** The decisions and receipts; the routine steps stay out of the Activity feed. */
    public const FEED_TYPES = [self::APPROVED, self::REJECTED, self::CANCELLED, self::RECEIVED, self::CLOSED_SHORT];

    /** The steps that make a person the order's preparer (P5): they cannot approve it. */
    public const PREPARED = [self::CREATED, self::EDITED, self::SUBMITTED];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('purchase_order_events');
        $this->addBehavior('EventLedger', [
            'subjectKey' => 'purchase_order_id',
            'subjectType' => 'purchase_order',
            'indexTypes' => self::FEED_TYPES,
        ]);
    }

    /**
     * The order as it stood: its id, number and supplier id. Names stay out:
     * the feed reads current display names.
     *
     * @param \Cake\Datasource\EntityInterface $order A purchase order.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $order): array
    {
        return [
            'purchase_order_id' => (int)$order->get('id'),
            'number' => (int)$order->get('number'),
            'supplier_id' => (int)$order->get('supplier_id'),
            'created_by' => (int)$order->get('created_by'),
        ];
    }
}
