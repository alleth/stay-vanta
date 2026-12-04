<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Reservation Types phase 3, received dates (G1-G10, approved 2026-12-03):
 * grant the Manager preset finance.deposit.backdate, finance.deposit.void and
 * settings.deposit_rule.manage, as recorded role changes (G7).
 */
class SeedDepositDateGrants extends BaseMigration
{
    private const GRANTS = ['finance.deposit.backdate', 'finance.deposit.void', 'settings.deposit_rule.manage'];

    /**
     * @return void
     */
    public function up(): void
    {
        $this->definitions()->grant('Deposit received dates, approved 2026-12-03', 'SeedDepositDateGrants');
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->definitions()->revoke(
            'admin',
            self::GRANTS,
            'Rolled back: SeedDepositDateGrants',
            'SeedDepositDateGrants',
        );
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
