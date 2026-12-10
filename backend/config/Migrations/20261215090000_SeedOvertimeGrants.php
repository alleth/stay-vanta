<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Overtime grants (Staff, OT4; approved by Alleth with HAG-14 item 8a, design review section 3):
 * every property role that clocks gets `staff.overtime.file` and `staff.overtime.view` (own
 * requests only); the Manager gets `view_all`, `approve` and `file_on_behalf` (and keeps the
 * filing window and threshold under `settings.payroll.edit`); the Property Owner holds the
 * Manager's set and, by name, `settings.overtime.edit`: only the Property Owner may switch
 * overtime approval off. Recorded as role changes (G7), the approval as the reason.
 *
 * A custom role that holds a starter code or name is skipped, never changed, and the skip is
 * logged here and in the log file (S2). Back end (OT1 to OT3) is already in the code, so nothing
 * can be filed or decided before this runs.
 */
class SeedOvertimeGrants extends BaseMigration
{
    private const EVERY_ROLE = [
        'staff.overtime.file',
        'staff.overtime.view',
    ];

    private const MANAGER = [
        'staff.overtime.view_all',
        'staff.overtime.approve',
        'staff.overtime.file_on_behalf',
    ];

    /** What each starter role gains. */
    private const GRANTS = [
        'admin' => [...self::EVERY_ROLE, ...self::MANAGER],
        'property_owner' => [...self::EVERY_ROLE, ...self::MANAGER, 'settings.overtime.edit'],
        'receptionist' => self::EVERY_ROLE,
        'housekeeping' => self::EVERY_ROLE,
        'maintenance' => self::EVERY_ROLE,
        'cashier' => self::EVERY_ROLE,
        'storekeeper' => self::EVERY_ROLE,
        'accountant' => self::EVERY_ROLE,
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        $result = $this->definitions()->grant(
            'Overtime filing permissions, approved by Alleth (HAG-14 item 8a)',
            'SeedOvertimeGrants',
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
                'Rolled back: SeedOvertimeGrants',
                'SeedOvertimeGrants',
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
