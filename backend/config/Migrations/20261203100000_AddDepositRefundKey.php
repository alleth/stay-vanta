<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Reservation Types phase 3: a deposit refund's request key, taken once per
 * property, as invoice refunds have. Additive and nullable: the previous code
 * ignores it.
 */
class AddDepositRefundKey extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('deposit_events')
            ->addColumn('idempotency_key', 'string', ['limit' => 64, 'null' => true, 'after' => 'method'])
            ->addIndex(['property_id', 'idempotency_key'], [
                'unique' => true,
                'name' => 'deposit_events_idempotency_key',
            ])
            ->update();
    }
}
