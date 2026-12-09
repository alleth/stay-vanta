import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, ButtonGroup, Card } from '../ui'
import { SkeletonCards } from '../Skeleton'
import ReportForm from './ReportForm'
import WorkOrderDialog from './WorkOrderDialog'
import { useTaskAction } from '../../hooks/useTaskAction'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { workOrders, startWorkOrder, completeWorkOrder } from '../../api/workOrders'
import { listRooms } from '../../api/frontdesk'
import { describeError } from '../../utils/apiError'
import { ageText } from '../../utils/housekeeping'
import { WO_NOTICES, WO_STATUS, WO_PRIORITY, STALE, woPlace } from '../../utils/workOrders'

function OrderCard({ order, busyId, readOnly, nowMs, onOpen, onAct }) {
  const { user, can } = useAuth()
  const busy = busyId === order.id
  const lock = readOnly || (busyId && !busy)
  const mine = order.assigned_to?.id === user?.id
  const st = WO_STATUS[order.status] ?? { label: order.status, bg: 'secondary' }
  const pr = WO_PRIORITY[order.priority] ?? WO_PRIORITY.normal
  const canUpdate = can(P.ROOMS_WORKORDER_UPDATE)
  return (
    <Card>
      <Card.Body>
        <div className="flex items-start justify-between gap-2">
          <div className="min-w-0">
            <div className="truncate text-xl font-bold leading-tight">{woPlace(order)}</div>
            <div className="mt-1 text-sm">{order.title}</div>
          </div>
          <div className="flex shrink-0 flex-wrap justify-end gap-1">
            {order.priority === 'urgent' && <Badge bg={pr.bg}>{pr.label}</Badge>}
            <Badge bg={st.bg}>{st.label}</Badge>
          </div>
        </div>
        <div className="mt-2 text-sm text-muted">
          {order.reported_by?.name ?? '—'} · {order.assigned_to ? `with ${order.assigned_to.name}` : 'unassigned'} · {ageText(order.created, nowMs)} ago
        </div>
        <div className="mt-3 flex flex-wrap items-center gap-2">
          {canUpdate && order.status === 'open' && (!order.assigned_to || mine) && (
            <Button busy={busy} busyText="Working…" disabled={lock} onClick={() => onAct(order, () => startWorkOrder(order), WO_NOTICES.started)}>Start</Button>
          )}
          {canUpdate && order.status === 'in_progress' && (
            <Button busy={busy} busyText="Working…" disabled={lock} onClick={() => onAct(order, () => completeWorkOrder(order), WO_NOTICES.completed)}>Mark done</Button>
          )}
          <Button size="sm" variant="outline-secondary" disabled={busy} onClick={() => onOpen(order)}>Details</Button>
        </div>
      </Card.Body>
    </Card>
  )
}

const CHIPS = [['active', 'Active'], ['open', 'Open'], ['in_progress', 'In progress'], ['done', 'Done'], ['void', 'Void']]

// Front Desk → Work orders (Rooms R2): repairs and requests. Mark done never touches the room;
// the room's status changes only through its own, separate action in the dialog.
export default function WorkOrdersTab({ propertyId }) {
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const [status, setStatus] = useState('active')
  const [scope, setScope] = useState(can(P.ROOMS_WORKORDER_UPDATE) ? 'me' : 'all')
  const [items, setItems] = useState(null)
  const [meta, setMeta] = useState({ counts: null, total: 0, page: 1 })
  const [nowMs, setNowMs] = useState(0)
  const [error, setError] = useState(null)
  const [rooms, setRooms] = useState(null)
  const [reporting, setReporting] = useState(false)
  const [openOrder, setOpenOrder] = useState(null)
  const [more, setMore] = useState(false)

  const fetchPage = useCallback((page) => {
    const params = { status, page }
    if (scope !== 'all') params.assigned_to = scope
    return workOrders(propertyId, params)
  }, [propertyId, status, scope])

  const load = useCallback(() => fetchPage(1)
    .then((r) => { setItems(r.work_orders); setMeta({ counts: r.counts, total: r.total, page: 1 }); setNowMs(Date.now()); setError(null) })
    .catch((ex) => setError(describeError(ex, 'Could not load the work orders.'))), [fetchPage])
  useEffect(() => { load() }, [load])

  const loadRooms = useCallback(() => {
    listRooms(propertyId).then(setRooms).catch(() => setRooms(null))
  }, [propertyId])
  useEffect(() => { loadRooms() }, [loadRooms])

  const showMore = async () => {
    setMore(true)
    try {
      const r = await fetchPage(meta.page + 1)
      setItems((prev) => [...prev, ...r.work_orders]); setMeta((m) => ({ ...m, page: m.page + 1, total: r.total }))
    } catch (ex) { setError(describeError(ex, 'Could not load more.')) } finally { setMore(false) }
  }

  const { busyId, act } = useTaskAction(load, STALE)
  const changed = useCallback(() => { load(); loadRooms() }, [load, loadRooms])

  if (error && !items) return <Alert variant="danger">{error}</Alert>
  if (!items) return <SkeletonCards count={3} />
  const c = meta.counts
  const countOf = { active: c.open + c.in_progress, open: c.open, in_progress: c.in_progress, done: c.done, void: c.void }
  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <ButtonGroup>
          {[['me', 'Mine'], ['unassigned', 'Unassigned'], ['all', 'All']].map(([k, l]) => (
            <Button key={k} size="sm" variant={scope === k ? 'secondary' : 'outline-secondary'} onClick={() => setScope(k)}>{l}</Button>
          ))}
        </ButtonGroup>
        {can(P.ROOMS_WORKORDER_REPORT) && !readOnly && <Button onClick={() => setReporting(true)}>Report a problem</Button>}
      </div>
      <div className="mb-3 flex flex-wrap gap-1">
        {CHIPS.map(([k, l]) => (
          <Button key={k} size="sm" variant={status === k ? 'secondary' : 'outline-secondary'} onClick={() => setStatus(k)}>
            {l} ({countOf[k]})
          </Button>
        ))}
      </div>
      {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}
      {error && <Alert variant="danger">{error}</Alert>}
      {items.length === 0 ? (
        <p className="py-6 text-center text-sm"><span aria-hidden className="mr-1.5 text-emerald-700 dark:text-emerald-400">✓</span>
          {status === 'active' ? 'No open work orders.' : 'Nothing here.'}</p>
      ) : (
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
          {items.map((o) => (
            <OrderCard key={o.id} order={o} busyId={busyId} readOnly={readOnly} nowMs={nowMs} onOpen={setOpenOrder} onAct={act} />
          ))}
        </div>
      )}
      {items.length < meta.total && (
        <div className="mt-3 text-center">
          <Button variant="outline-secondary" busy={more} busyText="Loading…" onClick={showMore}>Show more</Button>
        </div>
      )}
      {reporting && <ReportForm propertyId={propertyId} rooms={rooms} onHide={() => setReporting(false)} onSaved={changed} />}
      {openOrder && (
        <WorkOrderDialog key={openOrder.id} initial={openOrder} propertyId={propertyId} rooms={rooms} readOnly={readOnly}
          onHide={() => setOpenOrder(null)} onChanged={changed} />
      )}
    </div>
  )
}
