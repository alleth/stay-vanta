<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Rooms R2 (contract: specs/rooms-housekeeping-contract.md): work orders (a
 * repair or problem to fix, for a room or a common area) and their ledger.
 * A work order is the why and who of a repair; the room's service status and
 * its `room_events` stay as they are, and a work order only points at the
 * service change it was linked to.
 *
 * Additive only: two new tables, nothing changed in an existing one, nothing
 * in the previous code reads them. No foreign keys. No grants (they wait for
 * approval): until a role holds the new permissions nobody can use the
 * endpoints. No backfill.
 */
class CreateWorkOrders extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('work_orders')
            ->addColumn('property_id', 'integer', ['null' => false])
            // Null for a common area: `location` then says where.
            ->addColumn('room_id', 'integer', ['null' => true])
            ->addColumn('location', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('title', 'string', ['limit' => 150, 'null' => false])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('priority', 'string', ['limit' => 8, 'null' => false, 'default' => 'normal'])
            ->addColumn('status', 'string', ['limit' => 12, 'null' => false])
            ->addColumn('reported_by', 'integer', ['null' => false])
            ->addColumn('assigned_to', 'integer', ['null' => true])
            ->addColumn('room_event_id', 'integer', ['null' => true])
            ->addColumn('started_at', 'datetime', ['null' => true])
            ->addColumn('completed_by', 'integer', ['null' => true])
            ->addColumn('completed_at', 'datetime', ['null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'status'])
            ->addIndex(['room_id', 'id'])
            ->addIndex(['property_id', 'assigned_to'])
            ->create();

        $this->table('work_order_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('work_order_id', 'integer', ['null' => false])
            ->addColumn('room_id', 'integer', ['null' => true])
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
            ->addIndex(['work_order_id', 'id'])
            ->addIndex(['property_id', 'room_id'])
            ->addIndex(['property_id', 'correlation_id'])
            ->create();
    }
}
