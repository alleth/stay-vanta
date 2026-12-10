<?php
declare(strict_types=1);

namespace App\Model\Finance;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Who may approve a void, and on what basis (Void & Reissue V4, V5, VN3, VN13).
 * Decided by permissions, never by role codes: a person "holds" approval only
 * with an active membership at the property whose role grants
 * `finance.invoice.void_approve`. Relative to the requester an approver is
 * HIGHER (the requester's permissions are a strict subset of theirs), LOWER
 * (a strict subset of the requester's: never an approver) or a PEER (anything
 * else). The Platform Owner holds no membership at a hotel, so is never found.
 *
 * Order: HIGHER, then PEER, then SELF_APPROVED, at every tier. A PEER may
 * decide while a HIGHER exists only once the request has waited
 * `WAIT_DAYS` (flagged PEER_AFTER_WAIT). Self-approval is the last resort: no
 * other holder of the same or a higher tier.
 */
final class VoidApprovals
{
    public const HIGHER = 'HIGHER';
    public const PEER = 'PEER';
    public const PEER_AFTER_WAIT = 'PEER_AFTER_WAIT';
    public const SELF_APPROVED = 'SELF_APPROVED_NO_HIGHER_APPROVER';

    public const BASES = [self::HIGHER, self::PEER, self::PEER_AFTER_WAIT, self::SELF_APPROVED];

    /** Days a request waits for a higher approver before a peer may decide it (decided by Alleth). */
    public const WAIT_DAYS = 3;

    /**
     * The people other than the requester who hold approval at the property,
     * by tier relative to the requester.
     *
     * @return array{higher: array<int, string>, peers: array<int, string>} User id => name.
     */
    public static function approvers(int $propertyId, int $requesterId): array
    {
        $rows = TableRegistry::getTableLocator()->get('PropertyMemberships')->find('active')
            ->select(['user_id' => 'PropertyMemberships.user_id', 'role_id' => 'PropertyMemberships.role_id', 'name' => 'Users.name'])
            ->innerJoinWith('Users')
            ->where(['PropertyMemberships.property_id' => $propertyId])
            ->disableHydration()->all();
        $mine = self::grantsOf($rows->toList(), $requesterId);
        $higher = [];
        $peers = [];
        foreach ($rows as $row) {
            $userId = (int)$row['user_id'];
            if ($userId === $requesterId) {
                continue;
            }
            $theirs = StaffHierarchy::grants((int)$row['role_id']);
            if (!in_array(Permissions::FINANCE_INVOICE_VOID_APPROVE, $theirs, true)) {
                continue;
            }
            $theirsOverMine = array_diff($mine, $theirs) === [] && count($theirs) > count($mine);
            $lower = array_diff($theirs, $mine) === [] && count($theirs) < count($mine);
            if ($theirsOverMine) {
                $higher[$userId] = (string)$row['name'];
            } elseif (!$lower) {
                $peers[$userId] = (string)$row['name'];
            }
        }

        return ['higher' => $higher, 'peers' => $peers];
    }

    /**
     * The basis the actor would have deciding this request now, or null with
     * the reason they cannot.
     *
     * @return array{basis: ?string, refusal: ?string, blocked_by: ?string, waits_for: ?string}
     */
    public static function basisFor(
        int $propertyId,
        int $requesterId,
        int $actorId,
        DateTime $requestedAt,
    ): array {
        $approvers = self::approvers($propertyId, $requesterId);
        $higher = $approvers['higher'];
        $peers = $approvers['peers'];
        $waits = $higher !== [] ? 'HIGHER' : ($peers !== [] ? 'PEER' : null);

        if ($actorId === $requesterId) {
            if ($higher === [] && $peers === []) {
                return ['basis' => self::SELF_APPROVED, 'refusal' => null, 'blocked_by' => null, 'waits_for' => null];
            }
            $who = $higher !== [] ? reset($higher) : reset($peers);

            return [
                'basis' => null,
                'refusal' => 'You asked for this void, so someone else must approve it.',
                'blocked_by' => $who === false ? null : $who,
                'waits_for' => $waits,
            ];
        }
        if (isset($higher[$actorId])) {
            return ['basis' => self::HIGHER, 'refusal' => null, 'blocked_by' => null, 'waits_for' => null];
        }
        if (isset($peers[$actorId])) {
            if ($higher === []) {
                return ['basis' => self::PEER, 'refusal' => null, 'blocked_by' => null, 'waits_for' => null];
            }
            $waited = $requestedAt->addDays(self::WAIT_DAYS);
            if (!$waited->isFuture()) {
                return ['basis' => self::PEER_AFTER_WAIT, 'refusal' => null, 'blocked_by' => null, 'waits_for' => null];
            }

            return [
                'basis' => null,
                'refusal' => 'A higher approver must decide this first; it falls to a peer after '
                    . self::WAIT_DAYS . ' days.',
                'blocked_by' => (string)reset($higher),
                'waits_for' => 'HIGHER',
            ];
        }

        return [
            'basis' => null,
            'refusal' => 'Your role cannot approve a void requested by someone at or above its level.',
            'blocked_by' => null,
            'waits_for' => $waits,
        ];
    }

    /**
     * Throwing form of basisFor().
     *
     * @throws \Cake\Http\Exception\ForbiddenException
     */
    public static function requireBasis(int $propertyId, int $requesterId, int $actorId, DateTime $requestedAt): string
    {
        $answer = self::basisFor($propertyId, $requesterId, $actorId, $requestedAt);
        if ($answer['basis'] === null) {
            throw new ForbiddenException((string)$answer['refusal']);
        }

        return $answer['basis'];
    }

    /**
     * How many people other than `$exceptUserId` hold a permission at the property (active
     * membership, role grants it). For "is anyone else able to settle" (V7).
     */
    public static function otherHolders(int $propertyId, string $permission, int $exceptUserId): int
    {
        $rows = TableRegistry::getTableLocator()->get('PropertyMemberships')->find('active')
            ->select(['user_id' => 'PropertyMemberships.user_id', 'role_id' => 'PropertyMemberships.role_id'])
            ->where(['PropertyMemberships.property_id' => $propertyId])
            ->disableHydration()->all();
        $count = 0;
        foreach ($rows as $row) {
            if ((int)$row['user_id'] !== $exceptUserId && in_array($permission, StaffHierarchy::grants((int)$row['role_id']), true)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param list<array<string, mixed>> $rows Active membership rows (`user_id`, `role_id`).
     * @return list<string>
     */
    private static function grantsOf(array $rows, int $userId): array
    {
        foreach ($rows as $row) {
            if ((int)$row['user_id'] === $userId) {
                return StaffHierarchy::grants((int)$row['role_id']);
            }
        }

        return [];
    }
}
