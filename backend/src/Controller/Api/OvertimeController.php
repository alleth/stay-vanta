<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Table\OvertimeEventsTable;
use App\Model\Table\OvertimeRequestsTable;
use App\Model\Table\TimeEntriesTable;
use App\Model\Table\TimesheetsTable;
use App\Time\Overtime;
use App\Time\Timekeeping;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;

/**
 * Overtime filing (Staff, OT2; contract specs/overtime-filing-design-review.md
 * sections 4, 5, 7, 13 and 14, approved by Alleth with HAG-14 item 8). A person
 * files hours for a hotel day, an approver decides, and every step is an
 * `overtime_events` row. **Hours only**: no rate, no pay, nothing that reaches
 * Finance. Nobody decides their own request, and nobody decides one they filed
 * on someone's behalf. Lock order: the person's `users` row, then the request,
 * then the timesheet row (the same as time keeping).
 */
class OvertimeController extends AppController
{
    /** The most requests one list returns, newest first. */
    private const LIST_LIMIT = 200;

    /** A reason of at least this many characters, where one is required. */
    private const REASON_MIN = 5;

    /**
     * GET /api/overtime[?status=&staff_id=&from=&to=] (staff.overtime.view for your
     * own, staff.overtime.view_all for everyone's) → {overtime: [row],
     * counts_by_status, filing: {filing_days, requires_approval, today}}.
     *
     * Newest day first, at most 200. A person with only `view` sees their own
     * (a `staff_id` that is someone else's is 403); `view_all` sees the whole
     * property, or one person with `staff_id`. `counts_by_status` ignores the
     * `status` filter so the tabs can show every count.
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $all = $this->can(Permissions::STAFF_OVERTIME_VIEW_ALL);
        if (!$all) {
            $this->authorize(Permissions::STAFF_OVERTIME_VIEW);
        }
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        $staffId = $this->intQuery('staff_id');
        if (!$all && $staffId !== null && $staffId !== $me) {
            throw new ForbiddenException('You can only see your own overtime.');
        }
        if (!$all) {
            $staffId = $me;
        }
        $status = $this->request->getQuery('status');
        if ($status !== null && $status !== '' && !in_array($status, OvertimeRequestsTable::STATUSES, true)) {
            throw new BadRequestException(
                'status must be one of ' . implode(', ', OvertimeRequestsTable::STATUSES) . '.',
            );
        }
        $from = $this->dateQuery('from');
        $to = $this->dateQuery('to');

        $requests = $this->fetchTable('OvertimeRequests');
        $scope = $requests->find()->where(['OvertimeRequests.property_id' => $propertyId]);
        if ($staffId !== null) {
            $scope->where(['OvertimeRequests.staff_id' => $staffId]);
        }
        if ($from !== null) {
            $scope->where(['OvertimeRequests.work_date >=' => $from]);
        }
        if ($to !== null) {
            $scope->where(['OvertimeRequests.work_date <=' => $to]);
        }
        $counts = array_fill_keys(OvertimeRequestsTable::STATUSES, 0);
        $countRows = (clone $scope)->select([
            'status' => 'OvertimeRequests.status',
            'n' => $requests->find()->func()->count('*'),
        ])->groupBy(['OvertimeRequests.status'])->disableHydration()->all();
        foreach ($countRows as $row) {
            $counts[$row['status']] = (int)$row['n'];
        }
        if ($status !== null && $status !== '') {
            $scope->where(['OvertimeRequests.status' => $status]);
        }
        $rows = $scope->orderBy(['OvertimeRequests.work_date' => 'DESC', 'OvertimeRequests.id' => 'DESC'])
            ->limit(self::LIST_LIMIT)->all()->toList();

        $settings = Overtime::settings($propertyId);
        $this->set([
            'overtime' => $this->present($rows, $propertyId, $settings),
            'counts_by_status' => $counts,
            'filing' => [
                'filing_days' => $settings['filing_days'],
                'requires_approval' => $settings['requires_approval'],
                'today' => BusinessTime::todayString(),
            ],
        ]);
        $this->viewBuilder()->setOption('serialize', ['overtime', 'counts_by_status', 'filing']);
    }

    /**
     * GET /api/overtime/day?date=YYYY-MM-DD[&staff_id=] → what the filing dialog needs for
     * one day: the hotel's today, the settings it depends on, the hours worked and
     * the request already filed. **Your own day** needs `staff.overtime.file`;
     * **another person's** needs `staff.overtime.file_on_behalf` or
     * `staff.overtime.view_all` (`staff.overtime.view` never reaches another
     * person); a person of another property is 404.
     */
    public function day(): void
    {
        $this->request->allowMethod('get');
        $me = (int)$this->currentUser->id;
        $staffId = $this->intQuery('staff_id') ?? $me;
        if ($staffId === $me) {
            $this->authorize(Permissions::STAFF_OVERTIME_FILE);
        } elseif (
            !$this->can(Permissions::STAFF_OVERTIME_FILE_ON_BEHALF)
            && !$this->can(Permissions::STAFF_OVERTIME_VIEW_ALL)
        ) {
            $this->authorize(Permissions::STAFF_OVERTIME_FILE_ON_BEHALF);
        }
        $propertyId = $this->requiredPropertyId();
        $date = $this->dateQuery('date');
        if ($date === null) {
            throw new BadRequestException('date is required (YYYY-MM-DD).');
        }
        if ($staffId !== $me) {
            $this->requireMember($staffId, $propertyId);
        }

        $settings = Overtime::settings($propertyId);
        $today = BusinessTime::todayString();
        $worked = Overtime::workedHours($propertyId, [$staffId], [$date], DateTime::now())["$staffId|$date"] ?? 0.0;
        $filed = $this->fetchTable('OvertimeRequests')->find()->where([
            'property_id' => $propertyId,
            'staff_id' => $staffId,
            'work_date' => $date,
            'status IN' => OvertimeRequestsTable::ACTIVE,
        ])->first();

        $this->set([
            'today' => $today,
            'filing_days' => $settings['filing_days'],
            'requires_approval' => $settings['requires_approval'],
            'earliest_date' => Overtime::earliestDate($today, $settings['filing_days']),
            'work_date' => $date,
            'worked_hours' => $worked,
            'threshold_hours' => $settings['threshold_hours'],
            'over_threshold_hours' => Overtime::overThreshold($worked, $settings['threshold_hours']),
            'period_locked' => Timekeeping::frozenBy($propertyId, $staffId, $date) !== null,
            'filed' => $filed === null ? null : [
                'id' => (int)$filed->id,
                'status' => $filed->status,
                'hours' => Overtime::hours($filed->hours),
            ],
        ]);
        $this->viewBuilder()->setOption('serialize', [
            'today', 'filing_days', 'requires_approval', 'earliest_date', 'work_date', 'worked_hours',
            'threshold_hours', 'over_threshold_hours', 'period_locked', 'filed',
        ]);
    }

