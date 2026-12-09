<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Stock Count grants (approved by Alleth, HAG-14 item 6, stock-counts
 * contract draft 4): the Manager holds all six `inventory.count.*`
 * permissions, the Storekeeper counts and submits (view, start, submit), and
 * the Property Owner, who holds everything the Manager holds, gets them with
 * the Manager's set. Recorded as one role change (G7).
 *
 * A custom role that holds a starter code or name is skipped, never changed,
 * and the skip is logged here and in the log file (see S2).
 */
class SeedStockCountGrants extends BaseMigration
{
    private const COUNT = [
        'inventory.count.view',
        'inventory.count.start',
        'inventory.count.submit',
        'inventory.count.approve',
        'inventory.count.view_history',
        'inventory.count.configure',
    ];

    /** What each role gains. The Property Owner is the Manager's set plus a marker. */
    private const GRANTS = [
        'admin' => self::COUNT,
        'property_owner' => self::COUNT,
        'storekeeper' => ['inventory.count.view', 'inventory.count.start', 'inventory.count.submit'],
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        $result = $this->definitions()->grant(
            'Stock count permissions, approved by Alleth (HAG-14 item 6)',
            'SeedStockCountGrants',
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
                'Rolled back: SeedStockCountGrants',
                'SeedStockCountGrants',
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
