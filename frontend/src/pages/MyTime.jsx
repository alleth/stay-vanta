import { useCallback, useEffect, useState } from 'react'
import { Alert, Card } from '../components/ui'
import { SkeletonTable } from '../components/Skeleton'
import ClockCard from '../components/time/ClockCard'
import { EntriesTable, EntryDialog } from '../components/time/EntryParts'
import { useProperty } from '../context/PropertyContext'
import { timeEntries } from '../api/time'
import { describeError } from '../utils/apiError'

// My time (T1): your clock and your shifts of the last 14 days. Timesheets
// (submit, approve) arrive with the next slice.
export default function MyTime() {
  const { propertyId } = useProperty()
  const [tz, setTz] = useState(null)
  const [rows, setRows] = useState(null)
  const [error, setError] = useState(null)
  const [open, setOpen] = useState(null)

  const load = useCallback(() => timeEntries(propertyId)
    .then((r) => { setRows(r.time_entries); setError(null) })
    .catch((ex) => setError(describeError(ex, 'Could not load your shifts.'))), [propertyId])

  useEffect(() => { load() }, [load])

  return (
    <div>
      <div className="mb-4">
        <h1 className="mb-0 text-2xl font-bold">My time</h1>
        <small className="text-muted">Your clock and your shifts of the last 14 days.</small>
      </div>
      <ClockCard propertyId={propertyId} onChange={load} onZone={setTz} />
      {error && <Alert variant="danger">{error}</Alert>}
      {!rows && !error && <SkeletonTable rows={4} />}
      {rows && tz && (
        <Card>
          {rows.length === 0 ? (
            <Card.Body className="text-sm text-muted">No shifts in the last 14 days.</Card.Body>
          ) : (
            <EntriesTable entries={rows} tz={tz} onOpen={setOpen} />
          )}
        </Card>
      )}
      {open && <EntryDialog entry={open} tz={tz} propertyId={propertyId} onHide={() => setOpen(null)} />}
    </div>
  )
}
