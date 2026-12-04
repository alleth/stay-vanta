import { useCallback, useEffect, useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { SkeletonCards } from '../Skeleton'
import { useSubmit } from '../../hooks/useSubmit'
import { reservationRules, saveReservationRules } from '../../api/settings'
import { describeError } from '../../utils/apiError'

// Shortest reason accepted, as in ReasonModal.
const MIN_REASON = 5

// Settings → Holds: how late a booking may be held. Every change asks why and
// appears in the change log. Holds already saved stay as they are.
export default function HoldRules({ propertyId, canManage }) {
  const [rules, setRules] = useState(null)
  const [error, setError] = useState(null)

  const load = useCallback(() => reservationRules(propertyId)
    .then((r) => { setRules(r); setError(null) })
    .catch((ex) => setError(describeError(ex, 'Could not load the hold rules.'))), [propertyId])

  useEffect(() => { load() }, [load])

  if (error) return <Alert variant="danger">{error}</Alert>
  if (!rules) return <SkeletonCards count={1} />
  // Keyed by the saved values, so the form starts again from what was saved.
  return (
    <RulesForm key={`${rules.hold_latest_days_before}-${rules.hold_latest_time}`}
      rules={rules} propertyId={propertyId} canManage={canManage} onSaved={setRules} />
  )
}

function RulesForm({ rules, propertyId, canManage, onSaved }) {
  const [days, setDays] = useState(String(rules.hold_latest_days_before))
  const [time, setTime] = useState(rules.hold_latest_time)
  const [reason, setReason] = useState('')
  const changed = days !== String(rules.hold_latest_days_before) || time !== rules.hold_latest_time

  const { run, busy, err } = useSubmit(async () => {
    if (!changed) return null
    const saved = await saveReservationRules({
      hold_latest_days_before: Number(days), hold_latest_time: time, reason: reason.trim(),
    }, propertyId)
    onSaved(saved)
    return saved
  }, { notice: (r) => r && { kind: 'success', text: 'Hold rules saved' } })

  return (
    <Card>
      <Card.Body>
        <Form onSubmit={run}>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="mb-4 text-sm text-muted">
            The latest time a booking can be held until, counted back from its check-in date. A hold that
            passes is flagged on Front Desk; the room stays held until staff act. Holds already saved don&apos;t change.
          </p>
          <div className="grid grid-cols-1 gap-x-6 md:grid-cols-2">
            <Form.Group className="mb-4">
              <Form.Label>Days before check-in</Form.Label>
              <Form.Control type="number" min={0} max={30} step={1} required value={days} disabled={!canManage}
                onChange={(e) => setDays(e.target.value)} />
              <Form.Text muted>0 means the check-in date itself. Default {rules.defaults.hold_latest_days_before}.</Form.Text>
            </Form.Group>
            <Form.Group className="mb-4">
              <Form.Label>Latest time that day</Form.Label>
              <Form.Control type="time" required value={time} disabled={!canManage}
                onChange={(e) => setTime(e.target.value)} />
              <Form.Text muted>Default {rules.defaults.hold_latest_time}.</Form.Text>
            </Form.Group>
          </div>
          {canManage && changed && (
            <Form.Group className="mb-4">
              <Form.Label>Reason for the change</Form.Label>
              <Form.Control as="textarea" rows={2} maxLength={500} required minLength={MIN_REASON} value={reason}
                onChange={(e) => setReason(e.target.value)} />
              <Form.Text muted>Saved with the change and can’t be edited later.</Form.Text>
            </Form.Group>
          )}
          {canManage && (
            <div className="flex justify-end">
              <Button type="submit" busy={busy} busyText="Saving…"
                disabled={!changed || reason.trim().length < MIN_REASON}>
                Save rules
              </Button>
            </div>
          )}
        </Form>
      </Card.Body>
    </Card>
  )
}
