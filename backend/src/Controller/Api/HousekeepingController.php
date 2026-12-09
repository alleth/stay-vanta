<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Model\BusinessTime;
use App\Model\Table\HousekeepingEventsTable;
use App\Model\Table\HousekeepingTasksTable as Tasks;
use App\Model\Table\TimeEntriesTable;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;

/**
 * Housekeeping (Rooms R1, contract specs/rooms-housekeeping-contract.md): the
 * cleaning task a check-out opens, and the room board that reads from it.
 * Dirty → (Cleaning) → Cleaned, awaiting inspection → Ready; a Manager sends
 * a failed room back or voids a task with a reason. The inspector is never the
 * cleaner (H5). Every change locks the room, then the task (H8), and records
 * a `housekeeping_events` row in the same transaction. Nothing here shows a
 * guest's name.
 */
class HousekeepingController extends AppController
{
    private const PAGE_SIZE = 100;

    /**
     * GET /api/housekeeping/board (rooms.housekeeping.view) →
     * {rooms: [{room_id, room_number, room_type, occupancy, service_status,
     * cleanliness, cleanliness_since, task, arrival_today, next_arrival_date}],
     * inspection_required, counts}. `cleanliness` is null for a room that never
     * had a task (no chip), else dirty | cleaning | cleaned | ready.
     */
    public function board(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_VIEW);
        $propertyId = $this->requiredPropertyId();

        $rooms = $this->fetchTable('Rooms')->find()
            ->where(['Rooms.property_id' => $propertyId])
            ->orderBy(['Rooms.room_number' => 'ASC'])
            ->all()->toList();
        $ids = array_map(fn($r) => (int)$r->id, $rooms);
        /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
        $tasks = $this->fetchTable('HousekeepingTasks');
        $state = $tasks->cleanlinessOf($propertyId, $ids);
        $arrivals = $tasks->nextArrivals($propertyId, $ids);
        $taskIds = array_values(array_map(fn($s) => $s['task_id'], $state));
        $found = $taskIds === [] ? [] : $tasks->find()->where(['id IN' => $taskIds])->all()->indexBy('id')->toArray();
        $names = $this->namesOf($this->peopleOf(array_values($found)));
        $today = BusinessTime::todayString();

        $counts = ['dirty' => 0, 'cleaning' => 0, 'cleaned' => 0, 'ready' => 0, 'none' => 0];
        $out = [];
        foreach ($rooms as $room) {
            $id = (int)$room->id;
            $s = $state[$id] ?? null;
            $counts[$s['cleanliness'] ?? 'none']++;
            // The task is shown while it is being worked; a Ready room has none to show.
            $task = $s !== null && $s['cleanliness'] !== Tasks::READY ? ($found[$s['task_id']] ?? null) : null;
            $out[] = [
                'room_id' => $id,
                'room_number' => $room->room_number,
                'room_type' => $room->room_type,
                'occupancy' => $room->status,
                'service_status' => $room->service_status,
                'cleanliness' => $s['cleanliness'] ?? null,
                'cleanliness_since' => $s !== null ? TimeEntriesTable::iso($s['since']) : null,
                'task' => $task !== null
                    ? $this->shape($task, $room->room_number, $names, $arrivals[$id] ?? null, $today)
                    : null,
                'arrival_today' => ($arrivals[$id] ?? null) === $today,
                'next_arrival_date' => $arrivals[$id] ?? null,
            ];
        }

