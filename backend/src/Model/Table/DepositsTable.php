<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Entity\Deposit;
use App\Model\Entity\Invoice;
use App\Model\Entity\Reservation;
use App\Model\Finance\CollectionExports;
use App\Model\Finance\DepositDateRules;
use App\Model\Finance\DepositRefusedException;
use App\Model\Finance\DuplicateDepositException;
use Cake\I18n\Date;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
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
 * back), `refunded` (nothing left to give back), `voided` (a wrong entry,
 * which counts on no day). A transfer to another
 * reservation moves the row and is an event, not a state.
 *
 * Staff take a deposit through take(), which holds the rules (phase 3);
 * receive() is the record itself. Collections counts a deposit on the day of
 * `received_at`, refunds from the ledger by the day the money went back, and
 * the applied deposits against their invoices.
 *
 * @method \App\Model\Entity\Deposit get(mixed $primaryKey, array $options = [])
 */
class DepositsTable extends Table
{
    public const HELD = 'held';
    public const APPLIED = 'applied';
    public const RETAINED = 'retained';
    public const REFUNDED = 'refunded';
    public const VOIDED = 'voided';

    public const STATES = [self::HELD, self::APPLIED, self::RETAINED, self::REFUNDED, self::VOIDED];

    /** How a deposit is paid, and how it is paid back: the same list as POS sales and invoice refunds. */
    public const METHODS = FoodOrdersTable::PAYMENT_METHODS;

    /** Paid through a wallet: the transaction reference is required, both ways (R4). */
    public const WALLETS = ['gcash', 'maya', 'gotyme'];

    /** Suggested deposit on a Direct Booking; an Online Booking suggests none (R9). */
    public const DEFAULT_RATE_DIRECT = 0.5;

    /** Share kept when a reservation holding a deposit is cancelled. */
    public const RETENTION_RATE = 0.1;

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
     * Take a deposit for a reservation, with every rule, under the
     * reservation's lock: an Online or Direct Booking that is booked or
     * checked in, with a guest and no room charge posted yet; the property's
     * SI and OR booklets registered; a reference for a wallet payment; never
     * more than the quoted total, counting what it already holds. The request
     * key is taken once.
     *
     * @param \App\Event\EventContext $context Who is taking it.
     * @param \App\Model\Entity\Reservation $reservation The reservation.
     * @param float $quotedTotal The reservation's quoted total, read in the same transaction.
     * @param string|null $receivedOn An earlier hotel day it was received (Y-m-d), or null for today.
     *   The caller checks who may backdate; the property's date rules are checked here.
     * @param string|null $receivedReason Why it is entered late; required with `$receivedOn`.
     * @throws \App\Model\Finance\DuplicateDepositException On a repeat of the same key.
     * @throws \App\Model\Finance\DepositRefusedException When a rule refuses it.
     */
    public function take(
        EventContext $context,
        Reservation $reservation,
        float $quotedTotal,
        float $amount,
        string $method,
        ?string $reference,
        string $key,
        ?string $receivedOn = null,
        ?string $receivedReason = null,
    ): Deposit {
        $amount = round($amount, 2);

        return $this->getConnection()->transactional(
            function () use (
                $context,
                $reservation,
                $quotedTotal,
                $amount,
                $method,
                $reference,
                $key,
                $receivedOn,
                $receivedReason,
            ): Deposit {
                $locator = TableRegistry::getTableLocator();
                /** @var \App\Model\Entity\Reservation $locked */
                $locked = $locator->get('Reservations')->find()
                    ->where(['Reservations.id' => $reservation->id])->epilog('FOR UPDATE')->firstOrFail();
                $propertyId = (int)$locked->property_id;
                if ($this->exists(['property_id' => $propertyId, 'duplicate_request_key' => $key])) {
                    throw new DuplicateDepositException('This deposit was already recorded.');
                }
                if ($locked->source === BookingSourcesTable::WALK_IN) {
                    throw new DepositRefusedException('A walk-in takes no deposit.');
                }
                if (!in_array($locked->status, ['booked', 'checked_in'], true)) {
                    throw new DepositRefusedException(
                        'A deposit can only be taken for a booked or checked-in reservation.',
                    );
                }
                if (!$locked->guest_id) {
                    throw new DepositRefusedException('Add a guest to the reservation before taking a deposit.');
                }
                $this->assertBooklets($propertyId);
                $this->assertMethod($method);
                $this->assertWalletReference($method, $reference);
                /** @var \App\Model\Table\InvoicesTable $invoices */
                $invoices = $locator->get('Invoices');
                if ($invoices->invoiceForLine('reservation', (int)$locked->id) !== null) {
                    throw new DepositRefusedException(
                        "The room charge is already on the guest's invoice: settle the invoice instead.",
                    );
                }
                $already = $this->totalOn((int)$locked->id) + (float)$locked->downpayment;
                if (round($already + $amount, 2) > round($quotedTotal, 2)) {
                    throw new DepositRefusedException(sprintf(
                        'Deposits can\'t be more than the total: at most %s more can be taken.',
                        number_format(max(0.0, $quotedTotal - $already), 2),
                    ));
                }

                return $this->receive(
                    $context,
                    $propertyId,
                    (int)$locked->id,
                    (int)$locked->guest_id,
                    $amount,
                    $method,
                    $reference,
                    $key,
                    ['policy' => [
                        'default_rate' => $locked->source === BookingSourcesTable::DIRECT
                            ? self::DEFAULT_RATE_DIRECT : 0.0,
                        'retention_rate' => self::RETENTION_RATE,
                    ]],
                    $receivedOn,
                    $receivedReason,
                );
            },
        );
    }

