import { useEffect, useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { useSubmit } from '../../hooks/useSubmit'
import { stockCountSettings, saveStockCountSettings } from '../../api/stockCounts'
import { describeError } from '../../utils/apiError'
import { COUNT_NOTICES } from '../../utils/stockCounts'

const MIN_REASON = 5

// Settings → Inventory: the small-hotel switch for stock counts (inventory.count.configure to change; a reason is required).
export default function CountSettings({ propertyId, canEdit }) {
  const [saved, setSaved] = useState(null)
  const [on, setOn] = useState(true)
  const [reason, setReason] = useState('')
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    stockCountSettings(propertyId).then((s) => { if (active) { setSaved(s); setOn(s.approval_required) } })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load the setting.')) })
    return () => { active = false }
  }, [propertyId])
  const { run, busy, err } = useSubmit(async () => {
    const s = await saveStockCountSettings({ approval_required: on, reason: reason.trim(), version: saved.version })
    setSaved(s); setReason('')
    return s
  }, { notice: (s) => COUNT_NOTICES.settings(s.approval_required) })
  if (error) return <Alert variant="danger">{error}</Alert>
  if (!saved) return null
  const changed = on !== saved.approval_required
  return (
    <Card>
      <Card.Body>
        <Form onSubmit={run}>
          <h3 className="mb-2 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Stock counts</h3>
          {err && <Alert variant="danger">{err}</Alert>}
          <Form.Check id="count-approval-required" label="Require a second person to approve a count" checked={on} disabled={!canEdit || busy}
            onChange={(e) => setOn(e.target.checked)} />
          {!on && (
            <p className="mt-2 mb-0 text-sm text-muted">
              A person may approve their own count. Each one is recorded as self-approved and the Property Owner sees it in Activity.
            </p>
          )}
          {canEdit && changed && (
            <div className="mt-3">
              <Form.Label htmlFor="count-setting-reason">Reason</Form.Label>
              <Form.Control id="count-setting-reason" as="textarea" rows={2} maxLength={500} required minLength={MIN_REASON}
                value={reason} onChange={(e) => setReason(e.target.value)} />
              <Button className="mt-3" type="submit" busy={busy} busyText="Saving…" disabled={reason.trim().length < MIN_REASON}>Save</Button>
            </div>
          )}
        </Form>
      </Card.Body>
    </Card>
  )
}
