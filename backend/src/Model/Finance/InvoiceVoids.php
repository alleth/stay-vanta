<?php
declare(strict_types=1);

namespace App\Model\Finance;

use App\Auth\Permissions;
use App\Event\EventContext;
use App\Model\Entity\Invoice;
use App\Model\Entity\InvoiceVoidRequest;
use App\Model\Table\InvoiceEventsTable;
use App\Model\Table\InvoiceVoidRequestsTable;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use RuntimeException;

/**
 * Asking for, withdrawing and rejecting a void of a settled invoice (Void &
 * Reissue VN1, VN3, VN16). Approving is InvoicesTable::voidAndReplace(), the
 * one writer of the settled row. Every method follows the ledger rule: take
 * the locks (the reservation first, then the request, then the invoice, as
 * VN9 orders them), check, change, record in the same transaction.
 */
final class InvoiceVoids
{
    /** Shortest reason after trimming (VN1/VN16); a reject or withdraw needs only 5. */
    public const REASON_MIN = 15;

    /** The person who approved the void also settled the replacement (V7), in two kinds. */
    public const SETTLED_NO_OTHER = 'NO_OTHER_SETTLER';
    public const SETTLED_DECLARED = 'DECLARED_UNAVAILABLE';
    public const CATEGORY_OTHER = 'OTHER';
    public const CATEGORIES = ['OFF_DUTY', 'ABSENT', 'ENGAGED', self::CATEGORY_OTHER];
    public const UNAVAILABLE_TEXT_MIN = 15;
    public const UNAVAILABLE_OTHER_MIN = 40;
    public const DECISION_REASON_MIN = 5;

    /**
     * V7: the person who approved a void should not settle its replacement, but may when no one else can.
     * Returns null when the actor is not the approver (nothing to flag), else the flag to record; throws
     * when others can settle and the person gave no valid declaration of why they cannot.
     *
     * @param array<string, mixed>|null $declaration `category` and `text` of the person's declaration.
     * @return array{request: \App\Model\Entity\InvoiceVoidRequest, kind: string, category: ?string, text: ?string}|null
     * @throws \RuntimeException When a declaration is needed and is missing or too short.
     */
    public static function settlerFlag(EventContext $context, Invoice $replacement, ?array $declaration): ?array
    {
        /** @var \App\Model\Entity\InvoiceVoidRequest|null $request */
        $request = TableRegistry::getTableLocator()->get('InvoiceVoidRequests')->find()
            ->where(['replacement_invoice_id' => $replacement->id])->first();
        if ($request === null || $context->actorId === null || (int)$request->decided_by !== (int)$context->actorId) {
            return null;
        }
        $others = VoidApprovals::otherHolders(
            (int)$replacement->property_id,
            Permissions::FINANCE_INVOICE_SETTLE,
            (int)$context->actorId,
        );
        if ($others === 0) {
            return ['request' => $request, 'kind' => self::SETTLED_NO_OTHER, 'category' => null, 'text' => null];
        }
        $category = strtoupper(trim((string)($declaration['category'] ?? '')));
        $text = trim((string)($declaration['text'] ?? ''));
        $min = $category === self::CATEGORY_OTHER ? self::UNAVAILABLE_OTHER_MIN : self::UNAVAILABLE_TEXT_MIN;
        if (!in_array($category, self::CATEGORIES, true) || mb_strlen($text) < $min) {
            throw new RuntimeException(
                'You approved this void, so someone else should settle the replacement. If nobody else can, say '
                . 'why: unavailable_category (' . implode(', ', self::CATEGORIES) . ') and unavailable_text ('
                . self::UNAVAILABLE_TEXT_MIN . '+ characters, ' . self::UNAVAILABLE_OTHER_MIN . '+ for OTHER).',
            );
        }

        return ['request' => $request, 'kind' => self::SETTLED_DECLARED, 'category' => $category, 'text' => $text];
    }

    /**
     * Ask for a settled room-charge invoice to be voided.
     *
     * @throws \RuntimeException When the invoice cannot be voided or a request is already pending.
     */
    public static function request(
        EventContext $context,
        int $propertyId,
        int $invoiceId,
        float $intendedTotal,
    ): InvoiceVoidRequest {
        $invoices = TableRegistry::getTableLocator()->get('Invoices');
        $requests = TableRegistry::getTableLocator()->get('InvoiceVoidRequests');

        return $invoices->getConnection()->transactional(
            function () use ($context, $propertyId, $invoiceId, $intendedTotal, $invoices, $requests) {
                $peek = $invoices->find()
                    ->where(['Invoices.id' => $invoiceId, 'Invoices.property_id' => $propertyId])->first();
                if ($peek === null) {
                    throw new RuntimeException('Invoice not found.');
                }
                self::lockReservation((int)($peek->reservation_id ?? 0));
                /** @var \App\Model\Entity\Invoice $invoice */
                $invoice = $invoices->lockedForVoid($invoiceId);
                if ($invoice->voided_at !== null) {
                    throw new RuntimeException('This invoice was already voided and replaced.');
                }
                if ($invoice->status !== 'settled') {
                    throw new RuntimeException('Only a settled invoice can be voided; this one is still open.');
                }
                if (
                    $invoice->reservation_id === null
                    || $invoice->guest_id === null
                    || !self::isRoomChargeInvoice((int)$invoice->id)
                ) {
                    throw new RuntimeException('Only the invoice of a reservation\'s room charge can be voided.');
                }
                if ($requests->exists(['invoice_id' => $invoice->id, 'open_flag' => 1])) {
                    throw new RuntimeException('A void is already requested for this invoice.');
                }
                // Worked out here, never taken from the client: the corrected gross less what #A billed.
                $intendedDifference = round($intendedTotal - $invoices->grossOf($invoice), 2);
                /** @var \App\Model\Entity\InvoiceVoidRequest $request */
                $request = $requests->newEmptyEntity();
                $request->patch([
                    'property_id' => $propertyId,
                    'invoice_id' => $invoice->id,
                    'requested_by' => $context->actorId,
                    'requested_at' => DateTime::now(),
                    'reason' => (string)$context->reason,
                    'intended_total' => round($intendedTotal, 2),
                    'intended_difference' => round($intendedDifference, 2),
                    'status' => InvoiceVoidRequestsTable::PENDING,
                    'open_flag' => 1,
                    'settlement_flag' => 'NONE',
                    'version' => 1,
                ], ['guard' => false]);
                $requests->saveOrFail($request, ['atomic' => false]);
                TableRegistry::getTableLocator()->get('InvoiceEvents')->record(
                    $context,
                    InvoiceEventsTable::VOID_REQUESTED,
                    $invoice,
                    [
                        'changes' => [
                            'request_id' => $request->id,
                            'intended_total' => round($intendedTotal, 2),
                            'intended_difference' => round($intendedDifference, 2),
                        ],
                        'columns' => ['difference' => round($intendedDifference, 2)],
                    ],
                );

                return $request;
            },
        );
    }

