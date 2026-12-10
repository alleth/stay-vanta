<?php
declare(strict_types=1);

namespace App\Time;

use App\Model\Table\OvertimeRequestsTable;
use App\Model\Table\TimesheetEventsTable;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Overtime as the timesheet shows and keeps it (Staff, OT3; contract
 * specs/overtime-filing-design-review.md sections 7 and 14, Q-OT6): the
 * `overtime` block of a person's pay period, and the snapshot of approved
 * overtime written when the period is submitted. Hours only.
 */
final class OvertimeSheet
{
    /**
     * How many times the period has been submitted, counting the latest: the
     * snapshot's `submission_no`.
     */
    public static function submissionNo(int $propertyId, int $staffId, string $periodStart): int
    {
        return TableRegistry::getTableLocator()->get('TimesheetEvents')->find()->where([
            'property_id' => $propertyId,
            'staff_id' => $staffId,
            'period_start' => $periodStart,
            'event_type' => TimesheetEventsTable::SUBMITTED,
        ])->count();
    }

    /**
     * Write the approved overtime of the period as the next submission's
     * snapshot. Call in the submit's transaction, after the `submitted`
     * event is recorded, with the period's requests locked.
     *
     * @param \Cake\Datasource\EntityInterface $sheet The saved timesheet.
     * @param list<\Cake\Datasource\EntityInterface> $approved The period's approved requests.
     * @return int Rows written.
     */
    public static function snapshot(EntityInterface $sheet, array $approved, DateTime $now): int
    {
        $propertyId = (int)$sheet->get('property_id');
        $userId = (int)$sheet->get('user_id');
        $threshold = Overtime::settings($propertyId)['threshold_hours'];
        $days = array_map(fn($r) => $r->get('work_date')->format('Y-m-d'), $approved);
        $worked = Overtime::workedHours($propertyId, [$userId], $days, $now);
        $written = 0;
        $snapshots = TableRegistry::getTableLocator()->get('TimesheetOvertimeSnapshots');
        $start = $sheet->get('period_start');
        $no = self::submissionNo(
            (int)$sheet->get('property_id'),
            (int)$sheet->get('user_id'),
            substr((string)(is_object($start) ? $start->format('Y-m-d') : $start), 0, 10),
        );
        foreach ($approved as $request) {
            $day = $request->get('work_date')->format('Y-m-d');
            $hours = self::counted($request, $worked[$userId . '|' . $day] ?? 0.0, $threshold);
            if ($hours <= 0) {
                continue;
            }
            $written++;
            $snapshots->saveOrFail($snapshots->newEntity([
                'property_id' => (int)$sheet->get('property_id'),
                'timesheet_id' => (int)$sheet->get('id'),
                'submission_no' => $no,
                'staff_id' => (int)$request->get('staff_id'),
                'work_date' => $request->get('work_date')->format('Y-m-d'),
                'hours' => $hours,
                'overtime_request_id' => (int)$request->get('id'),
                'auto_approved' => (bool)$request->get('auto_approved'),
            ], ['accessibleFields' => ['*' => true]]), ['atomic' => false]);
        }

        return $written;
    }

    /**
     * The hours an approved request counts for: a `worked` one as approved; a `planned` one is only
     * a pre-clearance, so it counts no more than what was worked above the threshold that day.
     *
     * @param \Cake\Datasource\EntityInterface $request An approved request.
     */
    public static function counted(EntityInterface $request, float $worked, ?float $threshold): float
    {
        $hours = Overtime::hours($request->get('hours'));
        if ($request->get('kind') !== OvertimeRequestsTable::PLANNED) {
            return $hours;
        }

        return round(min($hours, Overtime::cap($worked, $threshold)), 2);
    }

