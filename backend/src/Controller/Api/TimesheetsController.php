<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Event\ReasonRequiredException;
use App\Model\BusinessTime;
use App\Model\Table\OvertimeRequestsTable;
use App\Model\Table\TimeEntriesTable;
use App\Model\Table\TimesheetEventsTable;
use App\Model\Table\TimesheetsTable;
use App\Time\OvertimeSheet;
use App\Time\PayPeriods;
use App\Time\Timekeeping;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;

/**
 * Timesheets: a person's pay period, submitted, approved or reopened (Time
 * keeping T1, slice 3; contract: specs/timekeeping-t1-contract.md). A
 * person-period with no row is `open` (derived). Submitting snapshots the
 * totals and freezes the period's entries; approving needs someone who is
 * neither the person nor whoever prepared the submit (K1); reopening needs a
 * reason. Lock order: the person's `users` row, then their entries, then the
 * timesheet row.
 */
class TimesheetsController extends AppController
{
    private const MAX_PERIODS = 24;

    /**
     * GET /api/timesheets?from=&to=&user_id=&status= (staff.time.view; view_all for others)
     * → {total, counts, timesheets}
     *
     * One row per person per pay period over the range (the period holding
     * today when none is given). Your own, or everyone with a membership that
     * overlaps the period (leavers included) with `view_all`. `counts` cover
     * the whole range whatever `status` filters; `total` is after the filter.
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        $all = $this->can(Permissions::STAFF_TIME_VIEW_ALL);
        $periods = $this->periodsOf($propertyId);

        $status = (string)($this->request->getQuery('status') ?? '');
        if ($status !== '' && !in_array($status, TimesheetsTable::STATUSES, true)) {
            throw new BadRequestException('status is one of open, submitted, approved or reopened.');
        }
        $today = BusinessTime::todayString();
        $from = $this->dayParam('from');
        $to = $this->dayParam('to');
        $from ??= $to ?? $today;
        $to ??= $from;
        if ($from > $to) {
            throw new BadRequestException('from must not be after to.');
        }
        $list = $periods->between($from, $to, self::MAX_PERIODS);
        if (count($list) > self::MAX_PERIODS) {
            throw new BadRequestException('Choose a shorter range: at most 24 pay periods at a time.');
        }
        if ($list === []) {
            throw new BadRequestException('No pay period covers that range.');
        }

        $only = null;
        $asked = $this->request->getQuery('user_id');
        if ($asked !== null && $asked !== '') {
            if (!ctype_digit((string)$asked)) {
                throw new BadRequestException("user_id must be a person's id.");
            }
            $only = (int)$asked;
            if ($only !== $me && !$all) {
                throw new ForbiddenException('You can only see your own time.');
            }
            if (!Timekeeping::memberDuring($propertyId, $only, $list[0]['start'], $list[count($list) - 1]['end'])) {
                throw new NotFoundException('Person not found.');
            }
        } elseif (!$all) {
            $only = $me;
        }

        $people = [];
        foreach ($list as $i => $period) {
            $ids = $only !== null ? [$only] : Timekeeping::membersDuring($propertyId, $period['start'], $period['end']);
            $people[$i] = $ids;
        }
        $rows = $this->rows($propertyId, $list, $people);
        $counts = array_fill_keys(TimesheetsTable::STATUSES, 0);
        foreach ($rows as $row) {
            $counts[$row['status']]++;
        }
        if ($status !== '') {
            $rows = array_values(array_filter($rows, fn($r) => $r['status'] === $status));
        }

        $this->set(['total' => count($rows), 'counts' => $counts, 'timesheets' => $rows]);
        $this->viewBuilder()->setOption('serialize', ['total', 'counts', 'timesheets']);
    }

    /**
     * GET /api/timesheets/{user_id}/{period_start} → {timesheet, entries}
     */
    public function view(int $userId, string $periodStart): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $propertyId = $this->requiredPropertyId();
        $period = $this->periodAt($propertyId, $periodStart);
        $this->requireVisible($userId, $propertyId, $period);

