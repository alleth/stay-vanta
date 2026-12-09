<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Event\EventContext;
use App\Model\BusinessTime;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use DateTimeInterface;

/**
 * A room's cleaning task (Rooms R1, contract specs/rooms-housekeeping-contract.md).
 * A check-out opens one (Dirty); it is optionally started, cleaned and then
 * inspected by someone else, or sent back or voided with a reason. A room's
 * cleanliness is derived from its tasks and never stored on the room (H1).
 *
 * Written only by HousekeepingController and the check-out hook, always under
 * a lock on the room row and then the task row (H8), with a
 * `housekeeping_events` row in the same transaction. Never deleted.
 */
class HousekeepingTasksTable extends Table
{
    public const DIRTY = 'dirty';
    public const IN_PROGRESS = 'in_progress';
    public const CLEANED = 'cleaned';
    public const INSPECTED = 'inspected';
    public const VOID = 'void';

    public const STATUSES = [self::DIRTY, self::IN_PROGRESS, self::CLEANED, self::INSPECTED, self::VOID];

    /** Statuses of a task still being worked: the room holds an open task (H3). */
    public const OPEN = [self::DIRTY, self::IN_PROGRESS, self::CLEANED];

    public const KIND_CHECKOUT = 'checkout';

    /** What a room reads as, for the board. `null` = it never had a task: no chip. */
    public const READY = 'ready';
    public const CLEANING = 'cleaning';

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('housekeeping_tasks');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Take a write lock on the room (H8: after the reservation, before the
     * task). Only the property's own room is locked.
     */
    public function lockRoom(int $roomId, int $propertyId): void
    {
        TableRegistry::getTableLocator()->get('Rooms')->find()
            ->where(['Rooms.id' => $roomId, 'Rooms.property_id' => $propertyId])
            ->epilog('FOR UPDATE')
            ->first();
    }

    /**
     * The room's open task, if any. Inside a transaction after lockRoom().
     */
    public function openTaskOf(int $roomId, bool $forUpdate = false): ?EntityInterface
    {
        $query = $this->find()->where(['open_room_id' => $roomId]);
        if ($forUpdate) {
            $query->epilog('FOR UPDATE');
        }

        return $query->first();
    }

    /**
     * A check-out opens a Dirty task for the room (H2). Call inside the
     * check-out's own transaction, after the reservation and the room are
     * locked. It never refuses the check-out: a room that already has an open
     * task keeps it and nothing is recorded (H3).
     *
     * @return int|null The open task's id (new or existing), null when the room isn't this property's.
     */
    public function openForCheckout(EventContext $context, int $propertyId, int $roomId, int $reservationId): ?int
    {
        $exists = TableRegistry::getTableLocator()->get('Rooms')->find()
            ->where(['Rooms.id' => $roomId, 'Rooms.property_id' => $propertyId])
            ->epilog('FOR UPDATE')->first();
        if ($exists === null) {
            return null;
        }
        $open = $this->openTaskOf($roomId, true);
        if ($open !== null) {
            // A room that was cleaned or being cleaned and then hosted a guest is
            // dirty again; the task goes back to Dirty, assignee kept (H3).
            if (in_array($open->get('status'), [self::IN_PROGRESS, self::CLEANED], true)) {
                $before = $open->get('status');
                foreach (['started_at', 'cleaned_by', 'cleaned_at'] as $field) {
                    $open->set($field, null, ['guard' => false]);
                }
                $open->set('status', self::DIRTY, ['guard' => false]);
                $open->set('inspection_waived', false, ['guard' => false]);
                $open->set('version', (int)$open->get('version') + 1, ['guard' => false]);
                $this->saveOrFail($open, ['atomic' => false]);
                /** @var \App\Model\Table\HousekeepingEventsTable $events */
                $events = TableRegistry::getTableLocator()->get('HousekeepingEvents');
                $events->record($context, HousekeepingEventsTable::RESET_BY_CHECKOUT, $open, [
                    'columns' => ['room_id' => $roomId],
                    'changes' => ['status' => [$before, self::DIRTY], 'reservation_id' => $reservationId],
                ]);
            }

            return (int)$open->get('id');
        }
        $task = $this->newEmptyEntity();
        $task->patch([
            'property_id' => $propertyId,
            'room_id' => $roomId,
            'kind' => self::KIND_CHECKOUT,
            'status' => self::DIRTY,
            'open_room_id' => $roomId,
            'reservation_id' => $reservationId,
            'inspection_waived' => false,
            'version' => 1,
        ], ['guard' => false]);
        $this->saveOrFail($task, ['atomic' => false]);
        /** @var \App\Model\Table\HousekeepingEventsTable $events */
        $events = TableRegistry::getTableLocator()->get('HousekeepingEvents');
        $events->record($context, HousekeepingEventsTable::TASK_CREATED, $task, [
            'columns' => ['room_id' => $roomId],
            'changes' => ['reservation_id' => $reservationId, 'status' => [null, self::DIRTY]],
        ]);

        return (int)$task->get('id');
    }

