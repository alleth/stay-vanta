<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * What arrived against a purchase order line, one row per line per receipt
 * (Purchasing P8), with the stock movement it posted and the `received`
 * event it belongs to. Real columns, so "ordered vs received" is a sum.
 * Append-only.
 */
class PurchaseOrderReceiptsTable extends Table
{
    use AppendOnlyTableTrait;

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('purchase_order_receipts');
        $this->addBehavior('AppendOnly');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', [
            'events' => ['Model.beforeSave' => ['created' => 'new']],
        ]);
    }
}
