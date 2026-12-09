<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Time keeping T1, slice 3 (contract: specs/timekeeping-t1-contract.md):
 * timesheets and their ledger. A person-period with no row is "open"
 * (derived, nothing stored); a row appears when the period is submitted and
 * keeps the totals as they were at that moment.
 *
 * Additive only: two new tables, nothing changed in an existing one, nothing
 * in the previous code reads them. No foreign keys. Dates are hotel days.
 */
class CreateTimesheets extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('timesheets')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('period_start', 'date', ['null' => false])
            ->addColumn('period_end', 'date', ['null' => false])
            ->addColumn('status', 'string', ['limit' => 10, 'null' => false])
            ->addColumn('worked_minutes', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('paid_break_minutes', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('unpaid_break_minutes', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('entry_count', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('submitted_at', 'datetime', ['null' => false])
            ->addColumn('submitted_by', 'integer', ['null' => false])
            ->addColumn('approved_at', 'datetime', ['null' => true])
            ->addColumn('approved_by', 'integer', ['null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'user_id', 'period_start'], ['unique' => true])
            ->addIndex(['property_id', 'status'])
            ->create();

        $this->table('timesheet_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('timesheet_id', 'integer', ['null' => false])
            ->addColumn('staff_id', 'integer', ['null' => false])
            ->addColumn('period_start', 'date', ['null' => false])
            ->addColumn('event_type', 'string', ['limit' => 40, 'null' => false])
            ->addColumn('actor_id', 'integer', ['null' => true])
            ->addColumn('actor_role', 'string', ['limit' => 60, 'null' => true])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false])
            ->addColumn('reason', 'text', ['null' => true])
            ->addColumn('changes', 'json', ['null' => true])
            ->addColumn('snapshot', 'json', ['null' => true])
            ->addColumn('correlation_id', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('occurred_at', 'datetime', ['null' => false])
            ->addColumn('corrects_event_id', 'integer', ['null' => true])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'occurred_at'])
            ->addIndex(['timesheet_id', 'id'])
            ->addIndex(['property_id', 'staff_id', 'period_start'])
            ->addIndex(['property_id', 'correlation_id'])
            ->create();
    }
}
