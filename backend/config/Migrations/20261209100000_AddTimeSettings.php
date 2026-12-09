<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Time keeping T1, slice 1 (contract approved 2026-12-09): each property's
 * break settings (one row, made when a Manager first saves them; no row = breaks
 * off) and its pay-period schedules (rows are only ever added, so an earlier
 * period keeps the schedule it was cut by). Additive: nothing reads them yet.
 * No foreign keys.
 */
class AddTimeSettings extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('time_settings')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('breaks_enabled', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('breaks_paid', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();

        $this->table('pay_period_schedules')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('period_type', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('cutoff_1', 'integer', ['null' => true])
            ->addColumn('cutoff_2', 'integer', ['null' => true])
            ->addColumn('week_start', 'integer', ['null' => true])
            ->addColumn('anchor_date', 'date', ['null' => true])
            ->addColumn('effective_from', 'date', ['null' => true])
            ->addColumn('created_by', 'integer', ['null' => true])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'effective_from'])
            ->create();
    }
}
