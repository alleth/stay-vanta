<?php
declare(strict_types=1);

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Starter roles and the Rooms grants (approved by Alleth, HAG-14 item 6;
 * specs/starter-roles-contract.md draft 3 and its approved answers): creates
 * the Property Owner, Housekeeping, Maintenance, Cashier, Storekeeper and
 * Accountant roles, and grants the thirteen Rooms permissions to the Manager
 * (all) and Front Desk Staff (four), as one recorded role change (G7).
 *
 * A custom role that already holds one of the new codes or names is skipped,
 * never changed, and the skip is logged here and in the log file: the release
 * must not fail on it. `bin/cake roles --observe` reports the missing role.
 */
class SeedStarterRolesAndRoomsGrants extends BaseMigration
{
    /** What each existing preset gains (the Rooms grants). */
    private const ROOMS = [
        'admin' => [
            'rooms.housekeeping.view',
            'rooms.housekeeping.clean',
            'rooms.housekeeping.assign',
            'rooms.housekeeping.inspect',
            'rooms.housekeeping.send_back',
            'rooms.housekeeping.void',
            'rooms.housekeeping.view_history',
            'settings.housekeeping.manage',
            'rooms.workorder.view',
            'rooms.workorder.report',
            'rooms.workorder.update',
            'rooms.workorder.void',
            'rooms.workorder.view_history',
        ],
        'receptionist' => [
            'rooms.housekeeping.view',
            'rooms.housekeeping.clean',
            'rooms.workorder.view',
            'rooms.workorder.report',
        ],
    ];

    private const NEW_ROLES = ['property_owner', 'housekeeping', 'maintenance', 'cashier', 'storekeeper', 'accountant'];

    /**
     * @return void
     */
    public function up(): void
    {
        $result = $this->definitions()->grant(
            'Starter roles and Rooms grants, approved by Alleth (HAG-14 item 6)',
            'SeedStarterRolesAndRoomsGrants',
        );
        foreach ($result['skipped'] as $line) {
            $this->getOutput()->writeln('[roles] ' . $line);
        }
    }

    /**
     * Roles are never deleted (the tables refuse it): a rollback empties the
     * new roles and takes the Rooms grants back, and leaves the six names in
     * the role list with nothing granted.
     *
     * @return void
     */
    public function down(): void
    {
        $reason = 'Rolled back: SeedStarterRolesAndRoomsGrants';
        foreach (self::ROOMS as $code => $permissions) {
            $this->definitions()->revoke($code, $permissions, $reason, 'SeedStarterRolesAndRoomsGrants');
        }
        foreach (self::NEW_ROLES as $code) {
            $permissions = Permissions::ROLE_GRANTS[$code];
            $this->definitions()->revoke($code, $permissions, $reason, 'SeedStarterRolesAndRoomsGrants');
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