        $row = $this->withOvertime($propertyId, $period, $this->rows($propertyId, [$period], [[$userId]])[0]);
        $entries = $this->fetchTable('TimeEntries')->find()->contain(['Breaks'])
            ->where([
                'TimeEntries.property_id' => $propertyId,
                'TimeEntries.user_id' => $userId,
                'TimeEntries.business_date >=' => $period['start'],
                'TimeEntries.business_date <=' => $period['end'],
            ])
            ->orderBy(['TimeEntries.clocked_in_at' => 'ASC', 'TimeEntries.id' => 'ASC'])->all()->toList();
        $now = DateTime::now();
        $statuses = Timekeeping::statusesOf($entries);
        $this->set([
            'timesheet' => $row,
            'entries' => array_map(
                fn($e) => TimeEntriesTable::present($e, $row['user_name'], $now, $statuses[(int)$e->id]),
                $entries,
            ),
        ]);
        $this->viewBuilder()->setOption('serialize', ['timesheet', 'entries']);
    }

    /**
     * GET /api/timesheets/{user_id}/{period_start}/history → {history}
     *
     * Submit, approve and reopen events of the period, newest first.
     */
    public function history(int $userId, string $periodStart): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $propertyId = $this->requiredPropertyId();
        $period = $this->periodAt($propertyId, $periodStart);
        $this->requireVisible($userId, $propertyId, $period);

        $rows = $this->fetchTable('TimesheetEvents')->find()
            ->where(['property_id' => $propertyId, 'staff_id' => $userId, 'period_start' => $period['start']])
            ->orderBy(['occurred_at' => 'DESC', 'id' => 'DESC'])->all()->toList();
        $names = $this->namesOf(array_values(array_filter(array_map(fn($r) => $r->actor_id, $rows))));
        $roleNames = StaffHierarchy::namesOf(array_map(fn($r) => $r->actor_role, $rows));
        $this->set('history', array_map(fn($r) => [
            'id' => (int)$r->id,
            'event' => $r->event_type,
            'at' => TimeEntriesTable::iso($r->occurred_at),
            'actor_id' => $r->actor_id !== null ? (int)$r->actor_id : null,
            'actor' => $r->actor_id !== null ? ($names[$r->actor_id] ?? null) : null,
            'actor_role' => $r->actor_role,
            'actor_role_name' => $roleNames[$r->actor_role] ?? null,
            'reason' => $r->reason,
            'changes' => $r->changes,
            'request_id' => $r->correlation_id,
        ], $rows));
        $this->viewBuilder()->setOption('serialize', ['history']);
    }

    /**
     * POST /api/timesheets/{user_id}/{period_start}/submit
     * (yourself with staff.time.clock; someone else with staff.timesheet.approve) → {timesheet}
     *
     * Sends a finished period to approval: snapshots the totals and freezes
     * its entries. A Manager submitting for someone records both people.
     * Refused: the period hasn't ended (hotel day), an entry or break still
     * open, nothing in it, already submitted or approved.
     */
    public function submit(int $userId, string $periodStart): void
    {
        $this->request->allowMethod('post');
        $me = (int)$this->currentUser->id;
        $this->authorize($userId === $me ? Permissions::STAFF_TIME_CLOCK : Permissions::STAFF_TIMESHEET_APPROVE);
        $propertyId = $this->requiredPropertyId();
        $period = $this->periodAt($propertyId, $periodStart);
        $this->requireVisible($userId, $propertyId, $period, true);
        if ($period['end'] >= BusinessTime::todayString()) {
            throw new BadRequestException("This pay period hasn't ended yet.");
        }
        $context = $this->eventContext();
        /** @var \App\Model\Table\TimesheetsTable $sheets */
        $sheets = $this->fetchTable('Timesheets');

        $sheets->getConnection()->transactional(
            function () use ($sheets, $propertyId, $userId, $period, $me, $context): void {
                Timekeeping::lockPerson($userId);
                // Lock order: person, their overtime requests, entries, timesheet.
                $overtime = $this->fetchTable('OvertimeRequests')->find()->where([
                    'property_id' => $propertyId,
                    'staff_id' => $userId,
                    'work_date >=' => $period['start'],
                    'work_date <=' => $period['end'],
                    'status IN' => OvertimeRequestsTable::ACTIVE,
                ])->epilog('FOR UPDATE')->all()->toList();
                $entries = $this->fetchTable('TimeEntries')->find()->contain(['Breaks'])
                    ->where([
                        'TimeEntries.property_id' => $propertyId,
                        'TimeEntries.user_id' => $userId,
                        'TimeEntries.business_date >=' => $period['start'],
                        'TimeEntries.business_date <=' => $period['end'],
                        'TimeEntries.status !=' => TimeEntriesTable::VOIDED,
                    ])->epilog('FOR UPDATE')->all()->toList();
                $sheet = $sheets->find()->where([
                    'property_id' => $propertyId, 'user_id' => $userId, 'period_start' => $period['start'],
                ])->epilog('FOR UPDATE')->first();
                if ($sheet !== null && in_array($sheet->status, TimesheetsTable::FROZEN, true)) {
                    throw new BadRequestException('This timesheet is already ' . $sheet->status . '.');
                }
                if ($entries === []) {
                    throw new BadRequestException('There is no time to submit in this period.');
                }
                $totals = Timekeeping::totals($entries, $context->now);
                if ($totals['open'] > 0) {
                    throw new BadRequestException('An entry in this period is still open: close it first.');
                }
                foreach ($overtime as $request) {
                    if ($request->status === OvertimeRequestsTable::PENDING) {
                        throw new BadRequestException(
                            'There is overtime waiting for a decision in this period: withdraw it or wait.',
                        );
                    }
                }
                $before = $sheet?->status;
                $sheet ??= $sheets->newEmptyEntity();
                $sheet->patch([
                    'property_id' => $propertyId,
                    'user_id' => $userId,
                    'period_start' => $period['start'],
                    'period_end' => $period['end'],
                    'status' => TimesheetsTable::SUBMITTED,
                    'worked_minutes' => $totals['worked'],
                    'paid_break_minutes' => $totals['paid_break'],
                    'unpaid_break_minutes' => $totals['unpaid_break'],
                    'entry_count' => $totals['count'],
                    'submitted_at' => $context->now,
                    'submitted_by' => $me,
                    'approved_at' => null,
                    'approved_by' => null,
                    'version' => $sheet->isNew() ? 1 : (int)$sheet->version + 1,
                ], ['guard' => false]);
                $sheets->saveOrFail($sheet, ['atomic' => false]);
                $this->record(TimesheetEventsTable::SUBMITTED, $sheet, [
                    'status' => [$before, TimesheetsTable::SUBMITTED],
                    'worked_minutes' => $totals['worked'],
                    'entry_count' => $totals['count'],
                    'on_behalf' => $me !== $userId,
                ]);
                OvertimeSheet::snapshot($sheet, $overtime, $context->now);
            },
        );

        $this->respondWithTimesheet($propertyId, $period, $userId);
    }

    /**
     * POST /api/timesheets/{user_id}/{period_start}/approve {version}
     * (staff.timesheet.approve) → {timesheet}
     *
     * Refused: your own (K1, 403), one you prepared (403: the approver is never
     * the preparer), not submitted (400), stale version (409). The totals are
     * the snapshot taken at submit.
     */
    public function approve(int $userId, string $periodStart): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_TIMESHEET_APPROVE);
        $me = (int)$this->currentUser->id;
        if ($userId === $me) {
            throw new ForbiddenException("You can't approve your own timesheet. Another Manager has to.");
        }
        $propertyId = $this->requiredPropertyId();
        $period = $this->periodAt($propertyId, $periodStart);
        $this->requireVisible($userId, $propertyId, $period, true);
        $version = $this->request->getData('version');
        $context = $this->eventContext();
        /** @var \App\Model\Table\TimesheetsTable $sheets */
        $sheets = $this->fetchTable('Timesheets');

        $sheets->getConnection()->transactional(
            function () use ($sheets, $propertyId, $userId, $period, $me, $version, $context): void {
                Timekeeping::lockPerson($userId);
                $sheet = $this->lockedSheet($propertyId, $userId, $period['start']);
                $this->refuseStale($sheet, $version);
                if ($sheet->status !== TimesheetsTable::SUBMITTED) {
                    throw new BadRequestException('Only a submitted timesheet can be approved.');
                }
                if ((int)$sheet->submitted_by === $me) {
                    throw new ForbiddenException("You prepared this timesheet, so you can't approve it.");
                }
                $sheet->patch([
                    'status' => TimesheetsTable::APPROVED,
                    'approved_at' => $context->now,
                    'approved_by' => $me,
                    'version' => (int)$sheet->version + 1,
                ], ['guard' => false]);
                $sheets->saveOrFail($sheet, ['atomic' => false]);
                $this->record(TimesheetEventsTable::APPROVED, $sheet, [
                    'status' => [TimesheetsTable::SUBMITTED, TimesheetsTable::APPROVED],
                ]);
            },
        );

        $this->respondWithTimesheet($propertyId, $period, $userId);
    }

    /**
     * POST /api/timesheets/{user_id}/{period_start}/reopen {reason, version}
     * (staff.timesheet.approve) → {timesheet}
     *
     * Entries become editable again and the period can be submitted again.
     * Refused: your own, one never submitted, one already reopened.
     */
    public function reopen(int $userId, string $periodStart): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_TIMESHEET_APPROVE);
        if ($this->eventContext()->reason === null) {
            throw new ReasonRequiredException();
        }
        $me = (int)$this->currentUser->id;
        if ($userId === $me) {
            throw new ForbiddenException("You can't reopen your own timesheet. Another Manager has to.");
        }
        $propertyId = $this->requiredPropertyId();
        $period = $this->periodAt($propertyId, $periodStart);
        $this->requireVisible($userId, $propertyId, $period, true);
        $version = $this->request->getData('version');
        /** @var \App\Model\Table\TimesheetsTable $sheets */
        $sheets = $this->fetchTable('Timesheets');

        $sheets->getConnection()->transactional(
            function () use ($sheets, $propertyId, $userId, $period, $version): void {
                Timekeeping::lockPerson($userId);
                $sheet = $this->lockedSheet($propertyId, $userId, $period['start']);
                $this->refuseStale($sheet, $version);
                if (!in_array($sheet->status, TimesheetsTable::FROZEN, true)) {
                    throw new BadRequestException('Only a submitted or approved timesheet can be reopened.');
                }
                $before = (string)$sheet->status;
                $sheet->patch([
                    'status' => TimesheetsTable::REOPENED,
                    'approved_at' => null,
                    'approved_by' => null,
                    'version' => (int)$sheet->version + 1,
                ], ['guard' => false]);
                $sheets->saveOrFail($sheet, ['atomic' => false]);
                $this->record(TimesheetEventsTable::REOPENED, $sheet, [
                    'status' => [$before, TimesheetsTable::REOPENED],
                ]);
            },
        );

        $this->respondWithTimesheet($propertyId, $period, $userId);
    }

    /**
     * The timesheet row, locked; 400 when this person-period was never submitted.
     */
    private function lockedSheet(int $propertyId, int $userId, string $periodStart): EntityInterface
    {
        $sheet = $this->fetchTable('Timesheets')->find()->where([
            'property_id' => $propertyId, 'user_id' => $userId, 'period_start' => $periodStart,
        ])->epilog('FOR UPDATE')->first();
        if ($sheet === null) {
            throw new BadRequestException('This timesheet has not been submitted.');
        }

        return $sheet;
    }

    /**
     * 409 unless the request carries the timesheet's current version.
     */
    private function refuseStale(EntityInterface $sheet, mixed $version): void
    {
        if (!is_numeric($version) || (int)$version !== (int)$sheet->get('version')) {
            throw new ConflictException('This timesheet was changed meanwhile: reload it and try again.');
        }
    }

    /**
     * The rows for people and periods: a stored timesheet reads from its
     * snapshot, any other from the entries as they are now.
     *
     * @param list<array{start: string, end: string, schedule_effective_from: string|null}> $periods Periods.
     * @param array<int, list<int>> $people Person ids for each period (same keys).
     * @return list<array<string, mixed>>
     */
    private function rows(int $propertyId, array $periods, array $people): array
    {
        $userIds = array_values(array_unique(array_merge(...array_values($people ?: [[]]))));
        if ($userIds === []) {
            return [];
        }
        $now = DateTime::now();
        $entries = $this->fetchTable('TimeEntries')->find()->contain(['Breaks'])
            ->where([
                'TimeEntries.property_id' => $propertyId,
                'TimeEntries.user_id IN' => $userIds,
                'TimeEntries.business_date >=' => $periods[0]['start'],
                'TimeEntries.business_date <=' => $periods[count($periods) - 1]['end'],
                'TimeEntries.status !=' => TimeEntriesTable::VOIDED,
            ])->all()->toList();
        $sheets = $this->fetchTable('Timesheets')->find()->where([
            'property_id' => $propertyId,
            'user_id IN' => $userIds,
            'period_start IN' => array_column($periods, 'start'),
        ])->all()->toList();
        $sheetOf = [];
        foreach ($sheets as $sheet) {
            $sheetOf[$sheet->user_id . '|' . $sheet->period_start->format('Y-m-d')] = $sheet;
        }
        $actorIds = [];
        foreach ($sheets as $sheet) {
            $actorIds[] = (int)$sheet->submitted_by;
            if ($sheet->approved_by !== null) {
                $actorIds[] = (int)$sheet->approved_by;
            }
        }
        $names = $this->namesOf(array_merge($userIds, $actorIds));

        $rows = [];
        foreach ($periods as $i => $period) {
            foreach ($people[$i] as $userId) {
                $sheet = $sheetOf[$userId . '|' . $period['start']] ?? null;
                $frozen = $sheet !== null && in_array($sheet->status, TimesheetsTable::FROZEN, true);
                if ($frozen) {
                    $worked = (int)$sheet->worked_minutes;
                    $unpaid = (int)$sheet->unpaid_break_minutes;
                    $paid = (int)$sheet->paid_break_minutes;
                    $count = (int)$sheet->entry_count;
                    $open = 0;
                } else {
                    $mine = array_filter($entries, fn($e) => (int)$e->user_id === $userId
                        && $e->business_date->format('Y-m-d') >= $period['start']
                        && $e->business_date->format('Y-m-d') <= $period['end']);
                    $t = Timekeeping::totals($mine, $now);
                    [$worked, $unpaid, $paid, $count, $open] = [
                        $t['worked'], $t['unpaid_break'], $t['paid_break'], $t['count'], $t['open'],
                    ];
                }
                $by = fn(?int $id) => $id === null ? null : ['user_id' => $id, 'name' => $names[$id] ?? null];
                $rows[] = [
                    'user_id' => $userId,
                    'user_name' => $names[$userId] ?? null,
                    'period_start' => $period['start'],
                    'period_end' => $period['end'],
                    'status' => $sheet?->status ?? TimesheetsTable::OPEN,
                    'worked_minutes' => $worked,
                    'paid_break_minutes' => $paid,
                    'unpaid_break_minutes' => $unpaid,
                    'entry_count' => $count,
                    'open_entries' => $open,
                    'submitted_by' => $sheet === null ? null : $by((int)$sheet->submitted_by),
                    'submitted_on_behalf' => $sheet !== null && (int)$sheet->submitted_by !== $userId,
                    'approved_by' => $sheet?->approved_by === null ? null : $by((int)$sheet->approved_by),
                    'version' => $sheet === null ? null : (int)$sheet->version,
                ];
            }
        }
        usort($rows, fn($a, $b) => [$b['period_start'], $a['user_name']] <=> [$a['period_start'], $b['user_name']]);

        return $rows;
    }

    /**
     * The row with its `overtime` block (Q-OT6): approved hours from the
     * snapshot once the timesheet is submitted, live before.
     *
     * @param array{start: string, end: string, schedule_effective_from: string|null} $period The period.
     * @param array<string, mixed> $row The timesheet row.
     * @return array<string, mixed>
     */
    private function withOvertime(int $propertyId, array $period, array $row): array
    {
        $userId = (int)$row['user_id'];
        $sheet = $this->fetchTable('Timesheets')->find()->where([
            'property_id' => $propertyId, 'user_id' => $userId, 'period_start' => $period['start'],
        ])->first();
        $frozen = $sheet !== null && in_array($sheet->status, TimesheetsTable::FROZEN, true);
        $row['overtime'] = OvertimeSheet::block($propertyId, $userId, $period, $sheet, $frozen, DateTime::now());

        return $row;
    }

    /**
     * The pay-period schedule of the property; 400 until a Manager sets one.
     */
    private function periodsOf(int $propertyId): PayPeriods
    {
        $periods = PayPeriods::of($propertyId);
        if (!$periods->configured()) {
            throw new BadRequestException("The pay period isn't set: a Manager sets it in Settings.");
        }

        return $periods;
    }

    /**
     * The period that starts on `$start`; 400 without a schedule, 404 when no
     * period starts that day.
     *
     * @return array{start: string, end: string, schedule_effective_from: string|null}
     */
    private function periodAt(int $propertyId, string $start): array
    {
        $periods = $this->periodsOf($propertyId);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $start, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new NotFoundException('Pay period not found.');
        }
        $period = $periods->periodContaining($start);
        if ($period === null || $period['start'] !== $start) {
            throw new NotFoundException('Pay period not found.');
        }

        return $period;
    }

    /**
     * The person must belong to the property during the period (a leaver
     * does, for their last days: 404 otherwise); someone without `view_all`
     * sees only themself (403), unless `$skipOwnCheck` (a write checks its
     * own rules).
     *
     * @param array{start: string, end: string, schedule_effective_from: string|null} $period The period.
     */
    private function requireVisible(int $userId, int $propertyId, array $period, bool $skipOwnCheck = false): void
    {
        if (!Timekeeping::memberDuring($propertyId, $userId, $period['start'], $period['end'])) {
            throw new NotFoundException('Person not found.');
        }
        if (
            !$skipOwnCheck
            && $userId !== (int)$this->currentUser->id
            && !$this->can(Permissions::STAFF_TIME_VIEW_ALL)
        ) {
            throw new ForbiddenException('You can only see your own time.');
        }
    }

    /**
     * Record one event for `$sheet` by the signed-in person, for the person it
     * is about. Needs the transaction of the change.
     *
     * @param array<string, mixed> $changes What changed.
     */
    private function record(string $type, EntityInterface $sheet, array $changes): void
    {
        $name = $this->fetchTable('Users')->find()->select(['name'])
            ->where(['id' => $sheet->get('user_id')])->first()?->get('name');
        /** @var \App\Model\Table\TimesheetEventsTable $events */
        $events = $this->fetchTable('TimesheetEvents');
        $events->record($this->eventContext(), $type, $sheet, [
            'columns' => [
                'staff_id' => (int)$sheet->get('user_id'),
                'period_start' => $sheet->get('period_start'),
            ],
            'changes' => $changes,
            'snapshot' => ['user_name' => $name],
        ]);
    }

    /**
     * Answer {timesheet} for the person-period as it stands now.
     *
     * @param array{start: string, end: string, schedule_effective_from: string|null} $period The period.
     */
    private function respondWithTimesheet(int $propertyId, array $period, int $userId): void
    {
        $this->set('timesheet', $this->withOvertime(
            $propertyId,
            $period,
            $this->rows($propertyId, [$period], [[$userId]])[0],
        ));
        $this->viewBuilder()->setOption('serialize', ['timesheet']);
    }

    /**
     * A `Y-m-d` day from the query (400 when it isn't a real date), or null.
     */
    private function dayParam(string $name): ?string
    {
        $value = $this->request->getQuery($name);
        if ($value === null || $value === '') {
            return null;
        }
        $value = (string)$value;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new BadRequestException("$name must be a date like 2026-12-31.");
        }

        return $value;
    }

    /**
     * @param list<int> $ids User ids.
     * @return array<int, string>
     */
    private function namesOf(array $ids): array
    {
        $ids = array_values(array_unique($ids));

        return $ids === [] ? [] : $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();
    }

    /**
     * The property this request acts in; 400 without one.
     */
    private function requiredPropertyId(): int
    {
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        return $propertyId;
    }
}