    /**
     * The deposits a reservation still holds or has applied, oldest first.
     *
     * @return list<\App\Model\Entity\Deposit>
     */
    public function openOn(int $reservationId): array
    {
        return $this->find()
            ->where(['reservation_id' => $reservationId, 'state IN' => [self::HELD, self::APPLIED]])
            ->orderBy(['id' => 'ASC'])->all()->toList();
    }

    /**
     * What a reservation holds or has applied, in all.
     */
    public function totalOn(int $reservationId): float
    {
        return round(array_sum(array_map(fn($d) => (float)$d->amount, $this->openOn($reservationId))), 2);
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
     * @param array<string, mixed> $changes Extra facts for the event.
     * @param string|null $receivedOn An earlier hotel day it was received (Y-m-d), or null for today.
     * @param string|null $receivedReason Why it is entered late; required with `$receivedOn`.
     * @throws \App\Model\Finance\DuplicateDepositException On a repeat of the same key.
     * @throws \App\Model\Finance\DepositRefusedException When the deposit isn't allowed.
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
        array $changes = [],
        ?string $receivedOn = null,
        ?string $receivedReason = null,
    ): Deposit {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new DepositRefusedException('A deposit must be more than zero.');
        }
        $this->assertMethod($method);
        $reference = $reference === null || trim($reference) === '' ? null : trim($reference);
        if ($reference !== null && mb_strlen($reference) > 100) {
            throw new DepositRefusedException('A transaction reference can be at most 100 characters.');
        }
        $key = $key === null || trim($key) === '' ? null : trim($key);
        if ($key !== null && mb_strlen($key) > 64) {
            throw new DepositRefusedException('A duplicate request key can be at most 64 characters.');
        }

        $today = DepositDateRules::dayOf($context->now);
        $day = $receivedOn === null ? $today : new Date($receivedOn);
        $late = !$day->equals($today);
        $receivedReason = trim((string)$receivedReason);
        if ($late && $receivedReason === '') {
            throw new DepositRefusedException('Say why this deposit is entered after the day it was received.');
        }
        if (mb_strlen($receivedReason) > 255) {
            throw new DepositRefusedException('The reason can be at most 255 characters.');
        }

