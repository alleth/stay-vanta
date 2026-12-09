<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\BusinessTime;
use App\Model\Entity\Reservation;
use App\Model\StatutoryDiscount;
use ArrayObject;
use Cake\Event\EventInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validator;
use Closure;

/**
 * Reservations model.
 *
 * @method \App\Model\Entity\Reservation newEmptyEntity()
 * @method \App\Model\Entity\Reservation get(mixed $primaryKey, array $options = [])
 */
class ReservationsTable extends Table
{
    public const STATUSES = ['booked', 'checked_in', 'checked_out', 'cancelled', 'no_show'];

    /** The guest never stayed: not a stay anywhere stays are listed or counted. */
    public const NEVER_STAYED = ['cancelled', 'no_show'];

    /** Over: nothing more happens to the reservation. */
    public const FINISHED = ['checked_out', 'cancelled', 'no_show'];

    /**
     * Statuses that actually hold a room. A checked-out or cancelled booking
     * releases it, so only these two can collide with a new one.
     */
    public const HOLDS_ROOM = ['booked', 'checked_in'];
    public const PAYMENT_STATUSES = ['unpaid', 'paid'];

    /**
     * How a channel discount is expressed: a percentage of the room subtotal,
     * or a fixed peso amount off the whole stay.
     */
    public const CHANNEL_DISCOUNT_TYPES = ['percent', 'fixed'];

    /**
     * Statutory Senior Citizen / PWD discount (Philippines). A booking carries
     * one `reservation_discounts` row per qualified guest rather than a single
     * flag, and the rate only ever covers each one's own share of the room —
     * see App\Model\StatutoryDiscount, which both this and Food & Orders price
     * through.
     */
    public const STATUTORY_DISCOUNT = StatutoryDiscount::RATE;

