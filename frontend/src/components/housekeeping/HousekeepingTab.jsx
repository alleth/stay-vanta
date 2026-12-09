import { useState } from 'react'
import { Button, ButtonGroup } from '../ui'
import TaskList from './TaskList'
import Board from './Board'
import InspectionSetting from './InspectionSetting'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'

// Front Desk → Housekeeping (Rooms R1). Tasks for the person cleaning, the Manager's inspection
// queue and the room board; each part shows only with its permission.
export default function HousekeepingTab({ propertyId }) {
  const { can } = useAuth()
  const views = [
    can(P.ROOMS_HOUSEKEEPING_VIEW) && ['tasks', 'Tasks'],
    can(P.ROOMS_HOUSEKEEPING_INSPECT) && ['inspect', 'Inspection'],
    can(P.ROOMS_HOUSEKEEPING_VIEW) && ['board', 'Board'],
  ].filter(Boolean)
  const [view, setView] = useState(views[0]?.[0] ?? 'tasks')
  return (
    <div>
      <ButtonGroup className="mb-4">
        {views.map(([k, l]) => (
          <Button key={k} variant={view === k ? 'secondary' : 'outline-secondary'} onClick={() => setView(k)}>{l}</Button>
        ))}
      </ButtonGroup>
      {view === 'tasks' && <TaskList propertyId={propertyId} mode="clean" />}
      {view === 'inspect' && <TaskList propertyId={propertyId} mode="inspect" />}
      {view === 'board' && <Board propertyId={propertyId} />}
      {can(P.ROOMS_HOUSEKEEPING_VIEW) && (
        <InspectionSetting propertyId={propertyId} canEdit={can(P.SETTINGS_HOUSEKEEPING_MANAGE)} />
      )}
    </div>
  )
}