    /**
     * What each room reads as now, from its latest task that isn't void: dirty,
     * cleaning, cleaned (awaiting inspection) or ready; null when it never had one.
     *
     * @param list<int> $roomIds Rooms of the property.
     * @return array<int, array{cleanliness: string, since: \DateTimeInterface|null, task_id: int}>
     */
    public function cleanlinessOf(int $propertyId, array $roomIds): array
    {
        if ($roomIds === []) {
            return [];
        }
        $latest = $this->find()
            ->select(['room_id', 'latest' => 'MAX(id)'])
            ->where(['property_id' => $propertyId, 'room_id IN' => $roomIds, 'status !=' => self::VOID])
            ->groupBy(['room_id'])
            ->disableHydration()->all()->extract('latest')->toList();
        if ($latest === []) {
            return [];
        }
        $out = [];
        foreach ($this->find()->where(['id IN' => $latest])->all() as $task) {
            $out[(int)$task->get('room_id')] = self::readsAs($task) + ['task_id' => (int)$task->get('id')];
        }

        return $out;
    }

    /**
     * How one task reads: its room's cleanliness and since when.
     *
     * @return array{cleanliness: string, since: \DateTimeInterface|null}
     */
    public static function readsAs(EntityInterface $task): array
    {
        $status = (string)$task->get('status');
        if ($status === self::DIRTY) {
            return ['cleanliness' => self::DIRTY, 'since' => $task->get('created')];
        }
        if ($status === self::IN_PROGRESS) {
            return ['cleanliness' => self::CLEANING, 'since' => $task->get('started_at') ?? $task->get('modified')];
        }
        if ($status === self::CLEANED && !$task->get('inspection_waived')) {
            return ['cleanliness' => self::CLEANED, 'since' => $task->get('cleaned_at')];
        }
        $since = $status === self::INSPECTED ? $task->get('inspected_at') : $task->get('cleaned_at');

        return ['cleanliness' => self::READY, 'since' => $since];
    }

    /**
     * Arrivals by room, for ordering and the board: whether a booking checks
     * in today and the date of the next one. Dates only, never a guest.
     *
     * @param list<int> $roomIds Rooms of the property.
     * @return array<int, string> room id => the next check-in date (today or later).
     */
    public function nextArrivals(int $propertyId, array $roomIds): array
    {
        if ($roomIds === []) {
            return [];
        }
        $rows = TableRegistry::getTableLocator()->get('Reservations')->find()
            ->select(['room_id', 'next' => 'MIN(Reservations.check_in)'])
            ->where([
                'Reservations.property_id' => $propertyId,
                'Reservations.room_id IN' => $roomIds,
                'Reservations.status' => 'booked',
                'Reservations.check_in >=' => BusinessTime::todayString(),
            ])
            ->groupBy(['Reservations.room_id'])
            ->disableHydration()->all();
        $out = [];
        foreach ($rows as $row) {
            $next = $row['next'];
            $out[(int)$row['room_id']] = $next instanceof DateTimeInterface ? $next->format('Y-m-d') : (string)$next;
        }

        return $out;
    }

    /**
     * People who may be given a task: active accounts with an active
     * membership at the property whose role holds `$permission`.
     *
     * @return list<array{id: int, name: string}>
     */
    public function assignees(int $propertyId, string $permission): array
    {
        $locator = TableRegistry::getTableLocator();
        $holders = $locator->get('PropertyMemberships')->find('active')
            ->select(['PropertyMemberships.user_id'])
            ->innerJoin(
                ['rp' => 'role_permissions'],
                ['rp.role_id = PropertyMemberships.role_id', 'rp.permission' => $permission],
            )
            ->where(['PropertyMemberships.property_id' => $propertyId])
            ->disableHydration()->all()->extract('user_id')->toList();
        if ($holders === []) {
            return [];
        }
        $people = $locator->get('Users')->find()
            ->select(['id', 'name'])
            ->where(['Users.id IN' => array_values(array_unique($holders)), 'Users.is_active' => true])
            ->orderBy(['Users.name' => 'ASC'])
            ->disableHydration()->all();
        $out = [];
        foreach ($people as $p) {
            $out[] = ['id' => (int)$p['id'], 'name' => (string)$p['name']];
        }

        return $out;
    }

    /**
     * Whether `$userId` may be given a task: see assignees().
     */
    public function mayHold(int $propertyId, int $userId, string $permission): bool
    {
        foreach ($this->assignees($propertyId, $permission) as $person) {
            if ($person['id'] === $userId) {
                return true;
            }
        }

        return false;
    }
}
