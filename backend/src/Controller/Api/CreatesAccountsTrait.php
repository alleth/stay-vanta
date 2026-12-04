<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\StaffHierarchy;
use App\Model\Entity\User;
use App\Model\Table\AccessEventsTable;
use Cake\Http\Exception\BadRequestException;

/**
 * Making a person's account: the account, its role at a property and the two
 * access events. Used by Staff and by adding a subscriber with its Manager.
 * For controllers that extend Api\AppController.
 */
trait CreatesAccountsTrait
{
    /**
     * Save a new account with a membership at the property, and record both.
     * Call inside a transaction, and roll it back when this answers false
     * (the account didn't validate; its errors say why).
     */
    private function createAccount(User $user, int $roleId, int $propertyId): bool
    {
        // The role as it stands now, locked: an archive can't slip in between.
        $role = $this->lockAssignableRole($roleId);
        if (!$this->fetchTable('Users')->save($user, ['atomic' => false])) {
            return false;
        }
        // Recorded before the membership exists, so its property is named
        // here rather than looked up (Phase 3d-1).
        $this->recordAccess($this->eventContext(), AccessEventsTable::ACCOUNT_CREATED, $user, [
            'changes' => ['after' => $this->accountValues($user, $role, $propertyId)],
            'propertyId' => $propertyId,
        ]);
        $this->grantMembership($user, $role, $propertyId);

        return true;
    }

    /**
     * An account as the API shows it (3D2-D2): `role`, `role_id`, `role_name`
     * and `property_id` from its active membership, so the response is what it
     * was while users.role / users.property_id were written. Output only; the
     * entity isn't saved again.
     */
    private function presented(User $user): User
    {
        $role = StaffHierarchy::rolesOf([(int)$user->id])[(int)$user->id] ?? null;
        if ($role !== null) {
            $this->presentRole($user, $role);
        }

        return $user;
    }

    /**
     * @param array{id: int, code: string, name: string, property_id: int} $role The membership's role.
     */
    private function presentRole(User $user, array $role): void
    {
        $user->set('role', $role['code']);
        $user->set('role_id', $role['id']);
        $user->set('role_name', $role['name']);
        $user->set('property_id', $role['property_id']);
    }

    /**
     * Re-read a role with FOR UPDATE inside the transaction and check it can
     * still be given (Phase 3c-2): property-scoped, assignable, not archived.
     * RoleDefinitions::archive() takes the same lock, so an archive and an
     * assignment can't both pass.
     *
     * @return array{id: int, code: string, name: string, kind: string}
     */
    private function lockAssignableRole(int $roleId): array
    {
        $role = $this->fetchTable('Roles')->find()
            ->select(['id', 'code', 'name', 'kind', 'scope', 'archived_at'])
            ->where(['id' => $roleId])->epilog('FOR UPDATE')->disableHydration()->first();
        if (
            $role === null || $role['scope'] !== 'property' || $role['archived_at'] !== null
            || !in_array($role['kind'], StaffHierarchy::ASSIGNABLE_KINDS, true)
        ) {
            throw new BadRequestException('This role can no longer be given. Choose another.');
        }

        return ['id' => (int)$role['id'], 'code' => $role['code'], 'name' => $role['name'], 'kind' => $role['kind']];
    }

    /**
     * A role as an event records it: id, code and name at that moment.
     *
     * @param array<string, mixed> $role
     * @return array{id: int, code: string, name: string}
     */
    private function roleValues(array $role): array
    {
        return ['id' => (int)$role['id'], 'code' => (string)$role['code'], 'name' => (string)$role['name']];
    }

    /**
     * An account's values for its creation event: never the password or the
     * email address (contact details stay out of ledgers).
     *
     * @param array{id: int, code: string, name: string} $role The role it starts with.
     * @param int $propertyId Where it starts.
     * @return array<string, mixed>
     */
    private function accountValues(User $user, array $role, int $propertyId): array
    {
        return [
            'name' => $user->name,
            'role' => $this->roleValues($role),
            'property_id' => $propertyId,
            'is_active' => (bool)$user->is_active,
        ];
    }

    /**
     * Give a new account its role at its property (step 10b): the membership
     * its access is read from, recorded as `membership_granted` in the
     * caller's transaction. The membership is the only record of the role
     * and property (users.role / users.property_id: not written since 3d-2).
     *
     * @param array{id: int, code: string, name: string} $role The locked role.
     */
    private function grantMembership(User $user, array $role, int $propertyId): void
    {
        $memberships = $this->fetchTable('PropertyMemberships');
        $membership = $memberships->saveOrFail($memberships->newEntity([
            'user_id' => (int)$user->id,
            'property_id' => $propertyId,
            'role_id' => $role['id'],
            'started_at' => $this->eventContext()->now,
        ], ['accessibleFields' => ['*' => true]]), ['atomic' => false]);
        $this->recordAccess($this->eventContext(), AccessEventsTable::MEMBERSHIP_GRANTED, $user, [
            'changes' => ['after' => ['property_id' => $propertyId, 'role' => $this->roleValues($role)]],
            'columns' => ['membership_id' => (int)$membership->id, 'role_id' => $role['id']],
        ]);
    }
}
