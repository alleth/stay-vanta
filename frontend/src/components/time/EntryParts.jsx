import { useEffect, useState } from 'react'
import { Alert, Badge, Button, Modal, Table } from '../ui'
import { Skeleton } from '../Skeleton'
import { timeEntryHistory } from '../../api/time'
import { describeError } from '../../utils/apiError'
import { formatClock, formatDay, formatMinutes } from '../../utils/hotelTime'
import { eventAt, timeEventLabel } from '../../utils/timeEvents'

export function EntryFlags({ entry }) {
  return (
    <div className="flex flex-wrap gap-1">
      {entry.status === 'open' && <Badge bg="info">Open</Badge>}
      {entry.open_past_day && <Badge bg="danger">Open past day</Badge>}
      {entry.origin === 'manager' && <Badge bg="secondary">Added by manager</Badge>}
      {entry.status === 'voided' && <Badge bg="secondary">Voided</Badge>}
    </div>
  )
}

const liveBreaks = (entry) => (entry.breaks ?? []).filter((b) => !b.voided)

// Day | In | Out | Breaks | Worked | Flags; a row opens the entry. `showPerson` adds a Person column.
export function EntriesTable({ entries, tz, showPerson = false, onOpen }) {
  return (
    <div className="overflow-x-auto">
      <Table hover>
        <thead>
          <tr>
            <th>Day</th>
            {showPerson && <th>Person</th>}
            <th>In</th><th>Out</th><th>Breaks</th><th>Worked</th><th>Flags</th>
          </tr>
        </thead>
        <tbody>
          {entries.map((e) => (
            <tr key={e.id} className="cursor-pointer" onClick={() => onOpen(e)}>
              <td>{formatDay(e.business_date)}</td>
              {showPerson && <td>{e.user_name}</td>}
              <td>{formatClock(e.clocked_in_at, tz)}</td>
              <td>{e.clocked_out_at ? formatClock(e.clocked_out_at, tz) : '—'}</td>
              <td>{liveBreaks(e).length}</td>
              <td>{formatMinutes(e.minutes?.worked)}</td>
              <td><EntryFlags entry={e} /></td>
            </tr>
          ))}
        </tbody>
      </Table>
    </div>
  )
}

// One shift, read only: times, each break, the minutes arithmetic and its history.
export function EntryDialog({ entry, tz, propertyId, onHide }) {
  const [history, setHistory] = useState(null)
  const [error, setError] = useState(null)

  useEffect(() => {
    let active = true
    timeEntryHistory(entry.id, propertyId)
      .then((h) => { if (active) setHistory(h) })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load the history.')) })
    return () => { active = false }
  }, [entry.id, propertyId])

  const m = entry.minutes ?? {}
  return (
    <Modal show onHide={onHide} centered>
      <Modal.Header closeButton><Modal.Title>{entry.user_name} · {formatDay(entry.business_date)}</Modal.Title></Modal.Header>
      <Modal.Body className="max-h-[70vh] overflow-y-auto">
        <div className="mb-3"><EntryFlags entry={entry} /></div>
        <dl className="mb-4 grid grid-cols-2 gap-y-1 text-sm">
          <dt className="text-muted">In</dt><dd>{formatClock(entry.clocked_in_at, tz)}</dd>
          <dt className="text-muted">Out</dt><dd>{entry.clocked_out_at ? formatClock(entry.clocked_out_at, tz) : 'Still open'}</dd>
          <dt className="text-muted">Elapsed</dt><dd>{formatMinutes(m.elapsed)}</dd>
          <dt className="text-muted">Unpaid breaks</dt><dd>− {formatMinutes(m.unpaid_break)}</dd>
          <dt className="font-semibold">Worked</dt><dd className="font-semibold">{formatMinutes(m.worked)}</dd>
        </dl>
        <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Breaks</h3>
        {liveBreaks(entry).length === 0 ? (
          <p className="mb-4 text-sm text-muted">No breaks.</p>
        ) : (
          <ul className="mb-4 space-y-1 text-sm">
            {liveBreaks(entry).map((b) => (
              <li key={b.id}>
                {formatClock(b.started_at, tz)} – {b.ended_at ? formatClock(b.ended_at, tz) : 'ongoing'}{' '}
                <span className="text-muted">({b.paid ? 'paid' : 'unpaid'})</span>
              </li>
            ))}
          </ul>
        )}
        <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">History</h3>
        {error && <Alert variant="danger">{error}</Alert>}
        {!history && !error && <Skeleton className="h-10 w-full" />}
        {history && (
          <ul className="space-y-2 text-sm">
            {history.map((h) => (
              <li key={h.id}>
                <div>{timeEventLabel(h.event)} <span className="text-muted">· {eventAt(h.at, tz)}</span></div>
                <div className="text-xs text-muted">
                  {h.actor ? `${h.actor}${h.actor_role_name ? ` (${h.actor_role_name})` : ''}` : 'System'}
                  {h.reason ? ` — ${h.reason}` : ''}
                </div>
              </li>
            ))}
          </ul>
        )}
      </Modal.Body>
      <Modal.Footer><Button variant="secondary" onClick={onHide}>Close</Button></Modal.Footer>
    </Modal>
  )
}
