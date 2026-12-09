<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Stock Counts (Inventory, contract specs/stock-counts-contract.md draft 4,
 * approved by Alleth with HAG-14 item 6): a count's header, its lines, its
 * ledger and the one property switch. A count never writes a quantity: an
 * approval posts one stock movement per variance through the existing
 * StockMovementsTable::record(), so stock_movements gains nothing.
 *
 * Additive only: four new tables, nothing changed in an existing one, nothing
 * in the previous code reads them. No foreign keys.
 */
class CreateStockCounts extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('stock_counts')
            ->addColumn('property_id', 'integer', ['null' => false])
            // NULL counts the whole property, else a category and its sub-categories.
            ->addColumn('scope_category_id', 'integer', ['null' => true])
            ->addColumn('status', 'string', ['limit' => 12, 'null' => false])
            // Equal to property_id while the count is open or submitted, NULL once
            // approved or void: the unique index then allows one open count per property (C5).
            ->addColumn('open_property_id', 'integer', ['null' => true])
            ->addColumn('started_by', 'integer', ['null' => false])
            ->addColumn('started_at', 'datetime', ['null' => false])
            ->addColumn('submitted_by', 'integer', ['null' => true])
            ->addColumn('submitted_at', 'datetime', ['null' => true])
            ->addColumn('decided_by', 'integer', ['null' => true])
            ->addColumn('decided_at', 'datetime', ['null' => true])
            ->addColumn('note', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['open_property_id'], ['unique' => true])
            ->addIndex(['property_id', 'status'])
            ->create();

        $this->table('stock_count_lines')
            ->addColumn('count_id', 'integer', ['null' => false])
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('inventory_item_id', 'integer', ['null' => false])
            // Read from the item under its lock at the moment the line is counted (C2).
            ->addColumn('expected_quantity', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('counted_quantity', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('counted_by', 'integer', ['null' => true])
            ->addColumn('counted_at', 'datetime', ['null' => true])
            // The counter's own words; a suggestion for the approver, never a reason (C8).
            ->addColumn('note', 'string', ['limit' => 500, 'null' => true])
            // Entered by the approver, with the approval (C8).
            ->addColumn('reason_category', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('reason_text', 'string', ['limit' => 500, 'null' => true])
            // The stock_movements row the approval posted; NULL for no variance.
            ->addColumn('movement_id', 'integer', ['null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addIndex(['count_id', 'inventory_item_id'], ['unique' => true])
            ->addIndex(['property_id', 'inventory_item_id'])
            ->create();

        $this->table('stock_count_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('count_id', 'integer', ['null' => false])
            ->addColumn('inventory_item_id', 'integer', ['null' => true])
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
            ->addIndex(['count_id', 'id'])
            ->addIndex(['property_id', 'correlation_id'])
            ->create();

        $this->table('stock_count_settings')
            ->addColumn('property_id', 'integer', ['null' => false])
            // Default true when there is no row: someone else must approve a count (4a).
            ->addColumn('approval_required', 'boolean', ['null' => false, 'default' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();
    }
}
