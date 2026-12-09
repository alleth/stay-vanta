// Words for the time keeping success notices (UI-016): past tense, what was done,
// no reasons and no names of actors. One map, like notices.js.
import { formatClock, formatDay } from './hotelTime'

export const TIME_NOTICES = {
  clockedIn: (entry, tz) => ({ kind: 'success', text: `Clocked in at ${formatClock(entry?.clocked_in_at, tz)}` }),
  clockedOut: (entry, tz) => ({ kind: 'success', text: `Clocked out at ${formatClock(entry?.clocked_out_at, tz)}` }),
  breakStarted: () => ({ kind: 'success', text: 'Break started' }),
  breakEnded: () => ({ kind: 'success', text: 'Break ended' }),
  timesheetSubmitted: () => ({ kind: 'success', text: 'Timesheet submitted' }),
  timesheetApproved: (sheet) => ({ kind: 'success', text: `Timesheet approved${sheet?.user_name ? `: ${sheet.user_name}` : ''}` }),
  timesheetReopened: (sheet) => ({ kind: 'success', text: `Timesheet reopened${sheet?.user_name ? `: ${sheet.user_name}` : ''}` }),
}

const who = (entry) => (entry?.user_name ? `: ${entry.user_name}${entry.business_date ? `, ${formatDay(entry.business_date).slice(0, -5)}` : ''}` : '')
Object.assign(TIME_NOTICES, {
  shiftAdded: (entry) => ({ kind: 'success', text: `Shift added${who(entry)}` }),
  shiftCorrected: (entry) => ({ kind: 'success', text: `Shift corrected${who(entry)}` }),
  shiftVoided: (entry) => ({ kind: 'success', text: `Shift voided${who(entry)}` }),
  shiftClosed: (entry) => ({ kind: 'success', text: `Open shift closed${who(entry)}` }),
})
