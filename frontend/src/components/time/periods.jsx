import { Alert, Badge, Button, Form } from '../ui'
import { STATUS, periodText } from '../../utils/timesheets'
import { Link } from 'react-router-dom'

export const StatusBadge = ({ status }) => (
  <Badge bg={STATUS[status]?.variant ?? 'secondary'}>{STATUS[status]?.label ?? status}</Badge>
)

// Previous / next arrows and a list of periods; `value` is a period's start day.
export function PeriodPicker({ periods, value, onChange }) {
  const i = periods.findIndex((p) => p.start === value)
  return (
    <div className="flex flex-wrap items-center gap-2">
      <Button size="sm" variant="outline-secondary" aria-label="Previous period" disabled={i <= 0}
        onClick={() => onChange(periods[i - 1].start)}>‹</Button>
      <Form.Select className="w-auto" aria-label="Pay period" value={value ?? ''} onChange={(e) => onChange(e.target.value)}>
        {periods.map((p) => <option key={p.start} value={p.start}>{periodText(p.start, p.end)}</option>)}
      </Form.Select>
      <Button size="sm" variant="outline-secondary" aria-label="Next period" disabled={i < 0 || i >= periods.length - 1}
        onClick={() => onChange(periods[i + 1].start)}>›</Button>
    </div>
  )
}

// Shown where timesheets can't open yet: no pay period is set.
export function NotConfigured({ canSet }) {
  return (
    <Alert variant="info">
      The pay period isn&apos;t set: a Manager sets it in Settings. Timesheets stay unavailable until then.
      {canSet && <> <Link to="/settings">Open Settings</Link></>}
    </Alert>
  )
}
