<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * A property's pay-period schedules (Time keeping T1). Rows are only ever
 * added: a change is a new row that starts at the next period, so an earlier
 * period keeps the schedule it was cut by (App\Time\PayPeriods). Each new row is
 * recorded in config_changes.
 */
class PayPeriodSchedulesTable extends Table
{
    public const TYPES = ['semi_monthly', 'monthly', 'weekly', 'biweekly'];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'pay_period',
            'defaultImpact' => ConfigChangesTable::IMPACT_OPERATIONAL,
        ]);
        $this->setTable('pay_period_schedules');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);
        // Rows are only ever added (a change is a new row): saving an existing
        // one or deleting any is refused, so an earlier period keeps its schedule.
        $this->addBehavior('AppendOnly');
    }
}