    /**
     * The `overtime` block for one person and pay period. A frozen
     * (submitted or approved) timesheet reads approved hours from its latest
     * snapshot; pending and declined stay live.
     *
     * @param array{start: string, end: string} $period The pay period.
     * @param \Cake\Datasource\EntityInterface|null $sheet The stored timesheet, if any.
     * @param bool $frozen Whether the timesheet is submitted or approved.
     * @return array<string, mixed>
     */
    public static function block(
        int $propertyId,
        int $userId,
        array $period,
        ?EntityInterface $sheet,
        bool $frozen,
        DateTime $now,
    ): array {
        $settings = Overtime::settings($propertyId);
        $threshold = $settings['threshold_hours'];
        $requests = TableRegistry::getTableLocator()->get('OvertimeRequests')->find()->where([
            'property_id' => $propertyId,
            'staff_id' => $userId,
            'work_date >=' => $period['start'],
            'work_date <=' => $period['end'],
        ])->all();

        $pendingHours = 0.0;
        $pendingCount = 0;
        $declined = 0.0;
        $activeByDay = [];
        $live = [];
        foreach ($requests as $r) {
            $day = $r->work_date->format('Y-m-d');
            $hours = Overtime::hours($r->hours);
            if ($r->status === OvertimeRequestsTable::PENDING) {
                $pendingHours += $hours;
                $pendingCount++;
                $activeByDay[$day] = ($activeByDay[$day] ?? 0.0) + $hours;
            } elseif ($r->status === OvertimeRequestsTable::DECLINED) {
                $declined += $hours;
            } elseif ($r->status === OvertimeRequestsTable::APPROVED) {
                $live[$day] = [
                    'hours' => $hours,
                    'auto' => (bool)$r->auto_approved,
                    'planned' => $r->kind === OvertimeRequestsTable::PLANNED,
                ];
                $activeByDay[$day] = ($activeByDay[$day] ?? 0.0) + $hours;
            }
        }

        $approvedByDay = $live;
        $isSnapshot = false;
        if ($frozen && $sheet !== null) {
            $isSnapshot = true;
            $no = self::submissionNo($propertyId, $userId, $period['start']);
            $rows = TableRegistry::getTableLocator()->get('TimesheetOvertimeSnapshots')->find()->where([
                'timesheet_id' => (int)$sheet->get('id'),
                'submission_no' => $no,
            ])->all();
            $approvedByDay = [];
            foreach ($rows as $row) {
                $day = $row->work_date->format('Y-m-d');
                $approvedByDay[$day] = [
                    'hours' => Overtime::hours($row->hours),
                    'auto' => (bool)$row->auto_approved,
                ];
            }
        }

        $days = [];
        for ($d = $period['start']; $d <= $period['end']; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $days[] = $d;
        }
        $worked = Overtime::workedHours($propertyId, [$userId], $days, $now);

        $byDay = [];
        $approvedTotal = 0.0;
        $autoTotal = 0.0;
        $hintTotal = 0.0;
        foreach ($days as $day) {
            $approved = $approvedByDay[$day]['hours'] ?? 0.0;
            $auto = $approvedByDay[$day]['auto'] ?? false;
            $hours = $worked[$userId . '|' . $day] ?? 0.0;
            $planned = $approvedByDay[$day]['planned'] ?? false;
            if ($planned) {
                $approved = round(min($approved, Overtime::cap($hours, $threshold)), 2);
            }
            $over = Overtime::overThreshold($hours, $threshold);
            $hint = $over === null ? 0.0 : round(max(0.0, $over - ($activeByDay[$day] ?? 0.0)), 2);
            $below = !$planned && $approved > 0 && Overtime::cap($hours, $threshold) + 0.001 < $approved;
            $approvedTotal += $approved;
            $autoTotal += $auto ? $approved : 0.0;
            $hintTotal += $hint;
            if ($approved > 0 || $hint > 0 || $below) {
                $byDay[] = [
                    'date' => $day,
                    'approved_hours' => $approved,
                    'unfiled_hint_hours' => $hint,
                    'auto_approved' => $auto && $approved > 0,
                    'below_approved_overtime' => $below,
                ];
            }
        }

        return [
            'approved_hours' => round($approvedTotal, 2),
            'pending_hours' => round($pendingHours, 2),
            'pending_count' => $pendingCount,
            'declined_hours' => round($declined, 2),
            'unfiled_hint_hours' => round($hintTotal, 2),
            'snapshot' => $isSnapshot,
            'submit_blocked_by_overtime' => !$frozen && $pendingCount > 0,
            'auto_approved_hours' => round($autoTotal, 2),
            'by_day' => $byDay,
        ];
    }
}
