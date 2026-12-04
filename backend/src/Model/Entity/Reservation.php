<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\I18n\DateTime;
use Cake\ORM\Entity;

/**
 * Reservation entity.
 *
 * Who did what is in `reservation_events`. `receptionist_id` ("last touched
 * by" before step 8) and `payment_status` (the old Mark paid flag; billing is
 * read from the invoice) are legacy: kept in the table as recorded, never
 * written by a request and never returned (G8b).
 *
 * @property int $id
 * @property int $property_id
 * @property int|null $room_id
 * @property int|null $guest_id
 * @property int|null $receptionist_id
 * @property \Cake\I18n\Date|null $check_in
 * @property \Cake\I18n\Date|null $check_out
 * @property \Cake\I18n\DateTime|null $checked_in_at   when check-in actually happened
 * @property \Cake\I18n\DateTime|null $checked_out_at  when check-out actually happened
 * @property \Cake\I18n\DateTime|null $cancelled_at    when the booking was cancelled
 * @property \Cake\I18n\DateTime|null $hold_until      until when the booking is held (phase 4)
 * @property \Cake\I18n\DateTime|null $no_show_at      when it was marked a no-show
 * @property bool $hold_expired     worked out, never stored
 * @property int|null $rebooked_from_id  the reservation this one replaced (phase 5)
 * @property int|null $rebooked_to_id    the reservation that replaced this one
 * @property string $status         booked | checked_in | checked_out | cancelled | no_show
 * @property string $source         walk_in, or one of the property's booking_sources codes
 * @property string|null $promo_rate
 * @property string|null $nightly_rate Base rate fixed at booking (step 9, C1); null = before step 9 (live).
 * @property array|null $rate_source Where the rate came from (room-rate row, promo row, values).
 * @property string|null $downpayment  50% collected up front on an advance booking
 * @property \App\Model\Entity\ReservationDiscount[] $reservation_discounts  one row per
 *   Senior/PWD guest on this booking; the statutory 20% covers each one's own share of
 *   the room (see ReservationsTable::quote()), so several can qualify at once
 * @property int $total_guests  how many people the room is billed between — the divisor
 *   the statutory discount is shared over
 * @property string|null $channel_discount_type  percent | fixed — a discount the booking
 *   channel promised the guest; null for none, and always null for a walk-in
 * @property string|null $channel_discount_value  the percentage (0-100] or the peso amount
 * @property string|null $discount_amount  flat referral discount amount, independent of
 *   and stackable with the statutory one (a guest can be senior/pwd *and* referred)
 * @property string $payment_status unpaid | paid — legacy; set on posting, read by nothing
 */
class Reservation extends Entity
{
    protected array $_accessible = [
        'property_id' => true,
        'room_id' => true,
        'guest_id' => true,
        'receptionist_id' => false,
        'check_in' => true,
        'check_out' => true,
        'checked_in_at' => true,
        'checked_out_at' => true,
        'cancelled_at' => true,
        'status' => true,
        'source' => true,
        'booking_reference' => true,
        'promo_rate' => true,
        // Set by the controller from the resolved rate, never from the request.
        'nightly_rate' => true,
        'rate_source' => true,
        'sold_rate' => true,
        'channel_discount_type' => true,
        'channel_discount_value' => true,
        'downpayment' => true,
        'total_guests' => true,
        'discount_amount' => true,
        'payment_status' => true,
        'additional_beds' => true,
    ];

    /**
     * Legacy columns left out of every response (G8b): the ledgers and
     * `billing_state` answer who acted and what's owed.
     */
    protected array $_hidden = ['receptionist_id', 'payment_status'];

    protected array $_virtual = ['hold_expired'];

    /**
     * A booking whose hold has passed. Flagged only: nothing releases it (R8).
     */
    protected function _getHoldExpired(): bool
    {
        $holdUntil = $this->_fields['hold_until'] ?? null;

        return ($this->_fields['status'] ?? null) === 'booked'
            && $holdUntil !== null && $holdUntil <= DateTime::now();
    }
}
