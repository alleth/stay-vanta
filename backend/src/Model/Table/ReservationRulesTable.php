<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's rules for holding a booking: one row per property, made when
 * a Manager first changes them; the defaults apply without one
 * (App\Model\ReservationRules). Configuration, so every change is recorded in
 * config_changes.
 */
class ReservationRulesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'reservation_rule',
            'defaultImpact' => ConfigChangesTable::IMPACT_BOOKING,
        ]);
        $this->setTable('reservation_rules');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }
}
