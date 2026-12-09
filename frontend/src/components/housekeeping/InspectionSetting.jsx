import { useEffect, useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { useSubmit } from '../../hooks/useSubmit'
import { housekeepingSettings, saveHousekeepingSettings } from '../../api/housekeeping'
import { describeError } from '../../utils/apiError'
import { HK_NOTICES } from '../../utils/housekeeping'

const MIN_REASON = 5

// Require inspection of cleaned rooms (settings.housekeeping.manage to change; a reason is required).
export default function InspectionSetting({ propertyId, canEdit }) {
  const [saved, setSaved] = useState(null)
  const [on, setOn] = useState(true)
  const [reason, setReason] = useState('')
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    housekeepingSettings(propertyId).then((s) => { if (active) { setSaved(s); setOn(s.inspection_required) } })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load the setting.')) })
    return () => { active = false }
  }, [propertyId])
  const { run, busy, err } = useSubmit(async () => {
    const s = await saveHousekeepingSettings({ inspection_required: on, reason: reason.trim(), version: saved.version })
    setSaved(s); setReason('')
    return s
  }, { notice: (s) => HK_NOTICES.settings(s.inspection_required) })
  if (error) return <Alert variant="danger">{error}</Alert>
  if (!saved) return null
  const changed = on !== saved.inspection_required
  return (
    <Card className="mt-6">
      <Card.Body>
        <Form onSubmit={run}>
          <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Inspection</h3>
          {err && <Alert variant="danger">{err}</Alert>}
          <Form.Check id="inspection-required" label="Require inspection of cleaned rooms" checked={on} disabled={!canEdit || busy}
            onChange={(e) => setOn(e.target.checked)} />
          {!on && <p className="mt-2 mb-0 text-sm text-muted">A cleaned room is Ready at once; nobody inspects.</p>}
          {canEdit && changed && (
            <div className="mt-3">
              <Form.Label>Reason</Form.Label>
              <Form.Control as="textarea" rows={2} maxLength={500} required minLength={MIN_REASON} value={reason} onChange={(e) => setReason(e.target.value)} />
              <Button className="mt-3" type="submit" busy={busy} busyText="Saving…">Save</Button>
            </div>
          )}
        </Form>
      </Card.Body>
    </Card>
  )
}
