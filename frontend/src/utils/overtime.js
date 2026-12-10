// Every word of the overtime screens, once. "Overtime", never "OT"; hours, never money.
import { formatDay, hotelDate } from './hotelTime'

export const OT_STATUS = {
  pending: { label: 'Filed', bg: 'info' },
  approved: { label: 'Approved', bg: 'success' },
  declined: { label: 'Declined', bg: 'danger' },
  withdrawn: { label: 'Withdrawn', bg: 'secondary' },
  revoked: { label: 'Revoked', bg: 'warning' },
  expired: { label: 'Expired', bg: 'secondary' },
}

export const hoursText = (h) => {
  const n = Number(h)
  return `${Number.isInteger(n) ? n : n.toString()} ${n === 1 ? 'hour' : 'hours'}`
}
const dayShort = (ymd) => formatDay(ymd).slice(0, -5)

export const OT_WORDS = {
  readOnly: 'Your subscription is read-only.',
  quarters: 'Enter hours in quarters, for example 1.5.',
  alreadyFiled: 'You already filed overtime for this day.',
  willBeDecided: 'A manager will approve or decline this.',
  willAutoApprove: 'Approval is switched off for this property: this will be approved automatically and recorded as yours.',
  planned: 'Planned: the hours that count are the ones you actually work, up to this.',
  periodLocked: 'Ask a manager to reopen the timesheet first.',
  periodLockedManager: 'Reopen the timesheet first.',
  alreadyFiledFor: 'Overtime is already filed for this day.',
  willAutoApproveFor: 'Approval is switched off for this property: this will be approved automatically and recorded as theirs.',
  empty: 'You have not filed any overtime.',
  notice: (row) => ({ kind: 'success', text: `Overtime filed for ${dayShort(row.work_date)}: ${hoursText(row.hours)}` }),
  withdrawn: () => ({ kind: 'success', text: 'Request withdrawn' }),
}

// What happened to a request, with who and when ("Approved by Maria · 10 Dec").
export function outcomeText(r, tz, mine = true) {
  const when = r.decided_at ? ` · ${dayShort(tz ? hotelDate(r.decided_at, tz) : r.decided_at.slice(0, 10))}` : ''
  const why = r.decision_reason ? `: “${r.decision_reason}”` : ''
  if (r.status === 'approved') {
    return r.auto_approved ? 'Approved automatically: approval is switched off' : `Approved by ${r.decided_by?.name ?? 'a manager'}${when}`
  }
  if (r.status === 'declined') return `Declined by ${r.decided_by?.name ?? 'a manager'}${why}`
  if (r.status === 'revoked') return `Revoked by ${r.decided_by?.name ?? 'a manager'}${why}`
  if (r.status === 'withdrawn') return mine ? 'Withdrawn by you' : `Withdrawn by ${r.staff?.name ?? 'them'}`
  if (r.status === 'expired') return 'Expired before it was decided'
  return null
}

export const isQuarter = (v) => {
  const n = Number(v)
  return v !== '' && Number.isFinite(n) && n >= 0.25 && n <= 12 && Math.abs(n * 4 - Math.round(n * 4)) < 1e-9
}
