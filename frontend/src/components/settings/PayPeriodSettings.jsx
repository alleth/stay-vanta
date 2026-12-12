import { useCallback, useEffect, useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { SkeletonCards } from '../Skeleton'
import ConfigHistory from './ConfigHistory'
import OvertimeSettings from './OvertimeSettings'
import { useSubmit } from '../../hooks/useSubmit'
import { timeSettings, saveTimeSettings, payPeriods } from '../../api/settings'
import { describeError } from '../../utils/apiError'

// Shortest reason accepted, as in ReasonModal.
const MIN_REASON = 5

const TYPES = [
  ['semi_monthly', 'Semi-monthly'],
  ['monthly', 'Monthly'],
  ['weekly', 'Weekly'],
  ['biweekly', 'Biweekly'],
]
const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']
const DAYS = Array.from({ length: 31 }, (_, i) => i + 1)

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

// "2026-12-16" → { d: 16, m: 'Dec', y: 2026 } (a calendar date, no time zone involved).
function parts(ymd) {
  const [y, m, d] = ymd.split('-').map(Number)
  return { y, d, m: MONTHS[m - 1] }
}
const dayText = (ymd) => { const p = parts(ymd); return `${p.d} ${p.m} ${p.y}` }

// "1–15 Dec", or "28 Dec – 10 Jan" when the period crosses a month.
function rangeText(start, end) {
  const a = parts(start)
  const b = parts(end)
  return a.m === b.m && a.y === b.y ? `${a.d}–${b.d} ${b.m}` : `${a.d} ${a.m} – ${b.d} ${b.m}`
}

// Today's date in the hotel's time zone, YYYY-MM-DD, plus `add` days.
function hotelDay(timezone, add = 0) {
  const now = new Date(Date.now() + add * 86400000)
  return new Intl.DateTimeFormat('en-CA', { timeZone: timezone || undefined }).format(now)
}

// A form's starting values from a saved schedule (or blank when none is set).
function scheduleForm(s) {
  return {
    type: s?.type ?? 'semi_monthly',
    cutoff_1: String(s?.cutoff_1 ?? (s?.type === 'monthly' ? 31 : 15)),
    cutoff_2: String(s?.cutoff_2 ?? 31),
    week_start: String(s?.week_start ?? 1),
    anchor_date: s?.anchor_date ?? '',
  }
}

// What the server takes for a period type: only the fields that type needs.
function schedulePayload(f) {
  switch (f.type) {
    case 'semi_monthly': return { type: f.type, cutoff_1: Number(f.cutoff_1), cutoff_2: Number(f.cutoff_2) }
    case 'monthly': return { type: f.type, cutoff_1: Number(f.cutoff_1) }
    case 'weekly': return { type: f.type, week_start: Number(f.week_start) }
    default: return { type: f.type, anchor_date: f.anchor_date }
  }
}

const sameSchedule = (a, b) => JSON.stringify(schedulePayload(a)) === JSON.stringify(schedulePayload(b))

// Settings → Pay period & breaks (T1): when a timesheet period ends, and whether staff
// record breaks. Every change asks why and appears in the change log.
export default function PayPeriodSettings({ propertyId, canEdit, canSeeLog, canSwitchApproval = false }) {
  const [settings, setSettings] = useState(null)
  const [error, setError] = useState(null)

  const load = useCallback(() => timeSettings(propertyId)
    .then((s) => { setSettings(s); setError(null) })
    .catch((ex) => setError(describeError(ex, 'Could not load the pay period settings.'))), [propertyId])

  useEffect(() => { load() }, [load])

  if (error) {
    return (
      <>
        <Alert variant="danger">{error}</Alert>
        <Button variant="outline-secondary" onClick={load}>Try again</Button>
      </>
    )
  }
  if (!settings) return <SkeletonCards count={2} />
  // Keyed by what was saved, so the form starts again from the saved values.
  const key = [settings.version, settings.pay_period?.effective_from, settings.pending_pay_period?.effective_from,
    JSON.stringify(settings.pending_pay_period)].join('|')
  return (
    <>
      <SettingsForm key={key} settings={settings} propertyId={propertyId} canEdit={canEdit}
        onSaved={setSettings} onStale={load} />
      {settings.overtime && (
        <OvertimeSettings overtime={settings.overtime} propertyId={propertyId} canEdit={canEdit}
          canSwitch={canSwitchApproval} onSaved={setSettings} onStale={load} />
      )}
      {canSeeLog && (
        <>
          <ConfigHistory entityType="pay_period" propertyId={propertyId} />
          <ConfigHistory entityType="time_settings" propertyId={propertyId} />
          <ConfigHistory entityType="overtime_setting" propertyId={propertyId} />
        </>
      )}
    </>
  )
}

function Preview({ settings, propertyId }) {
  const [text, setText] = useState(null)
  const pending = settings.pending_pay_period

  useEffect(() => {
    if (!settings.pay_period) return undefined
    let active = true
    const tz = settings.timezone
    const list = (from, to) => payPeriods(propertyId, { from, to }).then((r) => r.periods)
    const today = hotelDay(tz)
    Promise.all([
      list(today, hotelDay(tz, 45)),
      pending ? list(pending.effective_from, hotelDay(tz, 90)) : Promise.resolve([]),
    ]).then(([now, later]) => {
      if (!active) return
      const current = now.filter((p) => !pending || p.end < pending.effective_from).slice(0, 2)
        .map((p) => rangeText(p.start, p.end)).join(', ')
      const next = later.slice(0, 2).map((p) => rangeText(p.start, p.end)).join(', ')
      setText({ current, next })
    }).catch(() => { if (active) setText(null) })
    return () => { active = false }
  }, [settings, propertyId, pending])

  if (!text) return null
  return (
    <div className="mt-2 text-sm text-muted">
      <div>Current: {text.current}</div>
      {pending && text.next && <div>Starting {dayText(pending.effective_from)}: {text.next}</div>}
    </div>
  )
}

function SettingsForm({ settings, propertyId, canEdit, onSaved, onStale }) {
  const saved = settings.pay_period
  const pending = settings.pending_pay_period
  // Start from the schedule that will apply, so a second edit begins from it.
  const base = scheduleForm(pending ?? saved)
  const [sched, setSched] = useState(base)
  const [breaksOn, setBreaksOn] = useState(!!settings.breaks_enabled)
  const [breaksPaid, setBreaksPaid] = useState(!!settings.breaks_paid)
  const [reason, setReason] = useState('')

  const scheduleChanged = !(pending ?? saved) || !sameSchedule(sched, base)
  const breaksChanged = breaksOn !== !!settings.breaks_enabled || breaksPaid !== !!settings.breaks_paid
  const changed = scheduleChanged || breaksChanged
  const set = (k) => (e) => setSched((f) => ({ ...f, [k]: e.target.value }))

  const missingAnchor = sched.type === 'biweekly' && !sched.anchor_date
  const badOrder = sched.type === 'semi_monthly' && Number(sched.cutoff_1) >= Number(sched.cutoff_2)

  const { run, busy, err } = useSubmit(async () => {
    const body = { reason: reason.trim() }
    if (scheduleChanged) body.pay_period = schedulePayload(sched)
    if (breaksChanged) {
      body.breaks_enabled = breaksOn
      body.breaks_paid = breaksOn && breaksPaid
    }
    // The server wants the current version on every save once a settings row exists.
    if (settings.version != null) body.version = settings.version
    const next = await saveTimeSettings(body, propertyId)
    onSaved(next)
    return next
  }, { notice: () => ({ kind: 'success', text: 'Pay period and break settings saved' }) })

  const saveHint = (!changed ? 'Change a setting to save.' : missingAnchor ? 'Choose the first day of a pay period.' : badOrder ? 'The first cut-off must come before the second.' : reason.trim().length < MIN_REASON ? `Add a reason of at least ${MIN_REASON} characters to save.` : null)
  const disabled = !canEdit
  const dayOptions = (
    DAYS.map((d) => <option key={d} value={d}>{d === 31 ? 'Last day of the month' : d}</option>)
  )

  return (
    <Form onSubmit={run}>
      {!canEdit && (
        <Alert variant="info">
          You can view these settings but cannot change them right now. Changing them needs permission to change time settings
          (a Manager has it), and is not available while the subscription is read-only or during a support session.
        </Alert>
      )}
      {err && (
        <>
          <Alert variant="danger">{err}</Alert>
          <div className="mb-4"><Button size="sm" variant="outline-secondary" onClick={onStale}>Reload the saved settings</Button></div>
        </>
      )}
      <Card className="mb-4">
        <Card.Body>
          <h3 className="mb-1 text-base font-semibold">Pay period</h3>
          <p className="mb-4 text-sm text-muted">
            When each timesheet period starts and ends. Hours are counted in the hotel&apos;s time zone ({settings.timezone}).
          </p>
          {!saved && !pending && (
            <Alert variant="info">No pay period yet. Timesheets stay unavailable until you set one.</Alert>
          )}
          {pending && (
            <Alert variant="info">
              Changes on {dayText(pending.effective_from)}, after the period that contains today. Earlier periods are unchanged.
              Saving again replaces the change planned for {dayText(pending.effective_from)}.
            </Alert>
          )}
          <div className="grid grid-cols-1 gap-x-6 md:grid-cols-2">
            <Form.Group className="mb-4">
              <Form.Label>Period type</Form.Label>
              <Form.Select value={sched.type} disabled={disabled} onChange={set('type')}>
                {TYPES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
              </Form.Select>
            </Form.Group>
            {(sched.type === 'semi_monthly' || sched.type === 'monthly') && (
              <Form.Group className="mb-4">
                <Form.Label>{sched.type === 'monthly' ? 'Cut-off day' : 'First cut-off day'}</Form.Label>
                <Form.Select value={sched.cutoff_1} disabled={disabled} onChange={set('cutoff_1')}>{dayOptions}</Form.Select>
              </Form.Group>
            )}
            {sched.type === 'semi_monthly' && (
              <Form.Group className="mb-4">
                <Form.Label>Second cut-off day</Form.Label>
                <Form.Select value={sched.cutoff_2} disabled={disabled} onChange={set('cutoff_2')}>{dayOptions}</Form.Select>
                {badOrder && <Form.Text className="text-red-600 dark:text-red-400">The first cut-off must come before the second.</Form.Text>}
              </Form.Group>
            )}
            {sched.type === 'weekly' && (
              <Form.Group className="mb-4">
                <Form.Label>Week starts on</Form.Label>
                <Form.Select value={sched.week_start} disabled={disabled} onChange={set('week_start')}>
                  {WEEKDAYS.map((d, i) => <option key={d} value={i}>{d}</option>)}
                </Form.Select>
              </Form.Group>
            )}
            {sched.type === 'biweekly' && (
              <Form.Group className="mb-4">
                <Form.Label>First day of any pay period</Form.Label>
                <Form.Control type="date" required value={sched.anchor_date} disabled={disabled} onChange={set('anchor_date')} />
                <Form.Text muted>Each period lasts 14 days.</Form.Text>
              </Form.Group>
            )}
          </div>
          <Preview settings={settings} propertyId={propertyId} />
        </Card.Body>
      </Card>

      <Card className="mb-4">
        <Card.Body>
          <h3 className="mb-3 text-base font-semibold">Breaks</h3>
          <div className="mb-2"><Form.Check id="breaks-on" label="Staff can record breaks" checked={breaksOn}
            disabled={disabled} onChange={(e) => setBreaksOn(e.target.checked)} /></div>
          <div className="mb-3"><Form.Check id="breaks-paid" label="Breaks are paid" checked={breaksPaid}
            disabled={disabled || !breaksOn} onChange={(e) => setBreaksPaid(e.target.checked)} /></div>
          <p className="text-sm text-muted">
            Applies to breaks started after you save. Each break keeps the setting it was taken under.
            Nothing is deducted automatically.
          </p>
        </Card.Body>
      </Card>

      {canEdit && changed && (
        <Form.Group className="mb-4">
          <Form.Label>Reason for the change</Form.Label>
          <Form.Control as="textarea" rows={2} maxLength={500} required minLength={MIN_REASON} value={reason}
            onChange={(e) => setReason(e.target.value)} />
          <Form.Text muted>Saved with the change and can’t be edited later.</Form.Text>
        </Form.Group>
      )}
      {canEdit && (
        <div className="flex flex-col items-end gap-2">
          {saveHint && <p className="mb-0 text-sm text-muted" role="status">{saveHint}</p>}
          <Button type="submit" busy={busy} busyText="Saving…"
            disabled={!!saveHint}>
            Save
          </Button>
        </div>
      )}
    </Form>
  )
}
