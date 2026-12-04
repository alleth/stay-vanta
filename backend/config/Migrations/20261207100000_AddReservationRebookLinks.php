<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Reservation Types phase 5: Rebook links the closed reservation and the new one
 * both ways. Additive and nullable: the previous code ignores them.
 */
class AddReservationRebookLinks extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('reservations')
            ->addColumn('rebooked_from_id', 'integer', ['null' => true])
            ->addColumn('rebooked_to_id', 'integer', ['null' => true])
            ->addIndex(['rebooked_from_id'], ['unique' => true, 'name' => 'reservations_rebooked_from'])
            ->addIndex(['rebooked_to_id'], ['unique' => true, 'name' => 'reservations_rebooked_to'])
            ->update();
    }
}
