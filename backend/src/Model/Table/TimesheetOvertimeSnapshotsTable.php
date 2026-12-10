<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * The approved overtime of a period at the moment its timesheet was submitted
 * (Staff, OT1): one row per approved request, per submission. Append-only: a
 * resubmit after a reopen writes the next `submission_no` beside the old rows.
 * Written in the same transaction as the submit (OT3).
 */
class TimesheetOvertimeSnapshotsTable extends Table
{
    use AppendOnlyTableTrait;

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('timesheet_overtime_snapshots');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->addBehavior('AppendOnly');
    }
}
