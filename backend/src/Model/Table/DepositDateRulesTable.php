<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's limits on entering a deposit for an earlier day (G4, G5):
 * one row per property, made when a Manager first changes them; the defaults
 * apply without one (App\Model\Finance\DepositDateRules). Configuration, so
 * every change is recorded in config_changes.
 */
class DepositDateRulesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'deposit_date_rule',
            'defaultImpact' => ConfigChangesTable::IMPACT_OPERATIONAL,
        ]);
        $this->setTable('deposit_date_rules');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }
}
