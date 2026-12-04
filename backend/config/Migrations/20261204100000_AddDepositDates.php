<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Reservation Types phase 3, received dates (G1-G10, approved 2026-12-03):
 * why a deposit was entered after the day it was received, and each
 * property's two date limits (no row = the defaults). Additive: the previous
 * code ignores them.
 */
class AddDepositDates extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('deposits')
            ->addColumn('received_reason', 'string', ['limit' => 255, 'null' => true, 'after' => 'received_at'])
            ->update();
        $this->table('deposit_date_rules')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('max_days_back', 'integer', ['null' => false])
            ->addColumn('previous_month_until_day', 'integer', ['null' => false])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();
    }
}
