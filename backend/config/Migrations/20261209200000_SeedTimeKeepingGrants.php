<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Time keeping T1 (approved 2026-12-09): grant the presets the time and
 * payroll-settings permissions (the Manager all seven, Front Desk Staff clock
 * and view), as a recorded role change (G7).
 */
class SeedTimeKeepingGrants extends BaseMigration
{
    private const GRANTS = [
        'staff.time.clock',
        'staff.time.view',
        'staff.time.view_all',
        'staff.time.correct',
        'staff.timesheet.approve',
        'settings.payroll.view',
        'settings.payroll.edit',
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        $this->definitions()->grant('Time keeping T1, approved 2026-12-09', 'SeedTimeKeepingGrants');
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $held = ['admin' => self::GRANTS, 'receptionist' => ['staff.time.clock', 'staff.time.view']];
        foreach ($held as $code => $permissions) {
            $this->definitions()->revoke(
                $code,
                $permissions,
                'Rolled back: SeedTimeKeepingGrants',
                'SeedTimeKeepingGrants',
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
