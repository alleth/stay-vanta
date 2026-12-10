<?php
declare(strict_types=1);

use App\Auth\RoleDefinitions;
use Cake\Cache\Cache;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;

/**
 * Void & Reissue grants (approved by Alleth; void-reissue contract VN15, Q8): the Manager holds
 * `finance.invoice.void_request`, `void_approve` (elevated: a reason is required) and `void_view`; the
 * Property Owner, who holds everything the Manager holds, gets them with the Manager's set; the
 * Accountant may request and view, never approve. Recorded as role changes (G7). Back end and screens
 * (VR1 to VR4) are already in production code, so nothing can be approved before this runs.
 *
 * A custom role that holds a starter code or name is skipped, never changed, and the skip is logged
 * here and in the log file (see S2).
 */
class SeedVoidReissueGrants extends BaseMigration
{
    private const MANAGER = [
        'finance.invoice.void_request',
        'finance.invoice.void_approve',
        'finance.invoice.void_view',
    ];

    /** What each role gains. The Property Owner is the Manager's set plus a marker. */
    private const GRANTS = [
        'admin' => self::MANAGER,
        'property_owner' => self::MANAGER,
        'accountant' => ['finance.invoice.void_request', 'finance.invoice.void_view'],
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        $result = $this->definitions()->grant(
            'Void & Reissue permissions, approved by Alleth (contract VN15, Q8)',
            'SeedVoidReissueGrants',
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
                'Rolled back: SeedVoidReissueGrants',
                'SeedVoidReissueGrants',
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
