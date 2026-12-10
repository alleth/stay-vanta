<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's next purchase order number (Purchasing P2). The row is
 * locked to hand out a number, like a receipt booklet: never MAX+1, so two
 * orders created at once never share one.
 */
class PurchaseOrderCountersTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('purchase_order_counters');
        $this->setPrimaryKey('id');
    }

    /**
     * The next number for this property, consumed. Call inside a transaction
     * that already holds the property row's lock (the counter row may not
     * exist yet).
     */
    public function assignNext(int $propertyId): int
    {
        $row = $this->find()->where(['property_id' => $propertyId])->epilog('FOR UPDATE')->first();
        if ($row === null) {
            $this->insertQuery()->insert(['property_id', 'next_number'])
                ->values(['property_id' => $propertyId, 'next_number' => 2])->execute();

            return 1;
        }
        $number = (int)$row->next_number;
        $this->updateQuery()->set(['next_number' => $number + 1])->where(['id' => $row->id])->execute();

        return $number;
    }
}
