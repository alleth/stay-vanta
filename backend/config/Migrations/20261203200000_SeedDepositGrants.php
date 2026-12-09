<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Reservation Types phase 3 (approved 2026-11-10, build approved 2026-12-03):
 * grant finance.deposit.record to the Manager and Front Desk Staff presets and
 * finance.deposit.refund to the Manager, as recorded role changes (G7).
 *
 * "Direct" is now a reservation type. A property that had already typed it as
 * an online booking source keeps its row; it is only reported in the log.
 */
class SeedDepositGrants extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $definitions = $this->definitions();
        $definitions->grant('Reservation Types phase 3: deposits, approved 2026-12-03', 'SeedDepositGrants');

        $rows = $this->fetchAll(
            "SELECT property_id, code, name FROM booking_sources
             WHERE code = 'direct' OR LOWER(TRIM(name)) IN ('direct', 'direct booking')",
        );
        foreach ($rows as $row) {
            Log::warning(sprintf(
                'Booking source "%s" (code %s) of property %d reads as the new Direct type; review it.',
                $row['name'],
                $row['code'],
                $row['property_id'],
            ));
        }
        Log::info(sprintf('Booking sources named Direct found: %d', count($rows)));
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $definitions = $this->definitions();
        $reason = 'Rolled back: SeedDepositGrants';
        $definitions->revoke('admin', ['finance.deposit.record', 'finance.deposit.refund'], $reason, 'SeedDepositGrants');
        $definitions->revoke('receptionist', ['finance.deposit.record'], $reason, 'SeedDepositGrants');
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
