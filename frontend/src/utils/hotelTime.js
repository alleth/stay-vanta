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

// How far the hotel's clock is ahead of UTC at an instant, in ms.
function offsetMs(ms, timeZone) {
  const p = formatter(timeZone, {
    year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(ms)).reduce((acc, part) => ({ ...acc, [part.type]: part.value }), {})
  const whole = Math.floor(ms / 1000) * 1000
  return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - whole
}

/** A hotel date ("2026-12-09") and time ("08:30") as a UTC ISO string with Z. */
export function hotelToIso(ymd, hm, timeZone) {
  const [y, m, d] = ymd.split('-').map(Number)
  const [h, mi] = hm.split(':').map(Number)
  const naive = Date.UTC(y, m - 1, d, h, mi)
  const t = naive - offsetMs(naive - offsetMs(naive, timeZone), timeZone)
  return new Date(t).toISOString().replace('.000Z', 'Z')
}

/** {date: "2026-12-09", time: "08:30"} for a UTC ISO string, in the hotel's zone. */
export function hotelParts(iso, timeZone) {
  if (!iso) return { date: '', time: '' }
  const p = formatter(timeZone, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
    .formatToParts(new Date(iso)).reduce((acc, part) => ({ ...acc, [part.type]: part.value }), {})
  return { date: hotelDate(iso, timeZone), time: `${p.hour}:${p.minute}` }
}
