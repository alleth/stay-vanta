<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Purchasing (Inventory, A3, contract specs/purchasing-contract.md draft 2,
 * approved by Alleth with HAG-14 item 7b): suppliers, purchase orders, their
 * lines, the receipts against them, the order ledger, the per-property order
 * number counter and the one property switch (P15).
 *
 * Quantities only: no price, no total, no payable (Q1). A receipt never writes
 * a quantity: it posts one stock movement per line through the existing
 * StockMovementsTable::record(), so stock_movements gains nothing.
 *
 * Additive only: seven new tables, nothing changed in an existing one, nothing
 * in the previous code reads them. No foreign keys.
 */
class CreatePurchasing extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('suppliers')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('name', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('contact_person', 'string', ['limit' => 120, 'null' => true])
            ->addColumn('phone', 'string', ['limit' => 40, 'null' => true])
            ->addColumn('email', 'string', ['limit' => 120, 'null' => true])
            ->addColumn('address', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('note', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('active', 'boolean', ['null' => false, 'default' => true])
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'name'])
            ->create();

        // One row per property, locked to hand out the next number (P2: never MAX+1).
        $this->table('purchase_order_counters')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('next_number', 'integer', ['null' => false, 'default' => 1])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();

        $this->table('purchase_orders')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('number', 'integer', ['null' => false])
            ->addColumn('supplier_id', 'integer', ['null' => false])
            ->addColumn('status', 'string', ['limit' => 12, 'null' => false])
            ->addColumn('expected_on', 'date', ['null' => true])
            ->addColumn('note', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('created_by', 'integer', ['null' => false])
            ->addColumn('last_edited_by', 'integer', ['null' => true])
            ->addColumn('submitted_by', 'integer', ['null' => true])
            ->addColumn('submitted_at', 'datetime', ['null' => true])
            ->addColumn('decided_by', 'integer', ['null' => true])
            ->addColumn('decided_at', 'datetime', ['null' => true])
            ->addColumn('decision_note', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('closed_by', 'integer', ['null' => true])
            ->addColumn('closed_at', 'datetime', ['null' => true])
            // A rejected order copied into this new draft (P6).
            ->addColumn('copied_from_id', 'integer', ['null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'number'], ['unique' => true])
            ->addIndex(['property_id', 'status'])
            ->addIndex(['property_id', 'supplier_id'])
            ->create();

        $this->table('purchase_order_lines')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('purchase_order_id', 'integer', ['null' => false])
            ->addColumn('inventory_item_id', 'integer', ['null' => false])
            ->addColumn('quantity_ordered', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            // Maintained only by a receipt, never by an edit.
            ->addColumn('quantity_received', 'decimal', [
                'precision' => 12, 'scale' => 2, 'null' => false, 'default' => 0,
            ])
            // Set when the receiver marks a line whose item was deleted (P7).
            ->addColumn('unavailable_reason', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('note', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addIndex(['purchase_order_id', 'inventory_item_id'], ['unique' => true])
            ->addIndex(['property_id', 'inventory_item_id'])
            ->create();

        // One row per line per receipt (P8): real columns, so ordered vs received is a sum. Append-only.
        $this->table('purchase_order_receipts')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('purchase_order_id', 'integer', ['null' => false])
            ->addColumn('line_id', 'integer', ['null' => false])
            ->addColumn('event_id', 'integer', ['null' => false])
            ->addColumn('quantity', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('movement_id', 'integer', ['null' => false])
            ->addColumn('delivery_note', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('received_by', 'integer', ['null' => false])
            ->addColumn('received_at', 'datetime', ['null' => false])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addIndex(['purchase_order_id', 'id'])
            ->addIndex(['event_id'])
            ->create();

        $this->table('purchase_order_events')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('purchase_order_id', 'integer', ['null' => false])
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
            // The receive request's key (P14): a repeat is answered, never stocked twice.
            ->addColumn('request_key', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addIndex(['property_id', 'occurred_at'])
            ->addIndex(['purchase_order_id', 'id'])
            ->addIndex(['property_id', 'correlation_id'])
            ->addIndex(['purchase_order_id', 'request_key'], [
                'unique' => true,
                'name' => 'purchase_order_events_request_key',
            ])
            ->create();

        $this->table('purchasing_settings')
            ->addColumn('property_id', 'integer', ['null' => false])
            // Default true when there is no row: someone else must approve an order (P15).
            ->addColumn('approval_required', 'boolean', ['null' => false, 'default' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();
    }
}
