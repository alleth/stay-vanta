import { useEffect, useState } from 'react'
import { Alert, Button, Card, Modal } from '../ui'
import { Skeleton } from '../Skeleton'
import { guestDuplicates } from '../../api/guests'
import { describeError } from '../../utils/apiError'

const detail = (g) => [g.email, g.contact_number].filter(Boolean).join(' · ') || 'No contact details'
const day = (s) => (s ? new Date(s).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : '')

function Side({ guest, other, onKeep }) {
  return (
    <div className="min-w-0 flex-1">
      <div className="font-medium">{guest.full_name}</div>
      <div className="text-sm text-muted">{detail(guest)}</div>
      <div className="text-xs text-muted">Registered {day(guest.created)}</div>
      <Button size="sm" className="mt-2" variant="outline-primary" onClick={() => onKeep(guest, other)}>Keep this one</Button>
    </div>
  )
}

// Existing look-alike pairs (same name and the same email or phone), up to 50. Not remembered: v1 has no "not a duplicate".
export default function DuplicatesDialog({ propertyId, onClose, onReview }) {
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    guestDuplicates(propertyId).then((d) => { if (active) setData(d) })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not look for duplicates.')) })
    return () => { active = false }
  }, [propertyId])
  return (
    <Modal show onHide={onClose} centered scrollable>
      <Modal.Header closeButton><Modal.Title>Possible duplicates</Modal.Title></Modal.Header>
      <Modal.Body>
        {error && <Alert variant="danger">{error}</Alert>}
        {!data && !error && <Skeleton className="h-5 w-2/3" />}
        {data && data.pairs.length === 0 && <p className="mb-0 text-muted">No look-alike guests found.</p>}
        {data && data.pairs.length > 0 && (
          <>
            <p className="mb-3 text-sm text-muted">Same name and the same email or phone. Choose which record to keep; the other is hidden.{data.capped && ' Showing the first 50 pairs.'}</p>
            <div className="space-y-3">
              {data.pairs.map((p) => (
                <Card key={`${p.a.id}-${p.b.id}`}>
                  <Card.Body className="flex flex-col gap-4 sm:flex-row">
                    <Side guest={p.a} other={p.b} onKeep={(keep, other) => onReview(other, keep)} />
                    <Side guest={p.b} other={p.a} onKeep={(keep, other) => onReview(other, keep)} />
                  </Card.Body>
                </Card>
              ))}
            </div>
          </>
        )}
      </Modal.Body>
      <Modal.Footer><Button variant="secondary" onClick={onClose}>Close</Button></Modal.Footer>
    </Modal>
  )
}
