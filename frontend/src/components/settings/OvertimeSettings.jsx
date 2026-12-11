import { useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { useSubmit } from '../../hooks/useSubmit'
import { saveTimeSettings, saveOvertimeApproval } from '../../api/settings'

const MIN_REASON = 5

// Text for a saved threshold: "" when none is set.
const thresholdText = (v) => (v === null || v === undefined ? '' : String(Number(v)))

function ReasonField({ id, value, onChange }) {
  return (
    <Form.Group className="mb-4">
      <Form.Label htmlFor={id}>Reason for the change</Form.Label>
      <Form.Control id={id} as="textarea" rows={2} maxLength={500} required minLength={MIN_REASON} value={value}
        onChange={(e) => onChange(e.target.value)} />
      <Form.Text muted>Saved with the change and can’t be edited later.</Form.Text>
    </Form.Group>
  )
}

function SaveRow({ hint, busy }) {
  return (
    <div className="flex flex-col items-end gap-2">
      {hint && <p className="mb-0 text-sm text-muted" role="status">{hint}</p>}
      <Button type="submit" busy={busy} busyText="Saving…" disabled={!!hint}>Save</Button>
    </div>
  )
}

// Settings → Pay period & breaks → Overtime (OT1 settings): the Manager's filing window and daily
// threshold, and the Property Owner's "needs approval" switch. Each saves on its own with its own reason.
export default function OvertimeSettings({ overtime, propertyId, canEdit, canSwitch, onSaved, onStale }) {
  // Keyed by the saved values, so each form starts again from what was saved.
  const key = [overtime.version, overtime.filing_days, overtime.threshold_hours, overtime.requires_approval].join('|')
  return (
    <>
      <LimitsForm key={`l${key}`} overtime={overtime} propertyId={propertyId} canEdit={canEdit}
        onSaved={onSaved} onStale={onStale} />
      <ApprovalForm key={`a${key}`} overtime={overtime} propertyId={propertyId} canSwitch={canSwitch}
        onSaved={onSaved} onStale={onStale} />
    </>
  )
}

function LimitsForm({ overtime, propertyId, canEdit, onSaved, onStale }) {
  const [days, setDays] = useState(String(overtime.filing_days ?? 3))
  const [threshold, setThreshold] = useState(thresholdText(overtime.threshold_hours))
  const [reason, setReason] = useState('')

  const daysNum = Number(days)
  const daysBad = days === '' || !Number.isInteger(daysNum) || daysNum < 1 || daysNum > 14
  const tNum = Number(threshold)
  const thresholdBad = threshold.trim() !== '' && (!(tNum >= 0.25 && tNum <= 24) || (tNum * 4) % 1 !== 0)
  const daysChanged = !daysBad && daysNum !== Number(overtime.filing_days ?? 3)
  const thresholdChanged = !thresholdBad && thresholdText(threshold.trim() === '' ? null : tNum) !== thresholdText(overtime.threshold_hours)
  const changed = daysChanged || thresholdChanged

  const { run, busy, err } = useSubmit(async () => {
    const block = {}
    if (daysChanged) block.filing_days = daysNum
    if (thresholdChanged) block.threshold_hours = threshold.trim() === '' ? null : tNum
    if (overtime.version != null) block.version = overtime.version
    const next = await saveTimeSettings({ overtime: block, reason: reason.trim() }, propertyId)
    onSaved(next)
    return next
  }, { notice: () => ({ kind: 'success', text: 'Overtime settings saved' }) })

  const hint = daysBad ? 'The filing window is a whole number of days, 1 to 14.'
    : thresholdBad ? 'The threshold is 0.25 to 24 hours, in quarter hours, or empty for none.'
      : !changed ? 'Change a setting to save.'
        : reason.trim().length < MIN_REASON ? `Add a reason of at least ${MIN_REASON} characters to save.` : null

  return (
    <Form onSubmit={run}>
      {err && (
        <>
          <Alert variant="danger">{err}</Alert>
          <div className="mb-4"><Button size="sm" variant="outline-secondary" onClick={onStale}>Reload the saved settings</Button></div>
        </>
      )}
      <Card className="mb-4">
        <Card.Body>
          <h3 className="mb-1 text-base font-semibold">Overtime</h3>
          <p className="mb-4 text-sm text-muted">
            When staff may file overtime, and the hours a day that count as overtime.
          </p>
          <div className="grid grid-cols-1 gap-x-6 md:grid-cols-2">
            <Form.Group className="mb-4">
              <Form.Label htmlFor="ot-filing-days">Filing window (days)</Form.Label>
              <Form.Control id="ot-filing-days" type="number" inputMode="numeric" min={1} max={14} step={1}
                value={days} disabled={!canEdit} onChange={(e) => setDays(e.target.value)} />
              <Form.Text muted>Staff can file overtime for today and this many days back. 1 to 14; the default is 3.</Form.Text>
            </Form.Group>
            <Form.Group className="mb-4">
              <Form.Label htmlFor="ot-threshold">Daily threshold (hours)</Form.Label>
              <Form.Control id="ot-threshold" type="number" inputMode="decimal" min={0.25} max={24} step={0.25}
                placeholder="None" value={threshold} disabled={!canEdit} onChange={(e) => setThreshold(e.target.value)} />
              <Form.Text muted>
                Hours worked in a day beyond this are over the threshold. Quarter hours, 0.25 to 24. Leave empty for none.
              </Form.Text>
            </Form.Group>
          </div>
        </Card.Body>
      </Card>
      {canEdit && changed && <ReasonField id="ot-limits-reason" value={reason} onChange={setReason} />}
      {canEdit && <div className="mb-4"><SaveRow hint={hint} busy={busy} /></div>}
    </Form>
  )
}

function ApprovalForm({ overtime, propertyId, canSwitch, onSaved, onStale }) {
  const saved = overtime.requires_approval !== false
  const [on, setOn] = useState(saved)
  const [reason, setReason] = useState('')
  const changed = on !== saved

  const { run, busy, err } = useSubmit(async () => {
    const body = { requires_approval: on, reason: reason.trim() }
    if (overtime.version != null) body.version = overtime.version
    const next = await saveOvertimeApproval(body, propertyId)
    onSaved(next)
    return next
  }, { notice: () => ({ kind: 'success', text: 'Overtime approval setting saved' }) })

  const hint = !changed ? 'Change the setting to save.'
    : reason.trim().length < MIN_REASON ? `Add a reason of at least ${MIN_REASON} characters to save.` : null

  return (
    <Form onSubmit={run}>
      {err && (
        <>
          <Alert variant="danger">{err}</Alert>
          <div className="mb-4"><Button size="sm" variant="outline-secondary" onClick={onStale}>Reload the saved settings</Button></div>
        </>
      )}
      <Card className="mb-4">
        <Card.Body>
          <h3 className="mb-3 text-base font-semibold">Overtime approval</h3>
          <div className="mb-2">
            <Form.Check id="ot-needs-approval" label="Overtime needs approval" checked={on}
              disabled={!canSwitch} onChange={(e) => setOn(e.target.checked)} />
          </div>
          <p className="mb-2 text-sm text-muted">
            {on
              ? 'A request waits until someone with permission approves or declines it.'
              : 'Overtime will be approved automatically and recorded as the filer’s. Each one shows in Activity.'}
          </p>
          {!canSwitch && <p className="mb-0 text-sm text-muted">Only the Property Owner can change this.</p>}
          {canSwitch && <p className="mb-0 text-sm text-muted">Requests already waiting stay waiting.</p>}
        </Card.Body>
      </Card>
      {canSwitch && changed && <ReasonField id="ot-approval-reason" value={reason} onChange={setReason} />}
      {canSwitch && <SaveRow hint={hint} busy={busy} />}
    </Form>
  )
}
