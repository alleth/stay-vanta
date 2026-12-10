<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Void & Reissue, slice VR1 (Finance; contract specs/void-reissue-contract.md
 * draft 3, section 6): additive and nullable, so the previous code ignores it.
 *
 * - `invoices` gains the void pointers (`voided_at`, `voided_by_request_id`,
 *   `replaced_by_invoice_id`, `replaces_invoice_id`), `credit_overhang` (VR2)
 *   and the cancelled-receipt markers (`si_cancelled_at`, `or_cancelled_at`).
 *   Nothing but InvoicesTable::voidAndReplace() writes them (VN14).
 * - `invoice_void_requests`: one row per request; at most one pending per
 *   invoice (`open_flag` is 1 while pending and null after, so the unique index
 *   allows many closed rows).
 * - `invoice_events` gains the typed `difference` and `approval_basis`.
 */
class AddInvoiceVoids extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('invoices')
            ->addColumn('credit_overhang', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('voided_at', 'datetime', ['null' => true])
            ->addColumn('voided_by_request_id', 'integer', ['null' => true])
            ->addColumn('replaced_by_invoice_id', 'integer', ['null' => true])
            ->addColumn('replaces_invoice_id', 'integer', ['null' => true])
            ->addColumn('si_cancelled_at', 'datetime', ['null' => true])
            ->addColumn('or_cancelled_at', 'datetime', ['null' => true])
            ->addIndex(['replaced_by_invoice_id'], ['name' => 'idx_invoices_replaced_by'])
            ->addIndex(['replaces_invoice_id'], ['name' => 'idx_invoices_replaces'])
            ->update();

        $this->table('invoice_void_requests')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('invoice_id', 'integer', ['null' => false])
            ->addColumn('requested_by', 'integer', ['null' => false])
            ->addColumn('requested_at', 'datetime', ['null' => false])
            ->addColumn('reason', 'text', ['null' => false])
            ->addColumn('intended_total', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('intended_difference', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('status', 'string', ['limit' => 20, 'null' => false, 'default' => 'pending'])
            ->addColumn('open_flag', 'boolean', ['null' => true, 'default' => 1])
            ->addColumn('decided_by', 'integer', ['null' => true])
            ->addColumn('decided_at', 'datetime', ['null' => true])
            ->addColumn('approval_basis', 'string', ['limit' => 40, 'null' => true])
            ->addColumn('decision_reason', 'text', ['null' => true])
            ->addColumn('replacement_invoice_id', 'integer', ['null' => true])
            ->addColumn('settled_by', 'integer', ['null' => true])
            ->addColumn('settlement_flag', 'string', ['limit' => 40, 'null' => false, 'default' => 'NONE'])
            ->addColumn('unavailable_category', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('unavailable_text', 'text', ['null' => true])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['invoice_id', 'open_flag'], ['unique' => true, 'name' => 'uq_void_requests_open'])
            ->addIndex(['property_id', 'status'], ['name' => 'idx_void_requests_property_status'])
            ->create();

        $this->table('invoice_events')
            ->addColumn('difference', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('approval_basis', 'string', ['limit' => 40, 'null' => true])
            ->update();
    }
}
