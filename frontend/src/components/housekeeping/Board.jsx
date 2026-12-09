import { useEffect, useState } from 'react'
import { Alert, Badge, Button, ButtonGroup, Card } from '../ui'
import { SkeletonCards } from '../Skeleton'
import CleanlinessChip from './Chip'
import { housekeepingBoard } from '../../api/housekeeping'
import { describeError } from '../../utils/apiError'
import { roomServiceLabel, roomStatusLabel } from '../../utils/roles'

const FILTERS = [['all', 'All'], ['dirty', 'Dirty'], ['cleaning', 'Cleaning'], ['cleaned', 'Awaiting inspection'], ['ready', 'Ready']]

// Housekeeping → Board: every room with its three separate chips (occupancy, service, cleanliness).
export default function Board({ propertyId }) {
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [filter, setFilter] = useState('all')
  useEffect(() => {
    let active = true
    housekeepingBoard(propertyId).then((r) => { if (active) setData(r) })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load the rooms.')) })
    return () => { active = false }
  }, [propertyId])
  if (error) return <Alert variant="danger">{error}</Alert>
  if (!data) return <SkeletonCards count={4} />
  const rooms = data.rooms.filter((r) => filter === 'all' || r.cleanliness === filter)
  return (
    <div>
      <ButtonGroup className="mb-3 flex-wrap">
        {FILTERS.map(([k, l]) => (
          <Button key={k} size="sm" variant={filter === k ? 'secondary' : 'outline-secondary'} onClick={() => setFilter(k)}>
            {l}{k !== 'all' ? ` (${data.counts[k] ?? 0})` : ''}
          </Button>
        ))}
      </ButtonGroup>
      {!data.inspection_required && <p className="mb-3 text-sm text-muted">Inspection is switched off: a cleaned room is Ready at once.</p>}
      {rooms.length === 0 ? (
        <p className="py-6 text-center text-sm text-muted">No rooms here.</p>
      ) : (
        <div className="grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-4">
          {rooms.map((r) => (
            <Card key={r.room_id}>
              <Card.Body>
                <div className="text-2xl font-bold">{r.room_number}</div>
                <div className="mb-2 text-sm text-muted">{r.room_type ?? 'Room'}</div>
                <div className="flex flex-wrap gap-1">
                  <Badge bg={r.occupancy === 'occupied' ? 'danger' : 'secondary'}>{roomStatusLabel(r.occupancy)}</Badge>
                  {r.service_status && r.service_status !== 'in_service' && <Badge bg="warning">{roomServiceLabel(r.service_status)}</Badge>}
                  <CleanlinessChip value={r.cleanliness} short />
                  {r.arrival_today && r.cleanliness && r.cleanliness !== 'ready' && <Badge bg="danger">Arriving today</Badge>}
                </div>
              </Card.Body>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}
