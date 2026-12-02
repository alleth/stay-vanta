<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Event\EventContext;
use App\Model\Entity\Deposit;
use App\Model\Entity\Invoice;
use App\Model\Finance\DuplicateDepositException;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use RuntimeException;
use Throwable;

/**
 * Deposits model (Reservation Types phase 2), and the only way a deposit
 * changes. A deposit is a payment record: money taken against a reservation
 * before the stay. It is not an invoice line; the guest's invoice keeps its
 * full total and a deposit applied to it is deducted from the balance due.
 *
 * Every change follows the ledger rule (CLAUDE.md "Lock, then check, then
 * change, then record"): inside one transaction the deposit row (and the
 * invoice, when one is involved) is locked FOR UPDATE, checked against that
 * row, changed, and recorded in deposit_events. A repeat of any of them is
 * refused and records nothing. Rows are never deleted.
 *
 * States: `held` (taken, waiting), `applied` (put against an invoice),
 * `retained` (the share kept after a cancellation, until a Manager gives it
 * back), `refunded` (nothing left to give back). A transfer to another
 * reservation moves the row and is an event, not a state.
 *
 * The day a deposit was received is the ledger's: `deposit_events.occurred_at` of its `received` event
 * (Collections reads only that). `deposits.received_at` is a copy of the same moment and is never read
 * for money.
 *
 * Nothing in the application calls these methods yet: the endpoints that do
 * arrive with phase 3. Collections reads the ledger (Collected counts
 * `received`, Refunded the refund types) and the applied deposits.
 *
 * @method \App\Model\Entity\Deposit get(mixed $primaryKey, array $options = [])
 */
class DepositsTable extends Table
{
    public const HELD = 'held';
    public const APPLIED = 'applied';
    public const RETAINED = 'retained';
    public const REFUNDED = 'refunded';

    public const STATES = [self::HELD, self::APPLIED, self::RETAINED, self::REFUNDED];

    /** How a deposit is paid, and how it is paid back: the same list as POS sales and invoice refunds. */
    public const METHODS = FoodOrdersTable::PAYMENT_METHODS;

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('deposits');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Take a deposit against a reservation: held, and recorded as received.
     *
     * @param \App\Event\EventContext $context Who is taking it, for which property.
     * @param int $propertyId The property.
     * @param int $reservationId The reservation (must belong to the property).
     * @param int|null $guestId The guest paying (must belong to the property).
     * @param float $amount More than zero.
     * @param string $method One of METHODS.
     * @param string|null $reference The e-wallet or bank transaction reference, up to 100 characters.
     * @param string|null $key The request's duplicate-request key: the same key is taken once.
     * @throws \App\Model\Finance\DuplicateDepositException On a repeat of the same key.
     * @throws \RuntimeException When the deposit isn't allowed.
     */
    public function receive(
        EventContext $context,
        int $propertyId,
        int $reservationId,
        ?int $guestId,
        float $amount,
        string $method,
        ?string $reference = null,
        ?string $key = null,
    ): Deposit {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('A deposit must be more than zero.');
        }
        $this->assertMethod($method);
        $reference = $reference === null || trim($reference) === '' ? null : trim($reference);
        if ($reference !== null && mb_strlen($reference) > 100) {
            throw new RuntimeException('A transaction reference can be at most 100 characters.');
        }
        $key = $key === null || trim($key) === '' ? null : trim($key);
        if ($key !== null && mb_strlen($key) > 64) {
            throw new RuntimeException('A duplicate request key can be at most 64 characters.');
        }

