<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use DateTimeInterface;

/**
 * Timesheet ledger (Time keeping T1, slice 3): every submit, approval and
 * reopening, with who, for whom (`staff_id`, a real column), which period and
 * the request. A Manager submitting on someone's behalf records both people:
 * the actor and `staff_id`. All three types reach Operations → Activity.
 */
class TimesheetEventsTable extends Table
{
    use AppendOnlyTableTrait;
    use EventLedgerTableTrait;

    /** The period went to approval, by the person or on their behalf. */
    public const SUBMITTED = 'submitted';
    /** Approved by someone other than the person and the preparer (K1). */
    public const APPROVED = 'approved';
    /** A submitted or approved period reopened for correction. */
    public const REOPENED = 'reopened';

    public const TYPES = [self::SUBMITTED, self::APPROVED, self::REOPENED];

    public const REQUIRES_REASON = [self::REOPENED];

    public const REASON_GRACE = [];

    public const FEED_TYPES = [self::SUBMITTED, self::APPROVED, self::REOPENED];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('timesheet_events');
        $this->addBehavior('EventLedger', [
            'subjectKey' => 'timesheet_id',
            'subjectType' => 'timesheet',
            'indexTypes' => self::FEED_TYPES,
        ]);
    }

    /**
     * The timesheet as it stood: ids, the period and the totals.
     *
     * @param \Cake\Datasource\EntityInterface $sheet A timesheet.
     * @return array<string, mixed>
     */
    public function snapshotOf(EntityInterface $sheet): array
    {
        $start = $sheet->get('period_start');
        $end = $sheet->get('period_end');

        return [
            'timesheet_id' => (int)$sheet->get('id'),
            'staff_id' => (int)$sheet->get('user_id'),
            'period_start' => $start instanceof DateTimeInterface ? $start->format('Y-m-d') : $start,
            'period_end' => $end instanceof DateTimeInterface ? $end->format('Y-m-d') : $end,
            'worked_minutes' => (int)$sheet->get('worked_minutes'),
            'entry_count' => (int)$sheet->get('entry_count'),
        ];
    }
}
