// Times and days on the time keeping screens are the hotel's, never the device's:
// the server sends UTC ISO strings and the property's IANA time zone name
// (`timezone` on GET /time/status), and every time is formatted through here.

const cache = new Map()
function formatter(timeZone, options) {
  const key = `${timeZone}|${JSON.stringify(options)}`
  if (!cache.has(key)) cache.set(key, new Intl.DateTimeFormat('en-PH', { timeZone, ...options }))
  return cache.get(key)
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

/** "8:02 AM" for a UTC ISO string, in the hotel's zone. */
export function formatClock(iso, timeZone) {
  if (!iso) return '—'
  return formatter(timeZone, { hour: 'numeric', minute: '2-digit', hour12: true }).format(new Date(iso))
}

/** The hotel day (YYYY-MM-DD) a UTC ISO string falls on. */
export function hotelDate(iso, timeZone) {
  const p = formatter(timeZone, { year: 'numeric', month: '2-digit', day: '2-digit' })
    .formatToParts(new Date(iso))
    .reduce((acc, part) => ({ ...acc, [part.type]: part.value }), {})
  return `${p.year}-${p.month}-${p.day}`
}

/** "2 Dec 2026" for a hotel day (YYYY-MM-DD), as it is (no time zone involved). */
export function formatDay(ymd) {
  if (!ymd) return '—'
  const [y, m, d] = ymd.split('-').map(Number)
  return `${d} ${MONTHS[m - 1]} ${y}`
}

/** "2 Dec, 8:02 AM" for a UTC ISO string: the day shows only when it differs from `refDay`. */
export function formatStamp(iso, timeZone, refDay = null) {
  if (!iso) return '—'
  const day = hotelDate(iso, timeZone)
  return day === refDay ? formatClock(iso, timeZone) : `${formatDay(day).slice(0, -5)}, ${formatClock(iso, timeZone)}`
}

/** Minutes as "3 h 12 min". */
export function formatMinutes(minutes) {
  const m = Math.max(0, Math.round(Number(minutes) || 0))
  const h = Math.floor(m / 60)
  if (h === 0) return `${m} min`
  return m % 60 === 0 ? `${h} h` : `${h} h ${m % 60} min`
}

/** The hotel's today (YYYY-MM-DD) plus `add` days. */
export function hotelDay(timeZone, add = 0) {
  return hotelDate(new Date(Date.now() + add * 86400000).toISOString(), timeZone)
}
