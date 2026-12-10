<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's overtime settings (Staff, OT1, approved by Alleth with HAG-14
 * item 8): the filing window in hotel days, the optional daily threshold and
 * whether a request needs approval. One row per property, made when a setting is
 * first saved; without one the defaults apply (3 days, no threshold, approval
 * required). Configuration, so every change is recorded in config_changes
 * (entity `overtime_setting`). The window and threshold are a Manager's
 * (`settings.payroll.edit`); the approval switch is the Property Owner's alone
 * (`settings.overtime.edit`).
 */
class OvertimeSettingsTable extends Table
{
    public const DEFAULT_FILING_DAYS = 3;
    public const FILING_DAYS_MIN = 1;
    public const FILING_DAYS_MAX = 14;
    public const THRESHOLD_MAX = 24;

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'overtime_setting',
            'defaultImpact' => ConfigChangesTable::IMPACT_OPERATIONAL,
        ]);
        $this->setTable('overtime_settings');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }
}