    /**
     * POST /api/overtime {work_date, hours, note?, kind?, refiled_from_id?} (staff.overtime.file)
     * → 201 {overtime: row}. Your own request: a `worked` request for a day inside the filing
     * window (hours up to what was worked above the threshold), or `planned` for today or
     * tomorrow. 409 `{existing_id}` when the day already has a pending or approved request.
     */
    public function add(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_OVERTIME_FILE);
        $this->file((int)$this->currentUser->id, false);
    }

    /**
     * POST /api/overtime/file-on-behalf {staff_id, work_date, hours, reason, note?, kind?}
     * (staff.overtime.file_on_behalf) → 201 {overtime: row}. A forgotten request, filed by an
     * approver for someone else; never for yourself. The reason is required and recorded.
     */
    public function fileOnBehalf(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_OVERTIME_FILE_ON_BEHALF);
        $staffId = $this->request->getData('staff_id');
        if (!is_int($staffId) && !(is_string($staffId) && ctype_digit($staffId))) {
            $this->validationFailed(['staff_id' => ['Choose the person.']]);

            return;
        }
        $staffId = (int)$staffId;
        if ($staffId === (int)$this->currentUser->id) {
            throw new ForbiddenException("You can't file overtime on your own behalf.");
        }
        $this->requireMember($staffId, $this->requiredPropertyId());
        $this->requireReason();
        $this->file($staffId, true);
    }

    /**
     * POST /api/overtime/{id}/withdraw {version} (staff.overtime.file) → {overtime: row}.
     * You take back your own pending request. 403 someone else's; 400 not pending; 409 stale.
     */
    public function withdraw(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_OVERTIME_FILE);
        $propertyId = $this->requiredPropertyId();
        $existing = $this->requestOf($id, $propertyId);
        if ((int)$existing->staff_id !== (int)$this->currentUser->id) {
            throw new ForbiddenException('You can only withdraw your own overtime.');
        }
        $version = $this->request->getData('version');
        $this->decide(
            $id,
            $propertyId,
            (int)$existing->staff_id,
            function (EntityInterface $row) use ($version): array {
                $this->refuseStale($row, $version);
                if ($row->status !== OvertimeRequestsTable::PENDING) {
                    throw new BadRequestException('Only a request that is still waiting can be withdrawn.');
                }

                return [OvertimeRequestsTable::WITHDRAWN, OvertimeEventsTable::WITHDRAWN, false];
            },
        );
    }

    /**
     * POST /api/overtime/{id}/approve {version} (staff.overtime.approve) → {overtime: row}.
     * Never your own request, never one you filed on someone's behalf (403); the period must be open.
     */
    public function approve(int $id): void
    {
        $this->decideAs($id, 'approve');
    }

    /**
     * POST /api/overtime/{id}/decline {version, reason} (staff.overtime.approve) → {overtime: row}.
     */
    public function decline(int $id): void
    {
        $this->decideAs($id, 'decline');
    }

    /**
     * POST /api/overtime/{id}/revoke {version, reason} (staff.overtime.approve) → {overtime: row}.
     * Takes an approval back while the period is still open.
     */
    public function revoke(int $id): void
    {
        $this->decideAs($id, 'revoke');
    }

    /**
     * GET /api/overtime/{id}/history (staff.overtime.view for your own, view_all for anyone's)
     * → {history: [event]}, newest first.
     */
    public function history(int $id): void
    {
        $this->request->allowMethod('get');
        if (!$this->can(Permissions::STAFF_OVERTIME_VIEW_ALL)) {
            $this->authorize(Permissions::STAFF_OVERTIME_VIEW);
        }
        $propertyId = $this->requiredPropertyId();
        $request = $this->requestOf($id, $propertyId);
        if (
            (int)$request->staff_id !== (int)$this->currentUser->id
            && !$this->can(Permissions::STAFF_OVERTIME_VIEW_ALL)
        ) {
            throw new ForbiddenException('You can only see your own overtime.');
        }

        $rows = $this->fetchTable('OvertimeEvents')->find()
            ->where(['overtime_request_id' => $id, 'property_id' => $propertyId])
            ->orderBy(['occurred_at' => 'DESC', 'id' => 'DESC'])->all()->toList();
        $names = $this->namesOf(array_values(array_filter(array_map(fn($r) => $r->actor_id, $rows))));
        $roleNames = StaffHierarchy::namesOf(array_map(fn($r) => $r->actor_role, $rows));
        $this->set('history', array_map(fn($r) => [
            'id' => (int)$r->id,
            'event' => $r->event_type,
            'at' => TimeEntriesTable::iso($r->occurred_at),
            'actor_id' => $r->actor_id !== null ? (int)$r->actor_id : null,
            'actor' => $r->actor_id !== null ? ($names[(int)$r->actor_id] ?? null) : null,
            'actor_role' => $r->actor_role,
            'actor_role_name' => $roleNames[$r->actor_role] ?? null,
            'source' => $r->source,
            'reason' => $r->reason,
            'changes' => $r->changes,
            'request_id' => $r->correlation_id,
        ], $rows));
        $this->viewBuilder()->setOption('serialize', ['history']);
    }

    /**
     * File a request for `$staffId` (the person themselves, or someone an approver files for).
     */
    private function file(int $staffId, bool $onBehalf): void
    {
        $propertyId = $this->requiredPropertyId();
        [$clean, $errors] = $this->parseFiling((array)$this->request->getData());
        if ($errors !== []) {
            $this->validationFailed($errors);

            return;
        }
        $filer = (int)$this->currentUser->id;
        /** @var \App\Model\Table\OvertimeRequestsTable $requests */
        $requests = $this->fetchTable('OvertimeRequests');
        $events = $this->fetchTable('OvertimeEvents');

        $outcome = $requests->getConnection()->transactional(
            function () use ($requests, $events, $propertyId, $staffId, $filer, $onBehalf, $clean) {
                Timekeeping::lockPerson($staffId);
                $day = $clean['work_date'];
                $settings = Overtime::settings($propertyId);
                $this->checkFilingDay($propertyId, $staffId, $day, $clean['kind'], $settings, $onBehalf);
                $active = $requests->find()->where([
                    'property_id' => $propertyId,
                    'staff_id' => $staffId,
                    'work_date' => $day,
                    'status IN' => OvertimeRequestsTable::ACTIVE,
                ])->epilog('FOR UPDATE')->first();
                $this->refuseFrozenDay($propertyId, $staffId, $day, $onBehalf);
                if ($active !== null) {
                    return ['duplicate' => (int)$active->id];
                }
                if ($clean['refiled_from_id'] !== null) {
                    $from = $requests->find()->where([
                        'id' => $clean['refiled_from_id'],
                        'property_id' => $propertyId,
                        'staff_id' => $staffId,
                        'status' => OvertimeRequestsTable::DECLINED,
                    ])->first();
                    if ($from === null) {
                        throw new BadRequestException(
                            'Only a declined request of the same person can be filed again.',
                        );
                    }
                }
                if ($clean['kind'] === OvertimeRequestsTable::WORKED) {
                    $threshold = $settings['threshold_hours'];
                    $this->checkHours($propertyId, $staffId, $day, (float)$clean['hours'], $threshold);
                }

                $auto = !$settings['requires_approval'];
                $row = $requests->newEmptyEntity();
                $row->patch([
                    'property_id' => $propertyId,
                    'staff_id' => $staffId,
                    'work_date' => $day,
                    'hours' => $clean['hours'],
                    'kind' => $clean['kind'],
                    'note' => $clean['note'],
                    'status' => $auto ? OvertimeRequestsTable::APPROVED : OvertimeRequestsTable::PENDING,
                    'filed_by' => $filer,
                    'decided_by' => null,
                    'decided_at' => $auto ? DateTime::now() : null,
                    'refiled_from_id' => $clean['refiled_from_id'],
                    'auto_approved' => $auto,
                    'version' => 1,
                ], ['guard' => false]);
                $requests->saveOrFail($row, ['atomic' => false]);

                $columns = ['staff_id' => $staffId, 'work_date' => $day, 'hours' => $clean['hours']];
                $snapshot = ['staff_name' => $this->nameOf($staffId)];
                $events->record(
                    $this->eventContext(),
                    $onBehalf ? OvertimeEventsTable::FILED_ON_BEHALF : OvertimeEventsTable::FILED,
                    $row,
                    [
                        'columns' => $columns,
                        'changes' => [
                            'status' => [null, OvertimeRequestsTable::PENDING],
                            'hours' => $clean['hours'],
                            'kind' => $clean['kind'],
                            'note' => $clean['note'],
                            'refiled_from_id' => $clean['refiled_from_id'],
                        ],
                        'snapshot' => $snapshot,
                    ],
                );
                if ($auto) {
                    // The switch is off: the system approves, and says who is responsible.
                    $system = new EventContext(
                        null,
                        null,
                        $propertyId,
                        $this->correlationId(),
                        EventContext::SOURCE_SYSTEM,
                    );
                    $events->record($system, OvertimeEventsTable::APPROVED_AUTOMATICALLY, $row, [
                        'columns' => $columns,
                        'changes' => [
                            'status' => [OvertimeRequestsTable::PENDING, OvertimeRequestsTable::APPROVED],
                            'responsible' => $filer,
                            'auto_approved' => true,
                        ],
                        'snapshot' => $snapshot,
                    ]);
                }

                return ['id' => (int)$row->id];
            },
        );

        if (isset($outcome['duplicate'])) {
            $this->response = $this->response->withStatus(409);
            $this->set([
                'message' => 'That day already has overtime filed.',
                'code' => 409,
                'existing_id' => $outcome['duplicate'],
            ]);
            $this->viewBuilder()->setOption('serialize', ['message', 'code', 'existing_id']);

            return;
        }
        $this->response = $this->response->withStatus(201);
        $this->respondWithRow((int)$outcome['id'], $propertyId);
    }

    /**
     * The day a request names must be one the person worked here, inside the filing window (or
     * today or tomorrow for a planned one). The frozen-period check is refuseFrozenDay(), after the locks.
     *
     * @param array{filing_days: int, threshold_hours: float|null, requires_approval: bool, version: int|null} $settings
     */
    private function checkFilingDay(
        int $propertyId,
        int $staffId,
        string $day,
        string $kind,
        array $settings,
        bool $onBehalf,
    ): void {
        $today = BusinessTime::todayString();
        if (!Timekeeping::memberOn($propertyId, $staffId, $day)) {
            throw new BadRequestException("That person wasn't on this property's staff that day.");
        }
        if ($kind === OvertimeRequestsTable::PLANNED) {
            if ($day !== $today && $day !== date('Y-m-d', strtotime($today . ' +1 day'))) {
                throw new BadRequestException('Planned overtime can be filed for today or tomorrow only.');
            }
        } else {
            if ($day > $today) {
                throw new BadRequestException("Overtime can't be filed for a day that hasn't happened.");
            }
            if ($day < Overtime::earliestDate($today, $settings['filing_days'])) {
                throw new BadRequestException(
                    'That day is past the filing window of ' . $settings['filing_days'] . ' days.',
                );
            }
        }
    }

    /**
     * 400 when the day is in a submitted or approved period. Takes the timesheet row
     * `FOR UPDATE`, so it comes after the request rows are locked (person, request, timesheet).
     */
    private function refuseFrozenDay(int $propertyId, int $staffId, string $day, bool $onBehalf): void
    {
        if (Timekeeping::frozenBy($propertyId, $staffId, $day, true) !== null) {
            throw new BadRequestException(
                $onBehalf ? 'Reopen the timesheet first.' : 'Ask a manager to reopen the timesheet first.',
            );
        }
    }

    /**
     * A `worked` request may ask for at most what was worked above the threshold (all of the
     * day's worked time when no threshold is set).
     */
    private function checkHours(int $propertyId, int $staffId, string $day, float $hours, ?float $threshold): void
    {
        $worked = Overtime::workedHours($propertyId, [$staffId], [$day], DateTime::now())["$staffId|$day"] ?? 0.0;
        $cap = Overtime::cap($worked, $threshold);
        if ($hours <= $cap + 0.0001) {
            return;
        }
        throw new BadRequestException(
            $cap <= 0.0
                ? 'No time over the threshold was worked that day.'
                : 'At most ' . rtrim(rtrim(number_format($cap, 2, '.', ''), '0'), '.')
                    . ' hours can be filed for that day.',
        );
    }

    /**
     * Approve, decline or revoke.
     */
    private function decideAs(int $id, string $action): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_OVERTIME_APPROVE);
        $propertyId = $this->requiredPropertyId();
        $existing = $this->requestOf($id, $propertyId);
        $me = (int)$this->currentUser->id;
        if ((int)$existing->staff_id === $me) {
            throw new ForbiddenException("You can't decide your own overtime. Another approver must.");
        }
        if ((int)$existing->filed_by !== (int)$existing->staff_id && (int)$existing->filed_by === $me) {
            throw new ForbiddenException('You filed this for someone else, so another approver must decide it.');
        }
        if ($action !== 'approve') {
            $this->requireReason();
        }
        $version = $this->request->getData('version');
        $this->decide(
            $id,
            $propertyId,
            (int)$existing->staff_id,
            function (EntityInterface $row) use ($action, $version, $propertyId): array {
                $this->refuseStale($row, $version);
                $from = $action === 'revoke' ? OvertimeRequestsTable::APPROVED : OvertimeRequestsTable::PENDING;
                if ($row->status !== $from) {
                    throw new BadRequestException($action === 'revoke'
                        ? 'Only an approved request can be revoked.'
                        : 'This request is not waiting any more.');
                }
                $day = $row->work_date->format('Y-m-d');
                if (Timekeeping::frozenBy($propertyId, (int)$row->staff_id, $day, true) !== null) {
                    throw new BadRequestException('That period is submitted: reopen the timesheet first.');
                }

                return match ($action) {
                    'approve' => [OvertimeRequestsTable::APPROVED, OvertimeEventsTable::APPROVED, true],
                    'decline' => [OvertimeRequestsTable::DECLINED, OvertimeEventsTable::DECLINED, true],
                    default => [OvertimeRequestsTable::REVOKED, OvertimeEventsTable::REVOKED, true],
                };
            },
        );
    }

    /**
     * Change one request's status under the lock order (person, request), record the event and
     * answer the row. The callback checks and returns [new status, event type, whether it is a decision].
     *
     * @param callable(\Cake\Datasource\EntityInterface): array{0: string, 1: string, 2: bool} $check
     */
    private function decide(int $id, int $propertyId, int $staffId, callable $check): void
    {
        /** @var \App\Model\Table\OvertimeRequestsTable $requests */
        $requests = $this->fetchTable('OvertimeRequests');
        $events = $this->fetchTable('OvertimeEvents');
        $requests->getConnection()->transactional(
            function () use ($requests, $events, $id, $propertyId, $staffId, $check): void {
                Timekeeping::lockPerson($staffId);
                $row = $requests->find()->where([
                    'OvertimeRequests.id' => $id,
                    'OvertimeRequests.property_id' => $propertyId,
                ])->epilog('FOR UPDATE')->firstOrFail();
                [$status, $type, $decision] = $check($row);
                $before = (string)$row->status;
                $row->patch([
                    'status' => $status,
                    'version' => (int)$row->version + 1,
                ] + ($decision ? [
                    'decided_by' => (int)$this->currentUser->id,
                    'decided_at' => DateTime::now(),
                    'decision_reason' => $this->eventContext()->reason,
                ] : []), ['guard' => false]);
                $requests->saveOrFail($row, ['atomic' => false]);
                $events->record($this->eventContext(), $type, $row, [
                    'columns' => [
                        'staff_id' => (int)$row->staff_id,
                        'work_date' => $row->work_date->format('Y-m-d'),
                        'hours' => Overtime::hours($row->hours),
                    ],
                    'changes' => ['status' => [$before, $status]],
                    'snapshot' => ['staff_name' => $this->nameOf((int)$row->staff_id)],
                ]);
            },
        );
        $this->respondWithRow($id, $propertyId);
    }

    /**
     * A valid filing body (work_date, hours, kind, note, refiled_from_id), or what is wrong with it.
     *
     * @param array<string, mixed> $data The request body.
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    private function parseFiling(array $data): array
    {
        $errors = [];
        $day = $data['work_date'] ?? null;
        if (
            !is_string($day)
            || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $day) !== 1
            || date_create_immutable($day) === false
            || date_create_immutable($day)->format('Y-m-d') !== $day
        ) {
            $errors['work_date'] = ['Send the day as YYYY-MM-DD.'];
        }
        $hours = $data['hours'] ?? null;
        $number = is_bool($hours) || !is_numeric($hours) ? null : (float)$hours;
        if (
            $number === null
            || $number < OvertimeRequestsTable::HOURS_MIN
            || $number > OvertimeRequestsTable::HOURS_MAX
            || fmod($number * 4, 1.0) !== 0.0
        ) {
            $errors['hours'] = ['Hours must be from 0.25 to 12, in quarters.'];
        }
        $kind = $data['kind'] ?? OvertimeRequestsTable::WORKED;
        if (!is_string($kind) || !in_array($kind, OvertimeRequestsTable::KINDS, true)) {
            $errors['kind'] = ['kind must be worked or planned.'];
        }
        $note = $data['note'] ?? null;
        if ($note !== null && (!is_string($note) || mb_strlen(trim($note)) > 255)) {
            $errors['note'] = ['The note can be up to 255 characters.'];
        }
        $refiled = $data['refiled_from_id'] ?? null;
        if ($refiled !== null && !is_int($refiled) && !(is_string($refiled) && ctype_digit($refiled))) {
            $errors['refiled_from_id'] = ['Send the id of the declined request.'];
        }

        return [[
            'work_date' => is_string($day) ? $day : '',
            'hours' => $number === null ? 0.0 : round($number, 2),
            'kind' => is_string($kind) ? $kind : OvertimeRequestsTable::WORKED,
            'note' => is_string($note) && trim($note) !== '' ? trim($note) : null,
            'refiled_from_id' => $refiled === null ? null : (int)$refiled,
        ], $errors];
    }

    /**
     * 400 unless the request carries a reason of a few words.
     */
    private function requireReason(): void
    {
        $reason = $this->eventContext()->reason;
        if ($reason === null || mb_strlen($reason) < self::REASON_MIN) {
            throw new BadRequestException('A reason is required (at least ' . self::REASON_MIN . ' characters).');
        }
    }

    /**
     * 409 unless the request carries the request's current version.
     */
    private function refuseStale(EntityInterface $row, mixed $version): void
    {
        if (!is_numeric($version) || (int)$version !== (int)$row->get('version')) {
            throw new ConflictException('This request was changed meanwhile: reload it and try again.');
        }
    }

    /**
     * The request, if it is this property's; 404 otherwise.
     */
    private function requestOf(int $id, int $propertyId): EntityInterface
    {
        $row = $this->fetchTable('OvertimeRequests')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->first();
        if ($row === null) {
            throw new NotFoundException('Overtime request not found.');
        }

        return $row;
    }

    /**
     * 404 unless the person has (or had) a membership at this property: another
     * property's people are never hinted at.
     */
    private function requireMember(int $userId, int $propertyId): void
    {
        $member = $this->fetchTable('PropertyMemberships')->find()
            ->where(['user_id' => $userId, 'property_id' => $propertyId])->first();
        if ($member === null) {
            throw new NotFoundException('Person not found.');
        }
    }

    /**
     * Answer {overtime: row} for the request as it stands now.
     */
    private function respondWithRow(int $id, int $propertyId): void
    {
        $row = $this->fetchTable('OvertimeRequests')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->firstOrFail();
        $this->set('overtime', $this->present([$row], $propertyId, Overtime::settings($propertyId))[0]);
        $this->viewBuilder()->setOption('serialize', ['overtime']);
    }

    /**
     * The rows as the API shows them, with what the signed-in person may do with each.
     *
     * @param list<\Cake\Datasource\EntityInterface> $requests Requests of one property.
     * @param array{filing_days: int, threshold_hours: float|null, requires_approval: bool, version: int|null} $settings
     * @return list<array<string, mixed>>
     */
    private function present(array $requests, int $propertyId, array $settings): array
    {
        if ($requests === []) {
            return [];
        }
        $me = (int)$this->currentUser->id;
        $ids = [];
        $days = [];
        foreach ($requests as $r) {
            foreach (['staff_id', 'filed_by', 'decided_by'] as $field) {
                if ($r->{$field} !== null) {
                    $ids[] = (int)$r->{$field};
                }
            }
            $days[] = $r->work_date->format('Y-m-d');
        }
        $names = $this->namesOf(array_values(array_unique($ids)));
        $staffIds = array_values(array_unique(array_map(fn($r) => (int)$r->staff_id, $requests)));
        $worked = Overtime::workedHours($propertyId, $staffIds, array_values(array_unique($days)), DateTime::now());
        $frozen = $this->frozenPeriods($propertyId, $staffIds);
        $approver = $this->can(Permissions::STAFF_OVERTIME_APPROVE);
        $filer = $this->can(Permissions::STAFF_OVERTIME_FILE);

        $out = [];
        foreach ($requests as $r) {
            $staff = (int)$r->staff_id;
            $day = $r->work_date->format('Y-m-d');
            $hours = $worked["$staff|$day"] ?? 0.0;
            $block = null;
            if ($approver && in_array($r->status, OvertimeRequestsTable::ACTIVE, true)) {
                if ($staff === $me) {
                    $block = "You can't decide your own overtime. Another approver must.";
                } elseif ((int)$r->filed_by !== $staff && (int)$r->filed_by === $me) {
                    $block = 'You filed this for someone else, so another approver must decide it.';
                } elseif ($this->isFrozen($frozen, $staff, $day)) {
                    $block = 'That period is submitted: reopen the timesheet first.';
                }
            }
            $pending = $r->status === OvertimeRequestsTable::PENDING;
            $out[] = [
                'id' => (int)$r->id,
                'staff' => ['id' => $staff, 'name' => $names[$staff] ?? null],
                'work_date' => $day,
                'hours' => Overtime::hours($r->hours),
                'kind' => $r->kind,
                'note' => $r->note,
                'status' => $r->status,
                'decided_by' => $r->decided_by === null
                    ? null
                    : ['id' => (int)$r->decided_by, 'name' => $names[(int)$r->decided_by] ?? null],
                'decided_at' => TimeEntriesTable::iso($r->decided_at),
                'decision_reason' => $r->decision_reason,
                'auto_approved' => (bool)$r->auto_approved,
                'filed_by' => (int)$r->filed_by === $staff
                    ? null
                    : ['id' => (int)$r->filed_by, 'name' => $names[(int)$r->filed_by] ?? null],
                'refiled_from_id' => $r->refiled_from_id === null ? null : (int)$r->refiled_from_id,
                'worked_hours' => $hours,
                'over_threshold_hours' => Overtime::overThreshold($hours, $settings['threshold_hours']),
                'version' => (int)$r->version,
                'can_withdraw' => $filer && $staff === $me && $pending,
                'can_approve' => $approver && $block === null && $pending,
                'can_decline' => $approver && $block === null && $pending,
                'can_revoke' => $approver && $block === null && $r->status === OvertimeRequestsTable::APPROVED,
                'blocked_reason' => $block,
            ];
        }

        return $out;
    }

    /**
     * The submitted or approved timesheet periods of the people, as [user, start, end].
     *
     * @param list<int> $staffIds People.
     * @return list<array{0: int, 1: string, 2: string}>
     */
    private function frozenPeriods(int $propertyId, array $staffIds): array
    {
        $sheets = $this->fetchTable('Timesheets')->find()->where([
            'property_id' => $propertyId,
            'user_id IN' => $staffIds,
            'status IN' => TimesheetsTable::FROZEN,
        ])->all();
        $out = [];
        foreach ($sheets as $s) {
            $out[] = [(int)$s->user_id, $s->period_start->format('Y-m-d'), $s->period_end->format('Y-m-d')];
        }

        return $out;
    }

    /**
     * @param list<array{0: int, 1: string, 2: string}> $periods From frozenPeriods().
     */
    private function isFrozen(array $periods, int $staffId, string $day): bool
    {
        foreach ($periods as [$user, $start, $end]) {
            if ($user === $staffId && $start <= $day && $end >= $day) {
                return true;
            }
        }

        return false;
    }

    /**
     * Display names by user id.
     *
     * @param list<int> $ids User ids.
     * @return array<int, string>
     */
    private function namesOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->fetchTable('Users')->find()->select(['id', 'name'])->where(['id IN' => $ids])->all() as $u) {
            $out[(int)$u->id] = (string)$u->name;
        }

        return $out;
    }

    /**
     * One person's display name.
     */
    private function nameOf(int $userId): ?string
    {
        return $this->namesOf([$userId])[$userId] ?? null;
    }

    /**
     * A `YYYY-MM-DD` query parameter, or null when absent.
     */
    private function dateQuery(string $name): ?string
    {
        $value = $this->request->getQuery($name);
        if ($value === null || $value === '') {
            return null;
        }
        if (
            !is_string($value)
            || preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        ) {
            throw new BadRequestException("{$name} must be a YYYY-MM-DD date.");
        }

        return $value;
    }

    /**
     * A whole-number query parameter, or null when absent.
     */
    private function intQuery(string $name): ?int
    {
        $value = $this->request->getQuery($name);
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !ctype_digit($value)) {
            throw new BadRequestException("{$name} must be a number.");
        }

        return (int)$value;
    }

    /**
     * Answer 422 with what is wrong.
     *
     * @param array<string, mixed> $errors Field => messages.
     */
    private function validationFailed(array $errors): void
    {
        $this->response = $this->response->withStatus(422);
        $this->set('errors', $errors);
        $this->viewBuilder()->setOption('serialize', ['errors']);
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
