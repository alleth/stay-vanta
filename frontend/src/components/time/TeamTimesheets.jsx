import { useCallback, useEffect, useState } from 'react'
import { Alert, Button, ButtonGroup, Card, Modal, Table } from '../ui'
import { SkeletonTable } from '../Skeleton'
import TimesheetView from './TimesheetView'
import { NotConfigured, PeriodPicker, StatusBadge } from './periods'
import { STATUS } from '../../utils/timesheets'
import { usePeriods } from '../../hooks/usePeriods'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { timesheets } from '../../api/time'
import { describeError } from '../../utils/apiError'
import { formatMinutes } from '../../utils/hotelTime'

const FILTERS = ['all', 'open', 'submitted', 'approved', 'reopened']

// Staff → Time → Timesheets (staff.time.view_all): one row per person for a pay
// period, with status chips. A row opens the timesheet to approve, reopen or submit for them.
export default function TeamTimesheets({ propertyId, tz, initialStatus = 'submitted' }) {
  const { can } = useAuth()
  const { periods, configured, error: periodsError } = usePeriods(propertyId, tz)
  const [picked, setPicked] = useState(null)
  const [filter, setFilter] = useState(FILTERS.includes(initialStatus) ? initialStatus : 'submitted')
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [open, setOpen] = useState(null)
  const start = picked ?? periods?.at(-1)?.start ?? null
  const period = periods?.find((p) => p.start === start)

  const load = useCallback(() => {
    if (!period) return Promise.resolve()
    const params = { from: period.start, to: period.end }
    if (filter !== 'all') params.status = filter
    return timesheets(propertyId, params)
      .then((r) => { setData(r); setError(null) })
      .catch((ex) => setError(describeError(ex, 'Could not load the timesheets.')))
  }, [propertyId, period, filter])

  useEffect(() => { load() }, [load])

  if (periodsError) return <Alert variant="danger">{periodsError}</Alert>
  if (periods && !configured) return <NotConfigured canSet={can(P.SETTINGS_PAYROLL_VIEW)} />
  if (!periods || !period) return <SkeletonTable rows={4} />

  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <PeriodPicker periods={periods} value={start} onChange={setPicked} />
        <ButtonGroup>
          {FILTERS.map((f) => (
            <Button key={f} size="sm" variant={filter === f ? 'secondary' : 'outline-secondary'} onClick={() => setFilter(f)}>
              {f === 'all' ? 'All' : STATUS[f].label}{data?.counts && f !== 'all' ? ` (${data.counts[f]})` : ''}
            </Button>
          ))}
        </ButtonGroup>
      </div>
      {error && <Alert variant="danger">{error}</Alert>}
      {!data && !error && <SkeletonTable rows={4} />}
      {data && (
        <Card>
          {data.timesheets.length === 0 ? (
            <Card.Body className="text-sm text-muted">No timesheets here.</Card.Body>
          ) : (
            <div className="overflow-x-auto">
              <Table hover>
                <thead>
                  <tr><th>Person</th><th>Status</th><th>Worked</th><th>Unpaid breaks</th><th>Shifts</th><th>Open</th></tr>
                </thead>
                <tbody>
                  {data.timesheets.map((t) => (
                    <tr key={t.user_id} className="cursor-pointer" onClick={() => setOpen(t)}>
                      <td>{t.user_name}</td>
                      <td><StatusBadge status={t.status} /></td>
                      <td>{formatMinutes(t.worked_minutes)}</td>
                      <td>{formatMinutes(t.unpaid_break_minutes)}</td>
                      <td>{t.entry_count}</td>
                      <td>{t.open_entries > 0 ? t.open_entries : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </Table>
            </div>
          )}
        </Card>
      )}
      {open && (
        <Modal show onHide={() => setOpen(null)} centered size="lg">
          <Modal.Header closeButton><Modal.Title>{open.user_name}</Modal.Title></Modal.Header>
          <Modal.Body className="max-h-[75vh] overflow-y-auto">
            <TimesheetView userId={open.user_id} start={open.period_start} tz={tz} propertyId={propertyId} onChanged={load} />
          </Modal.Body>
        </Modal>
      )}
    </div>
  )
}
