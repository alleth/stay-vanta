import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// Rooms
export const listRooms = (propertyId, params = {}) =>
  client.get('/rooms', { params: withProp(params, propertyId) }).then((r) => r.data.rooms)

export const createRoom = (data, propertyId) =>
  client.post('/rooms', withProp(data, propertyId)).then((r) => r.data.room)

export const updateRoom = (id, data) =>
  client.patch(`/rooms/${id}`, data).then((r) => r.data.room)

// Deleting configuration needs a reason (step 9): it's kept with the change.
export const deleteRoom = (id, reason) =>
  client.delete(`/rooms/${id}`, { data: { reason } }).then((r) => r.data)

// Room rates
export const listRoomRates = (propertyId) =>
  client.get('/room-rates', { params: withProp({}, propertyId) }).then((r) => r.data.roomRates)

export const createRoomRate = (data, propertyId) =>
  client.post('/room-rates', withProp(data, propertyId)).then((r) => r.data.roomRate)

export const updateRoomRate = (id, data) =>
  client.patch(`/room-rates/${id}`, data).then((r) => r.data.roomRate)

// Booking sources — read-only from the frontend: the list a property books
// through (Cocotel, Agoda, ...) is created implicitly by typing a new name
// into "Add promo rate" (see createPromoRate/updatePromoRate below), not
// managed separately.
export const listBookingSources = (propertyId) =>
  client.get('/booking-sources', { params: withProp({}, propertyId) }).then((r) => r.data.bookingSources)

// Promo rates (admin-configured OTA nightly prices per booking source).
// `source_name` resolves-or-creates the booking source by name server-side.
export const listPromoRates = (propertyId) =>
  client.get('/promo-rates', { params: withProp({}, propertyId) }).then((r) => r.data.promoRates)

export const createPromoRate = (data, propertyId) =>
  client.post('/promo-rates', withProp(data, propertyId)).then((r) => r.data.promoRate)

export const updatePromoRate = (id, data) =>
  client.patch(`/promo-rates/${id}`, data).then((r) => r.data.promoRate)

export const deletePromoRate = (id, reason) =>
  client.delete(`/promo-rates/${id}`, { data: { reason } }).then((r) => r.data)

// Reservations
export const listReservations = (propertyId, params = {}) =>
  client.get('/reservations', { params: withProp(params, propertyId) }).then((r) => r.data.reservations)

// The Reservations table's paginated view → {reservations, total, page, limit}.
// `since` (YYYY-MM-DD) keeps finished stays from before it out; omit for all.
export const pageReservations = (propertyId, params = {}) =>
  client.get('/reservations', { params: withProp(params, propertyId) }).then((r) => r.data)

// The summary cards → {booked, checked_out_today, cancelled_today, no_shows_today, not_billed, open_invoices}.
export const reservationStats = (propertyId) =>
  client.get('/reservations/stats', { params: withProp({}, propertyId) }).then((r) => r.data)

export const createReservation = (data, propertyId) =>
  client.post('/reservations', withProp(data, propertyId)).then((r) => r.data.reservation)

// Fix a mistake made at booking (room, dates, source, discount) while the
// guest hasn't checked in yet. Blocked server-side once checked in, or once
// an advance-booking downpayment has been collected.
export const updateReservation = (id, data) =>
  client.patch(`/reservations/${id}`, data).then((r) => r.data.reservation)

// Admin only, with a reason (build step 8: a soft delete, recorded with who and
// why); refused once anything has been transacted against the reservation (a
// downpayment, charges on the invoice, food orders during the stay).
export const deleteReservation = (id, reason) =>
  client.delete(`/reservations/${id}`, { data: { reason } }).then((r) => r.data)

// The reservation's timeline (build step 8): its own events and the invoice
// events of its money, oldest first → {reservation_id, deleted, history}.
// Where a booking's price comes from (step 9): { basis, rate_source, current,
// history, config_changes, shows_actors, posted, notes }. Who changed the
// configuration is filled in only for a Manager (shows_actors).
export const reservationPrice = (id) =>
  client.get(`/reservations/${id}/price`).then((r) => r.data)

export const reservationHistory = (id) =>
  client.get(`/reservations/${id}/history`).then((r) => r.data)

// transition: 'check-in' | 'check-out' | 'cancel'
// `data` carries flags like { early_check_in: true } for the check-in transition.
export const transitionReservation = (id, transition, data = {}) =>
  client.post(`/reservations/${id}/${transition}`, data).then((r) => r.data.reservation)

// Post room charge: bills the stay onto the guest's open invoice (Not billed →
// Billed; Settled once that invoice is settled). The API refuses with a reason
// when nothing can be posted (no guest, no rate, cancelled).
export const postRoomCharge = (id) =>
  client.post(`/reservations/${id}/post-room-charge`).then((r) => r.data.reservation)

