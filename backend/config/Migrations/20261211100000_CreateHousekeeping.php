<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Rooms R1 (contract: specs/rooms-housekeeping-contract.md): housekeeping
 * tasks, their ledger and the one property setting. Cleanliness is derived
 * from the tasks and never stored on a room.
 *
 * Additive only: three new tables, nothing changed in an existing one, nothing
 * in the previous code reads them. No foreign keys. No grants (they wait for
 * approval): until a role holds the new permissions nobody can use the
 * endpoints. No backfill: a room checked out before this is simply Ready.
 */
class CreateHousekeeping extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('housekeeping_tasks')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('room_id', 'integer', ['null' => false])
            ->addColumn('kind', 'string', ['limit' => 20, 'null' => false, 'default' => 'checkout'])
            ->addColumn('status', 'string', ['limit' => 12, 'null' => false])
            // Equal to room_id while the task is open, NULL once done or void: the
            // unique index then allows one open task per room (H3).
            ->addColumn('open_room_id', 'integer', ['null' => true])
            ->addColumn('reservation_id', 'integer', ['null' => true])
            ->addColumn('assigned_to', 'integer', ['null' => true])
            ->addColumn('inspection_waived', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('started_at', 'datetime', ['null' => true])
            ->addColumn('cleaned_by', 'integer', ['null' => true])
            ->addColumn('cleaned_at', 'datetime', ['null' => true])
            ->addColumn('inspected_by', 'integer', ['null' => true])
            ->addColumn('inspected_at', 'datetime', ['null' => true])
            ->addColumn('note', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['open_room_id'], ['unique' => true])
            ->addIndex(['property_id', 'status'])
            ->addIndex(['room_id', 'id'])
            ->create();

        $this->table('housekeeping_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('task_id', 'integer', ['null' => false])
            ->addColumn('room_id', 'integer', ['null' => false])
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
            ->addIndex(['task_id', 'id'])
            ->addIndex(['property_id', 'room_id'])
            ->addIndex(['property_id', 'correlation_id'])
            ->create();

        $this->table('housekeeping_settings')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('inspection_required', 'boolean', ['null' => false, 'default' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();
    }
}
