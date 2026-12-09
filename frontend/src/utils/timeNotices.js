// Words for the time keeping success notices (UI-016): past tense, what was done,
// no reasons and no names of actors. One map, like notices.js.
import { formatClock } from './hotelTime'

export const TIME_NOTICES = {
  clockedIn: (entry, tz) => ({ kind: 'success', text: `Clocked in at ${formatClock(entry?.clocked_in_at, tz)}` }),
  clockedOut: (entry, tz) => ({ kind: 'success', text: `Clocked out at ${formatClock(entry?.clocked_out_at, tz)}` }),
  breakStarted: () => ({ kind: 'success', text: 'Break started' }),
  breakEnded: () => ({ kind: 'success', text: 'Break ended' }),
  timesheetSubmitted: () => ({ kind: 'success', text: 'Timesheet submitted' }),
  timesheetApproved: (sheet) => ({ kind: 'success', text: `Timesheet approved${sheet?.user_name ? `: ${sheet.user_name}` : ''}` }),
  timesheetReopened: (sheet) => ({ kind: 'success', text: `Timesheet reopened${sheet?.user_name ? `: ${sheet.user_name}` : ''}` }),
}
