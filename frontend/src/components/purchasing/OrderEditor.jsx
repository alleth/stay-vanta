import { useEffect, useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { SupplierDialog } from './SuppliersPanel'
import { useAuth } from '../../context/AuthContext'
import { useSubmit } from '../../hooks/useSubmit'
import { P } from '../../auth/permissions'
import { listItemsPage } from '../../api/inventory'
import { suppliers as listSuppliers, createOrder, saveOrder, submitOrder } from '../../api/purchasing'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import { PO_NOTICES, fmtQty } from '../../utils/purchasing'

const NUMBER = /^\d+(\.\d{1,2})?$|^\.\d{1,2}$/

// Pick an item to add: leaf items and parents that hold their own stock are orderable; deleted ones never appear.
function ItemPicker({ propertyId, taken, onAdd }) {
  const [q, setQ] = useState('')
  const [rows, setRows] = useState(null)
  useEffect(() => {
    const text = q.trim()
    if (text.length < 2) return undefined
    let active = true
    const t = setTimeout(() => {
      listItemsPage(propertyId, { q: text, limit: 8 }).then((d) => { if (active) setRows(d.items ?? []) }).catch(() => {})
    }, 300)
    return () => { active = false; clearTimeout(t) }
  }, [q, propertyId])
  const shown = q.trim().length < 2 ? null : rows
  return (
    <div className="mt-3">
      <Form.Label htmlFor="po-item-search">Add an item</Form.Label>
      <Form.Control id="po-item-search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Item name" />
      {shown && shown.length === 0 && <p className="mt-2 mb-0 text-sm text-muted">No item matches.</p>}
      <div className="mt-2 space-y-2">
        {(shown ?? []).map((it) => {
          const added = taken.has(it.id)
          const blocked = it.has_sub_items && !it.holds_own_stock
          return (
            <div key={it.id} className="flex items-center justify-between gap-2 rounded-lg border border-line px-3 py-2">
              <div className="min-w-0">
                <div className="truncate font-medium">{it.name}</div>
                <div className="text-xs text-muted">
                  {it.unit}{it.tracking_type === 'reusable' ? ' · Adds to owned and on the shelf' : ''}
                  {blocked ? ' · Order its sub-items' : ''}
                </div>
              </div>
              <Button size="sm" variant="outline-primary" disabled={added || blocked} onClick={() => { onAdd(it); setQ(''); setRows(null) }}>
                {added ? 'Already on this purchase order' : 'Add'}
              </Button>
            </div>
          )
        })}
      </div>
    </div>
  )
}

/**
 * Write or change a draft purchase order (inventory.purchasing.order). Quantities only; no price.
 * `lines` come from the API for an existing draft; `onSaved(order)` gets the saved order back.
 */
export default function OrderEditor({ propertyId, order = null, lines: startLines = [], approvalRequired = true, onClose, onSaved }) {
  const { can } = useAuth()
  const [supplierList, setSupplierList] = useState([])
  const [supplierId, setSupplierId] = useState(order?.supplier?.id ? String(order.supplier.id) : '')
  const [expectedOn, setExpectedOn] = useState(order?.expected_on ?? '')
  const [note, setNote] = useState(order?.note ?? '')
  const [lines, setLines] = useState(() => startLines.map((l) => ({ item_id: l.item_id, item_name: l.item_name, unit: l.unit, tracking_type: l.tracking_type, qty: fmtQty(l.quantity_ordered), note: l.note ?? '' })))
  const [newSupplier, setNewSupplier] = useState(false)
  const [loadError, setLoadError] = useState(null)
  useEffect(() => {
    let active = true
    listSuppliers(propertyId).then((s) => { if (active) setSupplierList(s) })
      .catch((ex) => { if (active) setLoadError(describeError(ex, 'Could not load the suppliers.')) })
    return () => { active = false }
  }, [propertyId])

  const taken = new Set(lines.map((l) => l.item_id))
  const bad = lines.some((l) => !NUMBER.test(String(l.qty).trim()) || Number(l.qty) <= 0)
  const canSave = supplierId !== '' && lines.length > 0 && !bad
  const patch = (id, p) => setLines((ls) => ls.map((l) => (l.item_id === id ? { ...l, ...p } : l)))

  const body = () => ({
    supplier_id: Number(supplierId),
    expected_on: expectedOn || null,
    note: note.trim() || null,
    lines: lines.map((l) => ({ item_id: l.item_id, quantity_ordered: Number(l.qty), note: l.note.trim() || null })),
  })
  const { run: saveDraft, busy: saving, err: saveErr } = useSubmit(async () => {
    const res = order ? await saveOrder(order, body()) : await createOrder(body(), propertyId)
    onSaved(res)
    return res
  }, { notice: (r) => (order ? PO_NOTICES.saved : PO_NOTICES.created)(r.purchase_order ?? r) })
  const { run: submit, busy: submitting, err: submitErr } = useSubmit(async () => {
    const saved = order ? await saveOrder(order, body()) : await createOrder(body(), propertyId)
    const o = saved.purchase_order ?? saved
    const res = await submitOrder(o)
    onSaved(res)
    return res.purchase_order ?? o
  }, { notice: PO_NOTICES.submitted })
  const busy = saving || submitting
  const [confirm, setConfirm] = useState(false)

  return (
    <div>
      <Button size="sm" variant="outline-secondary" className="mb-3" onClick={onClose} disabled={busy}>← Back</Button>
      <h2 className="mb-3 text-xl font-bold">{order ? 'Edit draft' : 'New purchase order'}</h2>
      {(saveErr || submitErr || loadError) && <Alert variant="danger">{saveErr || submitErr || loadError}</Alert>}
      <Form.Group className="mb-3">
        <Form.Label htmlFor="po-supplier">Supplier</Form.Label>
        <div className="flex gap-2">
          <Form.Select id="po-supplier" value={supplierId} onChange={(e) => setSupplierId(e.target.value)}>
            <option value="">Choose a supplier</option>
            {supplierList.filter((s) => s.active || String(s.id) === supplierId).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </Form.Select>
          {can(P.INVENTORY_SUPPLIER_MANAGE) && <Button variant="outline-secondary" onClick={() => setNewSupplier(true)}>New supplier</Button>}
        </div>
      </Form.Group>
      <Form.Group className="mb-3">
        <Form.Label htmlFor="po-expected">Expected date (optional)</Form.Label>
        <Form.Control id="po-expected" type="date" value={expectedOn ?? ''} onChange={(e) => setExpectedOn(e.target.value)} />
      </Form.Group>
      <Form.Group className="mb-3">
        <Form.Label htmlFor="po-note">Note (optional)</Form.Label>
        <Form.Control id="po-note" as="textarea" rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />
      </Form.Group>

      <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Items</h3>
      {lines.length === 0 && <p className="text-sm text-muted">No items yet. Search below to add one.</p>}
      <div className="space-y-2">
        {lines.map((l) => (
          <Card key={l.item_id}>
            <Card.Body>
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <div className="font-medium">{l.item_name}</div>
                  <div className="text-xs text-muted">{l.unit}{l.tracking_type === 'reusable' ? ' · Adds to owned and on the shelf' : ''}</div>
                </div>
                <Button size="sm" variant="outline-danger" onClick={() => setLines((ls) => ls.filter((x) => x.item_id !== l.item_id))}>Remove</Button>
              </div>
              <div className="mt-2 flex flex-wrap items-center gap-2">
                <Form.Control aria-label={`Quantity of ${l.item_name}`} inputMode="decimal" className="!w-28 !text-lg" value={l.qty}
                  onChange={(e) => patch(l.item_id, { qty: e.target.value })} />
                <span className="text-sm text-muted">{l.unit}</span>
              </div>
              {l.qty !== '' && (!NUMBER.test(String(l.qty).trim()) || Number(l.qty) <= 0) && (
                <div className="mt-1 text-sm text-danger" role="alert">Enter a quantity above 0, with at most two decimals.</div>
              )}
              <Form.Control aria-label={`Note for ${l.item_name}`} size="sm" className="mt-2" placeholder="Note (optional)" maxLength={200} value={l.note}
                onChange={(e) => patch(l.item_id, { note: e.target.value })} />
            </Card.Body>
          </Card>
        ))}
      </div>
      <ItemPicker propertyId={propertyId} taken={taken}
        onAdd={(it) => setLines((ls) => [...ls, { item_id: it.id, item_name: it.name, unit: it.unit, tracking_type: it.tracking_type, qty: '', note: '' }])} />

      <div className="mt-4 flex flex-wrap gap-2">
        <Button variant="outline-secondary" busy={saving} busyText="Saving…" disabled={!canSave || busy} onClick={saveDraft}>Save draft</Button>
        <Button disabled={!canSave || busy} onClick={() => setConfirm(true)}>Submit</Button>
      </div>
      {confirm && (
        <Alert variant="info" className="mt-3">
          <p className="mb-2">
            {approvalRequired
              ? 'You prepared this purchase order, so someone else will approve it. The lines cannot change once it is approved.'
              : 'Approval by someone else is switched off for this property. You may approve this purchase order yourself; it will be recorded as self-approved.'}
          </p>
          <div className="flex gap-2">
            <Button busy={submitting} busyText="Submitting…" onClick={submit}>Submit for approval</Button>
            <Button variant="secondary" disabled={busy} onClick={() => setConfirm(false)}>Back</Button>
          </div>
        </Alert>
      )}
      {newSupplier && <SupplierDialog propertyId={propertyId} onClose={() => setNewSupplier(false)}
        onSaved={(s) => { setNewSupplier(false); listSuppliers(propertyId).then(setSupplierList); if (s?.id) setSupplierId(String(s.id)); else notify(PO_NOTICES.supplierSaved(s ?? { name: 'supplier' })) }} />}
    </div>
  )
}
