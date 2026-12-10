import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Card, Form, ListGroup, Modal } from '../ui'
import { Skeleton, SkeletonCards } from '../Skeleton'
import ReasonModal from '../ReasonModal'
import OrderEditor from './OrderEditor'
import ReceiveDialog from './ReceiveDialog'
import { useAuth } from '../../context/AuthContext'
import { useSubmit } from '../../hooks/useSubmit'
import { P } from '../../auth/permissions'
import {
  purchaseOrder, submitOrder, recallOrder, approveOrder, rejectOrder, cancelOrder, closeOrder, copyOrder, orderHistory,
} from '../../api/purchasing'
import { describeError } from '../../utils/apiError'
import { actorWithRole } from '../../utils/actors'
import { notify } from '../../utils/notify'
import { ORDER_STALE, ORDER_STATUS, PO_NOTICES, fmtQty, poEventLabel, poLabel, stillDue } from '../../utils/purchasing'

const when = (s) => (s ? new Date(s).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')
const day = (s) => (s ? new Date(s).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : '')

function History({ id, propertyId, version }) {
  const [events, setEvents] = useState(null)
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    orderHistory(id, propertyId).then((h) => { if (active) setEvents(h) })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load the history.')) })
    return () => { active = false }
  }, [id, propertyId, version])
  if (error) return <Alert variant="danger">{error}</Alert>
  if (!events) return <Skeleton className="h-5 w-2/3" />
  if (events.length === 0) return <p className="mb-0 text-sm text-muted">Nothing recorded.</p>
  return (
    <ListGroup>
      {events.map((e) => (
        <ListGroup.Item key={e.id} className="px-0 py-3">
          <div className="flex flex-wrap items-center gap-2">
            <span className="font-medium">{poEventLabel(e.event)}</span>
            <span className="ml-auto text-xs text-muted">{new Date(e.at).toLocaleString()}</span>
          </div>
          <div className="text-sm text-muted">{actorWithRole(e)}</div>
          {e.reason && <div className="text-sm">“{e.reason}”</div>}
        </ListGroup.Item>
      ))}
    </ListGroup>
  )
}

