<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * FoodMenuItems model.
 *
 * @method \App\Model\Entity\FoodMenuItem newEmptyEntity()
 * @method \App\Model\Entity\FoodMenuItem get(mixed $primaryKey, array $options = [])
 */
class FoodMenuItemsTable extends Table
{
    public const TYPES = ['food', 'linen'];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        // Every change is recorded in config_changes (build step 9).
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'menu_item',
            'defaultImpact' => ConfigChangesTable::IMPACT_PRICE,
            'impacts' => [
                'price' => ConfigChangesTable::IMPACT_PRICE,
                'is_available' => ConfigChangesTable::IMPACT_OPERATIONAL,
                'name' => ConfigChangesTable::IMPACT_OPERATIONAL,
                'type' => ConfigChangesTable::IMPACT_OPERATIONAL,
                'inventory_item_id' => ConfigChangesTable::IMPACT_OPERATIONAL,
            ],
        ]);

        $this->setTable('food_menu_items');
        $this->setDisplayField('name');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Properties');
        $this->belongsTo('InventoryItems');
        $this->hasMany('FoodMenuItemIngredients', ['dependent' => true]);
        $this->hasMany('FoodMenuItemOptionGroups', ['dependent' => true]);
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('property_id', 'create')
            ->integer('property_id');

        $validator->inList('type', self::TYPES, 'Type must be food or linen.');

        $validator
            ->scalar('name')
            ->maxLength('name', 150)
            ->requirePresence('name', 'create')
            ->notEmptyString('name');

        $validator
            ->numeric('price')
            ->greaterThanOrEqual('price', 0)
            ->requirePresence('price', 'create');

        return $validator;
    }
}
