import { formatClock, formatDay, hotelDate } from './hotelTime'

// Words for a time entry's history (time_entry_events), like accessEvents.js.
// Names match TimeEntryEventsTable; closing an open shift is an entry_corrected. Unknown types read as their name.
const WORDS = {
  clocked_in: 'Clocked in',
  clocked_out: 'Clocked out',
  break_started: 'Started a break',
  break_ended: 'Ended a break',
  entry_added_by_manager: 'Shift added by a Manager',
  entry_corrected: 'Shift corrected by a Manager',
  entry_voided: 'Shift voided by a Manager',
}

export function timeEventLabel(event) {
  return WORDS[event] ?? String(event).replaceAll('_', ' ').replace(/^./, (c) => c.toUpperCase())
}

/** "5 Dec, 8:02 AM" for an event's `at`, in the hotel's zone. */
export function eventAt(iso, tz) {
  return `${formatDay(hotelDate(iso, tz)).slice(0, -5)}, ${formatClock(iso, tz)}`
}