function ApproveDialog({ order, own, onClose, onDone }) {
  const [note, setNote] = useState('')
  const { run, busy, err } = useSubmit(async () => {
    const res = await approveOrder(order, note.trim())
    onDone(res)
    return res.purchase_order ?? order
  }, { notice: PO_NOTICES.approved })
  return (
    <Modal show onHide={busy ? undefined : onClose} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Approve {poLabel(order)}</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="mb-3">The lines are frozen once it is approved.</p>
          {own && <Alert variant="warning">Approval by someone else is switched off for this property. This will be recorded as self-approved.</Alert>}
          <Form.Label htmlFor="po-approve-note">Note (optional)</Form.Label>
          <Form.Control id="po-approve-note" maxLength={300} value={note} onChange={(e) => setNote(e.target.value)} />
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Approving…">{own ? 'Approve my own purchase order' : 'Approve'}</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

// One purchase order: status, supplier, lines with ordered / received / still due, receipts, and the steps its flags allow.
export default function OrderView({ id, propertyId, readOnly, approvalRequired, onBack, onOpen }) {
  const { user, can } = useAuth()
  const [state, setState] = useState(null) // {purchase_order, lines, receipts}
  const [error, setError] = useState(null)
  const [dialog, setDialog] = useState(null) // 'edit' | 'approve' | 'reject' | 'cancel' | 'close' | 'recall' | 'receive'
  const [busy, setBusy] = useState(false)
  const [showHistory, setShowHistory] = useState(false)

  const load = useCallback(async () => {
    try { setState(await purchaseOrder(id, propertyId)); setError(null) } catch (ex) { setError(describeError(ex, 'Could not load the purchase order.')) }
  }, [id, propertyId])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load()
  }, [load])

  const apply = (res) => { if (res?.purchase_order && res?.lines) setState({ receipts: [], ...state, ...res }); else load() }

  // One step with a notice; a stale version says so and reloads.
  const act = async (fn, notice, after) => {
    if (busy) return
    setBusy(true)
    try {
      const res = await fn()
      notify(notice(res.purchase_order ?? state.purchase_order))
      if (after) after(res); else apply(res)
    } catch (ex) {
      const e = describeError(ex, 'That did not work.')
      notify({ kind: 'error', text: ex?.response?.status === 409 ? ORDER_STALE : e.message, requestId: e.requestId })
      await load()
    } finally { setBusy(false) }
  }

  if (error) return <div><Button size="sm" variant="outline-secondary" className="mb-3" onClick={onBack}>← Purchase orders</Button><Alert variant="danger">{error}</Alert></div>
  if (!state) return <SkeletonCards count={2} />
  const { purchase_order: po, lines, receipts } = state
  const st = ORDER_STATUS[po.status] ?? { label: po.status, bg: 'secondary' }
  const canOrder = can(P.INVENTORY_PURCHASING_ORDER)
  const mine = po.created_by?.id === user?.id
  const own = mine && approvalRequired === false
  const lock = readOnly || busy

  if (dialog === 'edit') {
    return <OrderEditor propertyId={propertyId} order={po} lines={lines} approvalRequired={approvalRequired}
      onClose={() => setDialog(null)} onSaved={(res) => { setDialog(null); apply(res) }} />
  }

  const received = lines.reduce((n, l) => n + Number(l.quantity_received || 0), 0)
  return (
    <div>
      <Button size="sm" variant="outline-secondary" className="mb-3" onClick={onBack}>← Purchase orders</Button>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <h2 className="mb-0 text-xl font-bold">{poLabel(po)}</h2>
        <Badge bg={st.bg}>{st.label}</Badge>
        {po.self_approved === true && <Badge bg="warning">Self-approved</Badge>}
      </div>
      <div className="mb-1">{po.supplier?.name}</div>
      <p className="mb-3 text-sm text-muted">
        {po.expected_on ? `Due ${day(po.expected_on)} · ` : ''}
        Prepared by {po.created_by?.name ?? '—'} {when(po.created_at)}
        {po.submitted_at ? ` · submitted ${when(po.submitted_at)}` : ''}
        {po.decided_at ? ` · ${po.status === 'rejected' ? 'rejected' : 'approved'} by ${po.decided_by?.name ?? '—'} ${when(po.decided_at)}` : ''}
      </p>
      {po.note && <p className="mb-3 text-sm">{po.note}</p>}
      {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}
      {po.status === 'submitted' && po.can_approve === false && po.blocked_reason && <Alert variant="info">{po.blocked_reason}</Alert>}

      <div className="mb-4 flex flex-wrap gap-2">
        {po.status === 'draft' && canOrder && <Button variant="outline-secondary" disabled={lock} onClick={() => setDialog('edit')}>Edit</Button>}
        {po.status === 'draft' && canOrder && (
          <Button disabled={lock} busy={busy} busyText="Working…" onClick={() => act(() => submitOrder(po), PO_NOTICES.submitted)}>Submit</Button>
        )}
        {po.status === 'submitted' && po.can_recall && <Button variant="outline-secondary" disabled={lock} onClick={() => setDialog('recall')}>Recall to draft</Button>}
        {po.status === 'submitted' && po.can_approve && (<>
          <Button disabled={lock} onClick={() => setDialog('approve')}>{own ? 'Approve my own purchase order' : 'Approve'}</Button>
          <Button variant="outline-secondary" disabled={lock} onClick={() => setDialog('reject')}>Reject</Button>
        </>)}
        {po.status === 'approved' && po.can_receive && <Button disabled={lock} onClick={() => setDialog('receive')}>Receive</Button>}
        {['draft', 'submitted', 'approved'].includes(po.status) && po.can_cancel && received === 0 && (
          <Button variant="outline-danger" disabled={lock} onClick={() => setDialog('cancel')}>Cancel</Button>
        )}
        {po.status === 'approved' && po.can_cancel && received > 0 && (
          <Button variant="outline-danger" disabled={lock} onClick={() => setDialog('close')}>Close short</Button>
        )}
        {po.status === 'rejected' && canOrder && (
          <Button variant="outline-secondary" disabled={lock} busy={busy} busyText="Working…"
            onClick={() => act(() => copyOrder(po), PO_NOTICES.copied, (res) => onOpen?.(res.purchase_order?.id))}>Copy into a new draft</Button>
        )}
      </div>

      <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Items</h3>
      <div className="mb-4 space-y-2">
        {lines.map((l) => (
          <Card key={l.id}>
            <Card.Body>
              <div className="flex items-start justify-between gap-2">
                <div className="font-medium">{l.item_name}</div>
                <div className="text-sm text-muted">{l.unit}</div>
              </div>
              <div className="mt-1 grid grid-cols-3 gap-2 text-center text-sm">
                <div><div className="text-xs text-muted">Ordered</div><div className="font-bold">{fmtQty(l.quantity_ordered)}</div></div>
                <div><div className="text-xs text-muted">Received</div><div className="font-bold">{fmtQty(l.quantity_received)}</div></div>
                <div><div className="text-xs text-muted">Still due</div><div className="font-bold">{l.unavailable_reason ? '—' : fmtQty(stillDue(l))}</div></div>
              </div>
              {l.unavailable_reason && <div className="mt-1 text-sm text-warning">Unavailable: {l.unavailable_reason}</div>}
              {po.status === 'closed' && !l.unavailable_reason && stillDue(l) > 0 && <div className="mt-1 text-sm text-warning">{fmtQty(stillDue(l))} {l.unit} short</div>}
              {l.note && <div className="mt-1 text-sm text-muted">{l.note}</div>}
            </Card.Body>
          </Card>
        ))}
      </div>

      {receipts.length > 0 && (
        <>
          <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Receipts</h3>
          <div className="mb-4 space-y-2">
            {[...receipts].sort((a, b) => String(b.received_at).localeCompare(String(a.received_at))).map((r) => (
              <Card key={r.id}>
                <Card.Body>
                  <div className="text-sm">{when(r.received_at)} · {r.received_by?.name ?? '—'}{r.delivery_note ? ` · note ${r.delivery_note}` : ''}</div>
                  <div className="text-sm text-muted">
                    {r.lines.map((x) => { const l = lines.find((y) => y.id === x.line_id); return `${l?.item_name ?? 'Item'} ${fmtQty(x.quantity)} ${l?.unit ?? ''}`.trim() }).join(', ')}
                  </div>
                </Card.Body>
              </Card>
            ))}
          </div>
        </>
      )}

      {can(P.INVENTORY_PURCHASING_VIEW_HISTORY) && (
        <div className="mt-4">
          <Button size="sm" variant="outline-secondary" onClick={() => setShowHistory((s) => !s)}>{showHistory ? 'Hide history' : 'History'}</Button>
          {showHistory && <div className="mt-2"><History id={po.id} propertyId={propertyId} version={po.version} /></div>}
        </div>
      )}

      {dialog === 'approve' && <ApproveDialog order={po} own={own} onClose={() => setDialog(null)} onDone={(res) => { setDialog(null); apply(res) }} />}
      {dialog === 'receive' && <ReceiveDialog order={po} lines={lines} onClose={() => setDialog(null)} onReceived={(res) => { setDialog(null); apply(res) }} />}
      <ReasonModal show={dialog === 'reject'} title={`Reject ${poLabel(po)}`} confirmLabel="Reject" description="Why is this purchase order rejected?"
        onHide={() => setDialog(null)}
        onConfirm={async (reason) => { const res = await rejectOrder(po, reason); setDialog(null); notify(PO_NOTICES.rejected(po)); apply(res) }} />
      <ReasonModal show={dialog === 'cancel'} title={`Cancel ${poLabel(po)}`} confirmLabel="Cancel purchase order" description="Why is this purchase order cancelled? It stays on record."
        onHide={() => setDialog(null)}
        onConfirm={async (reason) => { const res = await cancelOrder(po, reason); setDialog(null); notify(PO_NOTICES.cancelled(po)); apply(res) }} />
      <ReasonModal show={dialog === 'close'} title={`Close ${poLabel(po)} short`} confirmLabel="Close short" description="Why will the rest not come? What is already received stays in stock."
        onHide={() => setDialog(null)}
        onConfirm={async (reason) => { const res = await closeOrder(po, reason); setDialog(null); notify(PO_NOTICES.closed(po)); apply(res) }} />
      <ReasonModal show={dialog === 'recall'} title={`Recall ${poLabel(po)}`} confirmLabel="Recall to draft" optional description="The purchase order goes back to a draft so you can change it."
        onHide={() => setDialog(null)}
        onConfirm={async (reason) => { const res = await recallOrder(po, reason); setDialog(null); notify(PO_NOTICES.recalled(po)); apply(res) }} />
    </div>
  )
}
