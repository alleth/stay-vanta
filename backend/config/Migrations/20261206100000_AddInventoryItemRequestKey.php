<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Double-record audit gap 5: a new inventory item's request key, taken once per
 * property, so a repeated create adds no second item or opening stock. Additive
 * and nullable: the previous code and screens send none.
 */
class AddInventoryItemRequestKey extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('inventory_items')
            ->addColumn('request_key', 'string', ['limit' => 64, 'null' => true])
            ->addIndex(['property_id', 'request_key'], ['unique' => true, 'name' => 'inventory_items_request_key'])
            ->update();
    }
}
