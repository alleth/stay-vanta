// Hold-until (Reservation Types phase 4). The API answers UTC and takes the
// hotel's own time; like the rest of the app, the device's clock is the hotel's.

const pad = (n) => String(n).padStart(2, '0')

/** A saved hold as a datetime-local value ('' when there is none). */
export function holdInput(iso) {
  if (!iso) return ''
  const d = new Date(iso)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

/** A datetime-local value as the API takes it ('' clears). */
export const holdValue = (input) => input.replace('T', ' ')

/** The latest hold the property's rules allow for a check-in date, as a datetime-local value. */
export function latestHold(checkIn, rules) {
  if (!checkIn || !rules) return ''
  const [y, m, d] = String(checkIn).slice(0, 10).split('-').map(Number)
  const day = new Date(y, m - 1, d - Number(rules.hold_latest_days_before))
  return `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}T${rules.hold_latest_time}`
}

export const fmtHold = (iso) => (iso
  ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' })
  : '')
