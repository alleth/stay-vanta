<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Guest list and search (New Reservation name lookup): every query filters by
 * property, drops merged guests and sorts newest first. One composite index
 * serves all three, so the list reads the newest rows in order instead of
 * sorting every guest of the property. Additive; nothing reads it by name.
 */
class AddGuestListIndex extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('guests')
            ->addIndex(['property_id', 'merged_into_id', 'created'], ['name' => 'idx_guests_list'])
            ->update();
    }
}
