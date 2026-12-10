import { useState } from 'react'
import { Alert, Badge, Button, Form, Modal } from '../ui'
import ReasonModal from '../ReasonModal'
import { useSubmit } from '../../hooks/useSubmit'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { requestVoid, withdrawVoid } from '../../api/finance'
import { formatMoney } from '../../utils/format'
import { notify } from '../../utils/notify'
import { MIN_REQUEST, VOID_NOTICES, basisDone, differenceText, invoiceNo } from '../../utils/voids'

const MONEY = /^\d+(\.\d{1,2})?$/

/** Ask for a void of a settled room-charge invoice (finance.invoice.void_request). Its own dialog: it carries money. */
export function RequestVoidDialog({ invoice, onClose, onDone }) {
  const [reason, setReason] = useState('')
  const [total, setTotal] = useState('')
  const trimmed = reason.trim().length
  const okTotal = MONEY.test(total.trim())
  const { run, busy, err } = useSubmit(async () => {
    await requestVoid(invoice.id, { reason: reason.trim(), intended_total: Number(total) })
    onDone()
  }, { notice: VOID_NOTICES.requested })
  return (
    <Modal show onHide={busy ? undefined : onClose} centered scrollable locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Request a void of invoice {invoiceNo(invoice.id)}</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="text-sm text-muted">The invoice stays on record. If this is approved, a new invoice is opened for you to correct and settle. Say what is wrong.</p>
          <Form.Group className="mb-3">
            <Form.Label htmlFor="void-reason">What is wrong?</Form.Label>
            <Form.Control id="void-reason" as="textarea" rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
            <Form.Text muted>{Math.min(trimmed, MIN_REQUEST)} of {MIN_REQUEST} characters. Saved with the request and can’t be edited later.</Form.Text>
          </Form.Group>
          <Form.Group className="mb-2">
            <Form.Label htmlFor="void-total">What should the total be?</Form.Label>
            <Form.Control id="void-total" inputMode="decimal" value={total} onChange={(e) => setTotal(e.target.value)} />
          </Form.Group>
          {okTotal && !invoice.void?.replaces && <p className="mb-0 text-sm" role="status">{differenceText(invoice.total, total, formatMoney)}</p>}
          {okTotal && invoice.void?.replaces && <p className="mb-0 text-sm text-muted" role="status">The server works out the difference from what this invoice billed and the cash already collected.</p>}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Sending…" disabled={trimmed < MIN_REQUEST || !okTotal}>Request void</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

/**
 * The Void summary card for an invoice's folio (V10) plus the request / withdraw controls.
 * `invoice.void` is the server's block. Reason, requester, approver and basis show to void_view holders only.
 */
export function VoidSection({ invoice, readOnly, onChanged }) {
  const { can } = useAuth()
  const [asking, setAsking] = useState(false)
  const [withdrawing, setWithdrawing] = useState(false)
  const v = invoice.void
  if (!v) return null
  const seesDetail = can(P.FINANCE_INVOICE_VOID_VIEW) || can(P.FINANCE_INVOICE_VOID_APPROVE)
  const settled = invoice.status === 'settled'
  const canAsk = can(P.FINANCE_INVOICE_VOID_REQUEST) && settled && v.state === 'none' && !v.pending
  return (
    <div className="mt-4 space-y-2">
      {v.state === 'voided' && (
        <Alert variant="warning" className="mb-0">
          <div className="flex flex-wrap items-center gap-2">
            <Badge bg="secondary">Voided</Badge>
            <span>Voided{v.replaced_by ? `, replaced by ${invoiceNo(v.replaced_by.id)}` : ''}</span>
          </div>
          <div className="mt-1 text-sm">
            {invoice.invoice_number && <>Sales Invoice no. {invoice.invoice_number}{v.original_si_cancelled ? ' (Cancelled)' : ''}. </>}
            {v.original_or_number && <>Official Receipt no. {v.original_or_number}{v.original_or_cancelled ? ' (Cancelled)' : ''}.</>}
          </div>
        </Alert>
      )}
      {v.replaces && (
        <Alert variant="info" className="mb-0">
          Replaces invoice {invoiceNo(v.replaces.id)}. {invoice.status === 'open' ? 'Correct what was wrong, then settle.' : ''}
          {invoice.status === 'open' && <div className="mt-1 text-sm text-muted">The line “Cash collected on invoice {invoiceNo(v.replaces.id)}” is cash already taken; settling collects or refunds only the difference.</div>}
        </Alert>
      )}
      {v.pending && (
        <Alert variant="info" className="mb-0">
          <div>Void requested. Waiting for an approver.</div>
          {seesDetail && v.request?.reason && <div className="mt-1 text-sm">“{v.request.reason}”</div>}
          {v.request?.id && can(P.FINANCE_INVOICE_VOID_REQUEST) && (
            <div className="mt-2"><Button size="sm" variant="outline-secondary" disabled={readOnly} onClick={() => setWithdrawing(true)}>Withdraw</Button></div>
          )}
        </Alert>
      )}
      {seesDetail && v.request && v.request.status === 'approved' && (
        <div className="rounded-lg border border-line p-3 text-sm">
          <div className="font-medium">{basisDone(v.request.approval_basis)}</div>
          {v.request.reason && <div className="text-muted">Reason: “{v.request.reason}”</div>}
          {v.request.intended_difference != null && <div className="text-muted">Intended difference: {formatMoney(v.request.intended_difference)}</div>}
        </div>
      )}
      {canAsk && (
        <div><Button variant="outline-danger" disabled={readOnly} onClick={() => setAsking(true)}>Request a void</Button>
          {readOnly && <span className="ml-2 text-sm text-muted">Your subscription is read-only.</span>}</div>
      )}
      {asking && <RequestVoidDialog invoice={invoice} onClose={() => setAsking(false)} onDone={() => { setAsking(false); onChanged?.() }} />}
      <ReasonModal show={withdrawing} title="Withdraw the void request" confirmLabel="Withdraw" description="Why is the request withdrawn?"
        onHide={() => setWithdrawing(false)}
        onConfirm={async (reason) => { await withdrawVoid(invoice.id, reason); setWithdrawing(false); notify(VOID_NOTICES.withdrawn()); onChanged?.() }} />
    </div>
  )
}
