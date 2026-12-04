import { useCallback, useEffect, useState } from 'react'
import { Alert, Button, Card, Form } from '../ui'
import { SkeletonCards } from '../Skeleton'
import { useSubmit } from '../../hooks/useSubmit'
import { depositDateRules, saveDepositDateRules } from '../../api/settings'
import { describeError } from '../../utils/apiError'
import { fmtDay } from '../../utils/deposits'
import { NOTICES } from '../../utils/notices'

// Shortest reason accepted, as in ReasonModal.
const MIN_REASON = 5

// Settings → Deposits: how far back a Manager may date a deposit. Every change
// asks why and appears in the change log.
export default function DepositRules({ propertyId, canManage }) {
  const [rules, setRules] = useState(null)
  const [error, setError] = useState(null)

  const load = useCallback(() => depositDateRules(propertyId)
    .then((r) => { setRules(r); setError(null) })
    .catch((ex) => setError(describeError(ex, 'Could not load the deposit date limits.'))), [propertyId])

  useEffect(() => { load() }, [load])

  if (error) return <Alert variant="danger">{error}</Alert>
  if (!rules) return <SkeletonCards count={1} />
  // Keyed by the saved values, so the form starts again from what was saved.
  return (
    <RulesForm key={`${rules.max_days_back}-${rules.previous_month_until_day}`}
      rules={rules} propertyId={propertyId} canManage={canManage} onSaved={setRules} />
  )
}

function RulesForm({ rules, propertyId, canManage, onSaved }) {
  const [days, setDays] = useState(String(rules.max_days_back))
  const [until, setUntil] = useState(String(rules.previous_month_until_day))
  const [reason, setReason] = useState('')
  const changed = days !== String(rules.max_days_back) || until !== String(rules.previous_month_until_day)

  const { run, busy, err } = useSubmit(async () => {
    if (!changed) return null
    const saved = await saveDepositDateRules({
      max_days_back: Number(days), previous_month_until_day: Number(until), reason: reason.trim(),
    }, propertyId)
    onSaved(saved)
    return saved
  }, { notice: (r) => r && NOTICES.depositRulesSaved() })

  return (
    <Card>
      <Card.Body>
        <Form onSubmit={run}>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="mb-4 text-sm text-muted">
            A Manager may enter a deposit received on an earlier day, with a reason, or void a wrong one,
            within these limits. Today they allow dates from {fmtDay(rules.earliest_date)}.
          </p>
          <div className="grid grid-cols-1 gap-x-6 md:grid-cols-2">
            <Form.Group className="mb-4">
              <Form.Label>Days back</Form.Label>
              <Form.Control type="number" min={0} max={31} step={1} required value={days} disabled={!canManage}
                onChange={(e) => setDays(e.target.value)} />
              <Form.Text muted>0 means today only. Default {rules.defaults.max_days_back}.</Form.Text>
            </Form.Group>
            <Form.Group className="mb-4">
              <Form.Label>Previous month open until day</Form.Label>
              <Form.Control type="number" min={0} max={28} step={1} required value={until} disabled={!canManage}
                onChange={(e) => setUntil(e.target.value)} />
              <Form.Text muted>
                The day of this month; 0 never reopens last month. Default {rules.defaults.previous_month_until_day}.
              </Form.Text>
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
                Save limits
              </Button>
            </div>
          )}
        </Form>
      </Card.Body>
    </Card>
  )
}
