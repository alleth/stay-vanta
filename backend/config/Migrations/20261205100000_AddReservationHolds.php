<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Reservation Types phase 4 (approved 2026-11-10, N1/R8): until when a booking
 * is held, when it was marked a no-show, and each property's latest hold-until
 * (no row = the default). Additive: the previous code ignores them.
 */
class AddReservationHolds extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('reservations')
            ->addColumn('hold_until', 'datetime', ['null' => true])
            ->addColumn('no_show_at', 'datetime', ['null' => true])
            ->update();
        $this->table('reservation_rules')
            ->addColumn('property_id', 'integer', ['null' => false])
            ->addColumn('hold_latest_days_before', 'integer', ['null' => false])
            ->addColumn('hold_latest_time', 'string', ['limit' => 5, 'null' => false])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->addIndex(['property_id'], ['unique' => true])
            ->create();
    }
}
