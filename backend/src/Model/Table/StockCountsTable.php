<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * A stock count (Inventory, contract specs/stock-counts-contract.md): checking
 * what is on the shelf against what the system says. A count never writes a
 * quantity (C1): an approval posts one stock movement per variance through
 * StockMovementsTable::record().
 *
 * open → submitted → approved, or void; a rejection returns a submitted count
 * to open (C7). One open or submitted count per property (C5, the unique
 * `open_property_id`). Written only by StockCountsController, under a lock on
 * the count row (C10), with a `stock_count_events` row in the same
 * transaction. Never deleted.
 */
class StockCountsTable extends Table
{
    public const OPEN = 'open';
    public const SUBMITTED = 'submitted';
    public const APPROVED = 'approved';
    public const VOID = 'void';

    public const STATUSES = [self::OPEN, self::SUBMITTED, self::APPROVED, self::VOID];

    /** Statuses of a count still in progress: it holds the property's one slot. */
    public const IN_PROGRESS = [self::OPEN, self::SUBMITTED];

    /** Reason categories for a variance (C8); `other` needs words. */
    public const DAMAGED = 'damaged';
    public const EXPIRED = 'expired';
    public const SPOILED = 'spoiled';
    public const LOST = 'lost';
    public const FOUND = 'found';
    public const MISCOUNT = 'miscount';
    public const OTHER = 'other';

    public const REASON_CATEGORIES = [
        self::DAMAGED,
        self::EXPIRED,
        self::SPOILED,
        self::LOST,
        self::FOUND,
        self::MISCOUNT,
        self::OTHER,
    ];

    /** The reference stored on the stock movement an approval posts. */
    public const REFERENCE_TYPE = 'stock_count';

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('stock_counts');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Counts waiting to be approved and the oldest open one, for Operations
     * (display only).
     *
     * @return array{to_approve: int, open_since: ?\Cake\I18n\DateTime}
     */
    public function attention(int $propertyId): array
    {
        $to = $this->find()->where(['property_id' => $propertyId, 'status' => self::SUBMITTED])->count();
        $open = $this->find()->select(['started_at'])
            ->where(['property_id' => $propertyId, 'status IN' => self::IN_PROGRESS])
            ->orderBy(['started_at' => 'ASC'])->first();

        return ['to_approve' => $to, 'open_since' => $open?->started_at];
    }
}
