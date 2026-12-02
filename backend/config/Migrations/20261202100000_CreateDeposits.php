<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Reservation Types phase 2: the deposit foundation (docs/EVENTS.md,
 * deposit_events).
 *
 * - `deposits`: one row per payment taken against a reservation, never
 *   deleted. Its state is held, applied, refunded or retained.
 * - `deposit_events`: who received, applied, refunded, retained or moved each
 *   deposit, when, why, in which request, with the money in typed columns.
 *
 * Additive only: the previous code ignores both tables, and nothing writes to
 * them until the endpoints of phase 3 exist. No foreign keys and no
 * ON DELETE CASCADE: events outlive their subject.
 */
class CreateDeposits extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('deposits')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('reservation_id', 'integer', ['null' => false])
            ->addColumn('guest_id', 'integer', ['null' => true])
            ->addColumn('amount', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('method', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('transaction_reference', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('duplicate_request_key', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('received_at', 'datetime', ['null' => false])
            ->addColumn('state', 'string', ['limit' => 20, 'null' => false, 'default' => 'held'])
            ->addColumn('applied_invoice_id', 'integer', ['null' => true])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'received_at'])
            ->addIndex(['reservation_id'])
            ->addIndex(['applied_invoice_id'])
            ->addIndex(['property_id', 'duplicate_request_key'], ['unique' => true])
            ->create();

        $this->table('deposit_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('deposit_id', 'integer', ['null' => false])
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
            ->addColumn('amount', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('reservation_id', 'integer', ['null' => true])
            ->addColumn('invoice_id', 'integer', ['null' => true])
            ->addColumn('method', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('transaction_reference', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'occurred_at'])
            ->addIndex(['deposit_id', 'id'])
            ->addIndex(['property_id', 'correlation_id'])
            ->addIndex(['property_id', 'event_type', 'occurred_at'])
            ->create();
    }
}
