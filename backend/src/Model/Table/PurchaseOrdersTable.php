<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * A purchase order (Inventory, Purchasing A3, contract
 * specs/purchasing-contract.md draft 2): deciding to buy, getting that
 * approved, and receiving the goods. Quantities only: no price, no total, no
 * payable (Q1). A receipt never writes a quantity (P10): it posts one stock
 * movement per line through StockMovementsTable::record().
 *
 * draft → submitted → approved → received, or closed (short, with a reason);
 * a submitted order may be recalled to draft by its submitter, or rejected
 * (then copied into a new draft, never reopened); cancelled before anything
 * is received (P4, P6, P11). Written only by PurchaseOrdersController, under
 * a lock on the order row, with a `purchase_order_events` row in the same
 * transaction. Never deleted.
 */
class PurchaseOrdersTable extends Table
{
    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const APPROVED = 'approved';
    public const RECEIVED = 'received';
    public const CLOSED = 'closed';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::DRAFT,
        self::SUBMITTED,
        self::APPROVED,
        self::RECEIVED,
        self::CLOSED,
        self::REJECTED,
        self::CANCELLED,
    ];

    /** Orders that are neither finished nor ended. */
    public const OPEN = [self::DRAFT, self::SUBMITTED, self::APPROVED];

    /** The reference stored on the stock movement a receipt posts. */
    public const REFERENCE_TYPE = 'purchase_order_line';

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('purchase_orders');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * "Purchase order 000123" (P2; never "PO").
     */
    public static function label(int $number): string
    {
        return 'Purchase order ' . str_pad((string)$number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Orders waiting for approval and orders approved but not fully received,
     * with the earliest expected date among the latter, for Operations
     * (display only).
     *
     * @return array{to_approve: int, awaiting: int, oldest_expected_on: ?\Cake\I18n\Date}
     */
    public function attention(int $propertyId): array
    {
        $to = $this->find()->where(['property_id' => $propertyId, 'status' => self::SUBMITTED])->count();
        $awaiting = $this->find()->where(['property_id' => $propertyId, 'status' => self::APPROVED])->count();
        $oldest = $this->find()->select(['expected_on'])
            ->where(['property_id' => $propertyId, 'status' => self::APPROVED, 'expected_on IS NOT' => null])
            ->orderBy(['expected_on' => 'ASC'])->first();

        return ['to_approve' => $to, 'awaiting' => $awaiting, 'oldest_expected_on' => $oldest?->expected_on];
    }
}