        return $this->getConnection()->transactional(
            function () use (
                $context,
                $propertyId,
                $reservationId,
                $guestId,
                $amount,
                $method,
                $reference,
                $key,
                $changes,
                $today,
                $day,
                $late,
                $receivedReason,
            ): Deposit {
                $locator = TableRegistry::getTableLocator();
                if (
                    !$locator->get('Reservations')->find()->where(['id' => $reservationId, 'property_id' => $propertyId])
                        ->epilog('FOR UPDATE')->first()
                ) {
                    throw new DepositRefusedException('That reservation was not found at this property.');
                }
                if (
                    $guestId !== null
                    && !$locator->get('Guests')->exists(['id' => $guestId, 'property_id' => $propertyId])
                ) {
                    throw new DepositRefusedException('That guest was not found at this property.');
                }
                // A guest merged into another takes no new deposit (A7, M11 d); locked against a merge.
                if ($guestId !== null) {
                    $locator->get('Guests')->find()->where(['Guests.id' => $guestId])->epilog('FOR UPDATE')->first();
                    $locator->get('Guests')->assertActive($guestId);
                }
                if ($key !== null && $this->exists(['property_id' => $propertyId, 'duplicate_request_key' => $key])) {
                    throw new DuplicateDepositException('This deposit was already recorded.');
                }

                $receivedAt = $context->now;
                if ($late) {
                    $refusal = DepositDateRules::of($propertyId)->refusal($day, $today);
                    if ($refusal !== null) {
                        throw new DepositRefusedException($refusal);
                    }
                    // The time of day isn't known: noon of that hotel day.
                    $receivedAt = BusinessTime::midnightOf($day->format('Y-m-d'))->addHours(12);
                    $context = $context->withReason($receivedReason);
                    $changes['received_on'] = $day->format('Y-m-d');
                    $changes += $this->exportedBefore($propertyId, $changes['received_on']);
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
                    // The recording time, or the earlier day it was received (G1-G3).
                    'received_at' => $receivedAt,
                    'received_reason' => $late ? $receivedReason : null,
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
                    'changes' => $changes ?: null,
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
     * @throws \App\Model\Finance\DepositRefusedException When it isn't held, or the invoice isn't open, or belongs elsewhere.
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
                    throw new DepositRefusedException('This deposit is not held, so it cannot be applied.');
                }
                if ($lockedInvoice->status !== 'open') {
                    throw new DepositRefusedException('A deposit can only be applied to an open invoice.');
                }
                if ((int)$lockedInvoice->property_id !== (int)$locked->property_id) {
                    throw new DepositRefusedException('That invoice belongs to another property.');
                }
                if ($locked->guest_id !== null && (int)$lockedInvoice->guest_id !== (int)$locked->guest_id) {
                    throw new DepositRefusedException('That invoice belongs to another guest.');
                }

                // Never more than the invoice is worth: the excess stays held, where a Manager can refund it.
                $room = round((float)$lockedInvoice->total - $this->appliedTo($lockedInvoice), 2);
                if (round((float)$locked->amount, 2) > $room) {
                    throw new DepositRefusedException(sprintf(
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
     * Move a deposit applied to a voided invoice onto its replacement (Void & Reissue, VN4): the guest
     * does not pay it twice and the balance due logic holds. No money moves; the deposit stays applied.
     * The caller (InvoicesTable::voidAndReplace()) holds both invoice locks.
     *
     * @throws \App\Model\Finance\DepositRefusedException When it is not applied to the voided invoice.
     */
    public function reapply(EventContext $context, Deposit $deposit, Invoice $from, Invoice $to): Deposit
    {
        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $from, $to): Deposit {
                $locked = $this->lock($deposit);
                if ($locked->state !== self::APPLIED || (int)$locked->applied_invoice_id !== (int)$from->id) {
                    throw new DepositRefusedException('This deposit is not applied to the voided invoice.');
                }
                $locked->set('applied_invoice_id', $to->id);
                $this->saveOrFail($locked, ['atomic' => false]);
                $this->events()->record($context, DepositEventsTable::REAPPLIED, $locked, [
                    'changes' => ['applied_invoice_id' => [$from->id, $to->id]],
                    'columns' => [
                        'amount' => (float)$locked->amount,
                        'reservation_id' => $locked->reservation_id,
                        'invoice_id' => $to->id,
                    ],
                ]);

                return $locked;
            },
        );
    }

    /**
     * Settle a deposit when its reservation is cancelled: `$refund` goes back
     * (cash out, with its method) and the rest is kept (retained). A deposit
     * already applied to the guest's open invoice is released from it in the
     * same step, so the invoice owes that amount again before its room charge
     * is reversed. A deposit can be settled this way once.
     *
     * @param float $refund Between 0 and the deposit's amount.
     * @throws \App\Model\Finance\DepositRefusedException When it can't be, or the refund is out of range.
     */
    public function refundOnCancel(
        EventContext $context,
        Deposit $deposit,
        float $refund,
        ?string $method = null,
        ?string $reference = null,
    ): Deposit {
        return $this->settleOpen($context, $deposit, round($refund, 2), $method, $reference, [
            'rule' => 'reservation_cancellation',
            'retention_rate' => self::RETENTION_RATE,
        ]);
    }

    /**
     * The guest never arrived (phase 4, N2): the whole deposit is kept, held or
     * applied. No money moves; a Manager may refund it later (refund()).
     */
    public function retainOnNoShow(EventContext $context, Deposit $deposit): Deposit
    {
        return $this->settleOpen($context, $deposit, 0.0, null, null, ['rule' => 'no_show', 'retention_rate' => 1.0]);
    }

    /**
     * Close a held or applied deposit of a reservation that won't be stayed:
     * `$refund` goes back, the rest is kept, under the policy named.
     *
     * @param array<string, mixed> $policy Copied onto the events.
     */
    private function settleOpen(
        EventContext $context,
        Deposit $deposit,
        float $refund,
        ?string $method,
        ?string $reference,
        array $policy,
    ): Deposit {
        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $refund, $method, $reference, $policy): Deposit {
                // Invoice before deposit, the order apply() locks in.
                $invoiceId = $this->get($deposit->id)->applied_invoice_id;
                $invoice = $invoiceId === null ? null : TableRegistry::getTableLocator()->get('Invoices')->find()
                    ->where(['Invoices.id' => $invoiceId])->epilog('FOR UPDATE')->firstOrFail();
                $locked = $this->lock($deposit);
                if (!in_array($locked->state, [self::HELD, self::APPLIED], true)) {
                    throw new DepositRefusedException(
                        'This deposit is not held, so it cannot be settled.',
                    );
                }
                if ($locked->applied_invoice_id !== $invoiceId) {
                    throw new DepositRefusedException('This deposit changed meanwhile; try again.');
                }
                if ($invoice !== null && $invoice->get('status') !== 'open') {
                    throw new DepositRefusedException('This deposit is on a settled invoice.');
                }
                $amount = round((float)$locked->amount, 2);
                if ($refund < 0 || $refund > $amount) {
                    throw new DepositRefusedException(
                        sprintf('The refund must be between 0 and %s.', number_format($amount, 2)),
                    );
                }
                if ($refund > 0) {
                    $this->assertMethod($method);
                    $this->assertWalletReference((string)$method, $reference);
                }
                $kept = round($amount - $refund, 2);

                $before = $locked->state;
                $locked->set('state', $kept > 0 ? self::RETAINED : self::REFUNDED);
                $locked->set('applied_invoice_id', null);
                $this->saveOrFail($locked, ['atomic' => false]);
                $changes = [
                    'state' => [$before, $locked->state],
                    'policy' => $policy,
                ];
                if ($invoiceId !== null) {
                    $changes['applied_invoice_id'] = [$invoiceId, null];
                }
                if ($refund > 0) {
                    $this->events()->record($context, DepositEventsTable::REFUNDED_ON_CANCEL, $locked, [
                        'changes' => $changes,
                        'columns' => [
                            'amount' => -$refund,
                            'reservation_id' => $locked->reservation_id,
                            'invoice_id' => $invoiceId,
                            'method' => $method,
                            'transaction_reference' => $this->cleanReference($reference),
                        ],
                    ]);
                }
                if ($kept > 0) {
                    $this->events()->record($context, DepositEventsTable::RETAINED, $locked, [
                        'changes' => $changes,
                        'columns' => [
                            'amount' => $kept,
                            'reservation_id' => $locked->reservation_id,
                            'invoice_id' => $invoiceId,
                        ],
                    ]);
                }

                return $locked;
            },
        );
    }

    /**
     * A Manager gives money back: a retained deposit, or one recorded by
     * mistake (held, in full). Cash out, with a reason (the context's), a
     * method and, for a wallet, its reference. Never more than refundable(),
     * and a request key is taken once.
     *
     * @throws \App\Model\Finance\DuplicateDepositException On a repeat of the same key.
     * @throws \App\Model\Finance\DepositRefusedException When it can't be refunded.
     */
    public function refund(
        EventContext $context,
        Deposit $deposit,
        float $amount,
        string $method,
        ?string $reference = null,
        ?string $key = null,
    ): Deposit {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new DepositRefusedException('A refund must be more than zero.');
        }
        $this->assertMethod($method);
        $this->assertWalletReference($method, $reference);

        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $amount, $method, $reference, $key): Deposit {
                $locked = $this->lock($deposit);
                if (
                    $key !== null
                    && $this->events()->exists(['property_id' => $locked->property_id, 'idempotency_key' => $key])
                ) {
                    throw new DuplicateDepositException('This refund was already recorded.');
                }
                if (!in_array($locked->state, [self::HELD, self::RETAINED], true)) {
                    throw new DepositRefusedException('Only a held or retained deposit can be refunded.');
                }
                $refundable = $this->refundable($locked);
                if ($amount > $refundable) {
                    throw new DepositRefusedException(sprintf(
                        'At most %s can be refunded on this deposit.',
                        number_format($refundable, 2),
                    ));
                }
                if ($locked->state === self::HELD && $amount !== $refundable) {
                    throw new DepositRefusedException('A held deposit is refunded in full.');
                }

                $before = $locked->state;
                if (round($refundable - $amount, 2) <= 0) {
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
                        'idempotency_key' => $key,
                    ],
                ]);

                return $locked;
            },
        );
    }

    /**
     * What a `received` (earlier day) or `voided` event notes when a
     * collections export covering the day had already been made (G7); nothing
     * otherwise.
     *
     * @return array{exported_before?: list<array<string, mixed>>}
     */
    private function exportedBefore(int $propertyId, string $day): array
    {
        $exports = CollectionExports::covering($propertyId, $day);

        return $exports === [] ? [] : ['exported_before' => $exports];
    }

    /**
     * Void a wrong entry (G8): a held deposit with nothing refunded, received
     * on a day the property's date rules still open today. It then counts on
     * no day; its received date is never edited, so it is entered again. With a
     * reason (the context's). Outside the limits a Manager refunds it instead.
     *
     * @throws \App\Model\Finance\DuplicateDepositException When it is already voided.
     * @throws \App\Model\Finance\DepositRefusedException When it can't be voided.
     */
    public function void(EventContext $context, Deposit $deposit): Deposit
    {
        return $this->getConnection()->transactional(function () use ($context, $deposit): Deposit {
            $locked = $this->lock($deposit);
            if ($locked->state === self::VOIDED) {
                throw new DuplicateDepositException('This deposit is already voided.');
            }
            if ($locked->state !== self::HELD) {
                throw new DepositRefusedException('Only a held deposit can be voided.');
            }
            $today = DepositDateRules::dayOf($context->now);
            $day = DepositDateRules::dayOf($locked->received_at);
            if (DepositDateRules::of((int)$locked->property_id)->refusal($day, $today) !== null) {
                throw new DepositRefusedException(
                    'It is too late to void this deposit: refund it to the guest instead.',
                );
            }

            $locked->set('state', self::VOIDED);
            $this->saveOrFail($locked, ['atomic' => false]);
            $this->events()->record($context, DepositEventsTable::VOIDED, $locked, [
                'changes' => ['state' => [self::HELD, self::VOIDED], 'received_on' => $day->format('Y-m-d')]
                    + $this->exportedBefore((int)$locked->property_id, $day->format('Y-m-d')),
                'columns' => [
                    'amount' => -round((float)$locked->amount, 2),
                    'reservation_id' => $locked->reservation_id,
                    'method' => $locked->method,
                ],
            ]);

            return $locked;
        });
    }

    /**
     * Set what a response shows beside the stored columns: what a Manager could
     * give back, the hotel day it was received and when it was recorded,
     * whether it was entered late, and whether it could be voided today.
     *
     * @param \App\Model\Entity\Deposit $deposit The deposit.
     * @param \App\Model\Finance\DepositDateRules $rules Its property's date rules.
     */
    public function describe(Deposit $deposit, DepositDateRules $rules): Deposit
    {
        $received = DepositDateRules::dayOf($deposit->received_at);
        $recorded = $deposit->created ?? $deposit->received_at;
        $deposit->set('refundable', $this->refundable($deposit));
        $deposit->set('received_on', $received->format('Y-m-d'));
        $deposit->set('recorded_at', $recorded);
        $deposit->set('backdated', $deposit->received_reason !== null);
        $deposit->set('voidable', $deposit->state === self::HELD
            && $rules->refusal($received, BusinessTime::today()) === null);

        return $deposit;
    }

    /**
     * Move a held or applied deposit to another reservation of the property for
     * the same guest (Rebook). The same row and the same money: no refund event,
     * nothing retained. An applied one is released from its open invoice, held
     * again, and applies when the new room charge posts.
     *
     * @throws \App\Model\Finance\DepositRefusedException When it can't move there.
     */
    public function transfer(EventContext $context, Deposit $deposit, int $toReservationId): Deposit
    {
        return $this->getConnection()->transactional(
            function () use ($context, $deposit, $toReservationId): Deposit {
                // Invoice before deposit, the order apply() locks in.
                $invoiceId = $this->get($deposit->id)->applied_invoice_id;
                $invoice = $invoiceId === null ? null : TableRegistry::getTableLocator()->get('Invoices')->find()
                    ->where(['Invoices.id' => $invoiceId])->epilog('FOR UPDATE')->firstOrFail();
                $locked = $this->lock($deposit);
                if (!in_array($locked->state, [self::HELD, self::APPLIED], true)) {
                    throw new DepositRefusedException('This deposit is not held, so it cannot be transferred.');
                }
                if ($locked->applied_invoice_id !== $invoiceId) {
                    throw new DepositRefusedException('This deposit changed meanwhile; try again.');
                }
                if ($invoice !== null && $invoice->get('status') !== 'open') {
                    throw new DepositRefusedException('This deposit is on a settled invoice.');
                }
                if ((int)$locked->reservation_id === $toReservationId) {
                    throw new DepositRefusedException('The deposit is already on that reservation.');
                }
                $target = TableRegistry::getTableLocator()->get('Reservations')->find()
                    ->where(['Reservations.id' => $toReservationId, 'Reservations.property_id' => $locked->property_id])
                    ->epilog('FOR UPDATE')->first();
                if ($target === null) {
                    throw new DepositRefusedException('That reservation was not found at this property.');
                }
                if ($locked->guest_id !== null && (int)$target->get('guest_id') !== (int)$locked->guest_id) {
                    throw new DepositRefusedException('A deposit only moves to a reservation of the same guest.');
                }

                $from = (int)$locked->reservation_id;
                $changes = ['reservation_id' => [$from, $toReservationId]];
                if ($locked->state === self::APPLIED) {
                    $changes['state'] = [self::APPLIED, self::HELD];
                    $changes['applied_invoice_id'] = [$invoiceId, null];
                }
                $locked->set('reservation_id', $toReservationId);
                $locked->set('state', self::HELD);
                $locked->set('applied_invoice_id', null);
                $this->saveOrFail($locked, ['atomic' => false]);
                $this->events()->record($context, DepositEventsTable::TRANSFERRED, $locked, [
                    'changes' => $changes,
                    'columns' => [
                        'amount' => (float)$locked->amount,
                        'reservation_id' => $toReservationId,
                        'invoice_id' => $invoiceId,
                    ],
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
     * A property takes deposits only once its Sales Invoice and Official
     * Receipt booklets are registered and have numbers left (R5).
     *
     * @throws \App\Model\Finance\DepositRefusedException When one is missing.
     */
    private function assertBooklets(int $propertyId): void
    {
        $series = TableRegistry::getTableLocator()->get('ReceiptSeries');
        foreach (ReceiptSeriesTable::TYPES as $type) {
            $ready = $series->exists([
                'ReceiptSeries.property_id' => $propertyId,
                'ReceiptSeries.type' => $type,
                'ReceiptSeries.is_active' => true,
                'ReceiptSeries.next_number <= ReceiptSeries.end_number',
            ]);
            if (!$ready) {
                throw new DepositRefusedException(sprintf(
                    'Register a %s booklet in Finance before taking deposits.',
                    ReceiptSeriesTable::TYPE_LABELS[$type],
                ));
            }
        }
    }

    /**
     * @throws \App\Model\Finance\DepositRefusedException When a wallet payment has no reference.
     */
    private function assertWalletReference(string $method, ?string $reference): void
    {
        if (in_array($method, self::WALLETS, true) && trim((string)$reference) === '') {
            throw new DepositRefusedException('Enter the transaction reference for an e-wallet payment.');
        }
    }

    /**
     * @param string|null $method The payment method.
     * @return void
     * @throws \App\Model\Finance\DepositRefusedException When it isn't one of METHODS.
     */
    private function assertMethod(?string $method): void
    {
        if ($method === null || !in_array($method, self::METHODS, true)) {
            throw new DepositRefusedException('Choose how the money was paid: ' . implode(', ', self::METHODS) . '.');
        }
    }

    /**
     * @param string|null $reference A transaction reference.
     * @return string|null Trimmed, or null when empty.
     * @throws \App\Model\Finance\DepositRefusedException When longer than 100 characters.
     */
    private function cleanReference(?string $reference): ?string
    {
        $reference = $reference === null ? null : trim($reference);
        if ($reference !== null && mb_strlen($reference) > 100) {
            throw new DepositRefusedException('A transaction reference can be at most 100 characters.');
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
