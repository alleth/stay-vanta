<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * One item on a purchase order (Purchasing P3): the quantity ordered and,
 * maintained only by a receipt, the quantity received. No price (Q1).
 * Written only by PurchaseOrdersController under the order's lock. A line
 * changes only while its order is a draft; once approved it is frozen.
 */
class PurchaseOrderLinesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('purchase_order_lines');
        $this->setPrimaryKey('id');
    }
}
