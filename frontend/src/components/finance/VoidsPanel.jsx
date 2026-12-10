import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Card, Form, Modal } from '../ui'
import { SkeletonCards } from '../Skeleton'
import ReasonModal from '../ReasonModal'
import { useAuth } from '../../context/AuthContext'
import { useSubmit } from '../../hooks/useSubmit'
import { P } from '../../auth/permissions'
import { approveVoid, rejectVoid, voidRequests, voidReview } from '../../api/finance'
import { formatMoney } from '../../utils/format'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import {
  MIN_UNAVAILABLE, MY_BASIS, REQUEST_STATUS, REVIEW_KINDS, STALE, VOID_NOTICES, basisDone, invoiceNo,
} from '../../utils/voids'

const day = (s) => (s ? new Date(s).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : '')
const who = (p) => (p && typeof p === 'object' ? p.name : p) ?? '—'
const differenceWords = (d) => (Number(d) < 0 ? `The guest is owed ${formatMoney(-d)} back` : Number(d) > 0 ? `The guest owes ${formatMoney(d)} more` : 'No difference')

function Money({ r }) {
  return (
    <div className="mt-2 rounded-lg bg-subtle p-3 text-sm">
      <div>Settled: {formatMoney(r.invoice?.total)} · Intended: {formatMoney(r.intended_total)}</div>
      <div className="font-medium">{differenceWords(r.intended_difference)}</div>
    </div>
  )
}

function ApproveDialog({ request, onClose, onDone }) {
  const self = request.my_basis === 'SELF_APPROVED_NO_HIGHER_APPROVER'
  const [reason, setReason] = useState('')
  const [confirm, setConfirm] = useState(false)
  const need = self ? MIN_UNAVAILABLE : 0
  const { run, busy, err } = useSubmit(async () => {
    const body = reason.trim() ? { reason: reason.trim() } : {}
    if (self) body.confirm_self_approval = true
    const res = await approveVoid(request.id, body)
    onDone(res)
    return res
  }, { notice: VOID_NOTICES.approved })
  const ok = !self || (confirm && reason.trim().length >= need)
  return (
    <Modal show onHide={busy ? undefined : onClose} centered scrollable locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Approve the void of invoice {invoiceNo(request.invoice.id)}</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="mb-2 font-medium">{MY_BASIS[request.my_basis] ?? ''}</p>
          <p className="mb-2 text-sm">Reason: “{request.reason}”</p>
          <Money r={request} />
          <p className="mt-3 text-sm text-muted">Approving voids the invoice and opens a replacement for the same guest. It does not settle it.</p>
          <Form.Group className="mt-3">
            <Form.Label htmlFor="void-approve-note">{self ? 'Why are you approving this yourself?' : 'Note (optional)'}</Form.Label>
            <Form.Control id="void-approve-note" as="textarea" rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
            {self && <Form.Text muted>{Math.min(reason.trim().length, need)} of {need} characters</Form.Text>}
          </Form.Group>
          {self && <div className="mt-3"><Form.Check id="void-self" label="I confirm nobody else can approve this" checked={confirm} onChange={(e) => setConfirm(e.target.checked)} /></div>}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Approving…" disabled={!ok}>{self ? 'Approve my own request' : 'Approve'}</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

function RequestCard({ r, canApprove, readOnly, onApprove, onReject }) {
  const st = REQUEST_STATUS[r.status] ?? { label: r.status, bg: 'secondary' }
  const pending = r.status === 'pending'
  const blocked = pending && r.my_basis === 'none'
  return (
    <Card>
      <Card.Body>
        <div className="flex items-start justify-between gap-2">
          <div className="text-lg font-bold leading-tight">Invoice {invoiceNo(r.invoice.id)}{r.invoice.invoice_number ? ` · SI ${r.invoice.invoice_number}` : ''}</div>
          <Badge bg={st.bg}>{st.label}</Badge>
        </div>
        <div className="mt-1 text-sm text-muted">Requested by {who(r.requested_by)} · {day(r.requested_at)}</div>
        <p className="mt-2 mb-0 text-sm">“{r.reason}”</p>
        <Money r={r} />
        {pending && <div className="mt-2 text-sm text-muted">Waiting {r.age_days === 1 ? '1 day' : `${r.age_days} days`}{r.waits_for ? ` for ${r.waits_for}` : ''}</div>}
        {!pending && (
          <div className="mt-2 text-sm text-muted">
            {r.decided_by ? `${st.label} by ${who(r.decided_by)} · ${day(r.decided_at)}` : ''}
            {r.approval_basis ? ` · ${basisDone(r.approval_basis)}` : ''}
            {r.decision_reason ? ` · “${r.decision_reason}”` : ''}
            {r.replacement_invoice_id ? ` · replaced by ${invoiceNo(r.replacement_invoice_id)}` : ''}
          </div>
        )}
        {pending && blocked && <div className="mt-2 text-sm text-muted">{r.blocked_by?.name ? `${r.blocked_by.name} has to decide this.` : 'You cannot decide this request.'}</div>}
        {pending && canApprove && !blocked && (
          <div className="mt-3 flex flex-wrap gap-2">
            <Button size="sm" disabled={readOnly} onClick={() => onApprove(r)}>Approve</Button>
            <Button size="sm" variant="outline-secondary" disabled={readOnly} onClick={() => onReject(r)}>Reject</Button>
            {readOnly && <span className="self-center text-sm text-muted">Your subscription is read-only.</span>}
          </div>
        )}
      </Card.Body>
    </Card>
  )
}

function NeedsReview({ days = 90 }) {
  const [review, setReview] = useState(null)
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    voidReview(days).then((r) => { if (active) setReview(r) }).catch((ex) => { if (active) setError(describeError(ex, 'Could not load the review list.')) })
    return () => { active = false }
  }, [days])
  if (error) return <Alert variant="danger">{error}</Alert>
  if (!review) return <SkeletonCards count={2} />
  const items = review.items ?? []
  if (items.length === 0) return <p className="text-muted">Nothing to review in the last {days} days.</p>
  const kinds = Object.keys(REVIEW_KINDS).filter((k) => items.some((i) => i.kind === k))
  return (
    <div className="space-y-6">
      {kinds.map((k) => (
        <section key={k}>
          <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">{REVIEW_KINDS[k]} ({items.filter((i) => i.kind === k).length})</h3>
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
            {items.filter((i) => i.kind === k).map((i, n) => (
              <Card key={`${k}-${i.request_id}-${n}`}>
                <Card.Body className="text-sm">
                  <div className="font-bold">Invoice {invoiceNo(i.invoice_id)}{i.replacement_invoice_id ? ` → ${invoiceNo(i.replacement_invoice_id)}` : ''}</div>
                  <div className="text-muted">{day(i.at)}{i.requested_by ? ` · requested by ${who(i.requested_by)}` : ''}{i.decided_by ? ` · approved by ${who(i.decided_by)}` : ''}{i.settled_by ? ` · settled by ${who(i.settled_by)}` : ''}</div>
                  {i.reason && <div className="mt-1">“{i.reason}”</div>}
                  {i.text && <div className="mt-1">{i.category ? `${i.category.replaceAll('_', ' ').toLowerCase()}: ` : ''}“{i.text}”</div>}
                  {i.intended_difference != null && i.actual_difference != null && <div className="mt-1">Intended {formatMoney(i.intended_difference)}, actual {formatMoney(i.actual_difference)}</div>}
                  {i.age_days != null && <div className="mt-1">Waiting {i.age_days} days</div>}
                </Card.Body>
              </Card>
            ))}
          </div>
        </section>
      ))}
    </div>
  )
}

