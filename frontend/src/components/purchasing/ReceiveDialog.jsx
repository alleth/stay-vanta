import { useRef, useState } from 'react'
import { Alert, Button, Card, Form, Modal } from '../ui'
import { useSubmit } from '../../hooks/useSubmit'
import { receiveOrder } from '../../api/purchasing'
import { newRequestKey } from '../../utils/requestKeys'
import { notify } from '../../utils/notify'
import { OVER_RECEIPT, PO_NOTICES, fmtQty, stillDue } from '../../utils/purchasing'

const NUMBER = /^\d+(\.\d{1,2})?$|^\.\d{1,2}$/
const MIN_WHY = 5

/**
 * Receive stock against an approved purchase order (inventory.purchasing.receive). Phone-friendly: a card per line still due, a
 * box for what arrived now (empty means 0), "All still due", and Unavailable with a reason. The dialog makes one request key when
 * it opens and reuses it for a retry, so a double tap never stocks twice (a repeat answers with the stored result).
 */
export default function ReceiveDialog({ order, lines, onClose, onReceived }) {
  const key = useRef(newRequestKey())
  const open = lines.filter((l) => stillDue(l) > 0 && !l.unavailable_reason)
  const [qty, setQty] = useState({})
  const [unavail, setUnavail] = useState({}) // line id -> reason (string) when marked
  const [delivery, setDelivery] = useState('')
  const [note, setNote] = useState('')

  const due = (l) => stillDue(l)
  const entered = (l) => {
    const t = String(qty[l.id] ?? '').trim()
    return t === '' ? 0 : NUMBER.test(t) ? Number(t) : NaN
  }
  const lineError = (l) => {
    if (unavail[l.id] !== undefined) return unavail[l.id].trim().length < MIN_WHY ? 'Say why this cannot be received.' : null
    const n = entered(l)
    if (Number.isNaN(n)) return 'Enter a number, for example 12 or 2.5.'
    if (n > due(l) + 1e-9) return OVER_RECEIPT(fmtQty(due(l)), l.unit)
    return null
  }
  const anyQty = open.some((l) => unavail[l.id] === undefined && entered(l) > 0)
  const invalid = open.some((l) => lineError(l))
  const unavailableMarked = open.filter((l) => unavail[l.id] !== undefined)

  const { run, busy, err } = useSubmit(async () => {
    const body = {
      key: key.current,
      delivery_note: delivery.trim() || undefined,
      note: note.trim() || undefined,
      lines: open.map((l) => (unavail[l.id] !== undefined
        ? { line_id: l.id, quantity: 0, unavailable_reason: unavail[l.id].trim() }
        : { line_id: l.id, quantity: entered(l) })),
    }
    const res = await receiveOrder(order, body)
    if (res.repeat) notify(PO_NOTICES.repeat())
    onReceived(res)
    return { res, n: body.lines.filter((x) => x.quantity > 0).length }
  }, { notice: (r) => (r.res.repeat ? null : PO_NOTICES.received(r.n)) })

  const receiving = open.filter((l) => unavail[l.id] === undefined && entered(l) > 0)
  return (
    <Modal show onHide={busy ? undefined : onClose} centered scrollable locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Receive stock</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}<div className="mt-1 text-xs">Nothing was received unless it says so above. You can try again.</div></Alert>}
          {open.length === 0 && <p className="mb-0 text-muted">Nothing is still due.</p>}
          <div className="space-y-3">
            {open.map((l) => {
              const e = lineError(l)
              const un = unavail[l.id] !== undefined
              const n = entered(l)
              return (
                <Card key={l.id}>
                  <Card.Body>
                    <div className="font-medium">{l.item_name}</div>
                    <div className="text-sm text-muted">Ordered {fmtQty(l.quantity_ordered)} · Received {fmtQty(l.quantity_received)} · Still due {fmtQty(due(l))} {l.unit}</div>
                    {!un && (
                      <div className="mt-2 flex flex-wrap items-center gap-2">
                        <Form.Control aria-label={`Arrived now: ${l.item_name}`} inputMode="decimal" className="!w-28 !text-lg" placeholder="0"
                          value={qty[l.id] ?? ''} onChange={(ev) => setQty((s) => ({ ...s, [l.id]: ev.target.value }))} />
                        <Button size="sm" variant="outline-secondary" onClick={() => setQty((s) => ({ ...s, [l.id]: String(fmtQty(due(l))) }))}>All still due</Button>
                      </div>
                    )}
                    {!un && n > 0 && !Number.isNaN(n) && <div className="mt-1 text-xs text-muted">Still due after this receipt: {fmtQty(Math.max(0, due(l) - n))}</div>}
                    {un && (
                      <Form.Control aria-label={`Why ${l.item_name} cannot be received`} className="mt-2" placeholder="Why can’t this be received?" maxLength={200}
                        value={unavail[l.id]} onChange={(ev) => setUnavail((s) => ({ ...s, [l.id]: ev.target.value }))} />
                    )}
                    {l.item_deleted && <div className="mt-2">
                      <Button size="sm" variant="outline-secondary"
                        onClick={() => setUnavail((s) => { const c = { ...s }; if (un) delete c[l.id]; else c[l.id] = ''; return c })}>
                        {un ? 'It can be received' : 'Unavailable'}
                      </Button>
                    </div>}
                    {e && (qty[l.id] || un) && <div className="mt-1 text-sm text-danger" role="alert">{e}</div>}
                  </Card.Body>
                </Card>
              )
            })}
          </div>
          <Form.Group className="mt-3">
            <Form.Label htmlFor="po-delivery">Delivery note (optional)</Form.Label>
            <Form.Control id="po-delivery" maxLength={100} value={delivery} onChange={(e) => setDelivery(e.target.value)} />
          </Form.Group>
          <Form.Group className="mt-3">
            <Form.Label htmlFor="po-receive-note">Note (optional)</Form.Label>
            <Form.Control id="po-receive-note" maxLength={300} value={note} onChange={(e) => setNote(e.target.value)} />
          </Form.Group>
          {receiving.length > 0 && (
            <p className="mt-3 mb-0 text-sm">
              Receiving {receiving.length} {receiving.length === 1 ? 'line' : 'lines'}: {receiving.map((l) => `${l.item_name} ${fmtQty(entered(l))} ${l.unit ?? ''}`.trim()).join(', ')}. This adds stock.
            </p>
          )}
          {unavailableMarked.length > 0 && !anyQty && <p className="mt-2 mb-0 text-sm text-muted">Enter a quantity for at least one line to receive.</p>}
          {unavailableMarked.length > 0 && <p className="mt-2 mb-0 text-sm text-muted">{unavailableMarked.length} marked unavailable; they count as short if the purchase order is closed.</p>}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Receiving…" disabled={invalid || !anyQty}>Receive</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}
