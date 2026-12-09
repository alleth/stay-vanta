// Names for booking sources and rooms, shared by Front Desk and Settings.

export const WALK_IN = 'walk_in'
// A booking made with the property itself: no channel sold it.
export const DIRECT = 'direct'

const FIXED = { [WALK_IN]: 'Walk-in', [DIRECT]: 'Direct Booking' }

/** Whether a channel (a booking source) sold this stay. */
export const isChannelSource = (code) => !(code in FIXED)

/** A source code as people read it: "Walk-in", "Direct Booking", or the source's name. */
export const sourceLabel = (bookingSources, code) =>
  FIXED[code] ?? bookingSources.find((s) => s.code === code)?.name ?? code

export const roomLabel = (r) => `Room ${r.room_number} — ${r.room_type ?? 'Room'}`