// Add Booking ID: fills an online booking's missing channel ID (blank or "-")
// while the reservation can still be edited. No reason needed; changing a real
// ID is an edit.
export const addBookingReference = (id, bookingReference) =>
  client.post(`/reservations/${id}/booking-reference`, { booking_reference: bookingReference })
    .then((r) => r.data.reservation)

// No-show (from the check-in date, no undo): what marking would do now →
// {allowed, refusal, reason_required, deposit_kept, downpayment_kept}.
export const noShowPreview = (id) =>
  client.get(`/reservations/${id}/no-show`).then((r) => r.data.no_show)

export const markNoShow = (id, reason) =>
  client.post(`/reservations/${id}/no-show`, reason ? { reason } : {}).then((r) => r.data.reservation)

// One reservation read again, or null. The API has no single-reservation read,
// so it is found in the list: the bookings on its check-in day, else the
// cancelled ones and the no-shows (the day's list leaves both out).
export async function findReservation(reservation, propertyId) {
  const ended = [{ status: 'cancelled' }, { status: 'no_show' }]
  const filters = ended.some((f) => f.status === reservation.status)
    ? [{ status: reservation.status }]
    : [{ on_date: String(reservation.check_in).slice(0, 10) }, ...ended]
  for (const filter of filters) {
    for (let page = 1; ; page += 1) {
      const result = await pageReservations(propertyId, { ...filter, page, limit: 100 })
      const found = result.reservations.find((r) => r.id === reservation.id)
      if (found) return found
      if (result.reservations.length === 0 || page * result.limit >= result.total) break
    }
  }
  return null
}

// Rebook: closes a booking that holds a deposit and makes a new one in one
// step; the guest is kept and the deposits move. → {reservation, previous}
export const rebookReservation = (id, data, propertyId) =>
  client.post(`/reservations/${id}/rebook`, withProp(data, propertyId)).then((r) => r.data)

// The other side of a Rebook, by id, or null. No single-reservation read and no
// date to narrow by, so the list is paged through.
export async function findReservationById(id, propertyId, filter = {}) {
  for (let page = 1; ; page += 1) {
    const result = await pageReservations(propertyId, { ...filter, page, limit: 100 })
    const found = result.reservations.find((r) => r.id === id)
    if (found) return found
    if (result.reservations.length === 0 || page * result.limit >= result.total) return null
  }
}

// Deposits: money taken for a reservation. Recording returns the reservation
// with its deposits; a Manager's refund returns the deposit.
export const recordDeposit = (id, data) =>
  client.post(`/reservations/${id}/deposits`, data).then((r) => r.data.reservation)

export const refundDeposit = (id, data) =>
  client.post(`/deposits/${id}/refund`, data).then((r) => r.data.deposit)

export const voidDeposit = (id, reason) =>
  client.post(`/deposits/${id}/void`, { reason }).then((r) => r.data.deposit)

// May a deposit be dated `date`, why not, and which collections exports
// already cover that day → {date, backdated, allowed, refusal, exports}.
// `forVoid`: asked before voiding a deposit received that day, so the exports
// (today included) need only the void permission.
export const checkDepositDate = (date, { forVoid = false } = {}) =>
  client.get('/deposit-date-check', { params: { date, ...(forVoid ? { for: 'void' } : {}) } })
    .then((r) => r.data.deposit_date)

// Reverse room charge (Manager, reason required): reverses the stay's room
// charge lines and downpayment credit on the open invoice (Billed → Not
// billed). Refused once the invoice is settled.
export const reverseRoomCharge = (id, reason) =>
  client.post(`/reservations/${id}/reverse-room-charge`, { reason }).then((r) => r.data.reservation)

// Extra charges (admin-configurable surcharges, e.g. early check-in).
export const listExtraCharges = (propertyId) =>
  client.get('/extra-charges', { params: withProp({}, propertyId) }).then((r) => r.data.extraCharges)

export const createExtraCharge = (data, propertyId) =>
  client.post('/extra-charges', withProp(data, propertyId)).then((r) => r.data.extraCharge)

export const updateExtraCharge = (id, data) =>
  client.patch(`/extra-charges/${id}`, data).then((r) => r.data.extraCharge)

export const deleteExtraCharge = (id, reason) =>
  client.delete(`/extra-charges/${id}`, { data: { reason } }).then((r) => r.data)

// Room service availability (final review G4): in_service | maintenance |
// out_of_service, with a reason (required to start maintenance or take a room
// out of service). Occupancy follows check-in and check-out only.
export const setRoomService = (id, serviceStatus, reason) =>
  client.post(`/rooms/${id}/service`, { service_status: serviceStatus, ...(reason ? { reason } : {}) })
    .then((r) => r.data.room)

// A room's service history (Managers): before, after, who, why, request id.
export const roomHistory = (id, page = 1) =>
  client.get(`/rooms/${id}/history`, { params: { page } }).then((r) => r.data)
