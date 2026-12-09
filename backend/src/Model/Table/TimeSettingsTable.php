<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's break settings (Time keeping T1): one row per property, made
 * when a Manager first saves them; without one breaks are off. Configuration,
 * so every change is recorded in config_changes.
 */
class TimeSettingsTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'time_settings',
            'defaultImpact' => ConfigChangesTable::IMPACT_OPERATIONAL,
        ]);
        $this->setTable('time_settings');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }
}
