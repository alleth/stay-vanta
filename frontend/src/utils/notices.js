// Words for the success notices (UI-016 section 6), one entry per action, like
// accessEvents.js and configChanges.js: the same action reads the same
// everywhere. One line: what was done, then to what, past tense, in the terms
// of CLAUDE.md. Built from what the server returned, never from what was
// typed, and with no contact details, reasons or actor names.
//
// Each entry takes the API's response and the row it acted on, and returns a
// notice for notify(): { kind, text }.

const stay = (row) => [
  row?.room?.room_number != null ? `Room ${row.room.room_number}` : null,
  row?.guest?.full_name ?? null,
].filter(Boolean).join(' · ')

export const NOTICES = {
  // Front Desk → Add Booking ID: `saved` is the reservation the API returned.
  // `listStale`: the save went through but the list could not be refreshed.
  bookingIdAdded: (saved, row, listStale = false) => ({
    kind: 'success',
    text: `Booking ID ${saved?.booking_reference ?? ''} added${stay(row) ? `: ${stay(row)}` : ''}`.replace('  ', ' ')
      + (listStale ? '. The list could not be refreshed; reload the page to see it.' : ''),
  }),
}
