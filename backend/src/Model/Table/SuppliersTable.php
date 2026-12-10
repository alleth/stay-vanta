<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * Suppliers (Inventory, Purchasing A3, contract P1): who a property buys
 * from. Configuration, so every change is a `config_changes` row (entity
 * `supplier`). Soft-deleted only, and only while no purchase order names it:
 * a supplier with orders is deactivated instead, and its contact details are
 * kept for the audit trail (Q8, approved by Alleth with HAG-14 item 7b).
 */
class SuppliersTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'supplier',
            'defaultImpact' => ConfigChangesTable::IMPACT_ADMINISTRATIVE,
            'softDelete' => true,
            'ignore' => ['version'],
        ]);
        $this->setTable('suppliers');
        $this->setDisplayField('name');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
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
            ->maxLength('name', 120)
            ->requirePresence('name', 'create')
            ->notEmptyString('name', 'A supplier needs a name.');
        $validator->scalar('contact_person')->maxLength('contact_person', 120)->allowEmptyString('contact_person');
        $validator->scalar('phone')->maxLength('phone', 40)->allowEmptyString('phone');
        $validator->email('email', false, 'Enter a valid email address.')->maxLength('email', 120)
            ->allowEmptyString('email');
        $validator->scalar('address')->maxLength('address', 255)->allowEmptyString('address');
        $validator->scalar('note')->maxLength('note', 500)->allowEmptyString('note');
        $validator->boolean('active');

        return $validator;
    }
}
