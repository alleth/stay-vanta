<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;

/**
 * Who holds which role at which property (Permissions Phase 2, build step
 * 10b). A membership is never deleted: leaving a property sets `ended_at`,
 * and every grant, role change and end is an access event.
 */
class PropertyMembershipsTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('property_memberships');
        $this->addBehavior('Timestamp');
        $this->belongsTo('Users');
        $this->belongsTo('Properties');
        $this->belongsTo('Roles');
    }

    /**
     * A membership names a person, a property and a role that exist (there
     * are no foreign keys; a ghost property once got two staff accounts).
     *
     * @param \Cake\ORM\RulesChecker $rules The rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn('user_id', 'Users', 'This person does not exist.'), 'userExists');
        $rules->add($rules->existsIn('property_id', 'Properties', 'This property does not exist.'), 'propertyExists');
        $rules->add($rules->existsIn('role_id', 'Roles', 'This role does not exist.'), 'roleExists');

        return $rules;
    }

    /**
     * Memberships not ended.
     *
     * @param \Cake\ORM\Query\SelectQuery $query The query.
     * @return \Cake\ORM\Query\SelectQuery
     */
    public function findActive(SelectQuery $query): SelectQuery
    {
        return $query->where([$this->aliasField('ended_at') . ' IS' => null]);
    }
}
