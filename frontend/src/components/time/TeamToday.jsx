import { useCallback, useEffect, useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { ShiftFormModal } from './EntryForms'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { SkeletonTable } from '../Skeleton'
import { EntriesTable, EntryDialog } from './EntryParts'
import { timeStatus, timeEntries } from '../../api/time'
import { describeError } from '../../utils/apiError'
import { hotelDate } from '../../utils/hotelTime'

// Staff → Time → Today (staff.time.view_all): everyone's open shifts and today's
// finished ones, shifts open past the limit first. Read only; corrections arrive with the next slice.
export default function TeamToday({ propertyId }) {
  const [state, setState] = useState(null)
  const [error, setError] = useState(null)
  const [person, setPerson] = useState('')
  const [open, setOpen] = useState(null)
  const [adding, setAdding] = useState(false)
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)

  const load = useCallback(() => timeStatus(propertyId)
    .then((status) => {
      const today = hotelDate(status.now, status.timezone)
      return Promise.all([
        timeEntries(propertyId, { status: 'open', limit: 100 }),
        timeEntries(propertyId, { from: today, to: today, status: 'closed', limit: 100 }),
      ]).then(([openNow, todays]) => {
        const rows = [...openNow.time_entries, ...todays.time_entries]
          .filter((e, i, all) => all.findIndex((x) => x.id === e.id) === i)
          .sort((a, b) => Number(b.open_past_day) - Number(a.open_past_day) || b.clocked_in_at.localeCompare(a.clocked_in_at))
        setState({ rows, tz: status.timezone })
        setError(null)
      })
    })
    .catch((ex) => setError(describeError(ex, 'Could not load today’s shifts.'))), [propertyId])

  useEffect(() => { load() }, [load])

  if (error) return <Alert variant="danger">{error}</Alert>
  if (!state) return <SkeletonTable rows={4} />

  const people = [...new Map(state.rows.map((e) => [e.user_id, e.user_name])).entries()]
  const shown = person ? state.rows.filter((e) => String(e.user_id) === person) : state.rows
  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <Form.Select className="max-w-xs" value={person} onChange={(e) => setPerson(e.target.value)} aria-label="Person">
          <option value="">Everyone</option>
          {people.map(([id, name]) => <option key={id} value={id}>{name}</option>)}
        </Form.Select>
        {can(P.STAFF_TIME_CORRECT) && (
          <Button className="ml-auto" disabled={readOnly} onClick={() => setAdding(true)}>Add missed shift</Button>
        )}
        {can(P.STAFF_TIME_CORRECT) && readOnly && <span className="basis-full text-xs text-muted">Your subscription is read-only.</span>}
      </div>
      <Card>
        {shown.length === 0 ? (
          <Card.Body className="text-sm text-muted">Nobody has clocked in today.</Card.Body>
        ) : (
          <EntriesTable entries={shown} tz={state.tz} showPerson onOpen={setOpen} />
        )}
      </Card>
      {open && <EntryDialog entry={open} tz={state.tz} propertyId={propertyId} onHide={() => setOpen(null)} onChanged={load} />}
      {adding && <ShiftFormModal tz={state.tz} propertyId={propertyId} onHide={() => setAdding(false)} onDone={load} />}
    </div>
  )
}
