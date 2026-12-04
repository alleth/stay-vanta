// Success notices (UI-016 section 6) for Front Desk and invoices, in the same
// form as utils/notices.js: one line, what was done then to what, past tense,
// from what the server returned, falling back to the row acted on. A separate
// file so it doesn't collide with other open changes to that one.
import { formatMoney } from './format'

const stay = (saved, row) => {
  const room = saved?.room ?? row?.room
  const guest = saved?.guest ?? row?.guest
  return [room?.room_number != null ? `Room ${room.room_number}` : null, guest?.full_name ?? null]
    .filter(Boolean).join(' · ')
}

const done = (...parts) => ({ kind: 'success', text: parts.filter(Boolean).join(': ') })

const TRANSITION = { 'check-in': 'Checked in', 'check-out': 'Checked out', cancel: 'Reservation cancelled', 'no-show': 'Marked no-show' }

const SERVICE_DONE = {
  maintenance: 'Maintenance started', out_of_service: 'Taken out of service', in_service: 'Back in service',
}

export const DESK_NOTICES = {
  transition: (transition, saved, row) => done(TRANSITION[transition] ?? 'Saved', stay(saved, row)),
  reservationSaved: (saved, added, row) => done(added ? 'Reservation booked' : 'Reservation saved', stay(saved, row)),
  // `result` is null when a retry found the booking already closed.
  rebooked: (result, row) => (result
    ? done('Rebooked', stay(result.reservation, row))
    : {
      kind: 'info',
      text: 'This booking was already closed; nothing was rebooked again. Check the list: if the first try went through, the new booking is there.',
    }),
  reservationDeleted: (row) => done('Reservation deleted', stay(null, row)),
  roomChargePosted: (saved, row) => done('Room charge posted', stay(saved, row)),
  roomChargeReversed: (saved, row) => done('Room charge reversed', stay(saved, row)),
  roomService: (target, room) => done(SERVICE_DONE[target] ?? 'Room service changed', `Room ${room.room_number}`),
  lineReversed: (line) => done('Invoice line reversed', line?.description),
  invoiceRefunded: (amount, invoice) => done('Refund recorded',
    `${formatMoney(amount)} · invoice #${String(invoice.id).padStart(4, '0')}`),
}
