<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Model\Entity\InvoiceVoidRequest;
use App\Model\Finance\InvoiceVoids;
use App\Model\Finance\VoidApprovals;
use App\Model\Finance\VoidReview;
use App\Model\Table\InvoiceVoidRequestsTable;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\HttpException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;
use RuntimeException;

/**
 * Void & Reissue (Finance; contract specs/void-reissue-contract.md draft 3): a
 * settled room-charge invoice is never reopened. A request to void it is
 * approved by the right person (HIGHER, then PEER, then SELF_APPROVED, VoidApprovals),
 * which voids it and opens a replacement in one transaction. Every route is a
 * named route; nothing changes a settled invoice but InvoicesTable::voidAndReplace().
 */
class InvoiceVoidsController extends AppController
{
    /**
     * POST /api/invoices/{id}/void-request {reason, intended_total} (the difference is worked out here)
     * (finance.invoice.void_request) → 201 {void_request}. The reason is at least 15 characters; the
     * invoice must be a settled room-charge invoice with no request pending.
     */
    public function requestVoid(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::FINANCE_INVOICE_VOID_REQUEST);
        $propertyId = $this->requiredPropertyId();
        $this->requireReason(InvoiceVoids::REASON_MIN);
        $data = (array)$this->request->getData();
        $total = $this->amountFrom($data['intended_total'] ?? null, 'intended_total');
        try {
            $request = InvoiceVoids::request($this->eventContext(), $propertyId, $id, $total);
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BadRequestException($e->getMessage());
        }
        $this->response = $this->response->withStatus(201);
        $this->respondWith($request);
    }

    /**
     * POST /api/invoices/{id}/void-withdraw {reason} (finance.invoice.void_request): the person who
     * asked takes the pending request back (reason of at least 5 characters).
     */
    public function withdraw(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::FINANCE_INVOICE_VOID_REQUEST);
        $propertyId = $this->requiredPropertyId();
        $this->requireReason(InvoiceVoids::DECISION_REASON_MIN);
        $pending = $this->fetchTable('InvoiceVoidRequests')->find()
            ->where(['invoice_id' => $id, 'property_id' => $propertyId, 'open_flag' => 1])->first();
        if ($pending === null) {
            throw new BadRequestException('No void request is pending for this invoice.');
        }
        try {
            $request = InvoiceVoids::withdraw($this->eventContext(), $propertyId, (int)$pending->id);
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BadRequestException($e->getMessage());
        }
        $this->respondWith($request);
    }

    /**
     * GET /api/invoice-voids[?status=pending|all] (finance.invoice.void_view or void_approve) →
     * {void_requests}: newest first. Each row says what the caller could do with it (`my_basis`:
     * HIGHER, PEER, PEER_AFTER_WAIT, SELF_APPROVED_NO_HIGHER_APPROVER or `none`; `blocked_by`;
     * `waits_for`).
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        if (!$this->can(Permissions::FINANCE_INVOICE_VOID_APPROVE)) {
            $this->authorize(Permissions::FINANCE_INVOICE_VOID_VIEW);
        }
        $propertyId = $this->requiredPropertyId();
        $query = $this->fetchTable('InvoiceVoidRequests')->find()
            ->where(['property_id' => $propertyId])->orderBy(['id' => 'DESC'])->limit(200);
        if ($this->request->getQuery('status', 'pending') !== 'all') {
            $query->where(['status' => InvoiceVoidRequestsTable::PENDING]);
        }
        $this->set('void_requests', array_map(
            fn(InvoiceVoidRequest $r): array => $this->shape($r, true),
            $query->all()->toList(),
        ));
        $this->viewBuilder()->setOption('serialize', ['void_requests']);
    }

    /**
     * GET /api/invoice-voids/review[?days=90] (finance.invoice.void_approve: Manager, Property Owner) →
     * {counts: {kind: n}, items: [...]}: the cases to look at (V8), each kind on its own: self-approved
     * voids, a peer deciding after the wait, the approver settling the replacement (no other settler, or
     * declared unavailable), an OTHER declaration, a final difference that is not the one approved, and
     * requests pending past 3 days.
     */
    public function review(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::FINANCE_INVOICE_VOID_APPROVE);
        $propertyId = $this->requiredPropertyId();
        $days = max(1, min(365, (int)$this->request->getQuery('days', 90)));
        $this->set('review', VoidReview::forProperty($propertyId, $days));
        $this->viewBuilder()->setOption('serialize', ['review']);
    }

    /**
     * POST /api/invoice-voids/{id}/approve {reason, confirm_self_approval?}
     * (finance.invoice.void_approve, elevated) → {void_request, voided, replacement}: voids the
     * invoice and opens its replacement in one transaction. Who may: HIGHER, then PEER (a peer only
     * when no higher approver exists or the request waited 3 days), then the requester when nobody
     * else holds approval (flagged, 15-character reason, explicit confirmation).
     */
    public function approve(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::FINANCE_INVOICE_VOID_APPROVE, 'Only a Manager can approve a void.');
        $propertyId = $this->requiredPropertyId();
        $context = $this->eventContext();
        $actorId = (int)$context->actorId;
        $reason = trim((string)$context->reason);
        $confirm = filter_var($this->request->getData('confirm_self_approval'), FILTER_VALIDATE_BOOLEAN);
        $this->ownRequest($propertyId, $id);

        try {
            $done = $this->fetchTable('Invoices')->voidAndReplace(
                $context,
                $id,
                function (InvoiceVoidRequest $request) use ($propertyId, $actorId, $reason, $confirm): string {
                    $basis = VoidApprovals::requireBasis(
                        $propertyId,
                        (int)$request->requested_by,
                        $actorId,
                        $request->requested_at,
                    );
                    $min = $basis === VoidApprovals::SELF_APPROVED
                        ? InvoiceVoids::REASON_MIN
                        : InvoiceVoids::DECISION_REASON_MIN;
                    if (mb_strlen($reason) < $min) {
                        throw new BadRequestException("A reason of at least $min characters is required.");
                    }
                    if ($basis === VoidApprovals::SELF_APPROVED && !$confirm) {
                        throw new BadRequestException(
                            'Nobody else can approve this void. Confirm that you are approving your own request '
                            . '(confirm_self_approval); it will be reported.',
                        );
                    }

                    return $basis;
                },
            );
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BadRequestException($e->getMessage());
        }
        $this->set('void_request', $this->shape($done['request'], false));
        $this->set('voided', ['id' => (int)$done['voided']->id, 'invoice_number' => $done['voided']->invoice_number]);
        $this->set('replacement', [
            'id' => (int)$done['replacement']->id,
            'total' => round((float)$done['replacement']->total, 2),
            'status' => $done['replacement']->status,
        ]);
        $this->viewBuilder()->setOption('serialize', ['void_request', 'voided', 'replacement']);
    }

    /**
     * POST /api/invoice-voids/{id}/reject {reason} (finance.invoice.void_approve, elevated): an
     * approver turns the request down (reason of at least 5 characters). The requester withdraws
     * instead.
     */
    public function reject(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::FINANCE_INVOICE_VOID_APPROVE, 'Only a Manager can reject a void.');
        $propertyId = $this->requiredPropertyId();
        $this->requireReason(InvoiceVoids::DECISION_REASON_MIN);
        $context = $this->eventContext();
        $this->ownRequest($propertyId, $id);
        try {
            $request = InvoiceVoids::reject(
                $context,
                $propertyId,
                $id,
                function (InvoiceVoidRequest $request) use ($propertyId, $context): string {
                    if ((int)$request->requested_by === (int)$context->actorId) {
                        throw new BadRequestException('You asked for this void: withdraw it instead.');
                    }

                    return VoidApprovals::requireBasis(
                        $propertyId,
                        (int)$request->requested_by,
                        (int)$context->actorId,
                        $request->requested_at,
                    );
                },
            );
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BadRequestException($e->getMessage());
        }
        $this->respondWith($request);
    }

    /**
     * The request, only when it belongs to this property; 404 otherwise.
     */
    private function ownRequest(int $propertyId, int $id): InvoiceVoidRequest
    {
        /** @var \App\Model\Entity\InvoiceVoidRequest|null $request */
        $request = $this->fetchTable('InvoiceVoidRequests')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->first();
        if ($request === null) {
            throw new NotFoundException('Void request not found.');
        }

        return $request;
    }

    /**
     * The request, as the screens read it. With `$forCaller` it adds what the caller could do now.
     *
     * @return array<string, mixed>
     */
    private function shape(InvoiceVoidRequest $r, bool $forCaller): array
    {
        $names = $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => array_values(array_filter([$r->requested_by, $r->decided_by]))])
            ->disableHydration()->all()->combine('id', 'name')->toArray();
        $invoice = $this->fetchTable('Invoices')->find()->select(['id', 'invoice_number', 'total', 'reservation_id'])
            ->where(['id' => $r->invoice_id])->disableHydration()->first();
        $row = [
            'id' => (int)$r->id,
            'invoice' => [
                'id' => (int)$r->invoice_id,
                'invoice_number' => $invoice['invoice_number'] ?? null,
                'total' => isset($invoice['total']) ? round((float)$invoice['total'], 2) : null,
                'reservation_id' => $invoice['reservation_id'] ?? null,
            ],
            'status' => $r->status,
            'requested_by' => ['id' => (int)$r->requested_by, 'name' => $names[$r->requested_by] ?? null],
            'requested_at' => $r->requested_at->toIso8601String(),
            'reason' => $r->reason,
            'intended_total' => round((float)$r->intended_total, 2),
            'intended_difference' => round((float)$r->intended_difference, 2),
            'age_days' => (int)floor((DateTime::now()->getTimestamp() - $r->requested_at->getTimestamp()) / 86400),
            'decided_by' => $r->decided_by === null ? null : ['id' => (int)$r->decided_by, 'name' => $names[$r->decided_by] ?? null],
            'decided_at' => $r->decided_at?->toIso8601String(),
            'approval_basis' => $r->approval_basis,
            'decision_reason' => $r->decision_reason,
            'replacement_invoice_id' => $r->replacement_invoice_id === null ? null : (int)$r->replacement_invoice_id,
        ];
        if ($forCaller && $r->status === InvoiceVoidRequestsTable::PENDING) {
            $answer = VoidApprovals::basisFor(
                (int)$r->property_id,
                (int)$r->requested_by,
                (int)$this->currentUser->id,
                $r->requested_at,
            );
            $row['my_basis'] = $answer['basis'] ?? 'none';
            $row['blocked_by'] = $answer['blocked_by'] === null ? null : ['name' => $answer['blocked_by']];
            $row['waits_for'] = $answer['waits_for'];
        }

        return $row;
    }

    /**
     * Answer one request.
     */
    private function respondWith(InvoiceVoidRequest $request): void
    {
        $this->set('void_request', $this->shape($request, false));
        $this->viewBuilder()->setOption('serialize', ['void_request']);
    }

    /**
     * The request's `reason`, trimmed, at least `$min` characters; 400 otherwise.
     */
    private function requireReason(int $min): void
    {
        if (mb_strlen(trim((string)$this->eventContext()->reason)) < $min) {
            throw new BadRequestException("A reason of at least $min characters is required.");
        }
    }

    /**
     * A money figure from 0 up or negative (a difference may be); 400 when missing or not a number.
     */
    private function amountFrom(mixed $value, string $field): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new BadRequestException("$field is required: a number.");
        }

        return round((float)$value, 2);
    }

    /**
     * The request's property; 400 without one.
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
