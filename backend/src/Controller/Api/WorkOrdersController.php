<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Model\Table\RoomsTable;
use App\Model\Table\TimeEntriesTable;
use App\Model\Table\WorkOrderEventsTable;
use App\Model\Table\WorkOrdersTable as Orders;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;

/**
 * Work orders (Rooms R2, contract specs/rooms-housekeeping-contract.md): a
 * repair or problem to fix, for a room or a common area. Open → in progress →
 * done; a Manager voids one or reopens a finished one with a reason. A work
 * order never changes a room's service status by itself (H7): link-service is
 * its own action, with its own reason, through the same code as
 * `POST /rooms/{id}/service`. Every change locks the room (if any), then the
 * work order (H8), and records a `work_order_events` row in the same
 * transaction.
 */
class WorkOrdersController extends AppController
{
    private const PAGE_SIZE = 100;

    /**
     * GET /api/work-orders[?status=active|all|open|in_progress|done|void&assigned_to=me|unassigned|ID
     * &room_id=&priority=&page=] (rooms.workorder.view) → {work_orders, counts, total, page}.
     * The default `active` is open and in progress, urgent first, then the oldest.
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_WORKORDER_VIEW);
        $propertyId = $this->requiredPropertyId();
        $orders = $this->fetchTable('WorkOrders');

        $query = $orders->find()->where(['WorkOrders.property_id' => $propertyId]);
        $status = (string)($this->request->getQuery('status') ?? 'active');
        if ($status === 'active') {
            $query->where(['WorkOrders.status IN' => Orders::ACTIVE]);
        } elseif ($status !== 'all') {
            if (!in_array($status, Orders::STATUSES, true)) {
                throw new BadRequestException('status must be active, all, ' . implode(', ', Orders::STATUSES) . '.');
            }
            $query->where(['WorkOrders.status' => $status]);
        }
        $assigned = $this->request->getQuery('assigned_to');
        if ($assigned !== null && $assigned !== '') {
            if ($assigned === 'me') {
                $query->where(['WorkOrders.assigned_to' => (int)$this->currentUser->id]);
            } elseif ($assigned === 'unassigned') {
                $query->where(['WorkOrders.assigned_to IS' => null]);
            } elseif (ctype_digit((string)$assigned)) {
                $query->where(['WorkOrders.assigned_to' => (int)$assigned]);
            } else {
                throw new BadRequestException('assigned_to must be me, unassigned or a person id.');
            }
        }
        $roomId = $this->request->getQuery('room_id');
        if ($roomId !== null && $roomId !== '') {
            if (!ctype_digit((string)$roomId)) {
                throw new BadRequestException('room_id must be a number.');
            }
            $query->where(['WorkOrders.room_id' => (int)$roomId]);
        }
        $priority = $this->request->getQuery('priority');
        if ($priority !== null && $priority !== '') {
            if (!in_array($priority, Orders::PRIORITIES, true)) {
                throw new BadRequestException('priority must be ' . implode(', ', Orders::PRIORITIES) . '.');
            }
            $query->where(['WorkOrders.priority' => $priority]);
        }
        $page = (int)($this->request->getQuery('page') ?? 1);
        if ($page < 1 || $page > 1000) {
            throw new BadRequestException('page must be 1-1000.');
        }

        $total = (clone $query)->count();
        $rows = $query
            ->orderBy($query->newExpr(
                "CASE WorkOrders.priority WHEN 'urgent' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END ASC",
            ))
            ->orderBy(['WorkOrders.id' => 'ASC'])
            ->limit(self::PAGE_SIZE)->offset(($page - 1) * self::PAGE_SIZE)->all()->toList();

        $roomIds = array_values(array_unique(array_filter(array_map(
            fn($o) => $o->room_id !== null ? (int)$o->room_id : null,
            $rows,
        ))));
        $numbers = $this->roomNumbers($roomIds);
        $names = $this->namesOf($this->peopleOf($rows));

        $this->set('work_orders', array_map(fn($o) => $this->shape($o, $numbers, $names), $rows));
        $this->set('counts', $this->counts($propertyId));
        $this->set('total', $total);
        $this->set('page', $page);
        $this->viewBuilder()->setOption('serialize', ['work_orders', 'counts', 'total', 'page']);
    }

    /**
     * POST /api/work-orders {room_id | location, title, description?, priority?}
     * (rooms.workorder.report) → 201 {work_order}. Open for a room of this
     * property, or for a common area named in `location`. An urgent report is
     * its own event type (it reaches Activity).
     */
    public function add(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_WORKORDER_REPORT);
        $propertyId = $this->requiredPropertyId();

