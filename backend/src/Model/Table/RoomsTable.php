<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Event\EventContext;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;

/**
 * Rooms model.
 *
 * @method \App\Model\Entity\Room newEmptyEntity()
 * @method \App\Model\Entity\Room get(mixed $primaryKey, array $options = [])
 */
class RoomsTable extends Table
{
    /**
     * Occupancy values. `maintenance` is only the pre-G4 combined value: still
     * accepted so an untouched old row stays valid, never written since G8b.
     */
    public const STATUSES = ['available', 'occupied', 'maintenance'];

    // Service availability (final review G4): whether the room can be sold
    // and assigned. One writer: RoomsController::service(), recorded in
    // room_events. Occupancy is separate: only check-in and check-out set it.
    public const IN_SERVICE = 'in_service';
    public const MAINTENANCE = 'maintenance';
    public const OUT_OF_SERVICE = 'out_of_service';
    public const SERVICE_STATUSES = [self::IN_SERVICE, self::MAINTENANCE, self::OUT_OF_SERVICE];

    /** Display names, for refusals. */
    public const SERVICE_LABELS = [
        self::IN_SERVICE => 'in service',
        self::MAINTENANCE => 'under maintenance',
        self::OUT_OF_SERVICE => 'out of service',
    ];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        // Every change is recorded in config_changes (build step 9).
        $this->addBehavior('ConfigAudit', [
            'entityType' => 'room',
            'defaultImpact' => ConfigChangesTable::IMPACT_BOOKING,
            'impacts' => [
                'room_number' => ConfigChangesTable::IMPACT_OPERATIONAL,
                'room_type' => ConfigChangesTable::IMPACT_OPERATIONAL,
            ],
            // Occupancy (reservations) and service availability (room_events,
            // G4) are operational state with their own records, not
            // configuration.
            'ignore' => ['status', 'service_status'],
            'labelFields' => ['room_number'],
            'softDelete' => true,
        ]);

        $this->setTable('rooms');
        $this->setDisplayField('room_number');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Properties');
        $this->hasMany('RoomRates');
        $this->hasMany('Reservations');
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('property_id', 'create')
            ->integer('property_id');

        $validator
            ->scalar('room_number')
            ->maxLength('room_number', 30)
            ->requirePresence('room_number', 'create')
            ->notEmptyString('room_number');

        $validator->inList('status', self::STATUSES);
        $validator->inList('service_status', self::SERVICE_STATUSES);

        return $validator;
    }

    /**
     * Set a room's occupancy (check-in, check-out, cancellation, moving a
     * guest): occupied or available. `rooms.status` is occupancy only; whether
     * the room can be sold is `service_status` (G4), which this never touches,
     * so a check-out never clears maintenance. G8b stopped writing the old
     * combined `maintenance` value here.
     *
     * @param \Cake\Datasource\EntityInterface $room The room (saved by the caller).
     * @param bool $occupied Whether a guest is now in it.
     */
    public static function setOccupied(EntityInterface $room, bool $occupied): void
    {
        $room->set('status', $occupied ? 'occupied' : 'available');
    }

    /**
     * The one way a room's service availability changes (G4): used by
     * `POST /rooms/{id}/service` and by a work order's link-service. The room
     * must already be locked (`FOR UPDATE`) inside the caller's transaction.
     * `$mayCrossOutOfService` is called when out of service is involved and
     * throws when the person may not (Managers only).
     *
     * @param \App\Event\EventContext $context The request's context (its reason goes into the event).
     * @param \Cake\Datasource\EntityInterface $room The locked room.
     * @param string $target One of SERVICE_STATUSES.
     * @param callable(): void $mayCrossOutOfService Throws when not allowed.
     * @return \Cake\Datasource\EntityInterface The recorded `room_events` row.
     */
    public function changeService(
        EventContext $context,
        EntityInterface $room,
        string $target,
        callable $mayCrossOutOfService,
    ): EntityInterface {
        $before = (string)($room->get('service_status') ?? self::IN_SERVICE);
        if ($before === $target) {
            throw new BadRequestException(sprintf(
                'Room %s is already %s.',
                $room->get('room_number'),
                self::SERVICE_LABELS[$target],
            ));
        }
        if (in_array(self::OUT_OF_SERVICE, [$before, $target], true)) {
            $mayCrossOutOfService();
        }
        $room->set('service_status', $target);
        // The combined status older readers use: a guest in the room stays.
        self::setOccupied($room, $room->get('status') === 'occupied');
        $this->saveOrFail($room, ['atomic' => false]);
        /** @var \App\Model\Table\RoomEventsTable $events */
        $events = TableRegistry::getTableLocator()->get('RoomEvents');

        return $events->record($context, RoomEventsTable::typeOf($before, $target), $room, [
            'columns' => ['service_before' => $before, 'service_after' => $target],
            'changes' => ['service_status' => ['before' => $before, 'after' => $target]],
        ]);
    }
}