    /**
     * The requester takes the request back.
     *
     * @throws \RuntimeException When it is not pending or not the actor's own.
     */
    public static function withdraw(EventContext $context, int $propertyId, int $requestId): InvoiceVoidRequest
    {
        return self::close($context, $propertyId, $requestId, InvoiceVoidRequestsTable::WITHDRAWN, null);
    }

    /**
     * An approver turns the request down. The caller proved the actor may decide it;
     * `$basis` records on what footing.
     *
     * @throws \RuntimeException When it is not pending.
     */
    public static function reject(
        EventContext $context,
        int $propertyId,
        int $requestId,
        callable $decide,
    ): InvoiceVoidRequest {
        return self::close($context, $propertyId, $requestId, InvoiceVoidRequestsTable::REJECTED, $decide);
    }

    /**
     * @param callable|null $decide Takes the locked request, returns the approval basis or throws; null for a withdrawal.
     */
    private static function close(
        EventContext $context,
        int $propertyId,
        int $requestId,
        string $status,
        ?callable $decide,
    ): InvoiceVoidRequest {
        $invoices = TableRegistry::getTableLocator()->get('Invoices');
        $requests = TableRegistry::getTableLocator()->get('InvoiceVoidRequests');

        return $invoices->getConnection()->transactional(
            function () use ($context, $propertyId, $requestId, $status, $decide, $invoices, $requests) {
                $first = $requests->find()->where(['id' => $requestId, 'property_id' => $propertyId])->first();
                if ($first === null) {
                    throw new RuntimeException('Void request not found.');
                }
                $invoice = $invoices->get($first->invoice_id);
                self::lockReservation((int)($invoice->reservation_id ?? 0));
                /** @var \App\Model\Entity\InvoiceVoidRequest $request */
                $request = $requests->find()->where(['id' => $requestId])->epilog('FOR UPDATE')->firstOrFail();
                $invoice = $invoices->lockedForVoid((int)$request->invoice_id);
                if ($request->status !== InvoiceVoidRequestsTable::PENDING) {
                    throw new RuntimeException('This void request was already decided.');
                }
                $basis = null;
                if ($decide === null) {
                    if ((int)$request->requested_by !== (int)$context->actorId) {
                        throw new RuntimeException('Only the person who asked can withdraw a void request.');
                    }
                } else {
                    $basis = $decide($request);
                }
                $request->set('status', $status, ['guard' => false]);
                $request->set('open_flag', null, ['guard' => false]);
                $request->set('decided_by', $context->actorId, ['guard' => false]);
                $request->set('decided_at', DateTime::now(), ['guard' => false]);
                $request->set('approval_basis', $basis, ['guard' => false]);
                $request->set('decision_reason', $context->reason, ['guard' => false]);
                $request->set('version', (int)$request->version + 1, ['guard' => false]);
                $requests->saveOrFail($request, ['atomic' => false]);
                $type = $status === InvoiceVoidRequestsTable::WITHDRAWN
                    ? InvoiceEventsTable::VOID_WITHDRAWN
                    : InvoiceEventsTable::VOID_REJECTED;
                TableRegistry::getTableLocator()->get('InvoiceEvents')->record($context, $type, $invoice, [
                    'changes' => ['request_id' => $request->id],
                    'columns' => ['approval_basis' => $basis, 'difference' => (float)$request->intended_difference],
                ]);

                return $request;
            },
        );
    }

    /**
     * Whether the invoice holds a reservation's room charge in force (V3).
     */
    private static function isRoomChargeInvoice(int $invoiceId): bool
    {
        return TableRegistry::getTableLocator()->get('InvoiceLines')->find('active')
            ->where(['InvoiceLines.invoice_id' => $invoiceId, 'InvoiceLines.source_type' => 'reservation'])
            ->count() > 0;
    }

    /**
     * Take the reservation's lock first, as check-out and Post room charge do (VN9).
     */
    private static function lockReservation(int $reservationId): void
    {
        if ($reservationId <= 0) {
            return;
        }
        TableRegistry::getTableLocator()->get('Reservations')->find('all', withDeleted: true)
            ->where(['Reservations.id' => $reservationId])->epilog('FOR UPDATE')->first();
    }
}
