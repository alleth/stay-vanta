<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * One item's line in a stock count (Inventory, contract specs/stock-counts-contract.md).
 * The expected quantity is read from the item under its lock when the line is
 * counted (C2); the reason is entered by the approver, with the approval (C8).
 * Written only by StockCountsController, under the count's lock. Never deleted.
 */
class StockCountLinesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('stock_count_lines');
        $this->setPrimaryKey('id');
    }
}
