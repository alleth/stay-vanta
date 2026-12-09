<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * RoomRates model.
 *
 * @method \App\Model\Entity\RoomRate newEmptyEntity()
 * @method \App\Model\Entity\RoomRate get(mixed $primaryKey, array $options = [])
 */
class RoomRatesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        // Every change is recorded in config_changes (build step 9).
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'room_rate',
            'defaultImpact' => ConfigChangesTable::IMPACT_PRICE,
            'impacts' => [
                'base_rate' => ConfigChangesTable::IMPACT_PRICE,
                'room_id' => ConfigChangesTable::IMPACT_PRICE,
                'description' => ConfigChangesTable::IMPACT_OPERATIONAL,
            ],
        ]);

        $this->setTable('room_rates');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Properties');
        // SF-2026-006: only a room of the rate's own property ever joins.
        $this->belongsTo('Rooms', [
            'conditions' => ['Rooms.property_id = RoomRates.property_id'],
        ]);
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

        // What the guest gets: amenities & bed type shown on the Rates tab.
        $validator
            ->scalar('description')
            ->maxLength('description', 255)
            ->allowEmptyString('description');

        $validator
            ->numeric('base_rate')
            ->greaterThanOrEqual('base_rate', 0)
            ->requirePresence('base_rate', 'create');

        return $validator;
    }
}
