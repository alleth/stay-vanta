import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Card, Form, Modal } from '../ui'
import { SkeletonCards } from '../Skeleton'
import ReasonModal from '../ReasonModal'
import ConfigHistory from '../settings/ConfigHistory'
import { useAuth } from '../../context/AuthContext'
import { useSubmit } from '../../hooks/useSubmit'
import { P } from '../../auth/permissions'
import { suppliers as listSuppliers, createSupplier, updateSupplier, deleteSupplier } from '../../api/purchasing'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import { PO_NOTICES } from '../../utils/purchasing'

const EMPTY = { name: '', contact_person: '', phone: '', email: '', address: '', note: '', active: true }

/** Add or edit a supplier (inventory.supplier.manage; audited, so each edit ends with its history for Managers). */
export function SupplierDialog({ propertyId, supplier, onClose, onSaved }) {
  const { can } = useAuth()
  const [form, setForm] = useState(() => (supplier ? { ...EMPTY, ...supplier } : EMPTY))
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))
  const { run, busy, err } = useSubmit(async () => {
    const body = { name: form.name.trim(), contact_person: form.contact_person, phone: form.phone, email: form.email, address: form.address, note: form.note, active: form.active }
    const saved = supplier ? await updateSupplier(supplier.id, { ...body, version: supplier.version }) : await createSupplier(body, propertyId)
    onSaved(saved)
    return saved
  }, { notice: PO_NOTICES.supplierSaved })
  return (
    <Modal show onHide={busy ? undefined : onClose} centered scrollable locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>{supplier ? 'Edit supplier' : 'New supplier'}</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          {[['name', 'Name', true], ['contact_person', 'Contact person'], ['phone', 'Phone'], ['email', 'Email'], ['address', 'Address'], ['note', 'Note']].map(([k, label, req]) => (
            <Form.Group key={k} className="mb-3">
              <Form.Label htmlFor={`sup-${k}`}>{label}</Form.Label>
              <Form.Control id={`sup-${k}`} required={!!req} maxLength={200} value={form[k] ?? ''} onChange={set(k)} />
            </Form.Group>
          ))}
          <Form.Check id="sup-active" label="Active" checked={!!form.active} onChange={(e) => setForm((f) => ({ ...f, active: e.target.checked }))} />
          {supplier && can(P.SETTINGS_CHANGE_LOG_VIEW) && <div className="mt-4"><ConfigHistory entityType="supplier" entityId={supplier.id} propertyId={propertyId} /></div>}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Saving…" disabled={!form.name.trim()}>Save</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

// Suppliers list. A supplier with orders can be deactivated, not deleted (no Delete button for it).
export default function SuppliersPanel({ propertyId, onBack }) {
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const canManage = can(P.INVENTORY_SUPPLIER_MANAGE)
  const [rows, setRows] = useState(null)
  const [error, setError] = useState(null)
  const [edit, setEdit] = useState(null) // supplier | 'new'
  const [removing, setRemoving] = useState(null)
  const load = useCallback(async () => {
    try { setRows(await listSuppliers(propertyId)); setError(null) } catch (ex) { setError(describeError(ex, 'Could not load the suppliers.')) }
  }, [propertyId])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load()
  }, [load])
  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <Button size="sm" variant="outline-secondary" onClick={onBack}>← Purchase orders</Button>
        {canManage && <Button disabled={readOnly} onClick={() => setEdit('new')}>New supplier</Button>}
      </div>
      {error && <Alert variant="danger">{error}</Alert>}
      {!rows && !error && <SkeletonCards count={3} />}
      {rows && rows.length === 0 && <p className="text-muted">No suppliers yet.</p>}
      <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
        {(rows ?? []).map((s) => (
          <Card key={s.id}>
            <Card.Body>
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <div className="truncate text-lg font-bold">{s.name}</div>
                  {s.contact_person && <div className="text-sm text-muted">{s.contact_person}</div>}
                </div>
                <Badge bg={s.active ? 'success' : 'secondary'}>{s.active ? 'Active' : 'Inactive'}</Badge>
              </div>
              <div className="mt-2 text-sm">
                {s.phone && <div><a className="underline underline-offset-2" href={`tel:${s.phone}`}>{s.phone}</a></div>}
                {s.email && <div className="text-muted">{s.email}</div>}
              </div>
              <div className="mt-1 text-xs text-muted">{s.order_count ?? 0} purchase {s.order_count === 1 ? 'order' : 'orders'}</div>
              {canManage && (
                <div className="mt-3 flex flex-wrap gap-2">
                  <Button size="sm" variant="outline-secondary" disabled={readOnly} onClick={() => setEdit(s)}>Edit</Button>
                  {!s.order_count && <Button size="sm" variant="outline-danger" disabled={readOnly} onClick={() => setRemoving(s)}>Delete</Button>}
                </div>
              )}
            </Card.Body>
          </Card>
        ))}
      </div>
      {edit && <SupplierDialog propertyId={propertyId} supplier={edit === 'new' ? null : edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); load() }} />}
      <ReasonModal show={!!removing} title={`Delete ${removing?.name ?? 'supplier'}`} confirmLabel="Delete"
        description="The supplier is removed from the list. It stays on record."
        onHide={() => setRemoving(null)}
        onConfirm={async (reason) => { await deleteSupplier(removing.id, reason); setRemoving(null); notify(PO_NOTICES.supplierDeleted()); load() }} />
    </div>
  )
}
