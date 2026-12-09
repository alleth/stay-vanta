import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Form, ListGroup, Modal } from '../ui'
import { Skeleton } from '../Skeleton'
import ReasonModal from '../ReasonModal'
import { useTaskAction } from '../../hooks/useTaskAction'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import {
  workOrder, workOrderAssignees, workOrderHistory, assignWorkOrder, startWorkOrder, completeWorkOrder,
  voidWorkOrder, reopenWorkOrder, linkServiceStatus,
} from '../../api/workOrders'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import { actorWithRole } from '../../utils/actors'
import { roomServiceLabel } from '../../utils/roles'
import { WO_NOTICES, WO_STATUS, WO_PRIORITY, STALE, woEventLabel, woPlace } from '../../utils/workOrders'

function History({ id, propertyId, version }) {
  const [events, setEvents] = useState(null)
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    workOrderHistory(id, propertyId).then((h) => { if (active) setEvents(h) })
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
            <span className="font-medium">{woEventLabel(e.event)}</span>
            <span className="ml-auto text-xs text-muted">{new Date(e.at).toLocaleString()}</span>
          </div>
          <div className="text-sm text-muted">{actorWithRole(e)}</div>
          {e.reason && <div className="text-sm">“{e.reason}”</div>}
        </ListGroup.Item>
      ))}
    </ListGroup>
  )
}

