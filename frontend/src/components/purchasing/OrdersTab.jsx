import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Card, Form } from '../ui'
import { SkeletonCards } from '../Skeleton'
import OrderView from './OrderView'
import OrderEditor from './OrderEditor'
import SuppliersPanel from './SuppliersPanel'
import PurchasingSwitch from './PurchasingSwitch'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { purchaseOrders, suppliers as listSuppliers, purchasingSettings } from '../../api/purchasing'
import { describeError } from '../../utils/apiError'
import { ORDER_CHIPS, ORDER_STATUS, poLabel } from '../../utils/purchasing'

const day = (s) => (s ? new Date(`${s}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : '')
const OPEN = ['draft', 'submitted', 'approved']

function OrderCard({ order, onOpen, nowMs }) {
  const st = ORDER_STATUS[order.status] ?? { label: order.status, bg: 'secondary' }
  const overdue = order.status === 'approved' && order.expected_on && nowMs && Date.parse(`${order.expected_on}T23:59:59`) < nowMs
  return (
    <Card>
      <Card.Body>
        <div className="flex items-start justify-between gap-2">
          <div className="min-w-0">
            <div className="truncate text-lg font-bold leading-tight">{poLabel(order)}</div>
            <div className="mt-1 text-sm">{order.supplier?.name}</div>
          </div>
          <div className="flex shrink-0 flex-wrap justify-end gap-1">
            {order.self_approved === true && <Badge bg="warning">Self-approved</Badge>}
            <Badge bg={st.bg}>{st.label}</Badge>
          </div>
        </div>
        <div className="mt-2 text-sm text-muted">
          {order.expected_on ? <span className={overdue ? 'text-warning' : ''}>{overdue ? 'Overdue, was due' : 'Due'} {day(order.expected_on)} · </span> : ''}
          {order.lines_total} {order.lines_total === 1 ? 'line' : 'lines'}
          {order.status === 'approved' ? ` · ${order.lines_received ?? 0} of ${order.lines_total} fully received` : ''}
          {' · '}by {order.created_by?.name ?? '—'}
        </div>
        <div className="mt-3"><Button size="sm" variant="outline-secondary" onClick={() => onOpen(order.id)}>Open</Button></div>
      </Card.Body>
    </Card>
  )
}

// Inventory → Orders: the purchase order list, one order, a new draft, and the suppliers.
export default function OrdersTab({ propertyId, initialStatus = null }) {
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const canOrder = can(P.INVENTORY_PURCHASING_ORDER)
  const [screen, setScreen] = useState('list') // list | suppliers | new | {id}
  const [chip, setChip] = useState(ORDER_CHIPS.some(([k]) => k === initialStatus) ? initialStatus : 'open')
  const [supplierId, setSupplierId] = useState('')
  const [suppliersList, setSuppliersList] = useState([])
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [approvalRequired, setApprovalRequired] = useState(true)
  const [nowMs, setNowMs] = useState(0)

  const load = useCallback(async () => {
    try {
      const params = chip === 'open' ? { status: 'all', open: 1 } : { status: chip }
      if (supplierId) params.supplier_id = supplierId
      const first = await purchaseOrders(propertyId, params)
      // Pages 2.. are fetched until every order of the filter is in (a hotel's list is short).
      let rows = first.purchase_orders ?? []
      for (let p = 2; rows.length < (first.total ?? 0) && p <= 20; p += 1) {
        const more = await purchaseOrders(propertyId, { ...params, page: p })
        if (!(more.purchase_orders ?? []).length) break
        rows = [...rows, ...more.purchase_orders]
      }
      setData({ ...first, purchase_orders: rows })
      setNowMs(Date.now())
      setError(null)
    } catch (ex) { setError(describeError(ex, 'Could not load the purchase orders.')) }
  }, [propertyId, chip, supplierId])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load()
  }, [load])
  useEffect(() => {
    let active = true
    listSuppliers(propertyId).then((s) => { if (active) setSuppliersList(s) }).catch(() => {})
    purchasingSettings(propertyId).then((s) => { if (active) setApprovalRequired(s.approval_required) }).catch(() => {})
    return () => { active = false }
  }, [propertyId])

  if (screen === 'suppliers') return <SuppliersPanel propertyId={propertyId} onBack={() => setScreen('list')} />
  if (screen === 'new') {
    return <OrderEditor propertyId={propertyId} approvalRequired={approvalRequired} onClose={() => setScreen('list')}
      onSaved={(res) => { const id = res?.purchase_order?.id ?? res?.id; setScreen(id ? { id } : 'list'); load() }} />
  }
  if (typeof screen === 'object') {
    return <OrderView id={screen.id} propertyId={propertyId} readOnly={readOnly} approvalRequired={approvalRequired}
      onBack={() => { setScreen('list'); load() }} onOpen={(nid) => nid && setScreen({ id: nid })} />
  }

  const all = data?.purchase_orders ?? []
  const orders = chip === 'open' ? all.filter((o) => OPEN.includes(o.status)) : all
  const counts = data?.counts_by_status ?? {}
  return (
    <div>
      {error && <Alert variant="danger">{error}</Alert>}
      {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}
      <div className="mb-4 flex flex-wrap items-center gap-2">
        {canOrder && <Button disabled={readOnly} onClick={() => setScreen('new')}>New purchase order</Button>}
        <Button variant="outline-secondary" onClick={() => setScreen('suppliers')}>Suppliers</Button>
        <Form.Select aria-label="Supplier" className="!w-48" value={supplierId} onChange={(e) => setSupplierId(e.target.value)}>
          <option value="">All suppliers</option>
          {suppliersList.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </Form.Select>
      </div>
      <div className="mb-4 flex flex-wrap gap-2">
        {ORDER_CHIPS.map(([k, l]) => (
          <Button key={k} size="sm" variant={chip === k ? 'secondary' : 'outline-secondary'} onClick={() => setChip(k)}>
            {l}{counts[k] !== undefined && k !== 'all' && k !== 'open' ? ` (${counts[k]})` : ''}
          </Button>
        ))}
      </div>
      {!data && !error && <SkeletonCards count={3} />}
      {data && orders.length === 0 && <p className="text-muted">No purchase orders yet.</p>}
      <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
        {orders.map((o) => <OrderCard key={o.id} order={o} nowMs={nowMs} onOpen={(id) => setScreen({ id })} />)}
      </div>
      {can(P.INVENTORY_PURCHASING_VIEW) && <PurchasingSwitch propertyId={propertyId} canEdit={can(P.INVENTORY_PURCHASING_CONFIGURE) && !readOnly} />}
    </div>
  )
}
