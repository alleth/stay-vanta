<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Overtime filing (Staff, OT1, contract specs/overtime-filing-design-review.md
 * sections 4, 10, 13 and 14, approved by Alleth with HAG-14 item 8): the
 * property's overtime settings, the requests, their ledger and the per-submit
 * snapshot of approved overtime.
 *
 * Hours only: no rate, no pay, nothing that reaches Finance. Additive only: four
 * new tables, nothing changed in an existing one, nothing in the previous code
 * reads them. No foreign keys, no cascades. The six permissions are added to
 * the code without grants; the grants are a later migration (OT4).
 */
class CreateOvertime extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        // One row per property, made the first time a setting is saved. Without one:
        // filing window 3 hotel days, no threshold, approval required.
        $this->table('overtime_settings')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('filing_days', 'integer', ['null' => false, 'default' => 3])
            ->addColumn('threshold_hours', 'decimal', ['precision' => 4, 'scale' => 2, 'null' => true])
            ->addColumn('requires_approval', 'boolean', ['null' => false, 'default' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();

        $this->table('overtime_requests')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('staff_id', 'integer', ['null' => false])
            ->addColumn('work_date', 'date', ['null' => false])
            ->addColumn('hours', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false])
            ->addColumn('kind', 'string', ['limit' => 10, 'null' => false, 'default' => 'worked'])
            ->addColumn('note', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 10, 'null' => false])
            // Who filed it (the staff member, or a Manager on their behalf) and who decided it.
            ->addColumn('filed_by', 'integer', ['null' => false])
            ->addColumn('decided_by', 'integer', ['null' => true])
            ->addColumn('decided_at', 'datetime', ['null' => true])
            ->addColumn('decision_reason', 'text', ['null' => true])
            ->addColumn('refiled_from_id', 'integer', ['null' => true])
            // True only for an approved_automatically request (the switch was off).
            ->addColumn('auto_approved', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'status'])
            ->addIndex(['staff_id', 'work_date'])
            ->create();

        $this->table('overtime_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('overtime_request_id', 'integer', ['null' => false])
            ->addColumn('staff_id', 'integer', ['null' => false])
            ->addColumn('work_date', 'date', ['null' => false])
            ->addColumn('hours', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false])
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
            ->addIndex(['overtime_request_id', 'id'])
            ->addIndex(['staff_id', 'work_date'])
            ->addIndex(['property_id', 'correlation_id'])
            ->create();

        // Written in the same transaction as a timesheet submit: one row per approved
        // request of the period at that moment. Append-only; a resubmit after a reopen
        // writes the next submission_no beside the old rows.
        $this->table('timesheet_overtime_snapshots')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('timesheet_id', 'integer', ['null' => false])
            ->addColumn('submission_no', 'integer', ['null' => false])
            ->addColumn('staff_id', 'integer', ['null' => false])
            ->addColumn('work_date', 'date', ['null' => false])
            ->addColumn('hours', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false])
            ->addColumn('overtime_request_id', 'integer', ['null' => false])
            ->addColumn('auto_approved', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addIndex(['timesheet_id', 'submission_no', 'overtime_request_id'], [
                'unique' => true,
                'name' => 'timesheet_overtime_snapshots_unique',
            ])
            ->addIndex(['staff_id', 'work_date'])
            ->create();
    }
}
