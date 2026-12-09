<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Action feedback stage C (UI-016): a POS sale's and a manual stock movement's
 * request key, taken once per property, so a repeated request records nothing.
 * Additive and nullable: the previous code and screens send none.
 */
class AddRequestKeys extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        foreach (['food_orders', 'stock_movements'] as $table) {
            $this->table($table)
                ->addColumn('request_key', 'string', ['limit' => 64, 'null' => true])
                ->addIndex(['property_id', 'request_key'], ['unique' => true, 'name' => $table . '_request_key'])
                ->update();
        }
    }
}
