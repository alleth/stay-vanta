<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * Deposit entity: one payment taken against a reservation. Written only by
 * DepositsTable, which records every change in deposit_events.
 *
 * @property int $id
 * @property int $property_id
 * @property int $reservation_id
 * @property int|null $guest_id
 * @property string $amount
 * @property string $method
 * @property string|null $transaction_reference
 * @property string|null $duplicate_request_key
 * @property \Cake\I18n\DateTime $received_at
 * @property string $state held | applied | refunded | retained
 * @property int|null $applied_invoice_id
 */
class Deposit extends Entity
{
    /**
     * Nothing is mass-assigned: DepositsTable sets each field itself.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [];

    /**
     * The request key is for refusing repeats, not for showing.
     *
     * @var list<string>
     */
    protected array $_hidden = ['duplicate_request_key'];
}
