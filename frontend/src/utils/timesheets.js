import { formatDay } from './hotelTime'

export const STATUS = {
  open: { label: 'Open', variant: 'secondary' },
  submitted: { label: 'Submitted', variant: 'info' },
  approved: { label: 'Approved', variant: 'success' },
  reopened: { label: 'Reopened', variant: 'warning' },
}

// "1–15 Dec 2026" for a period; "28 Dec 2026 – 10 Jan 2027" across months.
export function periodText(start, end) {
  const a = formatDay(start).split(' ')
  const b = formatDay(end).split(' ')
  if (a[1] === b[1] && a[2] === b[2]) return `${a[0]}–${b[0]} ${b[1]} ${b[2]}`
  return `${formatDay(start)} – ${formatDay(end)}`
}