// Finance → Voids: the queue, Needs review (approvers) and history.
export default function VoidsPanel({ initialView = 'pending' }) {
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const canApprove = can(P.FINANCE_INVOICE_VOID_APPROVE)
  const [view, setView] = useState(initialView)
  const [rows, setRows] = useState(null)
  const [error, setError] = useState(null)
  const [approving, setApproving] = useState(null)
  const [rejecting, setRejecting] = useState(null)
  const load = useCallback(async () => {
    if (view === 'review') return
    try { setRows(await voidRequests(view === 'pending' ? 'pending' : 'all')); setError(null) } catch (ex) { setError(describeError(ex, 'Could not load the void requests.')) }
  }, [view])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load()
  }, [load])
  const chips = [['pending', 'Waiting'], ...(canApprove ? [['review', 'Needs review']] : []), ['all', 'History']]
  return (
    <div>
      <div className="mb-4 flex flex-wrap gap-2">
        {chips.map(([k, l]) => <Button key={k} size="sm" variant={view === k ? 'secondary' : 'outline-secondary'} onClick={() => { setRows(null); setView(k) }}>{l}</Button>)}
      </div>
      {error && view !== 'review' && <Alert variant="danger">{error}</Alert>}
      {view === 'review' ? <NeedsReview /> : (
        <>
          {!rows && !error && <SkeletonCards count={3} />}
          {rows && rows.length === 0 && <p className="text-muted">{view === 'pending' ? 'Nothing is waiting for you.' : 'No void requests yet.'}</p>}
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
            {(rows ?? []).map((r) => <RequestCard key={r.id} r={r} canApprove={canApprove} readOnly={readOnly} onApprove={setApproving} onReject={setRejecting} />)}
          </div>
        </>
      )}
      {approving && <ApproveDialog request={approving} onClose={() => setApproving(null)} onDone={() => { setApproving(null); load() }} />}
      <ReasonModal show={!!rejecting} title={`Reject the void of invoice ${rejecting ? invoiceNo(rejecting.invoice.id) : ''}`} confirmLabel="Reject"
        description="Why is this request rejected? The requester sees the reason." onHide={() => setRejecting(null)}
        onConfirm={async (reason) => {
          try { await rejectVoid(rejecting.id, reason); setRejecting(null); notify(VOID_NOTICES.rejected()); load() } catch (ex) {
            if (ex?.response?.status === 409) { setRejecting(null); notify({ kind: 'error', text: STALE }); load() } else throw ex
          }
        }} />
    </div>
  )
}
