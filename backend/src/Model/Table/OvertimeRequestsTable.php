<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * Overtime requests (Staff, OT1): the current state of each request. History is
 * the ledger (`overtime_events`); a request is never edited after a decision,
 * only revoked. Hours only. The actions that change a request arrive with OT2.
 */
class OvertimeRequestsTable extends Table
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const DECLINED = 'declined';
    public const WITHDRAWN = 'withdrawn';
    public const REVOKED = 'revoked';
    public const EXPIRED = 'expired';

    public const STATUSES = [
        self::PENDING,
        self::APPROVED,
        self::DECLINED,
        self::WITHDRAWN,
        self::REVOKED,
        self::EXPIRED,
    ];

    /** A person has one of these per day at most (design review section 7). */
    public const ACTIVE = [self::PENDING, self::APPROVED];

    public const PLANNED = 'planned';
    public const WORKED = 'worked';
    public const KINDS = [self::WORKED, self::PLANNED];

    /** Quarter hours, 0.25 to 12. */
    public const HOURS_MIN = 0.25;
    public const HOURS_MAX = 12.0;

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('overtime_requests');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }
}
