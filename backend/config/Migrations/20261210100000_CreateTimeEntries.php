<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Time keeping T1, slice 2 (contract: specs/timekeeping-t1-contract.md):
 * clock-in and clock-out, breaks, and the ledger that records them.
 *
 * Additive only: three new tables, nothing changed in an existing one, so the
 * previous code runs beside them (nothing reads them). No foreign keys.
 * Datetimes are UTC; `business_date` is the hotel's day of the clock-in (K6).
 * Nothing is deleted: an entry is voided, a break is voided, an event is
 * append-only.
 */
class CreateTimeEntries extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('time_entries')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('business_date', 'date', ['null' => false])
            ->addColumn('clocked_in_at', 'datetime', ['null' => false])
            ->addColumn('clocked_out_at', 'datetime', ['null' => true])
            ->addColumn('status', 'string', ['limit' => 10, 'null' => false, 'default' => 'open'])
            ->addColumn('origin', 'string', ['limit' => 10, 'null' => false, 'default' => 'clock'])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'user_id', 'business_date'])
            ->addIndex(['property_id', 'status'])
            ->addIndex(['user_id', 'status'])
            ->create();

        $this->table('time_breaks')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('time_entry_id', 'integer', ['null' => false])
            ->addColumn('started_at', 'datetime', ['null' => false])
            ->addColumn('ended_at', 'datetime', ['null' => true])
            ->addColumn('paid', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('voided_at', 'datetime', ['null' => true])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['time_entry_id'])
            ->create();

        $this->table('time_entry_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('time_entry_id', 'integer', ['null' => false])
            ->addColumn('staff_id', 'integer', ['null' => false])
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
            ->addIndex(['time_entry_id', 'id'])
            ->addIndex(['property_id', 'correlation_id'])
            ->create();
    }
}
