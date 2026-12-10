<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Event\EventContext;
use App\Model\Entity\Invoice;
use App\Model\Entity\InvoiceLine;
use App\Model\Finance\DepositRefusedException;
use App\Model\Finance\DuplicateRefundException;
use App\Model\Finance\InvoiceVoids;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\DateTime;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use RuntimeException;

/**
 * Invoices model, and since build step 6 the only way an invoice changes.
 *
 * Every change follows the ledger rule (CLAUDE.md "Lock, then check, then
 * change, then record"): inside one transaction the invoice row is locked
 * (FOR UPDATE), checked, changed, and the change recorded in invoice_events
 * with the request's EventContext. The rules it enforces:
 * - lines are never deleted: a cancelled line gets a negative line pointing
 *   at it (`reverses_line_id`), and the total is the sum of all lines;
 * - a settled invoice never changes; money given back is a refund event
 *   (refund(), build step 7c), never a line;
 * - settling happens once: a second settle is refused and takes no receipt
 *   number.
 * A guest has at most one `open` invoice per property; charges append to it.
 *
 * @method \App\Model\Entity\Invoice newEmptyEntity()
 * @method \App\Model\Entity\Invoice get(mixed $primaryKey, array $options = [])
 */
class InvoicesTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('invoices');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Properties');
        $this->belongsTo('Guests');
        $this->hasMany('InvoiceLines');
    }

    /**
     * Find the guest's open invoice, opening one if there's none. The guest
     * row is locked first, so two requests can't open two invoices for one
     * guest.
     */
    public function openInvoiceFor(
        EventContext $context,
        int $propertyId,
        int $guestId,
        ?int $reservationId = null,
    ): Invoice {
        return $this->getConnection()->transactional(
            function () use ($context, $propertyId, $guestId, $reservationId): Invoice {
                $guests = TableRegistry::getTableLocator()->get('Guests');
                $guest = $guests->find()->where(['id' => $guestId])->epilog('FOR UPDATE')->first();

                /** @var \App\Model\Entity\Invoice|null $invoice */
                $invoice = $this->find()
                    ->where(['property_id' => $propertyId, 'guest_id' => $guestId, 'status' => 'open'])
                    ->first();
                if ($invoice !== null) {
                    return $invoice;
                }
                // A guest merged into another gets no new invoice, except for a stay that already exists
                // (a reservation's charge, or a charge to the room of a checked-in stay): A7, M11 e, M12.
                if (
                    $guest !== null
                    && $guest->get('merged_into_id') !== null
                    && $reservationId === null
                    && !TableRegistry::getTableLocator()->get('Reservations')
                        ->exists(['guest_id' => $guestId, 'status' => 'checked_in'])
                ) {
                    $guests->assertActive($guestId);
                }

                return $this->open($context, $propertyId, $guestId, $reservationId);
            },
        );
    }

    /**
     * An invoice settled on the spot — money collected right now, e.g. an
     * advance-booking downpayment. Recorded as opened, its line added, and
     * settled_on_creation; it counts as collected immediately (by settled_at).
     */
    public function settledInvoiceWith(
        EventContext $context,
        int $propertyId,
        int $guestId,
        ?int $reservationId,
        string $description,
        float $amount,
        string $sourceType,
        int $sourceId,
    ): Invoice {
        return $this->getConnection()->transactional(
            function () use (
                $context,
                $propertyId,
                $guestId,
                $reservationId,
                $description,
                $amount,
                $sourceType,
                $sourceId,
            ): Invoice {
                $invoice = $this->open($context, $propertyId, $guestId, $reservationId);
                $this->addLine($context, $invoice, $description, $amount, $sourceType, $sourceId);

                $invoice = $this->lock($invoice);
                $invoice->set('status', 'settled');
                $invoice->set('settled_at', DateTime::now());
                $this->saveOrFail($invoice);
                $this->events()->record($context, InvoiceEventsTable::SETTLED_ON_CREATION, $invoice, [
                    'changes' => ['status' => ['open', 'settled']],
                    'columns' => ['amount' => $invoice->total, 'total_after' => $invoice->total],
                ]);

                return $invoice;
            },
        );
    }

    /**
     * The invoice holding a line in force from the given source, if any (a
     * reversed line doesn't count: its charge is no longer on the invoice).
     */
    public function invoiceForLine(string $sourceType, int $sourceId): ?Invoice
    {
        $line = $this->InvoiceLines->find('active')
            ->where(['InvoiceLines.source_type' => $sourceType, 'InvoiceLines.source_id' => $sourceId])
            ->first();

        return $line ? $this->get($line->invoice_id) : null;
    }

    /**
     * Append a line to an open invoice and recompute its total from all its
     * lines. Refused on a settled invoice, and (a negative line) when it would
     * leave the invoice worth less than the deposits applied to it.
     */
    public function addLine(
        EventContext $context,
        Invoice $invoice,
        string $description,
        float $amount,
        string $sourceType,
        int $sourceId,
    ): InvoiceLine {
        return $this->getConnection()->transactional(
            function () use ($context, $invoice, $description, $amount, $sourceType, $sourceId): InvoiceLine {
                $locked = $this->lock($invoice);
                $this->assertOpen($locked);

                $line = $this->insertLine($locked, $description, $amount, $sourceType, $sourceId);
                $this->retotal($locked, false);
                if ($amount < 0) {
                    $this->assertDepositsCovered($locked);
                }
                $this->events()->record($context, InvoiceEventsTable::LINE_ADDED, $locked, [
                    'columns' => [
                        'amount' => $amount,
                        'invoice_line_id' => $line->id,
                        'total_after' => $locked->total,
                    ],
                    'changes' => ['line' => ['description' => $description, 'source' => "$sourceType:$sourceId"]],
                ]);
                $invoice->set('total', $locked->total);

                return $line;
            },
        );
    }

    /**
     * How money goes back to a guest (the POS payment methods).
     */
    public const REFUND_METHODS = FoodOrdersTable::PAYMENT_METHODS;

    /**
     * Money returned against a settled invoice (build step 7c): cash out on
     * the day it happens. Recorded as its own event (`refunded`, a Manager
     * with a reason; or `refunded_on_cancel`, the downpayment policy refund)
     * with the amount (stored negative) and method. The invoice itself never
     * changes: no line, no new total. Locked, checked against the locked
     * row, recorded, in one transaction:
     * - only a settled invoice, only a positive amount, a known method;
     * - never more than the invoice still has to give back (refundable());
     * - exactly once: a repeated request (same `$key`) is refused, and an
     *   invoice gets at most one `refunded_on_cancel`.
     *
     * @param array<string, mixed> $changes What the event should say about why (e.g. the policy).
     * @throws \App\Model\Finance\DuplicateRefundException On a repeat.
     * @throws \RuntimeException When the refund isn't allowed.
     */
    public function refund(
        EventContext $context,
        Invoice $invoice,
        float $amount,
        string $method,
        string $type,
        ?string $key = null,
        array $changes = [],
    ): EntityInterface {
        $amount = round($amount, 2);
        if (!in_array($type, InvoiceEventsTable::REFUND_TYPES, true)) {
            throw new RuntimeException("'$type' is not a refund.");
        }
        if ($amount <= 0) {
            throw new RuntimeException('A refund must be more than zero.');
        }
        if (!in_array($method, self::REFUND_METHODS, true)) {
            throw new RuntimeException(
                'Choose how the money was returned: ' . implode(', ', self::REFUND_METHODS) . '.',
            );
        }

        return $this->getConnection()->transactional(
            function () use ($context, $invoice, $amount, $method, $type, $key, $changes): EntityInterface {
                $locked = $this->lock($invoice);
                $events = $this->events();
                if ($key !== null && $events->exists(['idempotency_key' => $key])) {
                    throw new DuplicateRefundException('This refund was already recorded.');
                }
                if (
                    $type === InvoiceEventsTable::REFUNDED_ON_CANCEL
                    && $events->exists(['invoice_id' => $locked->id, 'event_type' => $type])
                ) {
                    throw new DuplicateRefundException('This downpayment refund was already recorded.');
                }
                if ($locked->status !== 'settled') {
                    throw new RuntimeException('Only a settled invoice can be refunded; this one is still open.');
                }
                if ($locked->voided_at !== null) {
                    throw new RuntimeException(
                        'This invoice was voided and replaced by #' . $locked->replaced_by_invoice_id . '.',
                    );
                }
                $refundable = $this->refundable($locked);
                if ($amount > $refundable) {
                    throw new RuntimeException(sprintf(
                        'At most %s can be refunded on this invoice.',
                        number_format($refundable, 2),
                    ));
                }

                return $events->record($context, $type, $locked, [
                    'columns' => ['amount' => -$amount, 'method' => $method, 'idempotency_key' => $key],
                    'changes' => $changes ?: null,
                ]);
            },
        );
    }

    /**
     * What a settled invoice can still give back: all that was paid on it
     * (the balance collected at settlement and the deposits applied to it,
     * decided 2026-12-03), less every refund recorded against it. For an
     * invoice from before 7c with a downpayment refund line, `total` is
     * already net of that line and the line was cash in and out alike, so this
     * is `total` less the refund events in both cases. Zero for an open
     * invoice.
     */
    public function refundable(Invoice $invoice): float
    {
        if ($invoice->status !== 'settled') {
            return 0.0;
        }
        $query = $this->events()->find()->where([
            'invoice_id' => $invoice->id,
            'event_type IN' => InvoiceEventsTable::REFUND_TYPES,
        ]);
        $row = $query->select(['s' => $query->func()->sum('amount')])->disableHydration()->first();

        if ($invoice->replaces_invoice_id !== null) {
            // A replacement (Void & Reissue VN6): what was paid in is the balance at settlement, the deposits
            // applied and the overhang of its credit, not its (possibly negative) total.
            $settled = $this->events()->find()->where([
                'invoice_id' => $invoice->id,
                'event_type IN' => [InvoiceEventsTable::SETTLED, InvoiceEventsTable::SETTLED_ON_CREATION],
            ]);
            $paid = $settled->select(['s' => $settled->func()->sum('amount')])->disableHydration()->first();

            return max(0.0, round(
                (float)($paid['s'] ?? 0) + $this->deposits()->appliedTo($invoice)
                + (float)$invoice->credit_overhang + (float)($row['s'] ?? 0),
                2,
            ));
        }

        return max(0.0, round((float)$invoice->total + (float)($row['s'] ?? 0), 2));
    }

    /**
     * What an invoice billed, before any "cash collected" credit of a void: the sum of its lines other
     * than those credits (Void & Reissue `G`, VN6).
     */
    public function grossOf(Invoice $invoice): float
    {
        $query = $this->InvoiceLines->find()
            ->where(['invoice_id' => $invoice->id, 'source_type !=' => 'void_credit']);
        $row = $query->select(['s' => $query->func()->sum('amount')])->disableHydration()->first();

        return round((float)($row['s'] ?? 0), 2);
    }

    /**
     * Reverse every line in force from a source: because its business was
     * cancelled (a sale, a reservation's charges; the default type), or by a
     * Manager's decision (LINE_REVERSED, with the context's reason; e.g.
     * Front Desk's Reverse room charge). Refused if any of them is on a
     * settled invoice.
     *
     * @return int Lines reversed.
     */
    public function reverseLinesFor(
        EventContext $context,
        string $sourceType,
        int $sourceId,
        string $type = InvoiceEventsTable::LINE_REVERSED_ON_CANCEL,
        bool $checkDeposits = true,
    ): int {
        $work = function () use ($context, $sourceType, $sourceId, $type, $checkDeposits): int {
            $lines = $this->InvoiceLines->find('active')
                ->where(['InvoiceLines.source_type' => $sourceType, 'InvoiceLines.source_id' => $sourceId])
                ->all();
            $invoiceIds = [];
            foreach ($lines as $line) {
                $this->writeReversal($context, $line, $type);
                $invoiceIds[(int)$line->invoice_id] = true;
            }
            if ($checkDeposits) {
                foreach (array_keys($invoiceIds) as $invoiceId) {
                    $this->assertDepositsCovered($this->get($invoiceId));
                }
            }

            return $lines->count();
        };

        return $this->getConnection()->transactional($work);
    }

    /**
     * The deposits applied to an invoice may never be worth more than the
     * invoice: refuse a change (or a settlement) that would leave it so, since
     * the balance would be negative and the excess couldn't be given back.
     *
     * @throws \App\Model\Finance\DepositRefusedException When they are.
     */
    public function assertDepositsCovered(Invoice $invoice): void
    {
        if ($invoice->replaces_invoice_id !== null) {
            // Its credit may exceed its lines; the excess goes back at settlement (VN6c).
            return;
        }
        $applied = $this->deposits()->appliedTo($invoice);
        if ($applied > round((float)$invoice->total, 2)) {
            throw new DepositRefusedException(sprintf(
                'Deposits of %s are applied to this invoice, which would then total only %s.',
                number_format($applied, 2),
                number_format((float)$invoice->total, 2),
            ));
        }
    }

    /**
     * Reverse one line: a negative line pointing at it, the total recomputed
     * (never below zero, as before), and the reversal recorded. Refused on a
     * settled invoice, on a line already reversed, and on a reversal itself.
     *
     * @param string $type InvoiceEventsTable::LINE_REVERSED (by hand, needs a
     *   reason) or LINE_REVERSED_ON_CANCEL.
     */
    public function reverseLine(EventContext $context, InvoiceLine $line, string $type): InvoiceLine
    {
        return $this->getConnection()->transactional(function () use ($context, $line, $type): InvoiceLine {
            $reversal = $this->writeReversal($context, $line, $type);
            $this->assertDepositsCovered($this->get($line->invoice_id));

            return $reversal;
        });
    }

    /**
     * The reversal itself, without the deposit check its callers make once
     * every line of their change is written.
     */
    private function writeReversal(EventContext $context, InvoiceLine $line, string $type): InvoiceLine
    {
        return $this->getConnection()->transactional(function () use ($context, $line, $type): InvoiceLine {
            // Locked by id, with nothing read first: under repeatable read an
            // earlier plain read would hide a reversal committed while we waited.
            $invoice = $this->lockById((int)$line->invoice_id);
            $this->assertOpen($invoice);

            $lines = $this->InvoiceLines;
            /** @var \App\Model\Entity\InvoiceLine $fresh */
            $fresh = $lines->get($line->id);
            if ($fresh->reverses_line_id !== null) {
                throw new RuntimeException('A reversal line can\'t itself be reversed.');
            }
            if ($fresh->source_type === 'void_credit') {
                throw new RuntimeException('The cash credit of a voided invoice can\'t be reversed.');
            }
            // A locking read: it sees the latest rows even when the caller's
            // transaction had already read something (cancel reads the lines first).
            $reversed = $lines->find()
                ->where(['invoice_id' => $invoice->id, 'reverses_line_id' => $fresh->id])
                ->epilog('FOR UPDATE')
                ->first();
            if ($reversed !== null) {
                throw new RuntimeException('This line has already been reversed.');
            }

            $reversal = $this->insertLine(
                $invoice,
                'Reversed: ' . $fresh->description,
                -(float)$fresh->amount,
                'reversal',
                (int)$fresh->id,
                (int)$fresh->id,
            );
            // A replacement keeps its credit: its total may go below zero and is settled at max(0, ...) (VN6).
            $this->retotal($invoice, $invoice->replaces_invoice_id === null);
            $this->events()->record($context, $type, $invoice, [
                'columns' => [
                    'amount' => -(float)$fresh->amount,
                    'invoice_line_id' => $reversal->id,
                    'total_after' => $invoice->total,
                ],
                'changes' => ['reverses' => [
                    'line_id' => $fresh->id,
                    'description' => $fresh->description,
                    'source' => $fresh->source_type . ':' . $fresh->source_id,
                ]],
            ]);

            return $reversal;
        });
    }

    /**
     * Settle an open invoice once: assign its receipt numbers (each booklet
     * locked as it's used), mark it settled and record who did it. A second
     * settle is refused and takes no receipt number.
     */
    public function settle(
        EventContext $context,
        Invoice $invoice,
        bool $useInvoice,
        bool $useOr,
        ?array $refund = null,
        bool $mayRefund = false,
        ?array $declaration = null,
    ): Invoice {
        return $this->getConnection()->transactional(
            function () use ($context, $invoice, $useInvoice, $useOr, $refund, $mayRefund, $declaration): Invoice {
                $locked = $this->lock($invoice);
                if ($locked->status !== 'open') {
                    throw new RuntimeException('Invoice is not open.');
                }
                $replacement = $locked->replaces_invoice_id !== null;
                // V7: the approver settling the replacement is allowed only when nobody else can, and is flagged.
                $flag = $replacement ? InvoiceVoids::settlerFlag($context, $locked, $declaration) : null;
                $due = round((float)$locked->total - $this->deposits()->appliedTo($locked), 2);
                $overhang = 0.0;
                if ($replacement && $due < 0) {
                    // Void & Reissue VN6(c): settles at zero and gives the overpayment back in the same
                    // transaction; the person must be allowed to refund, and say how.
                    $overhang = -$due;
                    if (!$mayRefund) {
                        throw new ForbiddenException(
                            'This settlement returns money to the guest. Ask a Manager to settle it.',
                        );
                    }
                    $method = (string)($refund['method'] ?? '');
                    if (!in_array($method, self::REFUND_METHODS, true)) {
                        throw new RuntimeException(
                            'This settlement returns ' . number_format($overhang, 2) . ' to the guest. Choose how: '
                            . implode(', ', self::REFUND_METHODS) . '.',
                        );
                    }
                    if (trim((string)$context->reason) === '') {
                        throw new RuntimeException('A reason is needed to return money to the guest.');
                    }
                } else {
                    // Before any receipt number is taken.
                    $this->assertDepositsCovered($locked);
                }

                /** @var \App\Model\Table\ReceiptSeriesTable $series */
                $series = TableRegistry::getTableLocator()->get('ReceiptSeries');
                if ($useInvoice) {
                    $locked->set('invoice_number', $series->assignNext((int)$locked->property_id, 'invoice'));
                }
                if ($useOr) {
                    $locked->set('or_number', $series->assignNext((int)$locked->property_id, 'official_receipt'));
                }
                $locked->set('status', 'settled');
                $locked->set('settled_at', DateTime::now());
                if ($overhang > 0) {
                    $locked->set('credit_overhang', $overhang);
                }
                $this->saveOrFail($locked);
                $changes = ['status' => ['open', 'settled']];
                $columns = [
                    // The balance paid now: the total less deposits already applied (all of it when none).
                    'amount' => max(0.0, $due),
                    'total_after' => $locked->total,
                    'invoice_number' => $locked->invoice_number,
                    'or_number' => $locked->or_number,
                ];
                if ($replacement) {
                    [$changes, $columns] = $this->replacementSettlement($locked, $changes, $columns, $overhang);
                    if ($flag !== null) {
                        $changes['same_user_approved_and_settled'] = array_filter([
                            'kind' => $flag['kind'],
                            'category' => $flag['category'],
                            'text' => $flag['text'],
                        ]);
                    }
                }
                $this->events()->record($context, InvoiceEventsTable::SETTLED, $locked, [
                    'changes' => $changes,
                    'columns' => $columns,
                ]);
                if ($replacement) {
                    TableRegistry::getTableLocator()->get('InvoiceVoidRequests')->updateAll(
                        array_filter([
                            'settled_by' => $context->actorId,
                            'settlement_flag' => $flag['kind'] ?? null,
                            'unavailable_category' => $flag['category'] ?? null,
                            'unavailable_text' => $flag['text'] ?? null,
                        ], fn($v) => $v !== null),
                        ['replacement_invoice_id' => $locked->id],
                    );
                }
                if ($overhang > 0) {
                    $this->refund(
                        $context,
                        $locked,
                        $overhang,
                        (string)$refund['method'],
                        InvoiceEventsTable::REFUNDED,
                        isset($refund['key']) && $refund['key'] !== '' ? (string)$refund['key'] : null,
                        ['void_settlement' => true],
                    );
                }

                return $locked;
            },
        );
    }

    /**
     * What the settled event of a replacement adds (VN6, VN12): the difference it ended with, set against
     * the one the approver saw, and the credit it could not use.
     *
     * @param array<string, mixed> $changes Event changes so far.
     * @param array<string, mixed> $columns Event columns so far.
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function replacementSettlement(Invoice $invoice, array $changes, array $columns, float $overhang): array
    {
        $original = $this->find()->where(['id' => $invoice->replaces_invoice_id])->first();
        $actual = $original === null ? 0.0 : round($this->grossOf($invoice) - $this->grossOf($original), 2);
        $changes['replaces_invoice_id'] = (int)$invoice->replaces_invoice_id;
        $changes['difference'] = $actual;
        if ($overhang > 0) {
            $changes['credit_overhang'] = $overhang;
        }
        $columns['difference'] = $actual;
        $request = TableRegistry::getTableLocator()->get('InvoiceVoidRequests')
            ->find()->where(['replacement_invoice_id' => $invoice->id])->first();
        if ($request !== null) {
            $intended = round((float)$request->intended_difference, 2);
            $changes['intended_difference'] = $intended;
            if (abs($actual - $intended) > 0.004) {
                $changes['difference_differs_from_intended'] = true;
            }
        }

        return [$changes, $columns];
    }

    /**
     * What an invoice's settlement actually took from the guest, net of the money since given back
     * (Void & Reissue `N`, VN4/VN6): the cash at its settlement (the balance paid, deposits excluded
     * because they were collected on their own day) less every refund on it. It may be negative.
     */
    public function netCashCollected(Invoice $invoice): float
    {
        $events = $this->events();
        $paid = $events->find()->where([
            'invoice_id' => $invoice->id,
            'event_type IN' => [InvoiceEventsTable::SETTLED, InvoiceEventsTable::SETTLED_ON_CREATION],
        ]);
        $paidRow = $paid->select(['s' => $paid->func()->sum('amount')])->disableHydration()->first();
        $refunds = $events->find()->where([
            'invoice_id' => $invoice->id,
            'event_type IN' => InvoiceEventsTable::REFUND_TYPES,
        ]);
        $refundRow = $refunds->select(['s' => $refunds->func()->sum('amount')])->disableHydration()->first();

        return round((float)($paidRow['s'] ?? 0) + (float)($refundRow['s'] ?? 0), 2);
    }

    /**
     * The invoice row, locked, for the void requests (the lock comes after the reservation's).
     */
    public function lockedForVoid(int $id): Invoice
    {
        return $this->lockById($id);
    }

    /**
     * Approve a void: mark the settled invoice (#A) voided and open its replacement (#B) in one
     * transaction (Void & Reissue V1, V2, VN4, VN9, VN14). The one writer of the settled row's void
     * columns. Lock order: the reservation, the request, #A, then #B (the receipt series is taken
     * later, when #B settles). `$decide` runs on the locked request and #A, throws when the actor
     * may not approve, and returns the approval basis.
     *
     * #B carries #A's active lines (each with its source link), takes over the deposits applied to
     * #A, and gets one credit line for the cash #A collected net of refunds, so that settling it
     * collects (or, in VR2, refunds) only the difference. #A is never edited otherwise: its lines,
     * SI/OR and history stay, and its numbers are marked cancelled.
     *
     * @param callable(\App\Model\Entity\InvoiceVoidRequest, \App\Model\Entity\Invoice): string $decide
     * @return array{request: \App\Model\Entity\InvoiceVoidRequest, voided: \App\Model\Entity\Invoice, replacement: \App\Model\Entity\Invoice, basis: string}
     * @throws \RuntimeException When the request or the invoice is not in a state to approve.
     */
    public function voidAndReplace(EventContext $context, int $requestId, callable $decide): array
    {
        return $this->getConnection()->transactional(function () use ($context, $requestId, $decide): array {
            $requests = TableRegistry::getTableLocator()->get('InvoiceVoidRequests');
            $first = $requests->get($requestId);
            $original = $this->get($first->invoice_id);
            // 1. The reservation, as check-out and Post room charge take it first.
            if ($original->reservation_id !== null) {
                TableRegistry::getTableLocator()->get('Reservations')->find('all', withDeleted: true)
                    ->where(['Reservations.id' => $original->reservation_id])->epilog('FOR UPDATE')->first();
            }
            // 2. The request, 3. the settled invoice.
            /** @var \App\Model\Entity\InvoiceVoidRequest $request */
            $request = $requests->find()->where(['id' => $requestId])->epilog('FOR UPDATE')->firstOrFail();
            $voided = $this->lockById((int)$request->invoice_id);
            if ($request->status !== InvoiceVoidRequestsTable::PENDING) {
                throw new RuntimeException('This void request was already decided.');
            }
            if ($voided->status !== 'settled' || $voided->voided_at !== null) {
                throw new RuntimeException('This invoice is not a settled invoice that can be voided.');
            }
            $basis = $decide($request, $voided);

            $guestId = (int)$voided->guest_id;
            if ($this->exists(['property_id' => $voided->property_id, 'guest_id' => $guestId, 'status' => 'open'])) {
                throw new RuntimeException(
                    'This guest has another open invoice. Settle it first, then approve this void.',
                );
            }

            // 4. The replacement, then its lines, deposits and credit.
            $replacement = $this->open($context, (int)$voided->property_id, $guestId, $voided->reservation_id);
            $replacement->set('replaces_invoice_id', $voided->id, ['guard' => false]);
            $this->saveOrFail($replacement);
            $copied = $this->InvoiceLines->find('active')
                ->where(['InvoiceLines.invoice_id' => $voided->id])->orderBy(['InvoiceLines.id' => 'ASC'])
                ->all()->toList();
            foreach ($copied as $line) {
                $this->insertLine(
                    $replacement,
                    (string)$line->description,
                    (float)$line->amount,
                    (string)$line->source_type,
                    (int)$line->source_id,
                );
            }
            $reapplied = 0;
            $deposits = $this->deposits();
            foreach (
                $deposits->find()->where(['applied_invoice_id' => $voided->id, 'state' => DepositsTable::APPLIED])
                    ->orderBy(['id' => 'ASC'])->all() as $deposit
            ) {
                $deposits->reapply($context, $deposit, $voided, $replacement);
                $reapplied++;
            }
            $cash = $this->netCashCollected($voided);
            if ($cash !== 0.0) {
                $this->insertLine(
                    $replacement,
                    'Cash collected on invoice #' . $voided->id,
                    -$cash,
                    'void_credit',
                    (int)$voided->id,
                );
            }
            $this->retotal($replacement, false);

            // 5. The settled invoice: pointers and cancelled numbers only.
            $now = DateTime::now();
            $voided->set('voided_at', $now, ['guard' => false]);
            $voided->set('voided_by_request_id', $request->id, ['guard' => false]);
            $voided->set('replaced_by_invoice_id', $replacement->id, ['guard' => false]);
            if ($voided->invoice_number !== null && $voided->invoice_number !== '') {
                $voided->set('si_cancelled_at', $now, ['guard' => false]);
            }
            if ($voided->or_number !== null && $voided->or_number !== '') {
                $voided->set('or_cancelled_at', $now, ['guard' => false]);
            }
            $this->saveOrFail($voided);

            // 6. The request.
            $request->set('status', InvoiceVoidRequestsTable::APPROVED, ['guard' => false]);
            $request->set('open_flag', null, ['guard' => false]);
            $request->set('decided_by', $context->actorId, ['guard' => false]);
            $request->set('decided_at', $now, ['guard' => false]);
            $request->set('approval_basis', $basis, ['guard' => false]);
            $request->set('decision_reason', $context->reason, ['guard' => false]);
            $request->set('replacement_invoice_id', $replacement->id, ['guard' => false]);
            $request->set('version', (int)$request->version + 1, ['guard' => false]);
            $requests->saveOrFail($request, ['atomic' => false]);

            // 7. The ledger.
            $events = $this->events();
            $difference = (float)$request->intended_difference;
            $events->record($context, InvoiceEventsTable::VOID_APPROVED, $voided, [
                'changes' => ['request_id' => $request->id, 'approval_basis' => $basis],
                'columns' => ['difference' => $difference, 'approval_basis' => $basis],
            ]);
            $events->record($context, InvoiceEventsTable::VOIDED, $voided, [
                'changes' => [
                    'replaced_by' => $replacement->id,
                    'si_cancelled' => $voided->si_cancelled_at !== null,
                    'or_cancelled' => $voided->or_cancelled_at !== null,
                ],
                'columns' => ['difference' => $difference, 'approval_basis' => $basis],
            ]);
            $events->record($context, InvoiceEventsTable::REISSUED_FROM, $replacement, [
                'changes' => [
                    'replaces' => $voided->id,
                    'lines_copied' => count($copied),
                    'deposits_reapplied' => $reapplied,
                    'cash_credit' => -$cash,
                ],
                'columns' => ['difference' => $difference, 'approval_basis' => $basis, 'total_after' => $replacement->total],
            ]);

            return ['request' => $request, 'voided' => $voided, 'replacement' => $replacement, 'basis' => $basis];
        });
    }

    /**
     * Create an open invoice and record it.
     */
    private function open(EventContext $context, int $propertyId, int $guestId, ?int $reservationId): Invoice
    {
        $invoice = $this->newEntity([
            'property_id' => $propertyId,
            'guest_id' => $guestId,
            'reservation_id' => $reservationId,
            'status' => 'open',
            'total' => 0,
        ]);
        $this->saveOrFail($invoice);
        $this->events()->record($context, InvoiceEventsTable::OPENED, $invoice);

        return $invoice;
    }

    /**
     * Re-read the invoice with a FOR UPDATE lock inside the caller's
     * transaction (never trust an entity loaded before it).
     */
    private function lock(Invoice $invoice): Invoice
    {
        return $this->lockById((int)$invoice->id);
    }

    /**
     * The same lock when only the id is known: no read comes before it.
     */
    private function lockById(int $id): Invoice
    {
        /** @var \App\Model\Entity\Invoice $locked */
        $locked = $this->find()->where(['Invoices.id' => $id])->epilog('FOR UPDATE')->firstOrFail();

        return $locked;
    }

    /**
     * Refuse any change to a settled invoice.
     */
    private function assertOpen(Invoice $invoice): void
    {
        if ($invoice->status !== 'open') {
            throw new RuntimeException('This invoice is settled, so it can no longer change.');
        }
    }

    /**
     * Store a line (never deleted afterwards); a reversal names the line it answers.
     */
    private function insertLine(
        Invoice $invoice,
        string $description,
        float $amount,
        string $sourceType,
        int $sourceId,
        ?int $reversesLineId = null,
    ): InvoiceLine {
        $lines = $this->InvoiceLines;
        /** @var \App\Model\Entity\InvoiceLine $line */
        $line = $lines->newEntity([
            'invoice_id' => $invoice->id,
            'description' => $description,
            'amount' => $amount,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
        ]);
        $line->set('reverses_line_id', $reversesLineId);

        return $lines->saveOrFail($line);
    }

    /**
     * Set the total to the sum of all the invoice's lines (originals and
     * reversals). Reversals floor it at zero, as removing lines always did.
     */
    private function retotal(Invoice $invoice, bool $floorAtZero): void
    {
        // A locking read too, so a line committed since our first read is counted.
        $query = $this->InvoiceLines->find()->where(['invoice_id' => $invoice->id])->epilog('FOR UPDATE');
        $sum = $query->select(['s' => $query->func()->sum('amount')])->disableHydration()->first();
        $total = round((float)($sum['s'] ?? 0), 2);
        $invoice->set('total', $floorAtZero ? max(0, $total) : $total);
        $this->saveOrFail($invoice);
    }

    /**
     * Deposits (Reservation Types phase 2), for what's been applied to an invoice.
     */
    private function deposits(): DepositsTable
    {
        /** @var \App\Model\Table\DepositsTable $deposits */
        $deposits = TableRegistry::getTableLocator()->get('Deposits');

        return $deposits;
    }

    /**
     * The invoice ledger.
     */
    private function events(): InvoiceEventsTable
    {
        /** @var \App\Model\Table\InvoiceEventsTable $events */
        $events = TableRegistry::getTableLocator()->get('InvoiceEvents');

        return $events;
    }
}
