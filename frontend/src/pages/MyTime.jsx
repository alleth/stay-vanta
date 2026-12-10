import { useCallback, useEffect, useState } from 'react'
import { Alert, Card } from '../components/ui'
import { SkeletonTable } from '../components/Skeleton'
import ClockCard from '../components/time/ClockCard'
import { EntriesTable, EntryDialog } from '../components/time/EntryParts'
import MyOvertime from '../components/overtime/MyOvertime'
import TimesheetView from '../components/time/TimesheetView'
import { NotConfigured, PeriodPicker } from '../components/time/periods'
import { usePeriods } from '../hooks/usePeriods'
import { useAuth } from '../context/AuthContext'
import { useProperty } from '../context/PropertyContext'
import { P } from '../auth/permissions'
import { timeEntries } from '../api/time'
import { describeError } from '../utils/apiError'

// My time (T1): your clock, and your timesheet for a pay period (submit it when the
// period has ended). Until a Manager sets the pay period, your last 14 days of shifts.
export default function MyTime() {
  const { propertyId } = useProperty()
  const { user, can } = useAuth()
  const [tz, setTz] = useState(null)
  const [bump, setBump] = useState(0)
  const [picked, setPicked] = useState(null)
  const { periods, configured, error } = usePeriods(propertyId, tz)
  const start = picked ?? periods?.at(-1)?.start ?? null

  return (
    <div>
      <div className="mb-4">
        <h1 className="mb-0 text-2xl font-bold">My time</h1>
        <small className="text-muted">Your clock and your timesheet.</small>
      </div>
      <ClockCard propertyId={propertyId} onChange={() => setBump((n) => n + 1)} onZone={setTz} />
      <MyOvertime propertyId={propertyId} tz={tz} />
      {error && <Alert variant="danger">{error}</Alert>}
      {tz && periods && configured && periods.length > 0 && start && (
        <>
          <div className="mb-4"><PeriodPicker periods={periods} value={start} onChange={setPicked} /></div>
          <TimesheetView key={`${start}-${bump}`} userId={user.id} start={start} tz={tz} propertyId={propertyId} />
        </>
      )}
      {tz && periods && !configured && (
        <>
          <NotConfigured canSet={can(P.SETTINGS_PAYROLL_VIEW)} />
          <RecentShifts key={bump} propertyId={propertyId} tz={tz} />
        </>
      )}
    </div>
  )
}

// Your last 14 days of shifts, when there are no pay periods to group them by.
function RecentShifts({ propertyId, tz }) {
  const [rows, setRows] = useState(null)
  const [error, setError] = useState(null)
  const [open, setOpen] = useState(null)
  const load = useCallback(() => timeEntries(propertyId)
    .then((r) => { setRows(r.time_entries); setError(null) })
    .catch((ex) => setError(describeError(ex, 'Could not load your shifts.'))), [propertyId])
  useEffect(() => { load() }, [load])
  return (
    <>
      {error && <Alert variant="danger">{error}</Alert>}
      {!rows && !error && <SkeletonTable rows={4} />}
      {rows && (
        <Card>
          {rows.length === 0 ? (
            <Card.Body className="text-sm text-muted">No shifts in the last 14 days.</Card.Body>
          ) : (
            <EntriesTable entries={rows} tz={tz} onOpen={setOpen} />
          )}
        </Card>
      )}
      {open && <EntryDialog entry={open} tz={tz} propertyId={propertyId} onHide={() => setOpen(null)} />}
    </>
  )
}
