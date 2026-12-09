<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Each property's stock count setting (Inventory, contract 4a): whether a
 * count must be approved by someone other than the people who counted it.
 * One row per property, made when a Manager first changes it; without one the
 * default applies (approval required). Configuration, so every change is
 * recorded in config_changes.
 */
class StockCountSettingsTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'stock_count_settings',
            'defaultImpact' => ConfigChangesTable::IMPACT_OPERATIONAL,
        ]);
        $this->setTable('stock_count_settings');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Whether a count at this property must be approved by someone else.
     */
    public function approvalRequired(int $propertyId): bool
    {
        $row = $this->find()->select(['approval_required'])->where(['property_id' => $propertyId])->first();

        return $row === null ? true : (bool)$row->approval_required;
    }
}