        return $this->getConnection()->transactional(
            function () use ($context, $propertyId, $reservationId, $guestId, $amount, $method, $reference, $key): Deposit {
                $locator = TableRegistry::getTableLocator();
                if (
                    !$locator->get('Reservations')->find()->where(['id' => $reservationId, 'property_id' => $propertyId])
                        ->epilog('FOR UPDATE')->first()
                ) {
                    throw new RuntimeException('That reservation was not found at this property.');
                }
                if (
                    $guestId !== null
                    && !$locator->get('Guests')->exists(['id' => $guestId, 'property_id' => $propertyId])
                ) {
                    throw new RuntimeException('That guest was not found at this property.');
                }
                if ($key !== null && $this->exists(['property_id' => $propertyId, 'duplicate_request_key' => $key])) {
                    throw new DuplicateDepositException('This deposit was already recorded.');
                }

                /** @var \App\Model\Entity\Deposit $deposit */
                $deposit = $this->newEmptyEntity();
                $deposit->set([
                    'property_id' => $propertyId,
                    'reservation_id' => $reservationId,
                    'guest_id' => $guestId,
                    'amount' => $amount,
                    'method' => $method,
                    'transaction_reference' => $reference,
                    'duplicate_request_key' => $key,
                    'received_at' => $context->now,
                    'state' => self::HELD,
                    'applied_invoice_id' => null,
                ], ['guard' => false]);
                try {
                    $this->saveOrFail($deposit, ['atomic' => false]);
                } catch (Throwable $e) {
                    // Two identical requests at once: the unique key refuses the second.
                    if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                        throw new DuplicateDepositException('This deposit was already recorded.', 0, $e);
                    }
                    throw $e;
                }
                $this->events()->record($context, DepositEventsTable::RECEIVED, $deposit, [
                    'columns' => [
                        'amount' => $amount,
                        'reservation_id' => $reservationId,
                        'method' => $method,
                        'transaction_reference' => $reference,
                    ],
                ]);

                return $deposit;
            },
        );
    }

    /**
     * Put a held deposit against the guest's open invoice (done when the room
     * charge posts). The invoice keeps its total; the deposit comes off the
     * balance due. No money moves.
     *
     * @throws \RuntimeException When it isn't held, or the invoice isn't open, or belongs elsewhere.
     */
    public function apply(EventContext $context, Deposit $deposit, Invoice $invoice): Deposit
    {
        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $invoice): Deposit {
                // Invoice first, as InvoicesTable's own changes take it.
                /** @var \App\Model\Entity\Invoice $lockedInvoice */
                $lockedInvoice = TableRegistry::getTableLocator()->get('Invoices')->find()
                    ->where(['Invoices.id' => $invoice->id])->epilog('FOR UPDATE')->firstOrFail();
                $locked = $this->lock($deposit);

                if ($locked->state !== self::HELD) {
                    throw new RuntimeException('This deposit is not held, so it cannot be applied.');
                }
                if ($lockedInvoice->status !== 'open') {
                    throw new RuntimeException('A deposit can only be applied to an open invoice.');
                }
                if ((int)$lockedInvoice->property_id !== (int)$locked->property_id) {
                    throw new RuntimeException('That invoice belongs to another property.');
                }
                if ($locked->guest_id !== null && (int)$lockedInvoice->guest_id !== (int)$locked->guest_id) {
                    throw new RuntimeException('That invoice belongs to another guest.');
                }

                // Never more than the invoice is worth: the excess stays held, where a Manager can refund it.
                $room = round((float)$lockedInvoice->total - $this->appliedTo($lockedInvoice), 2);
                if (round((float)$locked->amount, 2) > $room) {
                    throw new RuntimeException(sprintf(
                        'This deposit is more than the invoice still owes (%s), so it cannot be applied.',
                        number_format(max(0.0, $room), 2),
                    ));
                }

                $locked->set('state', self::APPLIED);
                $locked->set('applied_invoice_id', $lockedInvoice->id);
                $this->saveOrFail($locked, ['atomic' => false]);
                $this->events()->record($context, DepositEventsTable::APPLIED, $locked, [
                    'changes' => ['state' => [self::HELD, self::APPLIED], 'applied_invoice_id' => [null, $lockedInvoice->id]],
                    'columns' => [
                        'amount' => (float)$locked->amount,
                        'reservation_id' => $locked->reservation_id,
                        'invoice_id' => $lockedInvoice->id,
                    ],
                ]);

                return $locked;
            },
        );
    }

    /**
     * Settle a held deposit when its reservation is cancelled: `$refund` goes
     * back (cash out, recorded with its method) and the rest is kept
     * (retained). A deposit can be settled this way once.
     *
     * @param float $refund Between 0 and the deposit's amount.
     * @throws \RuntimeException When it isn't held, or the refund is out of range.
     */
    public function refundOnCancel(
        EventContext $context,
        Deposit $deposit,
        float $refund,
        ?string $method = null,
        ?string $reference = null,
    ): Deposit {
        $refund = round($refund, 2);

        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $refund, $method, $reference): Deposit {
                $locked = $this->lock($deposit);
                if ($locked->state !== self::HELD) {
                    throw new RuntimeException('This deposit is not held, so it cannot be settled on cancellation.');
                }
                $amount = round((float)$locked->amount, 2);
                if ($refund < 0 || $refund > $amount) {
                    throw new RuntimeException(sprintf('The refund must be between 0 and %s.', number_format($amount, 2)));
                }
                if ($refund > 0) {
                    $this->assertMethod($method);
                }
                $kept = round($amount - $refund, 2);

                $locked->set('state', $kept > 0 ? self::RETAINED : self::REFUNDED);
                $this->saveOrFail($locked, ['atomic' => false]);
                if ($refund > 0) {
                    $this->events()->record($context, DepositEventsTable::REFUNDED_ON_CANCEL, $locked, [
                        'changes' => ['state' => [self::HELD, $locked->state]],
                        'columns' => [
                            'amount' => -$refund,
                            'reservation_id' => $locked->reservation_id,
                            'method' => $method,
                            'transaction_reference' => $this->cleanReference($reference),
                        ],
                    ]);
                }
                if ($kept > 0) {
                    $this->events()->record($context, DepositEventsTable::RETAINED, $locked, [
                        'changes' => ['state' => [self::HELD, self::RETAINED]],
                        'columns' => ['amount' => $kept, 'reservation_id' => $locked->reservation_id],
                    ]);
                }

                return $locked;
            },
        );
    }

    /**
     * A Manager gives money back: a retained deposit, or one recorded by
     * mistake (held, in full). Cash out, with a reason (the context's) and a
     * method. Never more than refundable().
     *
     * @throws \RuntimeException When it can't be refunded, or the amount is out of range.
     */
    public function refund(
        EventContext $context,
        Deposit $deposit,
        float $amount,
        string $method,
        ?string $reference = null,
    ): Deposit {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('A refund must be more than zero.');
        }
        $this->assertMethod($method);

        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $amount, $method, $reference): Deposit {
                $locked = $this->lock($deposit);
                if (!in_array($locked->state, [self::HELD, self::RETAINED], true)) {
                    throw new RuntimeException('Only a held or retained deposit can be refunded.');
                }
                $refundable = $this->refundable($locked);
                if ($amount > $refundable) {
                    throw new RuntimeException(sprintf('At most %s can be refunded on this deposit.', number_format($refundable, 2)));
                }
                if ($locked->state === self::HELD && $amount !== $refundable) {
                    throw new RuntimeException('A held deposit is refunded in full.');
                }

                $before = $locked->state;
                $left = round($refundable - $amount, 2);
                if ($left <= 0) {
                    $locked->set('state', self::REFUNDED);
                    $this->saveOrFail($locked, ['atomic' => false]);
                }
                $this->events()->record($context, DepositEventsTable::REFUNDED, $locked, [
                    'changes' => ['state' => [$before, $locked->state]],
                    'columns' => [
                        'amount' => -$amount,
                        'reservation_id' => $locked->reservation_id,
                        'method' => $method,
                        'transaction_reference' => $this->cleanReference($reference),
                    ],
                ]);

                return $locked;
            },
        );
    }

    /**
     * Move a held deposit to another reservation of the property (Rebook).
     * The same row and the same money: no refund event, nothing retained.
     *
     * @throws \RuntimeException When it isn't held, or the target isn't another reservation of this property.
     */
    public function transfer(EventContext $context, Deposit $deposit, int $toReservationId): Deposit
    {
        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $toReservationId): Deposit {
                $locked = $this->lock($deposit);
                if ($locked->state !== self::HELD) {
                    throw new RuntimeException('This deposit is not held, so it cannot be transferred.');
                }
                if ((int)$locked->reservation_id === $toReservationId) {
                    throw new RuntimeException('The deposit is already on that reservation.');
                }
                if (
                    !TableRegistry::getTableLocator()->get('Reservations')->find()
                        ->where(['id' => $toReservationId, 'property_id' => $locked->property_id])
                        ->epilog('FOR UPDATE')->first()
                ) {
                    throw new RuntimeException('That reservation was not found at this property.');
                }

                $from = (int)$locked->reservation_id;
                $locked->set('reservation_id', $toReservationId);
                $this->saveOrFail($locked, ['atomic' => false]);
                $this->events()->record($context, DepositEventsTable::TRANSFERRED, $locked, [
                    'changes' => ['reservation_id' => [$from, $toReservationId]],
                    'columns' => ['amount' => (float)$locked->amount, 'reservation_id' => $toReservationId],
                ]);

                return $locked;
            },
        );
    }

    /**
     * What a Manager could still give back: the whole amount while held; for a
     * retained deposit, what's left after the refunds recorded against it;
     * nothing once applied or refunded.
     */
    public function refundable(Deposit $deposit): float
    {
        $amount = round((float)$deposit->amount, 2);
        if ($deposit->state === self::HELD) {
            return $amount;
        }
        if ($deposit->state !== self::RETAINED) {
            return 0.0;
        }
        $query = $this->events()->find()->where([
            'deposit_id' => $deposit->id,
            'event_type IN' => DepositEventsTable::REFUND_TYPES,
        ]);
        $row = $query->select(['s' => $query->func()->sum('amount')])->disableHydration()->first();

        return max(0.0, round($amount + (float)($row['s'] ?? 0), 2));
    }

    /**
     * What's been applied to an invoice: the deposits against it, to be
     * deducted from what it still has to collect.
     */
    public function appliedTo(Invoice $invoice): float
    {
        $query = $this->find()->where([
            'applied_invoice_id' => $invoice->id,
            'state' => self::APPLIED,
        ]);
        $row = $query->select(['s' => $query->func()->sum('amount')])->disableHydration()->first();

        return round((float)($row['s'] ?? 0), 2);
    }

    /**
     * Re-read the deposit with a FOR UPDATE lock inside the caller's
     * transaction (never trust an entity loaded before it).
     */
    private function lock(Deposit $deposit): Deposit
    {
        /** @var \App\Model\Entity\Deposit $locked */
        $locked = $this->find()->where(['Deposits.id' => $deposit->id])->epilog('FOR UPDATE')->firstOrFail();

        return $locked;
    }

    /**
     * @param string|null $method The payment method.
     * @return void
     * @throws \RuntimeException When it isn't one of METHODS.
     */
    private function assertMethod(?string $method): void
    {
        if ($method === null || !in_array($method, self::METHODS, true)) {
            throw new RuntimeException('Choose how the money was paid: ' . implode(', ', self::METHODS) . '.');
        }
    }

    /**
     * @param string|null $reference A transaction reference.
     * @return string|null Trimmed, or null when empty.
     * @throws \RuntimeException When longer than 100 characters.
     */
    private function cleanReference(?string $reference): ?string
    {
        $reference = $reference === null ? null : trim($reference);
        if ($reference !== null && mb_strlen($reference) > 100) {
            throw new RuntimeException('A transaction reference can be at most 100 characters.');
        }

        return $reference === '' ? null : $reference;
    }

    /**
     * The deposit ledger.
     */
    private function events(): DepositEventsTable
    {
        /** @var \App\Model\Table\DepositEventsTable $events */
        $events = TableRegistry::getTableLocator()->get('DepositEvents');

        return $events;
    }
}
