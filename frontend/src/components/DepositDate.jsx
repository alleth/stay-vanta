import { useEffect, useState } from 'react'
import { Alert, Form } from './ui'
import { useProperty } from '../context/PropertyContext'
import { checkDepositDate } from '../api/frontdesk'
import { depositDateRules } from '../api/settings'
import { fmtDay } from '../utils/deposits'
import { describeError } from '../utils/apiError'

const deviceToday = () => new Date().toLocaleDateString('en-CA')

// Collections exports already made that cover `date` (G7): a downloaded file is
// never changed, so say what it will now get wrong.
export function ExportWarning({ date, exports, effect }) {
  if (exports.length === 0) return null
  return (
    <Alert variant="warning">
      A collections export covering {fmtDay(date)} was already made. {effect}
      {exports.map((x) => (
        <div key={x.exported_at} className="text-xs">
          {new Date(x.exported_at).toLocaleString()}{x.exported_by ? ` by ${x.exported_by}` : ''}
          {' '}({fmtDay(x.from)} to {fmtDay(x.to)})
        </div>
      ))}
    </Alert>
  )
}

// The day a deposit was actually received, for those who may date one earlier
// (finance.deposit.backdate). Today needs nothing more; an earlier day asks why,
// and warns when a collections export of that day was already made. The
// property's limits come from the API, which also refuses anything outside them.
export default function DepositDate({ value, onChange }) {
  const { propertyId } = useProperty()
  const [rules, setRules] = useState(null)
  const [check, setCheck] = useState(null) // {date, result} | {date, error}

  useEffect(() => {
    let active = true
    // Without the rules the field still works: the server refuses a closed day.
    depositDateRules(propertyId).then((r) => { if (active) setRules(r) }).catch(() => {})
    return () => { active = false }
  }, [propertyId])

  const today = rules?.today ?? deviceToday()
  const date = value.date

  useEffect(() => {
    if (!date) return undefined
    let active = true
    checkDepositDate(date)
      .then((result) => { if (active) setCheck({ date, result }) })
      .catch((ex) => { if (active) setCheck({ date, error: describeError(ex, 'Could not check that date.') }) })
    return () => { active = false }
  }, [date])

  const current = date && check?.date === date ? check : null
  const exported = current?.result?.exports ?? []

  return (
    <>
      <Form.Group className="mb-4 md:col-span-4">
        <Form.Label>Date received</Form.Label>
        <Form.Control type="date" value={date || today} min={rules?.earliest_date} max={today}
          onChange={(e) => {
            const next = e.target.value
            onChange({ ...value, date: next === today ? '' : next, ...(next === today || !next ? { dateReason: '' } : {}) })
          }} />
        <Form.Text muted>
          {rules ? `Today, or back to ${fmtDay(rules.earliest_date)}.` : 'Today unless it was received earlier.'}
        </Form.Text>
      </Form.Group>
      {date && (
        <Form.Group className="mb-4 md:col-span-8">
          <Form.Label>Why it’s entered late</Form.Label>
          <Form.Control value={value.dateReason} maxLength={255} required
            onChange={(e) => onChange({ ...value, dateReason: e.target.value })}
            placeholder="e.g. Received at night, entered the next morning" />
          <Form.Text muted>It counts as collected on {fmtDay(date)}. Saved with the deposit.</Form.Text>
        </Form.Group>
      )}
      {current && (current.error || current.result?.refusal || exported.length > 0) && (
        <div className="md:col-span-12">
          {current.error && <Alert variant="danger">{current.error}</Alert>}
          {current.result?.refusal && <Alert variant="danger">{current.result.refusal}</Alert>}
          <ExportWarning date={date} exports={exported} effect="That file won’t include this deposit." />
        </div>
      )}
    </>
  )
}
