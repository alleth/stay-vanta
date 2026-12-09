<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;

/**
 * Stock count ledger (Inventory, contract specs/stock-counts-contract.md):
 * every step of a count, with who, when and (for a rejection or a void) why.
 * Only the exceptions reach Operations → Activity (a rejected count, a count
 * approved, a voided one); the routine steps are in the count's history. The
 * stock an approval changes is written as ordinary `stock_movements` rows that
 * point back to the count line.
 */
class StockCountEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** A count was started and its lines made. */
    public const STARTED = 'started';
    /** A line was counted or its count changed (routine). */
    public const LINE_COUNTED = 'line_counted';
    /** The counter handed the count over for approval. */
    public const SUBMITTED = 'submitted';
    /** The variances were posted as stock movements. */
    public const APPROVED = 'approved';
    /** The approver sent the count back to be recounted. */
    public const REJECTED = 'rejected';
    /** The count no longer applies. */
    public const VOIDED = 'voided';

    public const TYPES = [
        self::STARTED,
        self::LINE_COUNTED,
        self::SUBMITTED,
        self::APPROVED,
        self::REJECTED,
        self::VOIDED,
    ];

    public const REQUIRES_REASON = [self::REJECTED, self::VOIDED];

    public const REASON_GRACE = [];

    /** Exceptions only: the routine steps stay out of the Activity feed. */
    public const FEED_TYPES = [self::REJECTED, self::VOIDED, self::APPROVED];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('stock_count_events');
        $this->addBehavior('EventLedger', [
            'subjectKey' => 'count_id',
            'subjectType' => 'stock_count',
            'indexTypes' => self::FEED_TYPES,
        ]);
    }

    /**
     * The count as it stood: its id and scope. Names stay out: the feed reads
     * current display names.
     *
     * @param \Cake\Datasource\EntityInterface $count A stock count.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $count): array
    {
        return [
            'count_id' => (int)$count->get('id'),
            'scope_category_id' => $count->get('scope_category_id') !== null
                ? (int)$count->get('scope_category_id') : null,
            'started_by' => (int)$count->get('started_by'),
        ];
    }
}
