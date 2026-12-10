<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Purchasing grants (approved by Alleth, HAG-14 item 7b, purchasing contract
 * draft 2): the Manager holds seven of the eight (everything but
 * `inventory.purchasing.configure`), the Storekeeper views, orders and
 * receives, and the Property Owner holds all eight: the Manager's set, plus
 * the switch that lets the preparer approve their own order (P15). Recorded
 * as one role change (G7).
 *
 * A custom role that holds a starter code or name is skipped, never changed,
 * and the skip is logged here and in the log file (see S2).
 */
class SeedPurchasingGrants extends BaseMigration
{
    private const MANAGER = [
        'inventory.purchasing.view',
        'inventory.purchasing.order',
        'inventory.purchasing.approve',
        'inventory.purchasing.receive',
        'inventory.purchasing.cancel',
        'inventory.purchasing.view_history',
        'inventory.supplier.manage',
    ];

    /** What each role gains. */
    private const GRANTS = [
        'admin' => self::MANAGER,
        'property_owner' => [...self::MANAGER, 'inventory.purchasing.configure'],
        'storekeeper' => ['inventory.purchasing.view', 'inventory.purchasing.order', 'inventory.purchasing.receive'],
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        $result = $this->definitions()->grant(
            'Purchasing permissions, approved by Alleth (HAG-14 item 7b)',
            'SeedPurchasingGrants',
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
                'Rolled back: SeedPurchasingGrants',
                'SeedPurchasingGrants',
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