    /**
     * @param array<string, mixed> $config
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reservations');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Properties');
        $this->belongsTo('Rooms');
        $this->belongsTo('Guests');
        $this->belongsTo('Receptionist', [
            'className' => 'Users',
            'foreignKey' => 'receptionist_id',
        ]);
        $this->hasMany('ReservationDiscounts', ['dependent' => true]);
        $this->hasMany('ReservationExtraCharges', ['dependent' => true]);
        // Money taken against it; never deleted with it (DepositsTable owns them).
        $this->hasMany('Deposits');
    }

    /**
     * A stay date is spelled YYYY-MM-DD, the one form the request checks read
     * (the date rule alone also takes "2026-1-5").
     *
     * @return array<string, mixed>
     */
    private static function dateSpelling(): array
    {
        return [
            'rule' => fn(mixed $value): bool => $value instanceof Date
                || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) === 1),
            'message' => 'Write the date as YYYY-MM-DD.',
            'last' => true,
        ];
    }

    /**
     * A stay date is written YYYY-MM-DD (the date rule alone also takes
     * "2026-1-5").
     *
     * @return array<string, mixed>
     */
    private static function dateFormat(): array
    {
        return [
            'rule' => fn(mixed $value): bool => $value instanceof Date
                || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) === 1),
            'message' => 'Write the date as YYYY-MM-DD.',
            'last' => true,
        ];
    }

    /**
     * Field validation for a reservation.
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->requirePresence('property_id', 'create')
            ->integer('property_id');

        $validator->inList('status', self::STATUSES);
        // Validity (walk_in, or one of the property's configured booking
        // sources) is checked in the controller, where the property is known.
        $validator->scalar('source')->maxLength('source', 50);
        $validator->inList('payment_status', self::PAYMENT_STATUSES);

        // How many people the room is billed between — the divisor the
        // statutory discount is shared over. One, unless the desk says
        // otherwise; never zero, which would make the share undefined.
        $validator
            ->integer('total_guests')
            ->greaterThanOrEqual('total_guests', 1, 'A booking has at least one guest.')
            ->allowEmptyString('total_guests');

        // Referral is a flat peso amount the receptionist decides, independent
        // of (and stackable with) the senior/pwd statutory discount — so it's
        // optional however many beneficiaries the booking carries, but must be
        // a positive number whenever it's set at all.
        $validator
            ->numeric('discount_amount')
            ->greaterThan('discount_amount', 0, 'Enter a referral discount amount greater than 0.')
            ->allowEmptyString('discount_amount');

        $validator
            ->date('check_in')
            ->add('check_in', 'format', self::dateSpelling())
            ->requirePresence('check_in', 'create')
            ->notEmptyDate('check_in');

        $validator
            ->date('check_out')
            ->add('check_out', 'format', self::dateSpelling())
            ->requirePresence('check_out', 'create')
            ->notEmptyDate('check_out')
            ->add('check_out', 'after', [
                'rule' => fn($value, $context) => empty($context['data']['check_in'])
                    || strtotime((string)$value) > strtotime((string)$context['data']['check_in']),
                'message' => 'Check-out must be after check-in.',
            ]);

        $validator
            ->nonNegativeInteger('additional_beds')
            ->allowEmptyString('additional_beds');

        $validator
            ->scalar('booking_reference')
            ->maxLength('booking_reference', 100)
            ->allowEmptyString('booking_reference');

        // What the channel sold the night for, gross. Not part of pricing —
        // promo_rate is still what the property charges — so it only has to
        // be a sensible figure when it's given at all.
        $validator
            ->numeric('sold_rate')
            ->greaterThan('sold_rate', 0, 'Enter the rate the channel sold it for, or leave it blank.')
            ->allowEmptyString('sold_rate');

        // A discount the booking channel promised the guest. Whether it may be
        // set at all (online bookings only, both fields or neither) is decided
        // by the controller; here it only has to make sense as a number.
        $validator
            ->inList('channel_discount_type', self::CHANNEL_DISCOUNT_TYPES)
            ->allowEmptyString('channel_discount_type');
        $validator
            ->numeric('channel_discount_value')
            ->greaterThan('channel_discount_value', 0, 'Enter a channel discount greater than 0.')
            ->add('channel_discount_value', 'percentCap', [
                'rule' => fn($value, $context) => ($context['data']['channel_discount_type'] ?? null) !== 'percent'
                    || (float)$value <= 100,
                'message' => 'A percentage discount cannot be more than 100%.',
            ])
            ->allowEmptyString('channel_discount_value');

        return $validator;
    }

    /**
     * Bookings whose hold has passed: the same set as the entity's
     * `hold_expired`.
     *
     * @return array<string, mixed>
     */
    public static function holdExpiredConditions(): array
    {
        return [
            'Reservations.status' => 'booked',
            'Reservations.hold_until IS NOT' => null,
            'Reservations.hold_until <=' => DateTime::now(),
        ];
    }

    /**
     * Whether a Booking ID is a real one: it has at least one letter or
     * digit. Blank, "-" and other placeholders mean the ID is still missing.
     */
    public static function isRealBookingReference(?string $value): bool
    {
        return $value !== null && preg_match('/[\p{L}\p{N}]/u', $value) === 1;
    }

    /**
     * A reservation's room and guest must belong to the same property as the
     * reservation itself.
     *
     * Both arrive as raw ids in the request body (`room_id`, `guest_id`) and
     * neither is something the caller should be trusted about: a booking
     * pointing at another property's room would flip that property's
     * `rooms.status` to occupied on check-in, and one pointing at another
     * property's guest would echo their name and contact details back through
     * the reservations index, which contains Guests.
     *
     * This lives in the table rather than the controller so every writer is
     * covered at once — `add()`, `edit()`, and anything added later — and so a
     * row that is already wrong can't be saved again by a lifecycle
     * transition without the problem surfacing.
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($this->inSameProperty('Rooms', 'room_id'), 'roomInProperty', [
            'errorField' => 'room_id',
            'message' => 'That room does not belong to this property.',
        ]);

        $rules->add($this->inSameProperty('Guests', 'guest_id'), 'guestInProperty', [
            'errorField' => 'guest_id',
            'message' => 'That guest does not belong to this property.',
        ]);

        // An online booking may be saved before the channel's Booking ID is
        // known (approved 2026-11-10): staff add it later instead of typing
        // "-". So a placeholder with no letter or digit is refused whenever
        // the ID is entered or changed. Rows saved with one before this rule
        // keep it, and can still be edited for anything else.
        $rules->add(
            fn(Reservation $reservation): bool => $reservation->booking_reference === null
                || (!$reservation->isNew()
                    && $reservation->getOriginal('booking_reference') === $reservation->booking_reference)
                || self::isRealBookingReference($reservation->booking_reference),
            'bookingReferenceNotPlaceholder',
            [
                'errorField' => 'booking_reference',
                'message' => "Enter the channel's Booking ID, or leave it blank and add it later.",
            ],
        );

        $rules->add(
            function (Reservation $reservation): bool {
                // A past stay an admin is entering (or correcting) is already
                // checked out, so it holds no room — but it still can't share
                // nights with a stay that really did happen in that room.
                $recordingPast = $reservation->check_in instanceof Date
                    && $reservation->check_in->lessThan(BusinessTime::today())
                    && (
                        $reservation->isNew()
                        || (
                            $reservation->status === 'checked_out'
                            && (
                                $reservation->isDirty('check_in')
                                || $reservation->isDirty('check_out')
                                || $reservation->isDirty('room_id')
                            )
                        )
                    );

                // A booking that no longer holds the room can't collide. Nor
                // can one naming another property's room: roomInProperty
                // refuses it, and saying whether that room is booked would
                // tell one hotel about another's (SF-2026-007).
                if (
                    $reservation->room_id === null
                    || !($this->inSameProperty('Rooms', 'room_id'))($reservation)
                    || (!in_array($reservation->status, self::HOLDS_ROOM, true) && !$recordingPast)
                    || !$reservation->check_in
                    || !$reservation->check_out
                ) {
                    return true;
                }

                return !$this->conflicting(
                    (int)$reservation->room_id,
                    $reservation->check_in,
                    $reservation->check_out,
                    $reservation->isNew() ? null : (int)$reservation->id,
                    $recordingPast ? [...self::HOLDS_ROOM, 'checked_out'] : self::HOLDS_ROOM,
                )->count();
            },
            'roomAvailable',
            [
                'errorField' => 'room_id',
                'message' => 'That room is already booked for those dates.',
            ],
        );

        return $rules;
    }

    /**
     * Bookings that hold `$roomId` for any night in `[$checkIn, $checkOut)`.
     *
     * Occupancy is the nights stayed, not the dates touched: a booking that
     * checks out on the 14th frees the room for someone checking in that same
     * day, which is why the comparisons are strict. (The Front Desk calendar
     * derives availability the same way.)
     *
     * @param \Cake\I18n\Date|string $checkIn
     * @param \Cake\I18n\Date|string $checkOut
     * @param array<string> $statuses Which bookings count — by default the ones
     *   still holding the room; recording a past stay also counts finished ones.
     */
    public function conflicting(
        int $roomId,
        mixed $checkIn,
        mixed $checkOut,
        ?int $excludeId = null,
        array $statuses = self::HOLDS_ROOM,
    ): SelectQuery {
        $query = $this->find()->where([
            'Reservations.room_id' => $roomId,
            'Reservations.status IN' => $statuses,
            'Reservations.check_in <' => $checkOut,
            'Reservations.check_out >' => $checkIn,
        ]);

        if ($excludeId !== null) {
            $query->where(['Reservations.id !=' => $excludeId]);
        }

        return $query;
    }

    /**
     * Soft delete (build step 8): a deleted reservation keeps its row, but no
     * query sees it unless it asks with `withDeleted` — lists, counts, the
     * calendar, room availability, guests in house, Operations, and every
     * association that contains reservations. Only the history and a
     * Manager's "Deleted" view ask.
     *
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event.
     * @param \Cake\ORM\Query\SelectQuery $query The query.
     * @param \ArrayObject<string, mixed> $options Find options (`withDeleted`).
     * @param bool $primary Whether this is the root query.
     * @return void
     */
    public function beforeFind(EventInterface $event, SelectQuery $query, ArrayObject $options, bool $primary): void
    {
        if (!empty($options['withDeleted'])) {
            return;
        }
        $query->where([$this->aliasField('deleted_at') . ' IS' => null]);
    }

    /**
     * The reservation re-read with a write lock for the rest of the current
     * transaction (build step 8: lock, then check, then change, then record).
     * Null when it doesn't exist or was deleted.
     */
    public function lockReservation(int $id): ?Reservation
    {
        /** @var \App\Model\Entity\Reservation|null $locked */
        $locked = $this->find()->where([$this->aliasField('id') => $id])->epilog('FOR UPDATE')->first();

        return $locked;
    }

    /**
     * Take a write lock on a room for the rest of the current transaction.
     *
     * The rule above closes the gap between two requests only if they can't
     * both pass it at once — checking availability and then inserting is two
     * steps, and two receptionists booking the same room at the same moment
     * would otherwise both find it free. Locking the room row serialises them:
     * the second waits, then re-runs the rule and sees the first booking.
     *
     * Only meaningful inside a transaction — the lock is released when that
     * transaction ends. Same idiom as ReceiptSeriesTable::assignNext(). Only
     * the property's own room is locked: another property's room is refused
     * by the roomInProperty rule, and its row is never touched.
     */
    public function lockRoom(int $roomId, int $propertyId): void
    {
        TableRegistry::getTableLocator()->get('Rooms')->find()
            ->where(['Rooms.id' => $roomId, 'Rooms.property_id' => $propertyId])
            ->epilog('FOR UPDATE')
            ->first();
    }

    /**
     * Build a rule asserting that the row `$field` points at shares the
     * reservation's property. A null id passes — whether the column may be
     * empty at all is validationDefault's business, not this rule's.
     */
    private function inSameProperty(string $association, string $field): Closure
    {
        return function (Reservation $reservation) use ($association, $field): bool {
            $id = $reservation->get($field);
            if ($id === null) {
                return true;
            }

            // Via the association's target rather than the table locator —
            // a Table has no getTableLocator() in CakePHP 5.
            return $this->getAssociation($association)->getTarget()->exists([
                $association . '.id' => $id,
                $association . '.property_id' => $reservation->property_id,
            ]);
        };
    }

    /**
     * Number of chargeable nights between check-in and check-out.
     */
    public function nights(Reservation $reservation): int
    {
        if (!$reservation->check_in || !$reservation->check_out) {
            return 0;
        }
        $diff = $reservation->check_in->diffInDays($reservation->check_out);

        return max(0, (int)$diff);
    }

    /**
     * The Senior/PWD beneficiaries on a booking.
     *
     * Contained rows are used as they are; otherwise they're read for the
     * booking's own id (an entity that was never saved has none, and so no
     * beneficiaries). Loading rather than trusting an absent association is
     * deliberate: quote() prices from the count, and a caller that forgot to
     * contain them would otherwise quietly bill the full rate.
     *
     * The rows are not written back onto the entity — a dirty hasMany would
     * ride along into the next save().
     *
     * @return list<\App\Model\Entity\ReservationDiscount>
     */
    public function beneficiariesFor(Reservation $reservation): array
    {
        if ($reservation->has('reservation_discounts')) {
            return array_values((array)$reservation->reservation_discounts);
        }
        if (!$reservation->id) {
            return [];
        }

        return TableRegistry::getTableLocator()->get('ReservationDiscounts')->find()
            ->where(['ReservationDiscounts.reservation_id' => $reservation->id])
            ->orderBy(['ReservationDiscounts.id' => 'ASC'])
            ->all()
            ->toList();
    }

    /**
     * The extra charges picked on a booking — contained rows if present,
     * otherwise loaded, for the same reason as beneficiariesFor(): a caller
     * that forgot to contain them would quietly under-bill.
     *
     * @return list<\App\Model\Entity\ReservationExtraCharge>
     */
    public function extrasFor(Reservation $reservation): array
    {
        if ($reservation->has('reservation_extra_charges')) {
            return array_values((array)$reservation->reservation_extra_charges);
        }
        if (!$reservation->id) {
            return [];
        }

        return TableRegistry::getTableLocator()->get('ReservationExtraCharges')->find()
            ->where(['ReservationExtraCharges.reservation_id' => $reservation->id])
            ->orderBy(['ReservationExtraCharges.id' => 'ASC'])
            ->all()
            ->toList();
    }

    /**
     * Compute a price quote for a reservation given the resolved nightly rate.
     * The promo rate (an OTA-negotiated nightly price) overrides the base rate
     * when present.
     *
     * Senior/PWD and referral (`discount_amount`) are independent and stack: a
     * guest can be, say, a senior citizen *and* have a referral discount.
     *
     * The statutory discount is **per beneficiary, not per booking**: a room
     * can hold several qualified guests (an elderly couple, say), each
     * recorded as a `reservation_discounts` row, and the 20% only covers each
     * one's own even share of the room — `subtotal * (beneficiaries /
     * total_guests) * 20%`, the rule RA 9994 states. A lone senior in a room
     * billed for three guests takes 20% of a third of it, not 20% of all of
     * it. `statutory_shares` is each beneficiary's own slice, in row order, so
     * ReservationsController::postRoomCharge() can post one invoice line per
     * beneficiary naming who it was for; the shares always sum to
     * `statutory_discount`.
     *
     * Referral is the receptionist-entered flat amount, applied on what's left
     * after the statutory discount and capped there so the total can never go
     * negative.
     *
     * A channel discount (an online booking's OTA promotion — a percentage or
     * a fixed peso amount) comes off first, before either of those: it's the
     * price the channel sold the stay at, so it's the room price the guest
     * actually pays, and the statutory 20% is a share of *that*. A fixed
     * amount is capped at the subtotal.
     *
     * Extra charges picked on the booking (`extras`, each `amount × quantity`)
     * are added after all of that: they're services on top of the room, not
     * the room, so neither the statutory 20% nor the referral covers them —
     * the same reason a food order's cooking charge is added after its
     * discount.
     *
     * @return array{
     *     nights:int, nightly_rate:float, subtotal:float, channel_discount:float,
     *     statutory_discount:float, statutory_shares:list<float>,
     *     referral_discount:float, discount:float, extras:float, total:float
     * }
     */
    public function quote(Reservation $reservation, float $baseNightlyRate): array
    {
        // The rate fixed at booking wins (step 9, C1): the channel's promo
        // rate, else the base rate locked then; only a booking from before
        // step 9 still reads the live base rate.
        $nightly = match (true) {
            $reservation->promo_rate !== null => (float)$reservation->promo_rate,
            $reservation->nightly_rate !== null => (float)$reservation->nightly_rate,
            default => $baseNightlyRate,
        };

        $nights = $this->nights($reservation);
        $subtotal = $nightly * $nights;

        $channelDiscount = $this->channelDiscount($reservation, $subtotal);
        $afterChannel = $subtotal - $channelDiscount;

        $totalGuests = max(1, (int)($reservation->total_guests ?? 1));
        // More beneficiaries than guests is rejected at the door by the
        // controller; capping here too keeps a hand-edited row from pricing
        // the discount above the statutory rate.
        $beneficiaries = min(count($this->beneficiariesFor($reservation)), $totalGuests);
        $split = StatutoryDiscount::split($afterChannel, $totalGuests, $beneficiaries);

        $statutoryDiscount = $split['total'];
        $remaining = max(0.0, $afterChannel - $statutoryDiscount);
        $referralDiscount = $reservation->discount_amount !== null
            ? round(min((float)$reservation->discount_amount, $remaining), 2)
            : 0.0;

        $discount = round($channelDiscount + $statutoryDiscount + $referralDiscount, 2);

        $extras = 0.0;
        foreach ($this->extrasFor($reservation) as $extra) {
            $extras += round((float)$extra->amount * (int)$extra->quantity, 2);
        }
        $extras = round($extras, 2);

        return [
            'nights' => $nights,
            'nightly_rate' => round($nightly, 2),
            'subtotal' => round($subtotal, 2),
            'channel_discount' => $channelDiscount,
            'statutory_discount' => $statutoryDiscount,
            'statutory_shares' => $split['shares'],
            'referral_discount' => $referralDiscount,
            'discount' => $discount,
            'extras' => $extras,
            'total' => round($subtotal - $discount + $extras, 2),
        ];
    }

    /**
     * The peso amount a booking's channel discount takes off `$subtotal`:
     * a percentage of it, or a fixed amount capped at it. Zero when the
     * booking has none.
     */
    private function channelDiscount(Reservation $reservation, float $subtotal): float
    {
        $value = (float)($reservation->channel_discount_value ?? 0);
        if ($value <= 0 || $subtotal <= 0) {
            return 0.0;
        }

        return match ($reservation->channel_discount_type) {
            'percent' => round($subtotal * min($value, 100.0) / 100, 2),
            'fixed' => round(min($value, $subtotal), 2),
            default => 0.0,
        };
    }
}
