<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Reservation Types phase 4 (Michael, 2026-12-04): grant the Manager preset
 * settings.reservation_rule.manage, as a recorded role change (G7).
 */
class SeedReservationRuleGrants extends BaseMigration
{
    private const GRANTS = ['settings.reservation_rule.manage'];

    /**
     * @return void
     */
    public function up(): void
    {
        $this->definitions()->grant('Reservation holds, approved 2026-12-04', 'SeedReservationRuleGrants');
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->definitions()->revoke(
            'admin',
            self::GRANTS,
            'Rolled back: SeedReservationRuleGrants',
            'SeedReservationRuleGrants',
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
