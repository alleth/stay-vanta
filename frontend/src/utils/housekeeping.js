// Words for the Housekeeping screens: one map each, like the other utils.
// Cleanliness is never merged with occupancy or service status.
export const CLEANLINESS = {
  dirty: { label: 'Dirty', bg: 'warning' },
  cleaning: { label: 'Cleaning', bg: 'secondary' },
  cleaned: { label: 'Cleaned, awaiting inspection', short: 'Awaiting inspection', bg: 'info' },
  ready: { label: 'Ready', bg: 'success' },
}

export const HK_NOTICES = {
  taken: (t) => ({ kind: 'success', text: `Room ${t.room_number}: task taken` }),
  assigned: (t) => ({ kind: 'success', text: `Room ${t.room_number} assigned${t.assigned_to ? ` to ${t.assigned_to.name}` : ''}` }),
  started: (t) => ({ kind: 'success', text: `Room ${t.room_number}: cleaning started` }),
  cleaned: (t) => ({ kind: 'success', text: `Room ${t.room_number} marked cleaned` }),
  inspected: (t) => ({ kind: 'success', text: `Room ${t.room_number} is ready` }),
  sentBack: (t) => ({ kind: 'success', text: `Room ${t.room_number} sent back` }),
  voided: (t) => ({ kind: 'success', text: `Room ${t.room_number}: task voided` }),
  settings: (on) => ({ kind: 'success', text: on ? 'Inspection is required' : 'Inspection is switched off' }),
}

export const STALE = 'Someone else changed this task. The list has been reloaded.'

/** "2 h ago" / "35 min ago" from an ISO time and a `now` (ms) kept in state, never read in render. */
export function ageText(iso, nowMs) {
  if (!iso || !nowMs) return ''
  const m = Math.max(0, Math.round((nowMs - Date.parse(iso)) / 60000))
  if (m < 60) return `${m} min`
  const h = Math.floor(m / 60)
  return h < 24 ? `${h} h` : `${Math.floor(h / 24)} d`
}
