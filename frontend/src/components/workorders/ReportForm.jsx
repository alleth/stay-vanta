import { useState } from 'react'
import { Alert, Button, Form, Modal } from '../ui'
import { useSubmit } from '../../hooks/useSubmit'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { reportWorkOrder, linkServiceStatus } from '../../api/workOrders'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import { WO_NOTICES } from '../../utils/workOrders'

const MIN_REASON = 5

// Report a problem. "Takes the room out of service" shows only to someone who may change a room's
// service status; it asks that change's own reason and never happens without it.
export default function ReportForm({ propertyId, rooms, onHide, onSaved }) {
  const { can } = useAuth()
  const canService = can(P.ROOMS_WORKORDER_UPDATE) && can(P.ROOMS_ROOM_UPDATE_STATUS)
  const [roomId, setRoomId] = useState('')
  const [location, setLocation] = useState('')
  const [title, setTitle] = useState('')
  const [description, setDescription] = useState('')
  const [priority, setPriority] = useState('normal')
  const [takeOut, setTakeOut] = useState(false)
  const [target, setTarget] = useState('maintenance')
  const [reason, setReason] = useState('')

  const { run, busy, err } = useSubmit(async () => {
    const body = { title: title.trim(), priority, ...(description.trim() ? { description: description.trim() } : {}) }
    if (roomId) body.room_id = Number(roomId)
    else body.location = location.trim()
    let order = await reportWorkOrder(body, propertyId)
    notify(WO_NOTICES.reported(order))
    if (roomId && takeOut) {
      try {
        order = await linkServiceStatus(order, target, reason.trim())
        notify(WO_NOTICES.linked(order, target))
      } catch (ex) {
        const e = describeError(ex, 'That did not work.')
        notify({ kind: 'error', text: `The work order was saved, but the room status was not changed: ${e.message} Open the work order to try again.`, requestId: e.requestId })
      }
    }
    onSaved()
    onHide()
    return order
  })

  const needsReason = roomId && takeOut
  return (
    <Modal show onHide={() => !busy && onHide()} locked={busy} scrollable>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Report a problem</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <Form.Group className="mb-3">
            <Form.Label htmlFor="wo-room">Room</Form.Label>
            <Form.Select id="wo-room" value={roomId} onChange={(e) => { setRoomId(e.target.value); setTakeOut(false) }} disabled={!rooms}>
              <option value="">{rooms ? 'Common area (no room)' : 'Loading rooms…'}</option>
              {(rooms ?? []).map((r) => <option key={r.id} value={r.id}>Room {r.room_number}</option>)}
            </Form.Select>
          </Form.Group>
          {!roomId && (
            <Form.Group className="mb-3">
              <Form.Label htmlFor="wo-where">Where</Form.Label>
              <Form.Control id="wo-where" required maxLength={120} value={location} onChange={(e) => setLocation(e.target.value)} placeholder="e.g. Lobby restroom" />
            </Form.Group>
          )}
          <Form.Group className="mb-3">
            <Form.Label htmlFor="wo-issue">Issue</Form.Label>
            <Form.Control id="wo-issue" required maxLength={160} value={title} onChange={(e) => setTitle(e.target.value)} placeholder="e.g. Air conditioner leaking" />
          </Form.Group>
          <Form.Group className="mb-3">
            <Form.Label htmlFor="wo-details">Details (optional)</Form.Label>
            <Form.Control id="wo-details" as="textarea" rows={3} maxLength={1000} value={description} onChange={(e) => setDescription(e.target.value)} />
          </Form.Group>
          <Form.Group className="mb-3">
            <Form.Label htmlFor="wo-priority">Priority</Form.Label>
            <Form.Select id="wo-priority" value={priority} onChange={(e) => setPriority(e.target.value)}>
              <option value="low">Low</option>
              <option value="normal">Normal</option>
              <option value="urgent">Urgent</option>
            </Form.Select>
          </Form.Group>
          {canService && roomId && (
            <div className="rounded-md border border-line p-3">
              <Form.Check id="wo-take-out" label="Takes the room out of service" checked={takeOut} onChange={(e) => setTakeOut(e.target.checked)} />
              {takeOut && (
                <div className="mt-3">
                  <Form.Select aria-label="Service status" className="mb-3" value={target} onChange={(e) => setTarget(e.target.value)}>
                    <option value="maintenance">Maintenance</option>
                    {can(P.ROOMS_ROOM_REMOVE_FROM_SERVICE) && <option value="out_of_service">Out of service</option>}
                  </Form.Select>
                  <Form.Label htmlFor="wo-why">Why does the room come out of service?</Form.Label>
                  <Form.Control id="wo-why" as="textarea" rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
                  <Form.Text>Saved with the room&apos;s status change and can&apos;t be edited later.</Form.Text>
                </div>
              )}
            </div>
          )}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onHide} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Saving…"
            disabled={!title.trim() || (!roomId && !location.trim()) || (needsReason && reason.trim().length < MIN_REASON)}>
            Report
          </Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}
