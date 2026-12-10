<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's purchasing setting (P15, approved by Alleth with HAG-14
 * item 7b): whether a purchase order must be approved by someone other than
 * the people who prepared it. One row per property, made when the Property
 * Owner first changes it; without one the default applies (approval
 * required). Configuration, so every change is recorded in config_changes.
 */
class PurchasingSettingsTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'purchasing_settings',
            'defaultImpact' => ConfigChangesTable::IMPACT_OPERATIONAL,
        ]);
        $this->setTable('purchasing_settings');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Whether a purchase order at this property must be approved by someone else.
     */
    public function approvalRequired(int $propertyId): bool
    {
        $row = $this->find()->select(['approval_required'])->where(['property_id' => $propertyId])->first();

        return $row === null ? true : (bool)$row->approval_required;
    }
}