        $this->set('rooms', $out);
        $this->set('inspection_required', $this->fetchTable('HousekeepingSettings')->inspectionRequired($propertyId));
        $this->set('counts', $counts);
        $this->viewBuilder()->setOption('serialize', ['rooms', 'inspection_required', 'counts']);
    }

    /**
     * GET /api/housekeeping/tasks[?status=open|all|dirty|in_progress|cleaned|inspected|void
     * &assigned_to=me|unassigned|ID&room_id=ID&page=N] (rooms.housekeeping.view) →
     * {tasks, counts, total, page}. The default `open` is what still needs
     * work: arrival today first, then the oldest. `counts` are the whole
     * property's, by status (`cleaned` waits for inspection; `waived` were
     * cleaned with inspection switched off).
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_VIEW);
        $propertyId = $this->requiredPropertyId();
        /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
        $tasks = $this->fetchTable('HousekeepingTasks');

        $query = $tasks->find()->where(['HousekeepingTasks.property_id' => $propertyId]);
        $status = (string)($this->request->getQuery('status') ?? 'open');
        if ($status === 'open') {
            $query->where([
                'HousekeepingTasks.status IN' => Tasks::OPEN,
                'NOT' => ['HousekeepingTasks.status' => Tasks::CLEANED, 'HousekeepingTasks.inspection_waived' => true],
            ]);
        } elseif ($status !== 'all') {
            if (!in_array($status, Tasks::STATUSES, true)) {
                throw new BadRequestException('status must be open, all, ' . implode(', ', Tasks::STATUSES) . '.');
            }
            $query->where(['HousekeepingTasks.status' => $status]);
            if ($status === Tasks::CLEANED) {
                // Cleaned and waiting for inspection; waived ones are in status=all.
                $query->where(['HousekeepingTasks.inspection_waived' => false]);
            }
        }
        $assigned = $this->request->getQuery('assigned_to');
        if ($assigned !== null && $assigned !== '') {
            if ($assigned === 'me') {
                $query->where(['HousekeepingTasks.assigned_to' => (int)$this->currentUser->id]);
            } elseif ($assigned === 'unassigned') {
                $query->where(['HousekeepingTasks.assigned_to IS' => null]);
            } elseif (ctype_digit((string)$assigned)) {
                $query->where(['HousekeepingTasks.assigned_to' => (int)$assigned]);
            } else {
                throw new BadRequestException('assigned_to must be me, unassigned or a person id.');
            }
        }
        $roomId = $this->request->getQuery('room_id');
        if ($roomId !== null && $roomId !== '') {
            if (!ctype_digit((string)$roomId)) {
                throw new BadRequestException('room_id must be a number.');
            }
            $query->where(['HousekeepingTasks.room_id' => (int)$roomId]);
        }
        $page = (int)($this->request->getQuery('page') ?? 1);
        if ($page < 1 || $page > 1000) {
            throw new BadRequestException('page must be 1-1000.');
        }

        $total = (clone $query)->count();
        $rows = $query->orderBy(['HousekeepingTasks.id' => $status === 'open' ? 'ASC' : 'DESC'])
            ->limit(self::PAGE_SIZE)->offset(($page - 1) * self::PAGE_SIZE)->all()->toList();

        $roomIds = array_values(array_unique(array_map(fn($t) => (int)$t->room_id, $rows)));
        $arrivals = $tasks->nextArrivals($propertyId, $roomIds);
        $numbers = $this->roomNumbers($roomIds);
        $names = $this->namesOf($this->peopleOf($rows));
        $today = BusinessTime::todayString();
        $list = array_map(
            fn($t) => $this->shape(
                $t,
                $numbers[(int)$t->room_id] ?? null,
                $names,
                $arrivals[(int)$t->room_id] ?? null,
                $today,
            ),
            $rows,
        );
        if ($status === 'open') {
            // Arrival today first, then the oldest (the query is oldest first).
            usort($list, fn($a, $b) => [$b['arrival_today'], $a['id']] <=> [$a['arrival_today'], $b['id']]);
        }

        $this->set('tasks', $list);
        $this->set('counts', $this->counts($propertyId));
        $this->set('total', $total);
        $this->set('page', $page);
        $this->viewBuilder()->setOption('serialize', ['tasks', 'counts', 'total', 'page']);
    }

    /**
     * GET /api/housekeeping/tasks/{id} (rooms.housekeeping.view) → {task}.
     */
    public function view(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_VIEW);
        $this->taskIn($this->requiredPropertyId(), $id);
        $this->respondWithTask($id);
    }

    /**
     * GET /api/housekeeping/tasks/{id}/history (rooms.housekeeping.view_history,
     * a Manager) → {history}: newest first, with who, when, why and the request id.
     */
    public function history(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_VIEW_HISTORY);
        $propertyId = $this->requiredPropertyId();
        $this->taskIn($propertyId, $id);

        $rows = $this->fetchTable('HousekeepingEvents')->find()
            ->where(['property_id' => $propertyId, 'task_id' => $id])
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
     * GET /api/housekeeping/assignees (rooms.housekeeping.assign or .clean) →
     * {assignees: [{id, name}]}: active people at this property whose role
     * holds rooms.housekeeping.clean. A role that can't read /users needs this.
     */
    public function assignees(): void
    {
        $this->request->allowMethod('get');
        if (!$this->can(Permissions::ROOMS_HOUSEKEEPING_CLEAN)) {
            $this->authorize(Permissions::ROOMS_HOUSEKEEPING_ASSIGN);
        }
        /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
        $tasks = $this->fetchTable('HousekeepingTasks');
        $this->set('assignees', $tasks->assignees($this->requiredPropertyId(), Permissions::ROOMS_HOUSEKEEPING_CLEAN));
        $this->viewBuilder()->setOption('serialize', ['assignees']);
    }

    /**
     * POST /api/housekeeping/tasks/{id}/assign {assigned_to, version}
     * (rooms.housekeeping.assign for someone else; yourself with .clean) →
     * {task}. The person must hold rooms.housekeeping.clean at this property
     * (H11). Only a task still to be cleaned can be given.
     */
    public function assign(int $id): void
    {
        $this->request->allowMethod('post');
        $given = $this->request->getData('assigned_to');
        $target = is_int($given) || (is_string($given) && ctype_digit($given)) ? (int)$given : null;
        $me = (int)$this->currentUser->id;
        // Taking a task yourself needs only the cleaning permission; giving it to someone else, assign.
        if ($target === $me && $this->can(Permissions::ROOMS_HOUSEKEEPING_CLEAN)) {
            $this->authorize(Permissions::ROOMS_HOUSEKEEPING_CLEAN);
        } else {
            $this->authorize(Permissions::ROOMS_HOUSEKEEPING_ASSIGN);
        }
        if ($target === null) {
            throw new BadRequestException('assigned_to must be a person id.');
        }
        $this->act($id, function (EntityInterface $task, int $propertyId) use ($target, $me): array {
            if (!in_array($task->get('status'), [Tasks::DIRTY, Tasks::IN_PROGRESS], true)) {
                throw new BadRequestException('Only a room still to be cleaned can be given to someone.');
            }
            $this->requireNotSomeoneElses($task, $me);
            if ((int)$task->get('assigned_to') === $target) {
                throw new BadRequestException('It is already assigned to this person.');
            }
            /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
            $tasks = $this->fetchTable('HousekeepingTasks');
            if (!$tasks->mayHold($propertyId, $target, Permissions::ROOMS_HOUSEKEEPING_CLEAN)) {
                throw new BadRequestException('That person cannot be given cleaning tasks at this property.');
            }
            $before = $task->get('assigned_to');
            $task->set('assigned_to', $target, ['guard' => false]);

            return [
                HousekeepingEventsTable::ASSIGNED,
                ['assigned_to' => [$before !== null ? (int)$before : null, $target]],
            ];
        });
    }

    /**
     * POST /api/housekeeping/tasks/{id}/start {version} (rooms.housekeeping.clean)
     * → {task}. Dirty → Cleaning; optional (clean works from Dirty). Takes an
     * unassigned task for you.
     */
    public function start(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_CLEAN);
        $me = (int)$this->currentUser->id;
        $this->act($id, function (EntityInterface $task) use ($me): array {
            $this->requireNotSomeoneElses($task, $me);
            if ($task->get('status') !== Tasks::DIRTY) {
                throw new BadRequestException('Only a Dirty room can be started.');
            }
            $changes = ['status' => [Tasks::DIRTY, Tasks::IN_PROGRESS]];
            if ($task->get('assigned_to') === null) {
                $task->set('assigned_to', $me, ['guard' => false]);
                $changes['assigned_to'] = [null, $me];
            }
            $task->set('status', Tasks::IN_PROGRESS, ['guard' => false]);
            $task->set('started_at', new DateTime(), ['guard' => false]);

            return [HousekeepingEventsTable::STARTED, $changes];
        });
    }

    /**
     * POST /api/housekeeping/tasks/{id}/clean {note?, version}
     * (rooms.housekeeping.clean) → {task}. Dirty or Cleaning → Cleaned,
     * awaiting inspection; with inspection switched off the room is Ready at
     * once and the task is marked `inspection_waived` (nobody inspected).
     */
    public function clean(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_CLEAN);
        $me = (int)$this->currentUser->id;
        $note = $this->request->getData('note');
        if ($note !== null && (!is_string($note) || mb_strlen($note) > 500)) {
            throw new BadRequestException('note must be text of up to 500 characters.');
        }
        $this->act($id, function (EntityInterface $task, int $propertyId) use ($me, $note): array {
            $this->requireNotSomeoneElses($task, $me);
            $from = (string)$task->get('status');
            if (!in_array($from, [Tasks::DIRTY, Tasks::IN_PROGRESS], true)) {
                throw new BadRequestException('Only a Dirty or Cleaning room can be marked cleaned.');
            }
            $waived = !$this->fetchTable('HousekeepingSettings')->inspectionRequired($propertyId);
            $task->set('status', Tasks::CLEANED, ['guard' => false]);
            $task->set('cleaned_by', $me, ['guard' => false]);
            $task->set('cleaned_at', new DateTime(), ['guard' => false]);
            $task->set('inspection_waived', $waived, ['guard' => false]);
            if ($note !== null && trim($note) !== '') {
                $task->set('note', trim($note), ['guard' => false]);
            }
            if ($waived) {
                // Done: the room is Ready and may get a new task at its next check-out.
                $task->set('open_room_id', null, ['guard' => false]);
            }
            $changes = ['status' => [$from, Tasks::CLEANED]];
            if ($waived) {
                $changes['inspection_waived'] = true;
            }

            return [HousekeepingEventsTable::MARKED_CLEAN, $changes];
        });
    }

    /**
     * POST /api/housekeeping/tasks/{id}/inspect {version}
     * (rooms.housekeeping.inspect) → {task}. Cleaned → Ready (Pass). Never
     * your own cleaning (403, H5); a task cleaned with inspection switched off
     * has nothing to inspect (400).
     */
    public function inspect(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_INSPECT);
        $me = (int)$this->currentUser->id;
        $this->act($id, function (EntityInterface $task) use ($me): array {
            if ($task->get('status') !== Tasks::CLEANED || $task->get('inspection_waived')) {
                throw new BadRequestException('Only a cleaned room waiting for inspection can be inspected.');
            }
            if ((int)$task->get('cleaned_by') === $me) {
                throw new ForbiddenException('Another person has to inspect this room: you cleaned it.');
            }
            $task->set('status', Tasks::INSPECTED, ['guard' => false]);
            $task->set('inspected_by', $me, ['guard' => false]);
            $task->set('inspected_at', new DateTime(), ['guard' => false]);
            $task->set('open_room_id', null, ['guard' => false]);

            return [HousekeepingEventsTable::INSPECTED, ['status' => [Tasks::CLEANED, Tasks::INSPECTED]]];
        });
    }

    /**
     * POST /api/housekeeping/tasks/{id}/send-back {reason, version}
     * (rooms.housekeeping.send_back, with a reason) → {task}. A failed
     * inspection: Cleaned → Dirty, keeping the person it was assigned to.
     */
    public function sendBack(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::ROOMS_HOUSEKEEPING_SEND_BACK, 'Only a Manager can send a room back.');
        $this->act($id, function (EntityInterface $task): array {
            if ($task->get('status') !== Tasks::CLEANED || $task->get('inspection_waived')) {
                throw new BadRequestException('Only a cleaned room waiting for inspection can be sent back.');
            }
            $task->set('status', Tasks::DIRTY, ['guard' => false]);
            $task->set('cleaned_by', null, ['guard' => false]);
            $task->set('cleaned_at', null, ['guard' => false]);
            $task->set('started_at', null, ['guard' => false]);

            return [HousekeepingEventsTable::SENT_BACK, ['status' => [Tasks::CLEANED, Tasks::DIRTY]]];
        });
    }

    /**
     * POST /api/housekeeping/tasks/{id}/void {reason, version}
     * (rooms.housekeeping.void, with a reason) → {task}. A task that no longer
     * applies; the room's earlier state stands.
     */
    public function void(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::ROOMS_HOUSEKEEPING_VOID, 'Only a Manager can void a cleaning task.');
        $this->act($id, function (EntityInterface $task): array {
            $from = (string)$task->get('status');
            if (!in_array($from, Tasks::OPEN, true) || $task->get('inspection_waived')) {
                throw new BadRequestException('Only a task still open can be voided.');
            }
            $task->set('status', Tasks::VOID, ['guard' => false]);
            $task->set('open_room_id', null, ['guard' => false]);

            return [HousekeepingEventsTable::VOIDED, ['status' => [$from, Tasks::VOID]]];
        });
    }

    /**
     * Lock, check, change, record, in one transaction (H8: the room, then the
     * task). `$apply` receives the locked task and the property id, changes the
     * entity and returns [event type, changes]; the version is checked first
     * (409), so a repeat of a request is refused and records nothing.
     *
     * @param callable(\Cake\Datasource\EntityInterface, int): array{0: string, 1: array<string, mixed>} $apply
     */
    private function act(int $id, callable $apply): void
    {
        $propertyId = $this->requiredPropertyId();
        $version = $this->request->getData('version');
        if (!is_numeric($version)) {
            throw new BadRequestException('version is required: send the task\'s current version.');
        }
        $found = $this->taskIn($propertyId, $id);
        /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
        $tasks = $this->fetchTable('HousekeepingTasks');
        $context = $this->eventContext();

        $tasks->getConnection()->transactional(
            function () use ($tasks, $propertyId, $id, $found, $version, $apply, $context): void {
                $tasks->lockRoom((int)$found->get('room_id'), $propertyId);
                $task = $tasks->find()->where(['id' => $id, 'property_id' => $propertyId])
                    ->epilog('FOR UPDATE')->first();
                if ($task === null) {
                    throw new NotFoundException('Task not found.');
                }
                if ((int)$version !== (int)$task->get('version')) {
                    throw new ConflictException('This task was changed meanwhile: reload it and try again.');
                }
                [$type, $changes] = $apply($task, $propertyId);
                $task->set('version', (int)$task->get('version') + 1, ['guard' => false]);
                $tasks->saveOrFail($task, ['atomic' => false]);
                /** @var \App\Model\Table\HousekeepingEventsTable $events */
                $events = $this->fetchTable('HousekeepingEvents');
                $events->record($context, $type, $task, [
                    'columns' => ['room_id' => (int)$task->get('room_id')],
                    'changes' => $changes,
                ]);
            },
        );
        $this->respondWithTask($id);
    }

    /**
     * A task of this property, or 404 (another hotel's is never revealed).
     */
    private function taskIn(int $propertyId, int $id): EntityInterface
    {
        $task = $this->fetchTable('HousekeepingTasks')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->first();
        if ($task === null) {
            throw new NotFoundException('Task not found.');
        }

        return $task;
    }

    /**
     * 403 when the task is assigned to someone else and you cannot assign.
     */
    private function requireNotSomeoneElses(EntityInterface $task, int $me): void
    {
        $assigned = $task->get('assigned_to');
        if ($assigned !== null && (int)$assigned !== $me && !$this->can(Permissions::ROOMS_HOUSEKEEPING_ASSIGN)) {
            throw new ForbiddenException('This task is assigned to someone else.');
        }
    }

    /**
     * Answer {task} as it stands now.
     */
    private function respondWithTask(int $id): void
    {
        $task = $this->fetchTable('HousekeepingTasks')->get($id);
        $roomId = (int)$task->get('room_id');
        /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
        $tasks = $this->fetchTable('HousekeepingTasks');
        $arrival = $tasks->nextArrivals((int)$task->get('property_id'), [$roomId])[$roomId] ?? null;
        $this->set('task', $this->shape(
            $task,
            $this->roomNumbers([$roomId])[$roomId] ?? null,
            $this->namesOf($this->peopleOf([$task])),
            $arrival,
            BusinessTime::todayString(),
        ));
        $this->viewBuilder()->setOption('serialize', ['task']);
    }

    /**
     * A task as the API shows it. Names are current display names; the
     * history keeps who did what at the time. No guest is ever named.
     *
     * @param array<int, string> $names Person id => name.
     * @return array<string, mixed>
     */
    private function shape(
        EntityInterface $task,
        ?string $roomNumber,
        array $names,
        ?string $nextArrival,
        string $today,
    ): array {
        $person = fn(mixed $id): ?array => $id === null ? null : ['id' => (int)$id, 'name' => $names[(int)$id] ?? null];

        return [
            'id' => (int)$task->get('id'),
            'room_id' => (int)$task->get('room_id'),
            'room_number' => $roomNumber,
            'kind' => $task->get('kind'),
            'status' => $task->get('status'),
            'cleanliness' => $task->get('status') === Tasks::VOID ? null : Tasks::readsAs($task)['cleanliness'],
            'assigned_to' => $person($task->get('assigned_to')),
            'started_at' => TimeEntriesTable::iso($task->get('started_at')),
            'cleaned_by' => $person($task->get('cleaned_by')),
            'cleaned_at' => TimeEntriesTable::iso($task->get('cleaned_at')),
            'inspected_by' => $person($task->get('inspected_by')),
            'inspected_at' => TimeEntriesTable::iso($task->get('inspected_at')),
            'inspection_waived' => (bool)$task->get('inspection_waived'),
            'note' => $task->get('note'),
            'arrival_today' => $nextArrival === $today,
            'next_arrival_date' => $nextArrival,
            'version' => (int)$task->get('version'),
            'created' => TimeEntriesTable::iso($task->get('created')),
            'modified' => TimeEntriesTable::iso($task->get('modified')),
        ];
    }

    /**
     * Counts of the property's tasks by status.
     *
     * @return array<string, int>
     */
    private function counts(int $propertyId): array
    {
        $tasks = $this->fetchTable('HousekeepingTasks');
        $count = fn(array $where): int => $tasks->find()->where(['property_id' => $propertyId] + $where)->count();
        $out = [];
        foreach ([Tasks::DIRTY, Tasks::IN_PROGRESS, Tasks::INSPECTED, Tasks::VOID] as $status) {
            $out[$status] = $count(['status' => $status]);
        }
        $out[Tasks::CLEANED] = $count(['status' => Tasks::CLEANED, 'inspection_waived' => false]);
        $out['waived'] = $count(['status' => Tasks::CLEANED, 'inspection_waived' => true]);

        return $out;
    }

    /**
     * @param list<int> $roomIds Room ids.
     * @return array<int, string> Room id => number.
     */
    private function roomNumbers(array $roomIds): array
    {
        if ($roomIds === []) {
            return [];
        }

        return $this->fetchTable('Rooms')->find()->select(['id', 'room_number'])
            ->where(['id IN' => $roomIds])->all()->combine('id', 'room_number')->toArray();
    }

    /**
     * Every person a set of tasks names.
     *
     * @param list<\Cake\Datasource\EntityInterface> $tasks Tasks.
     * @return list<int>
     */
    private function peopleOf(array $tasks): array
    {
        $ids = [];
        foreach ($tasks as $t) {
            foreach (['assigned_to', 'cleaned_by', 'inspected_by'] as $field) {
                if ($t->get($field) !== null) {
                    $ids[] = (int)$t->get($field);
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $ids Person ids.
     * @return array<int, string> Person id => name.
     */
    private function namesOf(array $ids): array
    {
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