function AssignPicker({ propertyId, current, onPick, disabled }) {
  const [people, setPeople] = useState(null)
  const [who, setWho] = useState(current?.id ? String(current.id) : '')
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    workOrderAssignees(propertyId).then((p) => { if (active) setPeople(p) })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load who can do this work.')) })
    return () => { active = false }
  }, [propertyId])
  return (
    <div>
      {error && <Alert variant="danger">{error}</Alert>}
      <div className="flex gap-2">
        <Form.Select aria-label="Person" value={who} onChange={(e) => setWho(e.target.value)} disabled={!people || disabled}>
          <option value="">{people ? 'Choose a person' : 'Loading…'}</option>
          {(people ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </Form.Select>
        <Button disabled={!who || disabled} onClick={() => onPick(Number(who))}>Assign</Button>
      </div>
      {people?.length === 0 && <p className="mt-2 mb-0 text-sm text-muted">Nobody here holds the maintenance permission yet.</p>}
    </div>
  )
}

// Change the room's service status from a work order: its own reason, never part of Mark done.
function ServiceModal({ order, room, initial, onHide, onDone }) {
  const { can } = useAuth()
  const current = room?.service_status ?? 'in_service'
  const options = ['in_service', 'maintenance', 'out_of_service']
    .filter((s) => s !== current && (s !== 'out_of_service' || can(P.ROOMS_ROOM_REMOVE_FROM_SERVICE)))
  const [target, setTarget] = useState(options.includes(initial) ? initial : options[0])
  return (
    <ReasonModal show title={`Change status of room ${order.room_number}`} confirmLabel="Change status"
      description={`It is now ${roomServiceLabel(current).toLowerCase()}. This is separate from the work order, which stays as it is.`}
      optional={target === 'in_service'} onHide={onHide}
      onConfirm={async (reason) => { const o = await linkServiceStatus(order, target, reason); notify(WO_NOTICES.linked(o, target)); onDone(o) }}>
      <Form.Group className="mb-3">
        <Form.Label>New status</Form.Label>
        <Form.Select value={target} onChange={(e) => setTarget(e.target.value)}>
          {options.map((s) => <option key={s} value={s}>{roomServiceLabel(s)}</option>)}
        </Form.Select>
      </Form.Group>
    </ReasonModal>
  )
}

// One work order: details, the steps its permissions allow, the room-status change, and history.
export default function WorkOrderDialog({ initial, propertyId, rooms, readOnly, onHide, onChanged }) {
  const { can } = useAuth()
  const [order, setOrder] = useState(initial)
  const [reasonFor, setReasonFor] = useState(null) // 'void' | 'reopen'
  const [servicing, setServicing] = useState(null) // service_status to preselect
  const [assigning, setAssigning] = useState(false)
  const [error, setError] = useState(null)

  const reload = useCallback(async () => {
    try { setOrder(await workOrder(initial.id, propertyId)); setError(null) } catch (ex) { setError(describeError(ex, 'Could not reload the work order.')) }
    onChanged()
  }, [initial.id, propertyId, onChanged])
  const { busyId, act } = useTaskAction(reload, STALE)
  const busy = busyId === order.id
  const lock = readOnly || busy

  const canUpdate = can(P.ROOMS_WORKORDER_UPDATE)
  const canVoid = can(P.ROOMS_WORKORDER_VOID)
  const active = ['open', 'in_progress'].includes(order.status)
  const room = rooms?.find((r) => r.id === order.room_id)
  const roomState = room?.service_status ?? 'in_service'
  const canChangeRoom = canUpdate && can(P.ROOMS_ROOM_UPDATE_STATUS) && order.room_id && order.status !== 'void'
    && (roomState !== 'out_of_service' || can(P.ROOMS_ROOM_REMOVE_FROM_SERVICE))
  const st = WO_STATUS[order.status] ?? { label: order.status, bg: 'secondary' }
  const pr = WO_PRIORITY[order.priority] ?? WO_PRIORITY.normal

  return (
    <>
    <Modal show onHide={onHide} scrollable>
      <Modal.Header closeButton><Modal.Title>{woPlace(order)}: {order.title}</Modal.Title></Modal.Header>
      <Modal.Body>
        {error && <Alert variant="danger">{error}</Alert>}
        <div className="mb-3 flex flex-wrap gap-1">
          <Badge bg={st.bg}>{st.label}</Badge>
          <Badge bg={pr.bg}>{pr.label}</Badge>
        </div>
        {order.description && <p className="mb-3 whitespace-pre-line text-sm">{order.description}</p>}
        <p className="mb-3 text-sm text-muted">
          Reported by {order.reported_by?.name ?? '—'} · {order.assigned_to ? `with ${order.assigned_to.name}` : 'unassigned'}
          {order.completed_at && ` · done by ${order.completed_by?.name ?? '—'}`}
        </p>
        {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}

        <div className="mb-3 flex flex-wrap gap-2">
          {canUpdate && order.status === 'open' && (
            <Button busy={busy} busyText="Working…" disabled={lock} onClick={() => act(order, () => startWorkOrder(order), WO_NOTICES.started)}>Start</Button>
          )}
          {canUpdate && active && (
            <Button busy={busy && order.status === 'in_progress'} busyText="Working…" disabled={lock}
              variant={order.status === 'in_progress' ? 'primary' : 'outline-secondary'}
              onClick={() => act(order, () => completeWorkOrder(order), WO_NOTICES.completed)}>Mark done</Button>
          )}
          {canUpdate && active && <Button variant="outline-secondary" disabled={lock} onClick={() => setAssigning((a) => !a)}>Assign</Button>}
          {canVoid && order.status === 'done' && <Button variant="outline-secondary" disabled={lock} onClick={() => setReasonFor('reopen')}>Reopen</Button>}
          {canVoid && order.status === 'void' && <Button variant="outline-secondary" disabled={lock} onClick={() => setReasonFor('reopen')}>Reopen</Button>}
          {canVoid && active && <Button variant="outline-danger" disabled={lock} onClick={() => setReasonFor('void')}>Void</Button>}
        </div>
        {assigning && active && (
          <div className="mb-3">
            <AssignPicker propertyId={propertyId} current={order.assigned_to} disabled={lock}
              onPick={(id) => { setAssigning(false); act(order, () => assignWorkOrder(order, id), (r) => WO_NOTICES.assigned(r)) }} />
          </div>
        )}

        {order.room_id && order.status !== 'void' && (
          <div className="mb-3 rounded-md border border-line p-3">
            <div className="mb-2 text-sm">
              {order.status === 'done' && roomState !== 'in_service'
                ? `Room ${order.room_number} is still ${roomServiceLabel(roomState).toLowerCase()}. Return it to service?`
                : `Room ${order.room_number} is ${room ? roomServiceLabel(roomState).toLowerCase() : '…'}.`}
            </div>
            {canChangeRoom ? (
              <Button size="sm" variant="outline-secondary" disabled={lock || !room}
                onClick={() => setServicing(roomState !== 'in_service' ? 'in_service' : 'maintenance')}>Change room status</Button>
            ) : (
              roomState !== 'in_service' && <div className="text-sm text-muted">A Manager returns the room to service.</div>
            )}
          </div>
        )}

        {can(P.ROOMS_WORKORDER_VIEW_HISTORY) && (
          <>
            <h3 className="mb-1 mt-4 text-sm font-semibold uppercase tracking-[0.04em] text-muted">History</h3>
            <History id={order.id} propertyId={propertyId} version={order.version} />
          </>
        )}
      </Modal.Body>
      <Modal.Footer><Button variant="secondary" onClick={onHide}>Close</Button></Modal.Footer>
    </Modal>

      <ReasonModal show={reasonFor === 'void'} title={`Void work order: ${order.title}`} confirmLabel="Void work order"
        description="This work does not need doing after all. The work order stays on record." onHide={() => setReasonFor(null)}
        onConfirm={async (reason) => { const o = await voidWorkOrder(order, reason); notify(WO_NOTICES.voided(o)); setOrder(o); setReasonFor(null); onChanged() }} />
      <ReasonModal show={reasonFor === 'reopen'} title={`Reopen work order: ${order.title}`} confirmLabel="Reopen"
        description="Why does this work need doing again?" onHide={() => setReasonFor(null)}
        onConfirm={async (reason) => { const o = await reopenWorkOrder(order, reason); notify(WO_NOTICES.reopened(o)); setOrder(o); setReasonFor(null); onChanged() }} />
      {servicing && (
        <ServiceModal order={order} room={room} initial={servicing} onHide={() => setServicing(null)}
          onDone={(o) => { setOrder(o); setServicing(null); onChanged() }} />
      )}
    </>
  )
}
