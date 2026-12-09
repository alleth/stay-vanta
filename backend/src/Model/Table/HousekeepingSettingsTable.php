<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's housekeeping setting (Rooms R1): whether a cleaned room
 * must be inspected before it is Ready. One row per property, made when a
 * Manager first changes it; without one the default applies (inspection
 * required). Configuration, so every change is recorded in config_changes.
 */
class HousekeepingSettingsTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'housekeeping_settings',
            'defaultImpact' => ConfigChangesTable::IMPACT_OPERATIONAL,
        ]);
        $this->setTable('housekeeping_settings');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Whether a cleaned room at this property waits for an inspection.
     */
    public function inspectionRequired(int $propertyId): bool
    {
        $row = $this->find()->select(['inspection_required'])->where(['property_id' => $propertyId])->first();

        return $row === null ? true : (bool)$row->inspection_required;
    }
}
