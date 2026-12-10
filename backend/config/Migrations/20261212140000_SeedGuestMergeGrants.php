<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Guest merge grants (approved by Alleth, HAG-14 item 7, guest-merge contract
 * draft 3): the Manager holds `guests.guest.merge` and `guests.guest.unmerge`
 * (both elevated: a reason is required), and the Property Owner, who holds
 * everything the Manager holds, gets them with the Manager's set. Recorded as
 * one role change (G7).
 *
 * A custom role that holds a starter code or name is skipped, never changed,
 * and the skip is logged here and in the log file (see S2).
 */
class SeedGuestMergeGrants extends BaseMigration
{
    private const MERGE = [
        'guests.guest.merge',
        'guests.guest.unmerge',
    ];

    /** What each role gains. The Property Owner is the Manager's set plus a marker. */
    private const GRANTS = [
        'admin' => self::MERGE,
        'property_owner' => self::MERGE,
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        $result = $this->definitions()->grant(
            'Guest merge permissions, approved by Alleth (HAG-14 item 7)',
            'SeedGuestMergeGrants',
        );
        foreach ($result['skipped'] as $line) {
            $this->getOutput()->writeln('[roles] ' . $line);
        }
    }

    /**
     * @return void
     */
    public function down(): void
    {
        foreach (self::GRANTS as $code => $permissions) {
            $this->definitions()->revoke(
                $code,
                $permissions,
                'Rolled back: SeedGuestMergeGrants',
                'SeedGuestMergeGrants',
            );
        }
    }

    /**
     * @return \App\Auth\RoleDefinitions
     */
    private function definitions(): RoleDefinitions
    {
        TableRegistry::getTableLocator()->clear();
        Cache::clear('_cake_model_');
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('default');

        return new RoleDefinitions($connection);
    }
}
