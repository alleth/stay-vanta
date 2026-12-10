<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use DateTimeInterface;

/**
 * Overtime ledger (Staff, OT1, contract specs/overtime-filing-design-review.md
 * section 4): every step of an overtime request, with who, when and (for a
 * decline, a revocation or a filing on someone's behalf) why. Subject
 * `overtime_request_id`; `staff_id` is the person the request is about, with
 * `work_date` and `hours` as real columns so a person's history can be listed
 * and summed. Written under a lock on the person's `users` row, then the
 * request. The exceptions reach Operations → Activity; routine steps stay in
 * the request's history. Hours only: nothing here reaches Finance.
 */
class OvertimeEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** The person filed their own request. */
    public const FILED = 'filed';
    /** A Manager filed it for someone (forgotten); needs a reason. */
    public const FILED_ON_BEHALF = 'filed_on_behalf';
    /** An approver approved it. */
    public const APPROVED = 'approved';
    /** Approved by the system because the approval switch is off (`changes.responsible` names the filer). */
    public const APPROVED_AUTOMATICALLY = 'approved_automatically';
    /** An approver turned it down; needs a reason. */
    public const DECLINED = 'declined';
    /** The person took back their own pending request. */
    public const WITHDRAWN = 'withdrawn';
    /** An approval was taken back while the period is open; needs a reason. */
    public const REVOKED = 'revoked';
    /** A pending request ran past the filing window (the system; nothing else ends it). */
    public const EXPIRED = 'expired';

    public const TYPES = [
        self::FILED,
        self::FILED_ON_BEHALF,
        self::APPROVED,
        self::APPROVED_AUTOMATICALLY,
        self::DECLINED,
        self::WITHDRAWN,
        self::REVOKED,
        self::EXPIRED,
    ];

    public const REQUIRES_REASON = [
        self::FILED_ON_BEHALF,
        self::DECLINED,
        self::REVOKED,
    ];

    public const REASON_GRACE = [];

    /** The exceptions; filing, withdrawing and expiring stay in the request's history. */
    public const FEED_TYPES = [
        self::FILED_ON_BEHALF,
        self::APPROVED,
        self::APPROVED_AUTOMATICALLY,
        self::DECLINED,
        self::REVOKED,
    ];

    /** The steps that make a person the request's preparer: they never decide it. */
    public const PREPARED = [self::FILED_ON_BEHALF];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('overtime_events');
        $this->addBehavior('EventLedger', [
            'subjectKey' => 'overtime_request_id',
            'subjectType' => 'overtime_request',
            'indexTypes' => self::FEED_TYPES,
        ]);
    }

    /**
     * The request as it stood: ids and the hotel day (names are added by the caller).
     *
     * @param \Cake\Datasource\EntityInterface $request An overtime request.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $request): array
    {
        $day = $request->get('work_date');

        return [
            'overtime_request_id' => (int)$request->get('id'),
            'staff_id' => (int)$request->get('staff_id'),
            'work_date' => $day instanceof DateTimeInterface ? $day->format('Y-m-d') : $day,
            'hours' => (float)$request->get('hours'),
            'filed_by' => (int)$request->get('filed_by'),
        ];
    }
}