        $title = $this->text('title', 150, true);
        $description = $this->text('description', 5000, false);
        $priority = (string)($this->request->getData('priority') ?? Orders::NORMAL);
        if (!in_array($priority, Orders::PRIORITIES, true)) {
            throw new BadRequestException('priority must be ' . implode(', ', Orders::PRIORITIES) . '.');
        }
        $roomId = $this->request->getData('room_id');
        $location = $this->text('location', 100, false);
        if ($roomId === null || $roomId === '') {
            $roomId = null;
            if ($location === null) {
                throw new BadRequestException('Name the room, or the place if it is not a room.');
            }
        } elseif (!is_int($roomId) && !(is_string($roomId) && ctype_digit($roomId))) {
            throw new BadRequestException('room_id must be a number.');
        } else {
            $roomId = (int)$roomId;
            $location = null;
        }

        /** @var \App\Model\Table\WorkOrdersTable $orders */
        $orders = $this->fetchTable('WorkOrders');
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;
        $id = $orders->getConnection()->transactional(
            function () use (
                $orders,
                $propertyId,
                $roomId,
                $location,
                $title,
                $description,
                $priority,
                $me,
                $context,
            ): int {
                if ($roomId !== null && $orders->lockRoom($roomId, $propertyId) === null) {
                    throw new NotFoundException('Room not found.');
                }
                $order = $orders->newEmptyEntity();
                $order->patch([
                    'property_id' => $propertyId,
                    'room_id' => $roomId,
                    'location' => $location,
                    'title' => $title,
                    'description' => $description,
                    'priority' => $priority,
                    'status' => Orders::OPEN,
                    'reported_by' => $me,
                    'version' => 1,
                ], ['guard' => false]);
                $orders->saveOrFail($order, ['atomic' => false]);
                /** @var \App\Model\Table\WorkOrderEventsTable $events */
                $events = $this->fetchTable('WorkOrderEvents');
                $events->record(
                    $context,
                    $priority === Orders::URGENT
                        ? WorkOrderEventsTable::REPORTED_URGENT
                        : WorkOrderEventsTable::REPORTED,
                    $order,
                    [
                        'columns' => ['room_id' => $roomId],
                        'changes' => ['status' => [null, Orders::OPEN], 'priority' => [null, $priority]],
                    ],
                );

                return (int)$order->get('id');
            },
        );
        $this->response = $this->response->withStatus(201);
        $this->respondWithOrder($id);
    }

    /**
     * GET /api/work-orders/{id} (rooms.workorder.view) → {work_order}.
     */
    public function view(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_WORKORDER_VIEW);
        $this->orderIn($this->requiredPropertyId(), $id);
        $this->respondWithOrder($id);
    }

    /**
     * GET /api/work-orders/{id}/history (rooms.workorder.view_history, a
     * Manager) → {history}: newest first, with who, when, why and the request id.
     */
    public function history(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_WORKORDER_VIEW_HISTORY);
        $propertyId = $this->requiredPropertyId();
        $this->orderIn($propertyId, $id);

        $rows = $this->fetchTable('WorkOrderEvents')->find()
            ->where(['property_id' => $propertyId, 'work_order_id' => $id])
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
     * GET /api/work-orders/assignees (rooms.workorder.update) →
     * {assignees: [{id, name}]}: active people at this property whose role
     * holds rooms.workorder.update. A role that can't read /users needs this.
     */
    public function assignees(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_WORKORDER_UPDATE);
        /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
        $tasks = $this->fetchTable('HousekeepingTasks');
        $this->set('assignees', $tasks->assignees($this->requiredPropertyId(), Permissions::ROOMS_WORKORDER_UPDATE));
        $this->viewBuilder()->setOption('serialize', ['assignees']);
    }

    /**
     * PATCH /api/work-orders/{id} {title?, description?, priority?, location?, version}
     * (rooms.workorder.update) → {work_order}. Only one still open or in
     * progress; a change that changes nothing is refused. `location` only for
     * a common area.
     */
    public function edit(int $id): void
    {
        $this->request->allowMethod(['patch', 'put']);
        $this->authorize(Permissions::ROOMS_WORKORDER_UPDATE);
        $data = $this->request->getData();
        $changes = [];
        if (array_key_exists('title', $data)) {
            $changes['title'] = $this->text('title', 150, true);
        }
        if (array_key_exists('description', $data)) {
            $changes['description'] = $this->text('description', 5000, false);
        }
        if (array_key_exists('priority', $data)) {
            if (!in_array($data['priority'], Orders::PRIORITIES, true)) {
                throw new BadRequestException('priority must be ' . implode(', ', Orders::PRIORITIES) . '.');
            }
            $changes['priority'] = $data['priority'];
        }
        if (array_key_exists('location', $data)) {
            $changes['location'] = $this->text('location', 100, false);
        }
        if ($changes === []) {
            throw new BadRequestException('Send a title, description, priority or location to change.');
        }
        $this->act($id, function (EntityInterface $order) use ($changes): array {
            if (!in_array($order->get('status'), Orders::ACTIVE, true)) {
                throw new BadRequestException('Only a work order still open or in progress can be edited.');
            }
            if (array_key_exists('location', $changes)) {
                if ($order->get('room_id') !== null) {
                    throw new BadRequestException('A work order for a room has no separate place.');
                }
                if ($changes['location'] === null) {
                    throw new BadRequestException('A work order not for a room needs a place.');
                }
            }
            $diff = [];
            foreach ($changes as $field => $value) {
                $before = $order->get($field);
                if ($before !== $value) {
                    $diff[$field] = [$before, $value];
                    $order->set($field, $value, ['guard' => false]);
                }
            }
            if ($diff === []) {
                throw new BadRequestException('Nothing changed.');
            }

            return [WorkOrderEventsTable::UPDATED, $diff];
        });
    }

    /**
     * POST /api/work-orders/{id}/assign {assigned_to, version}
     * (rooms.workorder.update) → {work_order}. The person must hold
     * rooms.workorder.update at this property (H11).
     */
    public function assign(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_WORKORDER_UPDATE);
        $given = $this->request->getData('assigned_to');
        if (!is_int($given) && !(is_string($given) && ctype_digit($given))) {
            throw new BadRequestException('assigned_to must be a person id.');
        }
        $target = (int)$given;
        $this->act($id, function (EntityInterface $order, int $propertyId) use ($target): array {
            if (!in_array($order->get('status'), Orders::ACTIVE, true)) {
                throw new BadRequestException('Only a work order still open or in progress can be given to someone.');
            }
            if ((int)$order->get('assigned_to') === $target) {
                throw new BadRequestException('It is already assigned to this person.');
            }
            /** @var \App\Model\Table\HousekeepingTasksTable $tasks */
            $tasks = $this->fetchTable('HousekeepingTasks');
            if (!$tasks->mayHold($propertyId, $target, Permissions::ROOMS_WORKORDER_UPDATE)) {
                throw new BadRequestException('That person cannot be given work orders at this property.');
            }
            $before = $order->get('assigned_to');
            $order->set('assigned_to', $target, ['guard' => false]);

            return [
                WorkOrderEventsTable::ASSIGNED,
                ['assigned_to' => [$before !== null ? (int)$before : null, $target]],
            ];
        });
    }

    /**
     * POST /api/work-orders/{id}/start {version} (rooms.workorder.update) →
     * {work_order}. Open → In progress; takes an unassigned one for you.
     */
    public function start(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_WORKORDER_UPDATE);
        $me = (int)$this->currentUser->id;
        $this->act($id, function (EntityInterface $order) use ($me): array {
            if ($order->get('status') !== Orders::OPEN) {
                throw new BadRequestException('Only an open work order can be started.');
            }
            $changes = ['status' => [Orders::OPEN, Orders::IN_PROGRESS]];
            if ($order->get('assigned_to') === null) {
                $order->set('assigned_to', $me, ['guard' => false]);
                $changes['assigned_to'] = [null, $me];
            }
            $order->set('status', Orders::IN_PROGRESS, ['guard' => false]);
            $order->set('started_at', new DateTime(), ['guard' => false]);

            return [WorkOrderEventsTable::STARTED, $changes];
        });
    }

    /**
     * POST /api/work-orders/{id}/complete {version} (rooms.workorder.update)
     * → {work_order}. Open or In progress → Done. It never returns the room to
     * service (H7): that is link-service, on its own.
     */
    public function complete(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_WORKORDER_UPDATE);
        $me = (int)$this->currentUser->id;
        $this->act($id, function (EntityInterface $order) use ($me): array {
            $from = (string)$order->get('status');
            if (!in_array($from, Orders::ACTIVE, true)) {
                throw new BadRequestException('Only a work order still open or in progress can be completed.');
            }
            $order->set('status', Orders::DONE, ['guard' => false]);
            $order->set('completed_by', $me, ['guard' => false]);
            $order->set('completed_at', new DateTime(), ['guard' => false]);

            return [WorkOrderEventsTable::COMPLETED, ['status' => [$from, Orders::DONE]]];
        });
    }

    /**
     * POST /api/work-orders/{id}/void {reason, version}
     * (rooms.workorder.void, with a reason) → {work_order}. A work order that
     * no longer applies.
     */
    public function void(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::ROOMS_WORKORDER_VOID, 'Only a Manager can void a work order.');
        $this->act($id, function (EntityInterface $order): array {
            $from = (string)$order->get('status');
            if (!in_array($from, Orders::ACTIVE, true)) {
                throw new BadRequestException('Only a work order still open or in progress can be voided.');
            }
            $order->set('status', Orders::VOID, ['guard' => false]);

            return [WorkOrderEventsTable::VOIDED, ['status' => [$from, Orders::VOID]]];
        });
    }

    /**
     * POST /api/work-orders/{id}/reopen {reason, version}
     * (rooms.workorder.void, with a reason) → {work_order}. A done or void work
     * order is open again; who it was assigned to stays.
     */
    public function reopen(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::ROOMS_WORKORDER_VOID, 'Only a Manager can reopen a work order.');
        $this->act($id, function (EntityInterface $order): array {
            $from = (string)$order->get('status');
            if (!in_array($from, [Orders::DONE, Orders::VOID], true)) {
                throw new BadRequestException('Only a done or void work order can be reopened.');
            }
            $order->set('status', Orders::OPEN, ['guard' => false]);
            $order->set('started_at', null, ['guard' => false]);
            $order->set('completed_by', null, ['guard' => false]);
            $order->set('completed_at', null, ['guard' => false]);

            return [WorkOrderEventsTable::REOPENED, ['status' => [$from, Orders::OPEN]]];
        });
    }

    /**
     * POST /api/work-orders/{id}/link-service {service_status, reason, version}
     * (rooms.workorder.update and the permission the service change needs,
     * H7) → {work_order}. Changes the room's service status through the same
     * code as `POST /rooms/{id}/service` (same reasons, same ledger) and keeps
     * a pointer to that `room_events` row. Never done by completing a work order.
     */
    public function linkService(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::ROOMS_WORKORDER_UPDATE);
        $this->authorize(Permissions::ROOMS_ROOM_UPDATE_STATUS);
        $target = (string)$this->request->getData('service_status');
        if (!in_array($target, RoomsTable::SERVICE_STATUSES, true)) {
            throw new BadRequestException('Choose in service, maintenance or out of service.');
        }
        $this->act($id, function (EntityInterface $order, int $propertyId, ?EntityInterface $room) use ($target) {
            if ($room === null) {
                throw new BadRequestException('Only a work order for a room can change a room\'s service status.');
            }
            if ($order->get('status') === Orders::VOID) {
                throw new BadRequestException('A void work order cannot change a room\'s service status.');
            }
            /** @var \App\Model\Table\RoomsTable $rooms */
            $rooms = $this->fetchTable('Rooms');
            $before = (string)($room->get('service_status') ?? RoomsTable::IN_SERVICE);
            $roomEvent = $rooms->changeService(
                $this->eventContext(),
                $room,
                $target,
                fn() => $this->authorize(
                    Permissions::ROOMS_ROOM_REMOVE_FROM_SERVICE,
                    'Only Managers can take a room out of service or return it.',
                ),
            );
            $previous = $order->get('room_event_id');
            $order->set('room_event_id', (int)$roomEvent->get('id'), ['guard' => false]);

            return [
                WorkOrderEventsTable::ROOM_LINKED,
                [
                    'service_status' => [$before, $target],
                    'room_event_id' => [$previous !== null ? (int)$previous : null, (int)$roomEvent->get('id')],
                ],
            ];
        });
    }

    /**
     * Lock, check, change, record, in one transaction (H8: the room if any,
     * then the work order). `$apply` receives the locked work order, the
     * property id and the locked room (or null), changes the entity and
     * returns [event type, changes]; the version is checked first (409), so a
     * repeat of a request is refused and records nothing.
     *
     * @param callable(\Cake\Datasource\EntityInterface, int, ?\Cake\Datasource\EntityInterface): array{0: string, 1: array<string, mixed>} $apply
     */
    private function act(int $id, callable $apply): void
    {
        $propertyId = $this->requiredPropertyId();
        $version = $this->request->getData('version');
        if (!is_numeric($version)) {
            throw new BadRequestException('version is required: send the work order\'s current version.');
        }
        $found = $this->orderIn($propertyId, $id);
        /** @var \App\Model\Table\WorkOrdersTable $orders */
        $orders = $this->fetchTable('WorkOrders');
        $context = $this->eventContext();

        $orders->getConnection()->transactional(
            function () use ($orders, $propertyId, $id, $found, $version, $apply, $context): void {
                $room = $found->get('room_id') !== null
                    ? $orders->lockRoom((int)$found->get('room_id'), $propertyId)
                    : null;
                $order = $orders->find()->where(['id' => $id, 'property_id' => $propertyId])
                    ->epilog('FOR UPDATE')->first();
                if ($order === null) {
                    throw new NotFoundException('Work order not found.');
                }
                if ((int)$version !== (int)$order->get('version')) {
                    throw new ConflictException('This work order was changed meanwhile: reload it and try again.');
                }
                [$type, $changes] = $apply($order, $propertyId, $room);
                $order->set('version', (int)$order->get('version') + 1, ['guard' => false]);
                $orders->saveOrFail($order, ['atomic' => false]);
                /** @var \App\Model\Table\WorkOrderEventsTable $events */
                $events = $this->fetchTable('WorkOrderEvents');
                $events->record($context, $type, $order, [
                    'columns' => ['room_id' => $order->get('room_id') !== null ? (int)$order->get('room_id') : null],
                    'changes' => $changes,
                ]);
            },
        );
        $this->respondWithOrder($id);
    }

    /**
     * A work order of this property, or 404 (another hotel's is never revealed).
     */
    private function orderIn(int $propertyId, int $id): EntityInterface
    {
        $order = $this->fetchTable('WorkOrders')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->first();
        if ($order === null) {
            throw new NotFoundException('Work order not found.');
        }

        return $order;
    }

    /**
     * A text field from the body: trimmed, null when empty, 400 when too long
     * or not text (or empty and required).
     */
    private function text(string $field, int $max, bool $required): ?string
    {
        $value = $this->request->getData($field);
        if ($value !== null && !is_string($value)) {
            throw new BadRequestException("$field must be text.");
        }
        $value = $value === null ? null : trim($value);
        if ($value === null || $value === '') {
            if ($required) {
                throw new BadRequestException("$field is required.");
            }

            return null;
        }
        if (mb_strlen($value) > $max) {
            throw new BadRequestException("$field must be at most $max characters.");
        }

        return $value;
    }

    /**
     * Answer {work_order} as it stands now.
     */
    private function respondWithOrder(int $id): void
    {
        $order = $this->fetchTable('WorkOrders')->get($id);
        $roomIds = $order->get('room_id') !== null ? [(int)$order->get('room_id')] : [];
        $this->set('work_order', $this->shape(
            $order,
            $this->roomNumbers($roomIds),
            $this->namesOf($this->peopleOf([$order])),
        ));
        $this->viewBuilder()->setOption('serialize', ['work_order']);
    }

    /**
     * A work order as the API shows it. Names are current display names; the
     * history keeps who did what at the time.
     *
     * @param array<int, string> $numbers Room id => number.
     * @param array<int, string> $names Person id => name.
     * @return array<string, mixed>
     */
    private function shape(EntityInterface $order, array $numbers, array $names): array
    {
        $person = fn(mixed $id): ?array => $id === null ? null : ['id' => (int)$id, 'name' => $names[(int)$id] ?? null];
        $roomId = $order->get('room_id') !== null ? (int)$order->get('room_id') : null;

        return [
            'id' => (int)$order->get('id'),
            'room_id' => $roomId,
            'room_number' => $roomId !== null ? ($numbers[$roomId] ?? null) : null,
            'location' => $order->get('location'),
            'title' => $order->get('title'),
            'description' => $order->get('description'),
            'priority' => $order->get('priority'),
            'status' => $order->get('status'),
            'reported_by' => $person($order->get('reported_by')),
            'assigned_to' => $person($order->get('assigned_to')),
            'started_at' => TimeEntriesTable::iso($order->get('started_at')),
            'completed_by' => $person($order->get('completed_by')),
            'completed_at' => TimeEntriesTable::iso($order->get('completed_at')),
            'room_event_id' => $order->get('room_event_id') !== null ? (int)$order->get('room_event_id') : null,
            'version' => (int)$order->get('version'),
            'created' => TimeEntriesTable::iso($order->get('created')),
            'modified' => TimeEntriesTable::iso($order->get('modified')),
        ];
    }

    /**
     * Counts of the property's work orders by status.
     *
     * @return array<string, int>
     */
    private function counts(int $propertyId): array
    {
        $orders = $this->fetchTable('WorkOrders');
        $out = [];
        foreach (Orders::STATUSES as $status) {
            $out[$status] = $orders->find()->where(['property_id' => $propertyId, 'status' => $status])->count();
        }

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
     * Every person a set of work orders names.
     *
     * @param list<\Cake\Datasource\EntityInterface> $orders Work orders.
     * @return list<int>
     */
    private function peopleOf(array $orders): array
    {
        $ids = [];
        foreach ($orders as $o) {
            foreach (['reported_by', 'assigned_to', 'completed_by'] as $field) {
                if ($o->get($field) !== null) {
                    $ids[] = (int)$o->get($field);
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
