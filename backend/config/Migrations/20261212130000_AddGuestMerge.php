<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Guest duplicate merge (A7, Guests; contract specs/guest-merge-contract.md
 * draft 3): a guest merged into another carries the survivor's id here. A
 * merge moves no business record (M1), so this one nullable column is the whole
 * schema change: no foreign key, no new table, nothing the previous code reads.
 */
class AddGuestMerge extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('guests')
            ->addColumn('merged_into_id', 'integer', ['null' => true, 'default' => null])
            ->addIndex(['merged_into_id'], ['name' => 'idx_guests_merged_into'])
            ->update();
    }
}
