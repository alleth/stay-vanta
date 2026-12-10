import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Button, ButtonGroup } from '../ui'
import OvertimeApprovals from '../overtime/OvertimeApprovals'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import TeamToday from './TeamToday'
import TeamTimesheets from './TeamTimesheets'
import { timeStatus } from '../../api/time'

// Staff → Time: Today (who is on shift) and Timesheets (per pay period).
// `?view=timesheets&status=submitted` opens the second view (Operations' link).
export default function TeamTime({ propertyId }) {
  const [params] = useSearchParams()
  const { can } = useAuth()
  const showOvertime = can(P.STAFF_OVERTIME_VIEW_ALL)
  const first = params.get('view')
  const [view, setView] = useState(first === 'timesheets' ? 'timesheets' : first === 'overtime' && showOvertime ? 'overtime' : 'today')
  const [tz, setTz] = useState(null)
  useEffect(() => {
    let active = true
    timeStatus(propertyId).then((s) => { if (active) setTz(s.timezone) }).catch(() => {})
    return () => { active = false }
  }, [propertyId])

  return (
    <div>
      <ButtonGroup className="mb-3">
        <Button variant={view === 'today' ? 'secondary' : 'outline-secondary'} onClick={() => setView('today')}>Today</Button>
        <Button variant={view === 'timesheets' ? 'secondary' : 'outline-secondary'} onClick={() => setView('timesheets')}>Timesheets</Button>
        {showOvertime && <Button variant={view === 'overtime' ? 'secondary' : 'outline-secondary'} onClick={() => setView('overtime')}>Overtime</Button>}
      </ButtonGroup>
      {view === 'today' && <TeamToday propertyId={propertyId} />}
      {view === 'overtime' && <OvertimeApprovals propertyId={propertyId} tz={tz} initialStatus={params.get('status') ?? 'pending'} />}
      {view === 'timesheets' && <TeamTimesheets propertyId={propertyId} tz={tz} initialStatus={params.get('status') ?? 'submitted'} />}
    </div>
  )
}
