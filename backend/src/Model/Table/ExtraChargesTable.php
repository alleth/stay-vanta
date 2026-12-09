<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Event\EventContext;
use App\Model\Entity\ExtraCharge;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * ExtraCharges model — admin-configurable surcharges per property.
 *
 * @method \App\Model\Entity\ExtraCharge newEmptyEntity()
 * @method \App\Model\Entity\ExtraCharge get(mixed $primaryKey, array $options = [])
 */
class ExtraChargesTable extends Table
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
            'entityType' => 'extra_charge',
            'defaultImpact' => ConfigChangesTable::IMPACT_PRICE,
            'impacts' => [
                'amount' => ConfigChangesTable::IMPACT_PRICE,
                'is_active' => ConfigChangesTable::IMPACT_BOOKING,
                'name' => ConfigChangesTable::IMPACT_ADMINISTRATIVE,
                'code' => ConfigChangesTable::IMPACT_ADMINISTRATIVE,
            ],
            'softDelete' => true,
        ]);

        $this->setTable('extra_charges');
        $this->setDisplayField('name');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Properties');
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

        $validator
            ->scalar('name')
            ->maxLength('name', 100)
            ->requirePresence('name', 'create')
            ->notEmptyString('name');

        $validator
            ->numeric('amount')
            ->greaterThanOrEqual('amount', 0, 'Amount cannot be negative.');

        return $validator;
    }

    /**
     * The property's built-in early check-in fee row, created (at 0) on first
     * access so the Extra Charges tab and the check-in flow always have it.
     */
    public function earlyCheckInFor(int $propertyId): ExtraCharge
    {
        $charge = $this->find()
            ->where(['property_id' => $propertyId, 'code' => ExtraCharge::CODE_EARLY_CHECK_IN])
            ->first();

        if ($charge === null) {
            $charge = $this->newEntity([
                'property_id' => $propertyId,
                'code' => ExtraCharge::CODE_EARLY_CHECK_IN,
                'name' => 'Early check-in',
                'amount' => 0,
                'is_active' => true,
            ]);
            // Created by the system, not by whoever opened the list (step 9).
            $this->saveOrFail($charge, [
                'eventContext' => EventContext::system($propertyId, 'seed-early-check-in'),
            ]);
        }

        return $charge;
    }
}
