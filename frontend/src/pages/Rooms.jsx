import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Tabs, Tab } from '../components/ui'
import HousekeepingTab from '../components/housekeeping/HousekeepingTab'
import WorkOrdersTab from '../components/workorders/WorkOrdersTab'
import { useAuth } from '../context/AuthContext'
import { useProperty } from '../context/PropertyContext'
import { P } from '../auth/permissions'

// Rooms (starter roles S3): the entry for people whose work is the rooms themselves. It renders
// only the cleaning board and the work orders, so it makes no reservation or guest call; Front
// Desk keeps the same two tabs for the people who also hold Front Desk.
export default function Rooms() {
  const { propertyId } = useProperty()
  const { can } = useAuth()
  const [searchParams] = useSearchParams()
  const hasClean = can(P.ROOMS_HOUSEKEEPING_VIEW)
  const hasOrders = can(P.ROOMS_WORKORDER_VIEW)
  // Land on work orders for someone who does repairs and does not clean (decided by permissions, never a role code);
  // `?tab=housekeeping|workorders` opens that tab when it is theirs.
  const [tab, setTab] = useState(() => {
    const want = searchParams.get('tab')
    if (want === 'housekeeping' && hasClean) return 'housekeeping'
    if (want === 'workorders' && hasOrders) return 'workorders'
    if (hasOrders && can(P.ROOMS_WORKORDER_UPDATE) && !can(P.ROOMS_HOUSEKEEPING_CLEAN)) return 'workorders'
    return hasClean ? 'housekeeping' : 'workorders'
  })

  return (
    <div>
      <h1 className="mb-4 text-2xl font-bold">Rooms</h1>
      <Tabs activeKey={tab} onSelect={setTab} className="mb-4">
        {hasClean && (
          <Tab eventKey="housekeeping" title="Cleaning">
            <HousekeepingTab propertyId={propertyId} />
          </Tab>
        )}
        {hasOrders && (
          <Tab eventKey="workorders" title="Work orders">
            <WorkOrdersTab propertyId={propertyId} />
          </Tab>
        )}
      </Tabs>
    </div>
  )
}
