import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import {
  Tab, Tabs, Card, Table, Button, Badge, Modal, Form, Alert, Spinner, ListGroup, InputGroup, Pagination,
} from '../components/ui'
import { useProperty } from '../context/PropertyContext'
import { useAuth } from '../context/AuthContext'
import { P } from '../auth/permissions'
import { formatMoney } from '../utils/format'
import { matchGuests, listGuests } from '../api/guests'
import ExportButton from '../components/ExportButton'
import { SkeletonTable, SkeletonCards } from '../components/Skeleton'
import NationalityField from '../components/NationalityField'
import { nationalityForType, LOCAL_NATIONALITY } from '../utils/nationalities'
import { SummaryGroup, SummaryRow } from '../components/StatCard'
import { InvoicesPanel } from '../components/finance/InvoicesPanel'
import { BILLING_STATE, roomStatusLabel, roomServiceLabel } from '../utils/roles'
import RoomServiceHistory from '../components/RoomServiceHistory'
import {
  listRooms, setRoomService, listRoomRates, listBookingSources, listPromoRates,
  listReservations, pageReservations, reservationStats,
  createReservation, updateReservation, deleteReservation, transitionReservation,
  postRoomCharge, reverseRoomCharge, addBookingReference,
  listExtraCharges, findReservation, findReservationById, rebookReservation,
} from '../api/frontdesk'
import { describeError } from '../utils/apiError'
import { useSubmit } from '../hooks/useSubmit'
import { NOTICES } from '../utils/notices'
import { DESK_NOTICES } from '../utils/deskNotices'
import { notify } from '../utils/notify'
import { actorLabel } from '../utils/actors'
import ReasonModal from '../components/ReasonModal'
import NoShowModal from '../components/NoShowModal'
import { reservationRules } from '../api/settings'
import { fmtHold, holdInput, holdValue, latestHold } from '../utils/holds'
import RefundMethodSelect from '../components/RefundMethodSelect'
import { newRefundKey } from '../utils/refunds'
import ReservationHistory from '../components/ReservationHistory'
import ReservationPrice from '../components/ReservationPrice'
import HousekeepingTab from '../components/housekeeping/HousekeepingTab'
import WorkOrdersTab from '../components/workorders/WorkOrdersTab'
import CleanlinessChip from '../components/housekeeping/Chip'
import { DIRECT, WALK_IN, isChannelSource, sourceLabel } from '../utils/bookingLabels'
import DepositFields from '../components/DepositFields'
import { DepositList, RecordDepositModal, RefundDepositModal, VoidDepositModal } from '../components/ReservationDeposits'
import { depositAmount, depositBody, depositsOnHand, emptyDeposit, isWallet } from '../utils/deposits'

// Standard check-in is from noon; arriving earlier in the day is an early check-in.
const isEarlyCheckInNow = () => new Date().getHours() < 12

// Today on the device's own clock (the hotel's), not UTC.
const todayStr = () => new Date().toLocaleDateString('en-CA')
// Monday of the current week as YYYY-MM-DD.
function startOfWeek() {
  const d = new Date()
  d.setDate(d.getDate() - ((d.getDay() + 6) % 7))
  return d.toLocaleDateString('en-CA')
}

const RESERVATIONS_PER_PAGE = 25

// 'walk_in' is fixed — always available, never admin-managed, never eligible
// for a promo rate. Every other source comes from the property's own
// `booking_sources` (created by promo-rate saves in Settings), replacing what used to be a
// hardcoded OTA list.
const ONLINE = 'online'

// The three ways a booking reaches the desk. Only an online one carries a
// channel's paperwork: its booking ID, its promotion and the rate it sold at.
const BOOKING_TYPES = [
  { id: WALK_IN, label: 'Walk-in', hint: 'Guest is here now' },
  { id: DIRECT, label: 'Direct booking', hint: 'Booked with the property' },
  { id: ONLINE, label: 'Online booking', hint: 'Agoda, Cocotel, …' },
]

// The longest reason the API keeps for a reservation change.
const REASON_MAX = 500

// The promo multiplier that applies to a source + room: the admin's
// room-specific row wins over a property-wide one; null when none is
// configured. The promo nightly price is the room's base rate × this.
function resolvePromoMultiplier(promoRates, source, roomId) {
  const forSource = promoRates.filter((p) => p.source === source)
  const specific = roomId ? forSource.find((p) => p.room_id === Number(roomId)) : null
  const found = specific ?? forSource.find((p) => p.room_id === null)
  return found ? Number(found.multiplier) : null
}

// The room's original nightly rate, mirroring the backend's resolveBaseRate:
// a room-specific rate wins, else the cheapest property-wide one, else 0.
function resolveBaseRate(rates, roomId) {
  const cheapest = (list) =>
    list.length ? Math.min(...list.map((rt) => Number(rt.base_rate))) : null
  const specific = cheapest(rates.filter((rt) => rt.room_id === Number(roomId)))
  return specific ?? cheapest(rates.filter((rt) => rt.room_id === null)) ?? 0
}

const ROOM_VARIANT = { available: 'success', occupied: 'danger', maintenance: 'warning', out_of_service: 'secondary' }
// A room can be sold when nobody is in it and it's in service (G4). Occupancy is
// `status` (occupied | available), service is `service_status`: never read
// maintenance from `status` (G8).
const inService = (r) => (r.service_status ?? 'in_service') === 'in_service'
const sellable = (r) => r.status !== 'occupied' && inService(r)
const RES_VARIANT = { booked: 'secondary', checked_in: 'primary', checked_out: 'success', cancelled: 'dark', no_show: 'dark' }
const statusLabel = (status) => (status === 'no_show' ? 'No-show' : status.replace('_', ' '))
// A reservation replaced by Rebook stays `cancelled`, and reads as Rebooked.
const reservationStatus = (r) => (r.status === 'cancelled' && r.rebooked_to_id ? 'Rebooked' : statusLabel(r.status))
// The server's refusal of a second Rebook: the booking is already closed.
const ALREADY_REBOOKED = /rebook a reservation that is cancelled/i
// Ended without a stay: they hold no room and can't be billed.
const neverStayed = (r) => r.status === 'cancelled' || r.status === 'no_show'

// The statutory discounts a guest can qualify for. A booking carries one
// beneficiary row per qualified guest (a room can hold several), so these are
// counted per row rather than read off a single flag.
const DISCOUNT_KINDS = [
  { type: 'senior', label: 'senior' },
  { type: 'pwd', label: 'PWD' },
]

const fmtDateTime = (s) => (s ? new Date(s).toLocaleString() : null)

// The booking form's running estimate, itemized the way the invoice will be:
// the room subtotal, then each discount that was applied as its own line
// (negative), then the total. Shared by the side rail (wider screens) and the Pricing section (phones) so the two
// can't drift apart.
// Why a reservation can't be edited by this user, or null when it can. The
// row always opens; this decides whether the modal opens editable or as a
// read-only view. Mirrors ReservationsController::edit()/delete().
function editBlockReason(r, canCorrect) {
  if (r.deleted_at) return 'This reservation was deleted. Its history is kept below.'
  if (r.room_charge_invoice === 'settled') {
    return 'Its invoice is settled, so it can no longer be edited or deleted.'
  }
  if (r.rebooked_to_id) return 'It was rebooked: the new booking replaces it.'
  if (r.status === 'cancelled') return 'A cancelled reservation can’t be edited.'
  if (r.status === 'no_show') return 'Marked as a no-show; it can’t be edited.'
  if (r.status !== 'booked' && !canCorrect) return 'Only a Manager can change a stay that’s checked in or out.'
  return null
}

// A Booking ID counts only if it has a letter or digit ("-" is a placeholder),
// as on the server (ReservationsTable::isRealBookingReference()).
const isRealBookingId = (v) => /[\p{L}\p{N}]/u.test(v ?? '')

// An online booking still waiting for its channel's Booking ID.
const missingBookingId = (r) =>
  isChannelSource(r.source) && !neverStayed(r) && !r.deleted_at && !isRealBookingId(r.booking_reference)

// Whether this user may add the missing ID now: the same rule as an edit
// (ReservationsController::editRefusal()). A booking before check-in without a
// downpayment; a started stay only for a Manager, until its room charge posts;
// never once settled.
function mayAddBookingId(r, canCorrect) {
  if (!missingBookingId(r) || editBlockReason(r, canCorrect)) return false
  if (Number(r.downpayment) > 0) return false
  if (r.status !== 'booked' && r.billing_state !== 'not_billed') return false
  return true
}

// The Rooms card: one occupancy figure and a bar split by status, instead of
// three separate tiles for parts of the same whole. Solid saturated fills
// read correctly in both themes, so the segments need no dark: pairs.
function RoomsOccupancy({ counts }) {
  const total = counts.available + counts.occupied + counts.maintenance + (counts.outOfService ?? 0)
  const pct = (n) => (total > 0 ? `${(n / total) * 100}%` : '0%')
  return (
    <>
      <div className="flex items-baseline gap-2">
        <span className="sv-serif text-2xl font-bold tabular-nums">{counts.occupied}</span>
        <span className="text-sm text-muted">of {total} room{total === 1 ? '' : 's'} occupied</span>
      </div>
      <div className="mt-2 flex h-2 overflow-hidden rounded-full bg-subtle"
        role="img"
        aria-label={`${counts.occupied} occupied, ${counts.available} vacant, ${counts.maintenance} in maintenance, ${counts.outOfService ?? 0} out of service`}>
        <div className="bg-red-500" style={{ width: pct(counts.occupied) }} />
        <div className="bg-emerald-500" style={{ width: pct(counts.available) }} />
        <div className="bg-amber-500" style={{ width: pct(counts.maintenance) }} />
        <div className="bg-slate-500" style={{ width: pct(counts.outOfService ?? 0) }} />
      </div>
      <div className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-muted">
        <span className="inline-flex items-center gap-1">
          <span className="h-2 w-2 rounded-full bg-red-500" />{counts.occupied} occupied
        </span>
        <span className="inline-flex items-center gap-1">
          <span className="h-2 w-2 rounded-full bg-emerald-500" />{counts.available} vacant
        </span>
        <span className="inline-flex items-center gap-1">
          <span className="h-2 w-2 rounded-full bg-amber-500" />{counts.maintenance} maintenance
        </span>
        {counts.outOfService > 0 && (
          <span className="inline-flex items-center gap-1">
            <span className="h-2 w-2 rounded-full bg-slate-500" />{counts.outOfService} out of service
          </span>
        )}
      </div>
    </>
  )
}

function EstimateBreakdown({ subtotalLabel, subtotal, discounts, extras = [], total }) {
  if (subtotal <= 0) {
    return <div className="sv-serif mt-1 text-xl font-bold">—</div>
  }
  return (
    <div className="mt-2 text-xs">
      <div className="flex items-baseline justify-between gap-2">
        <span className="text-muted">{subtotalLabel}</span>
        <span className="tabular-nums">{formatMoney(subtotal)}</span>
      </div>
      {discounts.map((d) => (
        <div key={d.label} className="mt-1 flex items-baseline justify-between gap-2">
          <span className="text-muted">{d.label}</span>
          <span className="whitespace-nowrap tabular-nums text-emerald-700 dark:text-emerald-400">
            −{formatMoney(d.amount)}
          </span>
        </div>
      ))}
      {/* Added after the discounts, which don't cover them. */}
      {extras.map((x) => (
        <div key={x.label} className="mt-1 flex items-baseline justify-between gap-2">
          <span className="text-muted">{x.label}</span>
          <span className="whitespace-nowrap tabular-nums">+{formatMoney(x.amount)}</span>
        </div>
      ))}
      <div className="mt-2 flex items-baseline justify-between gap-2 border-t border-line pt-2">
        <span className="font-medium uppercase tracking-[0.04em] text-muted">Total</span>
        <span className="sv-serif text-xl font-bold tabular-nums">{formatMoney(total)}</span>
      </div>
    </div>
  )
}

// Allowed manual status changes per current room status. A room becomes
// `occupied` only by booking + checking in a guest (so picking "occupied" opens
// the reservation flow), and returns to `available` automatically on check-out.
// Service changes a room card offers (G4): what each one does, and why it asks.
const SERVICE_ACTIONS = {
  maintenance: {
    title: 'Start maintenance',
    description: 'The room comes off sale for now: no guest can check in until maintenance is done. Bookings for later dates stay. Say what needs fixing.',
  },
  out_of_service: {
    title: 'Take out of service',
    description: 'The room can’t be booked or checked into until it’s returned to service. Say why.',
  },
  in_service: {
    title: 'Back in service',
    description: 'The room can be sold and checked into again.',
  },
}

/**
 * A room card's actions (G4): book it, start or end maintenance (Front Desk
 * and Managers), take it out of service or return it (Managers), and its
 * service history (Managers). Occupancy is never set by hand (R4).
 */
function RoomActions({ room, can, onBook, onService, onHistory }) {
  const service = room.service_status ?? 'in_service'
  const canChange = can(P.ROOMS_ROOM_UPDATE_STATUS)
  const canRemove = can(P.ROOMS_ROOM_REMOVE_FROM_SERVICE)
  return (
    <div className="flex flex-wrap gap-1">
      {service === 'in_service' && room.status !== 'occupied' && can(P.FRONT_DESK_RESERVATION_MANAGE) && (
        <Button size="sm" variant="outline-primary" onClick={onBook}>New booking</Button>
      )}
      {service === 'in_service' && canChange && (
        <Button size="sm" variant="outline-secondary" onClick={() => onService('maintenance')}>Maintenance</Button>
      )}
      {service === 'maintenance' && canChange && (
        <Button size="sm" variant="outline-success" onClick={() => onService('in_service')}>Maintenance done</Button>
      )}
      {service !== 'out_of_service' && canRemove && (
        <Button size="sm" variant="outline-danger" onClick={() => onService('out_of_service')}>Out of service</Button>
      )}
      {service === 'out_of_service' && canRemove && (
        <Button size="sm" variant="outline-success" onClick={() => onService('in_service')}>Return to service</Button>
      )}
      {can(P.ROOMS_ROOM_VIEW_HISTORY) && (
        <Button size="sm" variant="link" onClick={onHistory}>History</Button>
      )}
    </div>
  )
}

export default function FrontDesk() {
  const { propertyId } = useProperty()
  const { can } = useAuth()
  // Rooms, rates, promo rates and extra charges are set up in Settings (step 9).
  const canSetUpRooms = can(P.SETTINGS_ROOM_MANAGE)
  // Anyone can fix a booking before check-in; a Manager can also correct (or
  // delete) a stay that's under way or over — the backend decides the rest.
  const canCorrect = can(P.FRONT_DESK_RESERVATION_CORRECT)
  const canDelete = can(P.FRONT_DESK_RESERVATION_DELETE)
  // Reverse room charge (elevated: a Manager, with a reason).
  const canReverse = can(P.FINANCE_INVOICE_REVERSE)
  // Every row opens its reservation; whether it opens editable is
  // editBlockReason()'s call (the backend enforces the same rules).
  const [rooms, setRooms] = useState([])
  const [rates, setRates] = useState([])
  const [bookingSources, setBookingSources] = useState([])
  const [promoRates, setPromoRates] = useState([])
  // Three separate views of reservations, each fetched for its own purpose —
  // the table's current page, the calendar date's stays, and the card counts —
  // so none of them is computed from a truncated list.
  const [reservations, setReservations] = useState([]) // the table's page
  const [resTotal, setResTotal] = useState(0)
  const [resPage, setResPage] = useState(1)
  const [calReservations, setCalReservations] = useState([])
  const [resStats, setResStats] = useState({ booked: 0, checked_out_today: 0, cancelled_today: 0, not_billed: 0, open_invoices: 0 })
  const [extraCharges, setExtraCharges] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState(null)
  const [modal, setModal] = useState(null) // { type: 'reservation', reservation? }
  const [reservationRoomId, setReservationRoomId] = useState(null)
  const [reservationDate, setReservationDate] = useState(null)
  const [calDate, setCalDate] = useState(todayStr)
  // Operations' "holds past their time" line opens this list.
  const [searchParams, setSearchParams] = useSearchParams()
  const [resHoldExpired, setResHoldExpired] = useState(() => searchParams.get('hold') === 'expired')
  const [resFilter, setResFilter] = useState(resHoldExpired ? 'all' : 'today') // today | week | all
  // Set by clicking the Receivables "not billed" figure: the table then lists
  // exactly what that number counts.
  const [resBilling, setResBilling] = useState(null) // null | 'not_billed'
  // Online bookings still waiting for the channel's Booking ID.
  const [resMissingId, setResMissingId] = useState(false)
  const [bookingIdFor, setBookingIdFor] = useState(null) // reservation getting its Booking ID
  // Controlled so the summary cards can jump to the list behind a number.
  // `?tab=housekeeping|workorders` (Operations' attention lines) opens that tab when its permission is held.
  const [tab, setTab] = useState(() => {
    const want = searchParams.get('tab')
    if (want === 'housekeeping' && can(P.ROOMS_HOUSEKEEPING_VIEW)) return 'housekeeping'
    if (want === 'workorders' && can(P.ROOMS_WORKORDER_VIEW)) return 'workorders'
    return 'reservations'
  })
  const [pending, setPending] = useState(null) // key of the in-flight inline action
  const [earlyConfirm, setEarlyConfirm] = useState(null) // reservation pending an early check-in
  const [checkOutOf, setCheckOutOf] = useState(null) // reservation pending check-out
  const [noShowOf, setNoShowOf] = useState(null) // booking being marked a no-show
  const [reverseFor, setReverseFor] = useState(null) // reservation whose room charge is being reversed
  const [cancelRefund, setCancelRefund] = useState(null) // {reservation, method, reason}: an advance booking being cancelled
  const [cancelWithReason, setCancelWithReason] = useState(null) // a stay with charges being cancelled
  const today = todayStr()

  // Front Desk shows a "fresh start" each day: pending bookings (booked /
  // checked_in) always show, but completed transactions (checked_out /
  // cancelled) only show if they happened within the selected window — the
  // server applies it, since the table is paginated there.
  const since = resFilter === 'all' || resFilter === 'deleted' ? undefined
    : resFilter === 'week' ? startOfWeek() : today
  // A Manager's read-only view of deleted reservations (build step 8).
  const deletedOnly = resFilter === 'deleted' ? 'only' : undefined

  const refresh = useCallback(async () => {
    if (!propertyId) return
    try {
      const [rm, rt, bs, pr, pageData, cal, st, ec] = await Promise.all([
        listRooms(propertyId), listRoomRates(propertyId), listBookingSources(propertyId),
        listPromoRates(propertyId),
        pageReservations(propertyId, {
          page: resPage, limit: RESERVATIONS_PER_PAGE, since, billing: resBilling ?? undefined, deleted: deletedOnly,
          booking_reference: resMissingId ? 'missing' : undefined,
          hold: resHoldExpired ? 'expired' : undefined,
        }),
        listReservations(propertyId, { on_date: calDate }),
        reservationStats(propertyId), listExtraCharges(propertyId),
      ])
      setRooms(rm)
      setRates(rt)
      setBookingSources(bs)
      setPromoRates(pr)
      // A delete can empty the last page; step back rather than show nothing.
      if (pageData.reservations.length === 0 && resPage > 1) setResPage((p) => p - 1)
      setReservations(pageData.reservations)
      setResTotal(pageData.total ?? 0)
      setCalReservations(cal)
      setResStats(st)
      setExtraCharges(ec)
      setError(null)
    } catch {
      setError('Could not load front desk data.')
    } finally {
      setLoading(false)
    }
  }, [propertyId, resPage, since, resBilling, resMissingId, resHoldExpired, calDate, deletedOnly])

  // The active early check-in fee (0 if none) — shown in the warning and billed
  // automatically by the backend when an early check-in is confirmed.
  const earlyFee = useMemo(() => {
    const c = extraCharges.find((x) => x.code === 'early_check_in' && x.is_active)
    return c ? Number(c.amount) : 0
  }, [extraCharges])

  useEffect(() => {
    // State updates occur after the awaited fetch; safe data effect.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    refresh()
  }, [refresh])

  const availableRooms = useMemo(() => rooms.filter(sellable), [rooms])

  // At-a-glance counts. A `booked` reservation is a pending stay; once checked in
  // the room is "occupied" (counted there, not as a reservation). The checked-out
  // and cancelled cards monitor what happened *today*.
  const counts = useMemo(() => ({
    available: rooms.filter(sellable).length,
    occupied: rooms.filter((r) => r.status === 'occupied').length,
    // A vacant room off service (G4): maintenance, or out of service until further notice.
    maintenance: rooms.filter((r) => r.status !== 'occupied' && (r.service_status ?? 'in_service') === 'maintenance').length,
    outOfService: rooms.filter((r) => r.status !== 'occupied' && r.service_status === 'out_of_service').length,
    reservations: resStats.booked,
    checkedOutToday: resStats.checked_out_today,
    cancelledToday: resStats.cancelled_today,
    noShowsToday: resStats.no_shows_today ?? 0,
    notBilled: resStats.not_billed ?? 0,
    openInvoices: resStats.open_invoices ?? 0,
  }), [rooms, resStats])

  const resPages = Math.max(1, Math.ceil(resTotal / RESERVATIONS_PER_PAGE))

  // Date filter: which rooms are free, and which reservations fall on calDate
  // (the server returns only stays touching it). A reservation occupies a room
  // for the nights [check_in, check_out), so the check-out day is free again.
  const occupiedOnDate = useMemo(() => {
    const occ = new Set()
    for (const r of calReservations) {
      if (neverStayed(r) || !r.check_in || !r.check_out) continue
      if (r.check_in <= calDate && calDate < r.check_out) occ.add(r.room_id)
    }
    return occ
  }, [calReservations, calDate])

  const availableOnDate = useMemo(
    // Only rooms in service can be sold (G4); occupancy comes from the stays.
    () => rooms.filter((r) => inService(r) && !occupiedOnDate.has(r.id)),
    [rooms, occupiedOnDate],
  )

  // Reservations touching the date (inclusive of arrival & departure days).
  const reservationsOnDate = useMemo(
    () => calReservations.filter((r) =>
      !neverStayed(r) && r.check_in && r.check_out
      && r.check_in <= calDate && calDate <= r.check_out),
    [calReservations, calDate],
  )

  async function runTransition(id, transition, data = {}) {
    setPending(`${transition}-${id}`)
    setError(null)
    try {
      const saved = await transitionReservation(id, transition, data)
      notify(DESK_NOTICES.transition(transition, saved, reservations.find((r) => r.id === id)))
      await refresh()
    } catch (ex) {
      setError(describeError(ex, 'Action failed.'))
    } finally {
      setPending(null)
    }
  }

  // Button entry point. Check-in before noon routes through the early check-in
  // warning; check-out confirms first (it posts the room charge).
  function onTransition(r, transition) {
    if (transition === 'check-in') {
      if (isEarlyCheckInNow()) { setEarlyConfirm(r); return }
      runTransition(r.id, 'check-in')
      return
    }
    if (transition === 'check-out') { setCheckOutOf(r); return }
    // Cancelling with a deposit (or an earlier downpayment) keeps 10% and
    // returns 90%: a refund (cash out today), so it asks how the money went back.
    if (transition === 'cancel'
      && (depositsOnHand(r) > 0 || (r.status === 'booked' && Number(r.downpayment) > 0))) {
      setCancelRefund({ reservation: r, method: '', reference: '' })
      return
    }
    // Once money was taken (charges posted, or the guest is in the room with
    // charges likely), cancelling records why (build step 8, R2).
    if (transition === 'cancel' && (r.status === 'checked_in' || r.billing_state === 'billed')) {
      setCancelWithReason(r)
      return
    }
    runTransition(r.id, transition)
  }

  // Post room charge: bills the stay onto the guest's open invoice. Billing
  // state then follows the invoice (Billed, then Settled once it's settled).
  // The undo is Reverse room charge: a Manager, with a reason, while the
  // invoice is open (recorded in invoice_events; lines are never deleted).
  async function onPostCharge(r) {
    setPending(`charge-${r.id}`)
    setError(null)
    try {
      const saved = await postRoomCharge(r.id)
      notify(DESK_NOTICES.roomChargePosted(saved, r))
      await refresh()
    } catch (ex) {
      setError(describeError(ex, 'Could not post the room charge.'))
    } finally {
      setPending(null)
    }
  }

  // A room's service availability (G4): { room, target } while the reason
  // dialog is open. Occupancy is never set here: it follows check-in and
  // check-out.
  const [serviceChange, setServiceChange] = useState(null)
  const [roomHistoryOf, setRoomHistoryOf] = useState(null)

  function openReservation(roomId = null, date = null) {
    setReservationRoomId(roomId)
    setReservationDate(date)
    setModal({ type: 'reservation' })
  }

  // `?new=1` (Operations' quick action) opens the New reservation dialog once, when rooms are in.
  const wantsNew = searchParams.get('new') === '1'
  useEffect(() => {
    if (!wantsNew || availableRooms.length === 0) return
    // eslint-disable-next-line react-hooks/set-state-in-effect
    openReservation()
    setSearchParams({}, { replace: true })
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [wantsNew, availableRooms.length])

  if (!propertyId)
    return <Alert variant="info">Select or create a property to use the front desk.</Alert>

  return (
    <div>
      <h1 className="mb-4 text-2xl font-bold">Front Desk</h1>
      {error && <Alert variant="danger" onClose={() => setError(null)} dismissible>{error}</Alert>}

      {loading ? (
        <>
          <SkeletonCards count={3} />
          <SkeletonTable rows={5} />
        </>
      ) : (
        <>
        {/* Three questions instead of eight tiles: how full are the rooms,
            what happened today, and what's outstanding. The last one is
            ringed when anything is owed, and its figures open the list behind
            them. */}
        <div className="mb-4 grid grid-cols-1 gap-3 md:grid-cols-3">
          <SummaryGroup label="Rooms">
            <RoomsOccupancy counts={counts} />
          </SummaryGroup>
          <SummaryGroup label="Today">
            <SummaryRow value={counts.reservations} label="upcoming bookings" variant="primary" />
            <SummaryRow value={counts.checkedOutToday} label="checked out today" variant="secondary" />
            <SummaryRow value={counts.cancelledToday} label="cancelled today" variant="secondary" />
            <SummaryRow value={counts.noShowsToday} label="no-shows today" variant="secondary" />
          </SummaryGroup>
          <SummaryGroup label="Receivables" highlight={counts.notBilled + counts.openInvoices > 0}>
            <SummaryRow value={counts.notBilled} label="not billed"
              variant={counts.notBilled > 0 ? 'warning' : 'secondary'}
              title="Started stays with no room charge posted. Show them in the table."
              onClick={() => { setResBilling('not_billed'); setResFilter('all'); setResPage(1); setTab('reservations') }} />
            <SummaryRow value={counts.openInvoices} label="outstanding invoices"
              variant={counts.openInvoices > 0 ? 'warning' : 'secondary'}
              title="Open the Invoices tab"
              onClick={() => setTab('invoices')} />
          </SummaryGroup>
        </div>

        <Tabs activeKey={tab} onSelect={setTab} className="mb-4">
          {/* ---- Reservations ---- */}
          <Tab eventKey="reservations" title={`Reservations (${resTotal})`}>
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
              <div className="flex flex-wrap items-center gap-2">
                <Form.Group className="mb-0 flex items-center gap-2">
                  <Form.Label className="mb-0 text-muted">Show</Form.Label>
                  <Form.Select size="sm" value={resFilter} style={{ width: 'auto' }}
                    onChange={(e) => {
                      setResFilter(e.target.value)
                      if (e.target.value === 'deleted') { setResMissingId(false); setResHoldExpired(false) }
                      setResPage(1)
                    }}>
                    <option value="today">Today&apos;s activity</option>
                    <option value="week">This week</option>
                    <option value="all">All</option>
                    {canDelete && <option value="deleted">Deleted</option>}
                  </Form.Select>
                </Form.Group>
                {resBilling === 'not_billed' && (
                  <Button size="sm" variant="outline-secondary" title="Show every reservation again"
                    onClick={() => { setResBilling(null); setResPage(1) }}>
                    Not billed only ✕
                  </Button>
                )}
                {resFilter !== 'deleted' && (
                  <Button size="sm" variant={resMissingId ? 'outline-primary' : 'outline-secondary'}
                    aria-pressed={resMissingId}
                    title={resMissingId
                      ? 'Show every reservation again'
                      : 'Online bookings still waiting for the channel’s Booking ID'}
                    onClick={() => {
                      // Over every date, like the not billed list: a gap
                      // from last week is still a gap.
                      if (!resMissingId) setResFilter('all')
                      setResMissingId(!resMissingId)
                      setResPage(1)
                    }}>
                    {resMissingId ? 'Booking ID missing ✕' : 'Booking ID missing'}
                  </Button>
                )}
                {resFilter !== 'deleted' && (
                  <Button size="sm" variant={resHoldExpired ? 'outline-primary' : 'outline-secondary'}
                    aria-pressed={resHoldExpired}
                    title={resHoldExpired ? 'Show every reservation again' : 'Bookings whose hold-until has passed'}
                    onClick={() => {
                      if (!resHoldExpired) setResFilter('all')
                      else setSearchParams({}, { replace: true })
                      setResHoldExpired(!resHoldExpired)
                      setResPage(1)
                    }}>
                    {resHoldExpired ? 'Hold expired ✕' : 'Hold expired'}
                  </Button>
                )}
              </div>
              <div className="flex items-center gap-2">
                {can(P.FRONT_DESK_RESERVATION_EXPORT) && (
                  <ExportButton what="reservations" dateLabel="check-in date" path="/reservations/export" dataset="reservations" />
                )}
                <Button onClick={() => openReservation()} disabled={availableRooms.length === 0}>
                  New reservation
                </Button>
              </div>
            </div>
            <Card>
              <Table hover>
                <thead>
                  <tr>
                    <th>Guest</th><th>Room</th><th>Dates</th><th>Source</th>
                    <th className="text-right">Total</th><th>Status</th><th>Billing</th>
                    <th>Logs</th><th>Booked by</th><th className="text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {reservations.length === 0 && (
                    <tr><td colSpan={10} className="py-6 text-center text-muted">No reservations to show.</td></tr>
                  )}
                  {reservations.map((r) => (
                    <tr key={r.id}
                      className={[
                        neverStayed(r) && 'text-muted',
                        'cursor-pointer',
                      ].filter(Boolean).join(' ')}
                      title={editBlockReason(r, canCorrect)
                        ? 'Click to view the details'
                        : canDelete ? 'Click to view, edit or delete' : 'Click to view or edit this booking'}
                      onClick={() => setModal({ type: 'reservation', reservation: r })}>
                      <td className="font-semibold">
                        {r.guest?.full_name ?? '—'}{' '}
                        {r.guest && (
                          <Badge bg="light" className="font-normal">{r.guest.guest_type}</Badge>
                        )}
                      </td>
                      <td>{r.room?.room_number ?? '—'}</td>
                      <td className="text-xs">{r.check_in} → {r.check_out}</td>
                      <td className="text-xs">
                        {sourceLabel(bookingSources, r.source)}
                        {missingBookingId(r) && (
                          <Badge bg="warning" className="ml-1"
                            title="Add the channel’s Booking ID while the reservation can still be edited.">
                            Booking ID missing
                          </Badge>
                        )}
                        {/* One badge per qualified guest, since a room can
                            hold several — "senior ×2" beats a bare flag. */}
                        {DISCOUNT_KINDS.map(({ type, label }) => {
                          const n = (r.reservation_discounts ?? [])
                            .filter((d) => d.discount_type === type).length
                          return n > 0 && (
                            <Badge key={type} bg="info" className="ml-1">
                              {label}{n > 1 ? ` ×${n}` : ''}
                            </Badge>
                          )
                        })}
                        {Number(r.discount_amount) > 0 && (
                          <Badge bg="info" className="ml-1">referral</Badge>
                        )}
                      </td>
                      <td className="text-right">
                        {formatMoney(r.quote?.total)}
                        {r.promo_rate !== null && r.promo_rate !== undefined && (
                          <div className="whitespace-nowrap text-[11px] text-muted">promo rate</div>
                        )}
                        {Number(r.quote?.channel_discount) > 0 && (
                          <div className="whitespace-nowrap text-[11px] text-muted">
                            −{formatMoney(r.quote.channel_discount)} (
                            {r.channel_discount_type === 'percent'
                              ? `${Number(r.channel_discount_value)}% `
                              : ''}
                            {sourceLabel(bookingSources, r.source)})
                          </div>
                        )}
                        {Number(r.quote?.statutory_discount) > 0 && (
                          <div className="whitespace-nowrap text-[11px] text-muted">
                            −{formatMoney(r.quote.statutory_discount)} (
                            {r.reservation_discounts?.length ?? 0}/{r.total_guests ?? 1} guests)
                          </div>
                        )}
                        {Number(r.quote?.referral_discount) > 0 && (
                          <div className="whitespace-nowrap text-[11px] text-muted">
                            −{formatMoney(r.quote.referral_discount)} (referral)
                          </div>
                        )}
                        {Number(r.quote?.extras) > 0 && (
                          <div className="whitespace-nowrap text-[11px] text-muted">
                            +{formatMoney(r.quote.extras)} (extras)
                          </div>
                        )}
                        {Number(r.downpayment) > 0 && (
                          <div className="whitespace-nowrap text-xs text-muted">DP {formatMoney(r.downpayment)}</div>
                        )}
                        {Number(r.deposit_total) > 0 ? (
                          <div className="whitespace-nowrap text-xs text-muted">Deposit {formatMoney(r.deposit_total)}</div>
                        ) : r.source !== WALK_IN && r.status === 'booked' && !(Number(r.downpayment) > 0) && (
                          <Badge bg="secondary">No deposit</Badge>
                        )}
                      </td>
                      <td>
                        <Badge bg={RES_VARIANT[r.status]}>{reservationStatus(r)}</Badge>
                        {r.hold_expired && <div className="mt-1"><Badge bg="warning">Hold expired</Badge></div>}
                        {r.status === 'booked' && r.hold_until && (
                          <div className="mt-0.5 whitespace-nowrap text-[11px] text-muted">Held until {fmtHold(r.hold_until)}</div>
                        )}
                      </td>
                      <td>
                        {/* Billing comes from the invoice (BL1): Not billed →
                            Billed (charge on an open invoice) → Settled. */}
                        <Badge bg={BILLING_STATE[r.billing_state]?.bg ?? 'secondary'}
                          title={r.billing_state === 'billed'
                            ? 'Settle it on the Invoices tab (Front Desk or Finance) for it to count as collected.'
                            : r.billing_state === 'settled'
                              ? 'Collected. It can no longer be edited or deleted.'
                              : 'No room charge posted yet.'}>
                          {BILLING_STATE[r.billing_state]?.label ?? 'Not billed'}
                        </Badge>
                      </td>
                      <td className="min-w-[170px] text-xs text-muted">
                        <div>Booked: {fmtDateTime(r.created) ?? '—'}</div>
                        {r.checked_in_at && <div>In: {fmtDateTime(r.checked_in_at)}</div>}
                        {r.checked_out_at && <div>Out: {fmtDateTime(r.checked_out_at)}</div>}
                      </td>
                      <td className="text-xs text-muted">
                        {r.booked_by ? actorLabel(r.booked_by.name, r.booked_by.recorded) : '—'}
                      </td>
                      <td className="text-right" onClick={(e) => e.stopPropagation()}>
                        {r.deleted_at ? <Badge bg="secondary">Deleted</Badge> : (
                        <div className="inline-flex flex-wrap justify-end gap-1">
                          {r.status === 'booked' && (
                            <Button size="sm" variant="outline-primary"
                              disabled={pending !== null} busy={pending === `check-in-${r.id}`} busyText="Saving…"
                              onClick={() => onTransition(r, 'check-in')}>
                              Check in
                            </Button>
                          )}
                          {r.status === 'checked_in' && (
                            <Button size="sm" variant="outline-success"
                              disabled={pending !== null}
                              onClick={() => onTransition(r, 'check-out')}>
                              Check out
                            </Button>
                          )}
                          {!neverStayed(r) && r.billing_state === 'not_billed' && (
                            <Button size="sm" variant="outline-secondary"
                              disabled={pending !== null || !r.guest_id}
                              title={r.guest_id
                                ? 'Post the room charge to the guest’s invoice'
                                : 'Add a guest first to post the room charge.'}
                              busy={pending === `charge-${r.id}`} busyText="Posting…"
                              onClick={() => onPostCharge(r)}>
                              Post room charge
                            </Button>
                          )}
                          {mayAddBookingId(r, canCorrect) && (
                            <Button size="sm" variant="outline-secondary"
                              disabled={pending !== null}
                              title="Record the channel’s Booking ID"
                              onClick={() => setBookingIdFor(r)}>
                              Add Booking ID
                            </Button>
                          )}
                          {canReverse && r.billing_state === 'billed' && (
                            <Button size="sm" variant="outline-danger"
                              disabled={pending !== null}
                              title="Take the room charge off the guest’s open invoice (reason required)"
                              onClick={() => setReverseFor(r)}>
                              Reverse charge
                            </Button>
                          )}
                          {r.status === 'booked' && can(P.FRONT_DESK_RESERVATION_MANAGE)
                            && String(r.check_in).slice(0, 10) <= today && (
                            <Button size="sm" variant="outline-secondary"
                              disabled={pending !== null}
                              title="The guest never arrived"
                              onClick={() => setNoShowOf(r)}>
                              Mark no-show
                            </Button>
                          )}
                          {(r.status === 'booked' || r.status === 'checked_in') && (
                            <Button size="sm" variant="outline-danger"
                              disabled={pending !== null}
                              busy={pending === `cancel-${r.id}`} busyText="Cancelling…"
                              onClick={() => onTransition(r, 'cancel')}>
                              Cancel
                            </Button>
                          )}
                        </div>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </Table>
            </Card>
            {resTotal > RESERVATIONS_PER_PAGE && (
              <div className="mt-3 flex items-center justify-end gap-3">
                <span className="text-sm text-muted">
                  Page {resPage} of {resPages} · {resTotal} reservation(s)
                </span>
                <Pagination>
                  <Pagination.Prev disabled={resPage <= 1}
                    onClick={() => setResPage((p) => Math.max(1, p - 1))} />
                  <Pagination.Next disabled={resPage >= resPages}
                    onClick={() => setResPage((p) => Math.min(resPages, p + 1))} />
                </Pagination>
              </div>
            )}
          </Tab>

          {/* ---- Invoices ---- the same panel as Finance, so the desk
              can settle a guest's invoice at check-out without leaving; settling
              refreshes the billing badges above. */}
          <Tab eventKey="invoices" title="Invoices">
            <InvoicesPanel propertyId={propertyId} onSettled={refresh} />
          </Tab>

          {/* ---- Rooms ---- */}
          <Tab eventKey="rooms" title={`Rooms (${rooms.length})`}>
            {canSetUpRooms && (
              <p className="mb-3 text-sm text-muted">
                Rooms, rates, promo rates and extra charges are set up in Settings (from Home).
              </p>
            )}
            <div className="grid grid-cols-2 gap-4 md:grid-cols-3 lg:grid-cols-4">
              {rooms.length === 0 && <p className="text-muted">No rooms yet.</p>}
              {rooms.map((room) => (
                <Card key={room.id} className="h-full">
                  <Card.Body>
                    <div className="flex items-start justify-between gap-2">
                      <div className="text-2xl font-bold">{room.room_number}</div>
                      <div className="flex flex-wrap justify-end gap-1">
                        {room.status === 'occupied' && <Badge bg={ROOM_VARIANT.occupied}>{roomStatusLabel('occupied')}</Badge>}
                        {(room.service_status ?? 'in_service') !== 'in_service' ? (
                          <Badge bg={ROOM_VARIANT[room.service_status]}>{roomServiceLabel(room.service_status)}</Badge>
                        ) : room.status !== 'occupied' && (
                          <Badge bg={ROOM_VARIANT.available}>{roomStatusLabel('available')}</Badge>
                        )}
                        <CleanlinessChip value={room.cleanliness} short />
                      </div>
                    </div>
                    <div className="mb-2 text-sm text-muted">{room.room_type ?? 'Room'}</div>
                    <RoomActions room={room} can={can}
                      onBook={() => openReservation(room.id)}
                      onService={(target) => setServiceChange({ room, target })}
                      onHistory={() => setRoomHistoryOf(room)} />
                  </Card.Body>
                </Card>
              ))}
            </div>
          </Tab>

          {/* ---- Calendar / availability by date ---- */}
          <Tab eventKey="calendar" title="Calendar">
            <Card className="mb-4">
              <Card.Body className="flex flex-wrap items-center gap-4 p-4">
                <Form.Group className="mb-0 flex items-center gap-2">
                  <Form.Label className="mb-0 font-semibold">Date</Form.Label>
                  <Form.Control type="date" value={calDate} style={{ maxWidth: 190 }}
                    onChange={(e) => setCalDate(e.target.value)} />
                </Form.Group>
                <span className="text-sm text-muted">
                  {availableOnDate.length} room(s) free · {reservationsOnDate.length} reservation(s) on this date
                </span>
              </Card.Body>
            </Card>
            <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
              <div className="lg:col-span-5">
                <Card className="h-full">
                  <Card.Header>Free rooms</Card.Header>
                  {availableOnDate.length === 0 ? (
                    <Card.Body><p className="mb-0 text-muted">No rooms free on this date.</p></Card.Body>
                  ) : (
                    <ListGroup>
                      {availableOnDate.map((r) => (
                        <ListGroup.Item key={r.id} className="flex items-center justify-between px-4 py-3">
                          <span>
                            <span className="font-semibold">{r.room_number}</span>
                            <span className="ml-2 text-xs text-muted">{r.room_type ?? 'Room'}</span>
                          </span>
                          {calDate >= today && (
                            <Button size="sm" variant="outline-primary"
                              onClick={() => openReservation(r.id, calDate)}>Book</Button>
                          )}
                        </ListGroup.Item>
                      ))}
                    </ListGroup>
                  )}
                </Card>
              </div>
              <div className="lg:col-span-7">
                <Card className="h-full">
                  <Card.Header>Reservations on this date</Card.Header>
                  <Table hover>
                    <thead>
                      <tr><th>Guest</th><th>Room</th><th>Dates</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                      {reservationsOnDate.length === 0 && (
                        <tr><td colSpan={4} className="py-6 text-center text-muted">No reservations on this date.</td></tr>
                      )}
                      {reservationsOnDate.map((r) => (
                        <tr key={r.id}>
                          <td className="font-semibold">{r.guest?.full_name ?? '—'}</td>
                          <td>{r.room?.room_number ?? '—'}</td>
                          <td className="text-xs">{r.check_in} → {r.check_out}</td>
                          <td>
                            <Badge bg={RES_VARIANT[r.status]}>{reservationStatus(r)}</Badge>
                            {r.hold_expired && <Badge bg="warning" className="ml-1">Hold expired</Badge>}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </Table>
                </Card>
              </div>
            </div>
          </Tab>

          {/* ---- Housekeeping (Rooms R1): only with its permission ---- */}
          {can(P.ROOMS_HOUSEKEEPING_VIEW) && (
            <Tab eventKey="housekeeping" title="Housekeeping">
              <HousekeepingTab propertyId={propertyId} />
            </Tab>
          )}
          {/* ---- Work orders (Rooms R2): only with its permission ---- */}
          {can(P.ROOMS_WORKORDER_VIEW) && (
            <Tab eventKey="workorders" title="Work orders">
              <WorkOrdersTab propertyId={propertyId} />
            </Tab>
          )}
        </Tabs>
        </>
      )}

      {cancelRefund && (() => {
        const r = cancelRefund.reservation
        const held = depositsOnHand(r)
        const paid = held + (r.status === 'booked' ? Number(r.downpayment ?? 0) : 0)
        const wallet = held > 0 && isWallet(cancelRefund.method)
        return (
          <ReasonModal show
            title="Cancel reservation"
            description={`${r.guest?.full_name ?? 'The guest'} paid ${formatMoney(paid)} ${held > 0 ? 'as a deposit' : 'as a downpayment'}. `
              + `10% (${formatMoney(paid * 0.1)}) is retained and ${formatMoney(paid * 0.9)} goes back to the guest, recorded as a refund today.`}
            confirmLabel={`Cancel and refund ${formatMoney(paid * 0.9)}`}
            ready={cancelRefund.method !== '' && (!wallet || cancelRefund.reference.trim() !== '')}
            onHide={() => setCancelRefund(null)}
            onConfirm={async (reason) => {
              const saved = await transitionReservation(r.id, 'cancel', {
                refund_method: cancelRefund.method,
                ...(wallet ? { refund_reference: cancelRefund.reference.trim() } : {}),
                reason,
              })
              notify(DESK_NOTICES.transition('cancel', saved, r))
              setCancelRefund(null)
              await refresh()
            }}>
            <RefundMethodSelect id="cancel-refund-method" value={cancelRefund.method}
              onChange={(method) => setCancelRefund({ ...cancelRefund, method })} />
            {wallet && (
              <Form.Group className="mb-3">
                <Form.Label>Reference number</Form.Label>
                <Form.Control value={cancelRefund.reference} maxLength={100}
                  onChange={(e) => setCancelRefund({ ...cancelRefund, reference: e.target.value })} />
              </Form.Group>
            )}
          </ReasonModal>
        )
      })()}
      <ReasonModal show={cancelWithReason !== null}
        title="Cancel reservation"
        description={cancelWithReason && `Cancelling ${cancelWithReason.guest?.full_name ?? 'this stay'}`
          + ' reverses the charges already posted to the guest’s invoice. The reversal lines stay on the invoice.'}
        confirmLabel="Cancel reservation"
        onHide={() => setCancelWithReason(null)}
        onConfirm={async (reason) => {
          const saved = await transitionReservation(cancelWithReason.id, 'cancel', { reason })
          notify(DESK_NOTICES.transition('cancel', saved, cancelWithReason))
          setCancelWithReason(null)
          await refresh()
        }} />
      <ReasonModal show={reverseFor !== null}
        title="Reverse room charge"
        description={reverseFor && `Takes the room charge${Number(reverseFor.downpayment) > 0 ? ' and downpayment credit' : ''} for `
          + `${reverseFor.guest?.full_name ?? 'this stay'} off the open invoice. The lines stay on the invoice as reversals; `
          + 'the stay reads Not billed and can be billed again.'}
        confirmLabel="Reverse charge"
        onHide={() => setReverseFor(null)}
        onConfirm={async (reason) => {
          const saved = await reverseRoomCharge(reverseFor.id, reason)
          notify(DESK_NOTICES.roomChargeReversed(saved, reverseFor))
          setReverseFor(null)
          await refresh()
        }} />
      {bookingIdFor && (
        <BookingIdModal reservation={bookingIdFor}
          sourceName={sourceLabel(bookingSources, bookingIdFor.source)}
          onHide={() => setBookingIdFor(null)}
          onSaved={async () => {
            setBookingIdFor(null)
            await refresh()
          }} />
      )}
      {serviceChange && (
        <ReasonModal show
          title={`Room ${serviceChange.room.room_number}: ${SERVICE_ACTIONS[serviceChange.target].title}`}
          description={SERVICE_ACTIONS[serviceChange.target].description}
          confirmLabel={SERVICE_ACTIONS[serviceChange.target].title}
          optional={serviceChange.target === 'in_service'}
          onHide={() => setServiceChange(null)}
          onConfirm={async (reason) => {
            await setRoomService(serviceChange.room.id, serviceChange.target, reason)
            notify(DESK_NOTICES.roomService(serviceChange.target, serviceChange.room))
            setServiceChange(null)
            await refresh()
          }} />
      )}
      {roomHistoryOf && (
        <Modal show onHide={() => setRoomHistoryOf(null)} centered>
          <Modal.Header closeButton><Modal.Title>Room {roomHistoryOf.room_number} · service history</Modal.Title></Modal.Header>
          <Modal.Body className="max-h-[65vh] overflow-y-auto">
            <RoomServiceHistory roomId={roomHistoryOf.id} />
          </Modal.Body>
          <Modal.Footer><Button variant="secondary" onClick={() => setRoomHistoryOf(null)}>Close</Button></Modal.Footer>
        </Modal>
      )}

      {modal?.type === 'rebook' && (
        <ReservationModal key={`rebook-${modal.of.id}`} rooms={rooms} rates={rates}
          bookingSources={bookingSources} promoRates={promoRates} extraCharges={extraCharges}
          propertyId={propertyId} rebookOf={modal.of} initial={modal.initial}
          onClose={() => setModal({ type: 'reservation', reservation: modal.of })}
          onSaved={() => { setModal(null); refresh() }} />
      )}
      {modal?.type === 'reservation' && (
        <ReservationModal key={modal.reservation?.id ?? 'new'}
          onRebook={(of, initial) => setModal({ type: 'rebook', of, initial })}
          onOpen={(next) => setModal({ type: 'reservation', reservation: next })}
          rooms={rooms} rates={rates} bookingSources={bookingSources} promoRates={promoRates}
          extraCharges={extraCharges}
          propertyId={propertyId} defaultRoomId={reservationRoomId} defaultCheckIn={reservationDate}
          reservation={modal.reservation}
          onClose={() => setModal(null)} onSaved={() => { setModal(null); refresh() }}
          onChanged={refresh} />
      )}

      {earlyConfirm && (
        <EarlyCheckInModal reservation={earlyConfirm} fee={earlyFee}
          onHide={() => setEarlyConfirm(null)}
          onDone={async () => { setEarlyConfirm(null); await refresh() }} />
      )}
      {noShowOf && (
        <NoShowModal reservation={noShowOf}
          onHide={() => setNoShowOf(null)}
          onDone={async () => { setNoShowOf(null); await refresh() }} />
      )}
      {checkOutOf && (
        <CheckOutModal reservation={checkOutOf}
          onHide={() => setCheckOutOf(null)}
          onDone={async () => { setCheckOutOf(null); await refresh() }} />
      )}
    </div>
  )
}

// Check-in before noon: says what it costs before doing it.
function EarlyCheckInModal({ reservation, fee, onHide, onDone }) {
  const { run, busy, err } = useSubmit(async () => {
    const saved = await transitionReservation(reservation.id, 'check-in', { early_check_in: true })
    await onDone()
    return saved
  }, { notice: (saved) => DESK_NOTICES.transition('check-in', saved, reservation) })

  return (
    <Modal show onHide={onHide} centered locked={busy}>
      <Modal.Header closeButton><Modal.Title>Early check-in</Modal.Title></Modal.Header>
      <Modal.Body>
        {err && <Alert variant="danger">{err}</Alert>}
        <p>
          It&apos;s before noon, so checking in{' '}
          <strong>{reservation.guest?.full_name ?? 'this guest'}</strong> now counts as an{' '}
          <strong>early check-in</strong>.
        </p>
        {fee > 0 ? (
          reservation.guest_id ? (
            <Alert variant="warning" className="mb-0">
              An early check-in fee of <strong>{formatMoney(fee)}</strong> will be added
              to the guest&apos;s invoice.
            </Alert>
          ) : (
            <Alert variant="secondary" className="mb-0">
              This reservation has no guest on file, so the {formatMoney(fee)} fee can&apos;t
              be billed — the guest will simply be checked in early.
            </Alert>
          )
        ) : (
          <Alert variant="secondary" className="mb-0">
            No early check-in fee is set, so nothing will be charged.
          </Alert>
        )}
      </Modal.Body>
      <Modal.Footer>
        <Button variant="secondary" onClick={onHide} disabled={busy}>Cancel</Button>
        <Button variant="primary" busy={busy} busyText="Checking in…" onClick={run}>
          Proceed with early check-in
        </Button>
      </Modal.Footer>
    </Modal>
  )
}

// Check-out is confirmed in the app: it finishes the stay and posts the charge.
function CheckOutModal({ reservation, onHide, onDone }) {
  const { run, busy, err } = useSubmit(async () => {
    const saved = await transitionReservation(reservation.id, 'check-out')
    await onDone()
    return saved
  }, { notice: (saved) => DESK_NOTICES.transition('check-out', saved, reservation) })

  return (
    <Modal show onHide={onHide} centered locked={busy}>
      <Modal.Header closeButton><Modal.Title>Check out</Modal.Title></Modal.Header>
      <Modal.Body>
        {err && <Alert variant="danger">{err}</Alert>}
        <p className="mb-2 font-semibold">
          {reservation.guest?.full_name ?? 'This guest'} · Room {reservation.room?.room_number ?? '—'}
        </p>
        <p className="mb-0">This finishes the stay and posts the room charge to the guest&apos;s invoice.</p>
      </Modal.Body>
      <Modal.Footer>
        <Button variant="secondary" onClick={onHide} disabled={busy}>Cancel</Button>
        <Button variant="success" busy={busy} busyText="Checking out…" onClick={run}>Check out</Button>
      </Modal.Footer>
    </Modal>
  )
}

// Editing an existing 'booked' reservation reuses this same modal, scoped to
// booking details only (room/dates/source/discount/beds) — the linked guest
// isn't editable here (that's the Guests module's job), and the backend
// blocks the edit entirely once checked in or once a downpayment has been
// collected against the original quote (cancel and rebook instead).
// Add Booking ID: records the channel's ID on an online booking saved without
// one. No reason is asked: it fills a blank, and the history records who and when.
// The first screen on the UI-016 action kit: the shared hook ignores a second
// click, the dialog can't be closed mid-request, the button says what it's
// doing, and a notice confirms what changed once it closes.
function BookingIdModal({ reservation, sourceName, onHide, onSaved }) {
  const [value, setValue] = useState('')
  const valid = isRealBookingId(value)

  const { run, busy, err } = useSubmit(async () => {
    if (!valid) return null
    const saved = await addBookingReference(reservation.id, value.trim())
    // The Booking ID is saved: a failed close or list refresh must not read
    // as a failed save, so the notice says the list is out of date instead.
    let listStale = false
    try { await onSaved() } catch { listStale = true }
    return { saved, listStale }
  }, {
    notice: (r) => r && NOTICES.bookingIdAdded(r.saved, reservation, r.listStale),
  })

  return (
    <Modal show onHide={onHide} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Add Booking ID</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="mb-3 text-sm text-muted">
            {reservation.guest?.full_name ?? 'This booking'} · Room {reservation.room?.room_number ?? '—'}
            {' · '}{reservation.check_in} → {reservation.check_out} · {sourceName}
          </p>
          <Form.Group>
            <Form.Label>Booking ID</Form.Label>
            <Form.Control value={value} onChange={(e) => setValue(e.target.value)} autoFocus
              maxLength={100} placeholder="e.g. 4821993077" />
            <Form.Text muted>
              The channel&apos;s confirmation number. To change an ID once it&apos;s recorded, edit the
              reservation.
            </Form.Text>
          </Form.Group>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="outline-secondary" onClick={onHide} disabled={busy}>Cancel</Button>
          <Button type="submit" busy={busy} busyText="Saving…" disabled={!valid}>
            Save Booking ID
          </Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

// Money beside money: what a booking costs and what has been taken for it.
function DepositSummary({ rows }) {
  return (
    <dl className="m-0 grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
      {rows.map(([label, amount]) => (
        <div key={label}>
          <dt className="text-xs text-muted">{label}</dt>
          <dd className="m-0 font-semibold tabular-nums">{formatMoney(amount)}</dd>
        </div>
      ))}
    </dl>
  )
}

function ReservationModal({
  rooms, rates, bookingSources, promoRates, extraCharges = [], propertyId, defaultRoomId, defaultCheckIn, reservation,
  onClose, onSaved, onChanged,
  // Rebook: the booking being replaced and the values the form starts with.
  rebookOf, initial, onRebook, onOpen,
}) {
  const editing = Boolean(reservation)
  const rebooking = Boolean(rebookOf)
  const firstAvailable = rooms.find((r) => r.status === 'available')
  // New bookings start as a walk-in, since that's the common case at a desk —
  // but opening the form from a future date on the Calendar clearly isn't one,
  // so that defaults to a channel instead (and keeps the date that was picked).
  // Never walk-in for a future date: a walk-in checks the guest in today
  // whatever date the form shows. With no channel it is a Direct Booking.
  const forFutureDate = Boolean(defaultCheckIn) && defaultCheckIn > todayStr()
  const [form, setForm] = useState(() => initial?.form ?? {
    room_id: reservation?.room_id ?? defaultRoomId ?? firstAvailable?.id ?? '',
    // Never blank: a walk-in's date field is disabled, so an empty default
    // would leave a required field nobody can fill.
    check_in: reservation?.check_in ?? defaultCheckIn ?? todayStr(),
    check_out: reservation?.check_out ?? '',
    source: reservation?.source
      ?? (forFutureDate ? bookingSources[0]?.code ?? DIRECT : WALK_IN),
    booking_reference: reservation?.booking_reference ?? '',
    sold_rate: reservation?.sold_rate ?? '',
    // The channel's own promotion: '' (none) | percent | fixed.
    channel_discount_type: reservation?.channel_discount_type ?? '',
    channel_discount_value: reservation?.channel_discount_value ?? '',
    referral: Boolean(reservation?.discount_amount),
    discount_amount: reservation?.discount_amount ?? '',
    guest_name: '', guest_type: 'local', nationality: nationalityForType('local'),
    contact_number: '', email: '', address: '',
    // Optional: how long the booking is held (phase 4), the hotel's time.
    hold_until: holdInput(reservation?.hold_until),
  })
  // The latest hold the property allows, shown beside the field; the server
  // decides, so a failed read only hides the hint.
  const [holdRules, setHoldRules] = useState(null)
  useEffect(() => {
    reservationRules(propertyId).then(setHoldRules).catch(() => {})
  }, [propertyId])
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value })

  // Senior/PWD statutory discount — a room can hold several qualified guests
  // (an elderly couple, say), each recorded with their own name + ID. The 20%
  // only covers each beneficiary's own even share of the room, so it needs the
  // guest count to divide by. [{key, discount_type, name, id_number}], exactly
  // as Food & Orders records the diners on an order.
  const [beneficiaries, setBeneficiaries] = useState(
    () => initial?.beneficiaries ?? (reservation?.reservation_discounts ?? []).map((d, i) => ({
      key: i, discount_type: d.discount_type, name: d.beneficiary_name, id_number: d.id_number,
    })),
  )
  const [totalGuests, setTotalGuests] = useState(initial?.totalGuests ?? (Number(reservation?.total_guests) || 1))

  // The admin's custom extra charges (Settings → Extra charges), each with a
  // quantity: {extra_charge_id: qty}. A charge already on the booking is
  // offered at the name/amount it was picked at, even if it has since been
  // repriced or switched off — the backend keeps that snapshot too. Early
  // check-in isn't offered: check-in itself bills that.
  const [extraQty, setExtraQty] = useState(() => initial?.extraQty ?? Object.fromEntries(
    (reservation?.reservation_extra_charges ?? []).map((x) => [x.extra_charge_id, x.quantity]),
  ))
  const onBooking = reservation?.reservation_extra_charges ?? []
  const extraOptions = [
    ...onBooking.map((x) => ({ id: x.extra_charge_id, name: x.name, amount: x.amount })),
    ...extraCharges
      .filter((c) => !c.code && c.is_active && !onBooking.some((x) => x.extra_charge_id === c.id))
      .map((c) => ({ id: c.id, name: c.name, amount: c.amount })),
  ]
  const pickedExtras = extraOptions
    .filter((o) => extraQty[o.id] > 0)
    .map((o) => ({ ...o, quantity: extraQty[o.id] }))
  // A new booking is priced from today's charges: say which picked ones are gone.
  const droppedExtras = (initial?.picked ?? []).filter((x) => !extraOptions.some((o) => o.id === x.id))
  const setExtra = (id, qty) => setExtraQty((q) => ({ ...q, [id]: qty }))
  const addBeneficiary = () => {
    setBeneficiaries((bs) => [...bs, { key: Date.now(), discount_type: 'senior', name: '', id_number: '' }])
    // Never fewer guests than beneficiaries — the backend rejects that, and it
    // would mean discounting more of the room than there are people in it.
    setTotalGuests((tg) => Math.max(tg, beneficiaries.length + 1))
  }
  const removeBeneficiary = (key) => setBeneficiaries((bs) => bs.filter((b) => b.key !== key))
  const setBeneficiaryField = (key, field) => (e) =>
    setBeneficiaries((bs) => bs.map((b) => (b.key === key ? { ...b, [field]: e.target.value } : b)))

  // `source` stays the single value that gets submitted — walk_in or a
  // channel code. The two controls above it are just a clearer way to pick
  // one: a walk-in and an OTA booking are different situations, not two
  // neighbours in one long list.
  const isWalkIn = form.source === WALK_IN
  const isDirect = form.source === DIRECT
  const isChannel = isChannelSource(form.source)
  const bookingType = isWalkIn ? WALK_IN : isDirect ? DIRECT : ONLINE
  const [deposit, setDeposit] = useState(emptyDeposit)
  const [depositKey] = useState(newRefundKey) // one booking, one deposit
  // The reservation's deposits, kept here so recording or refunding one shows
  // without closing the dialog. {type: 'record'} | {type: 'refund', deposit}
  const [deposits, setDeposits] = useState(reservation?.deposits ?? [])
  const [depositDialog, setDepositDialog] = useState(null)
  const [depositChanges, setDepositChanges] = useState(0)
  const depositsChanged = (next) => {
    setDeposits(next)
    setDepositDialog(null)
    setDepositChanges((n) => n + 1)
    onChanged?.()
  }
  // Read the deposits again for an open deposit dialog; if something was
  // recorded meanwhile, the history below and the list behind follow.
  const reloadDeposits = async () => {
    const fresh = await findReservation(reservation, propertyId)
    if (!fresh) throw new Error('Reservation not found.')
    const next = fresh.deposits ?? []
    const stamp = (rows) => rows.map((d) => `${d.id}:${d.state}:${d.refundable}`).sort().join()
    if (stamp(next) === stamp(deposits)) return
    setDeposits(next)
    setDepositChanges((n) => n + 1)
    onChanged?.()
  }
  const liveDeposit = (d) => deposits.find((x) => x.id === d.id) ?? d
  const hasChannels = bookingSources.length > 0

  // Only a holder of front_desk.reservation.backdate (a Manager) may record a
  // stay that started before today (the backend refuses anyone else). It's
  // saved as whatever its dates say it is by now: checked out if it's over,
  // checked in if the guest is still here.
  const { can } = useAuth()
  const canBackdate = can(P.FRONT_DESK_RESERVATION_BACKDATE)
  const canCorrect = can(P.FRONT_DESK_RESERVATION_CORRECT)
  const canDelete = can(P.FRONT_DESK_RESERVATION_DELETE)
  const canDeposit = can(P.FINANCE_DEPOSIT_RECORD)
  const canRefundDeposit = can(P.FINANCE_DEPOSIT_REFUND)
  const canVoidDeposit = can(P.FINANCE_DEPOSIT_VOID)
  const suggestedPercent = isDirect ? 50 : 0
  // What a deposit may still be taken for: the quote less what's already held.
  const depositDue = editing
    ? Math.max(0, Number(reservation.quote?.total ?? 0) - depositsOnHand({ deposits })
      - Number(reservation.downpayment ?? 0))
    : 0
  // What a Rebook would move, and whether this booking may be rebooked.
  const received = editing ? depositsOnHand({ deposits }) : 0
  const moving = rebooking ? depositsOnHand(rebookOf) : 0
  const mayRebook = editing && can(P.FRONT_DESK_RESERVATION_MANAGE) && reservation.status === 'booked'
    && received > 0 && !(Number(reservation.downpayment) > 0) && reservation.room_charge_invoice !== 'settled'
  const rebooked = editing && Boolean(reservation.rebooked_from_id || reservation.rebooked_to_id)
  const mayRecordDeposit = editing && canDeposit && reservation.source !== WALK_IN && reservation.guest
    && (reservation.status === 'booked' || reservation.status === 'checked_in')
    && reservation.billing_state === 'not_billed' && depositDue > 0
  // Opened on a reservation this user can't change (settled, cancelled, or a
  // stay only an admin may correct): same form, every field disabled, no
  // Save/Delete — a view of all its details.
  const readOnlyReason = editing ? editBlockReason(reservation, canCorrect) : null
  const readOnly = readOnlyReason !== null
  const isPast = !editing && Boolean(form.check_in) && form.check_in < todayStr()
  const pastEnded = isPast && Boolean(form.check_out) && form.check_out <= todayStr()
  // A stay that's under way or over (admin-only to edit) keeps its status, so
  // its dates can't be moved to say it hasn't happened yet.
  const isStay = reservation?.status === 'checked_in' || reservation?.status === 'checked_out'
  // Build step 8: the changes that say why, asked in the form (the server
  // refuses them without one). One reason covers the whole save.
  const [reason, setReason] = useState('')
  const movesIntoPast = editing && reservation.status === 'booked' && Boolean(form.check_in)
    && form.check_in < todayStr() && form.check_in !== reservation.check_in
  const referralSet = Boolean(form.referral) && Number(form.discount_amount) > 0
    && (!editing || Number(form.discount_amount) !== Number(reservation.discount_amount ?? 0))
  const reasonNeeded = rebooking ? 'Rebooking'
    : editing && isStay ? 'Correcting a stay'
    : (isPast || movesIntoPast) ? 'Entering a stay before today'
      : referralSet ? 'Giving a referral discount' : null
  // Any room may be picked for nights that are already over; today's status
  // says nothing about who was in it then.
  const stayEnded = Boolean(form.check_in) && form.check_in < todayStr()
    && Boolean(form.check_out) && form.check_out <= todayStr()

  // Deleting is a Manager's soft delete with a reason (build step 8): the
  // reservation and its history are kept, hidden from the lists.
  const [confirmDelete, setConfirmDelete] = useState(false)
  const deleting = confirmDelete

  // A walk-in is someone at the desk right now, so the stay starts today and
  // the date isn't the receptionist's to choose. The backend decides this for
  // itself too — this only keeps the form from disagreeing with the result.
  function setBookingType(type) {
    setForm((f) => (type === WALK_IN
      ? { ...f, source: WALK_IN, check_in: todayStr() }
      : { ...f, source: type === DIRECT ? DIRECT : bookingSources[0]?.code ?? '' }))
    setDeposit(emptyDeposit)
  }

  // The promo rate is read-only here: the room's original rate × the admin's
  // multiplier for the picked source (the backend computes the same on booking).
  const baseRate = resolveBaseRate(rates, form.room_id)
  const multiplier = !isChannel
    ? null
    : resolvePromoMultiplier(promoRates, form.source, form.room_id)
  const promoRate = multiplier !== null && baseRate > 0 ? multiplier * baseRate : null

  // The estimate, promo rate and discounts included. Senior/PWD is 20% of each
  // beneficiary's own share of the room, not 20% of the room; referral is a
  // flat amount the receptionist types in, applied on top of whatever's left
  // after the statutory discount and capped there so the estimate can't go
  // negative while they're still typing — the two stack, since a guest can be
  // a senior citizen *and* have a referral.
  const nights = form.check_in && form.check_out
    ? Math.max(0, Math.round((new Date(form.check_out) - new Date(form.check_in)) / 86400000))
    : 0
  const nightly = promoRate ?? (baseRate > 0 ? baseRate : null)
  const estSubtotal = nightly !== null && nights > 0 ? nightly * nights : 0
  // The channel's promotion comes off first — it's the price the OTA sold
  // the stay at, so the Senior/PWD share and the referral are taken from that.
  const channelValue = Number(form.channel_discount_value) || 0
  const estChannelDiscount = !isChannel || channelValue <= 0 ? 0
    : form.channel_discount_type === 'percent' ? estSubtotal * Math.min(channelValue, 100) / 100
      : form.channel_discount_type === 'fixed' ? Math.min(channelValue, estSubtotal)
        : 0
  const estAfterChannel = estSubtotal - estChannelDiscount
  const qualifying = Math.min(beneficiaries.length, totalGuests)
  const estStatutoryDiscount = qualifying > 0
    ? estAfterChannel * (qualifying / totalGuests) * 0.2
    : 0
  const estRemaining = Math.max(0, estAfterChannel - estStatutoryDiscount)
  const estReferralDiscount = form.referral
    ? Math.min(Number(form.discount_amount) || 0, estRemaining)
    : 0
  const estDiscount = estChannelDiscount + estStatutoryDiscount + estReferralDiscount
  const extraLines = pickedExtras.map((x) => ({
    label: `${x.name} × ${x.quantity}`,
    amount: Number(x.amount) * x.quantity,
  }))
  const estExtras = extraLines.reduce((sum, x) => sum + x.amount, 0)
  const estTotal = Math.max(0, estSubtotal - estDiscount) + estExtras
  // Only the discounts actually applied, each as its own line.
  const estimate = {
    subtotalLabel: `${nights} night${nights === 1 ? '' : 's'} × ${formatMoney(nightly ?? 0)}`
      + (promoRate !== null ? ' (promo)' : ''),
    subtotal: estSubtotal,
    discounts: [
      estChannelDiscount > 0 && {
        label: `${sourceLabel(bookingSources, form.source)} discount`
          + (form.channel_discount_type === 'percent' ? ` (${channelValue}%)` : ''),
        amount: estChannelDiscount,
      },
      estStatutoryDiscount > 0 && {
        label: `Senior/PWD (${qualifying} of ${totalGuests})`,
        amount: estStatutoryDiscount,
      },
      estReferralDiscount > 0 && { label: 'Referral', amount: estReferralDiscount },
    ].filter(Boolean),
    extras: extraLines,
    total: estTotal,
  }
  const [guestId, setGuestId] = useState(null) // set when reusing an existing guest
  // The picked guest's saved nationality: an existing guest keeps it, and it is
  // sent only when the person changed it.
  const [pickedNationality, setPickedNationality] = useState('')
  const [duplicates, setDuplicates] = useState(null)
  // Booking with a new guest despite look-alikes needs a reason (G3, GU3).
  const [newGuestReason, setNewGuestReason] = useState('')
  const forceNewGuest = useRef(false)
  // Guest name autocomplete over previously-registered guests.
  const [suggestions, setSuggestions] = useState([])
  const [showSug, setShowSug] = useState(false)
  const [searching, setSearching] = useState(false) // true while a debounced lookup is in flight
  const guestSearchCache = useRef(new Map()) // query -> suggestions: retyping costs no request

  useEffect(() => {
    if (editing || !showSug || guestId) return undefined
    const q = form.guest_name.trim()
    // eslint-disable-next-line react-hooks/set-state-in-effect -- derived reset, not a data fetch
    if (q.length < 2) { setSuggestions([]); setSearching(false); return undefined }
    let active = true
    const key = `${propertyId ?? ''}|${q.toLowerCase()}`
    const cached = guestSearchCache.current.get(key)
    if (cached) { setSuggestions(cached); setSearching(false); return undefined }
    setSearching(true)
    const t = setTimeout(async () => {
      try {
<<<<<<< HEAD
        // Ask for only the 8 rows shown (the API's minimum page is 5), not the whole registry.
        const list = (await listGuests(propertyId, { q, limit: 8, page: 1 })).slice(0, 8)
        guestSearchCache.current.set(key, list)
        if (active) setSuggestions(list)
=======
        const list = await listGuests(propertyId, { q, limit: 8 })
        if (active) setSuggestions(list.slice(0, 8))
>>>>>>> origin/main
      } catch { /* ignore search errors */ } finally {
        if (active) setSearching(false)
      }
    }, 250)
    return () => { active = false; clearTimeout(t) }
  }, [form.guest_name, showSug, guestId, propertyId, editing])

  // Reuse an existing guest: pin its id and pre-fill the detail fields. Any
  // field the user then fills that was empty on file completes the record on save.
  function pickGuest(g) {
    setGuestId(g.id)
    setPickedNationality(g.nationality ?? '')
    setDuplicates(null)
    setShowSug(false)
    setSuggestions([])
    setForm((f) => ({
      ...f,
      guest_name: g.full_name,
      guest_type: g.guest_type ?? f.guest_type,
      nationality: g.nationality ?? '',
      contact_number: g.contact_number ?? '',
      email: g.email ?? '',
      address: g.address ?? '',
    }))
  }

  // Undo picking a guest (e.g. the wrong suggestion was clicked): drop the
  // link and blank every auto-filled detail field back out so the receptionist
  // can search again or type a fresh guest from scratch.
  function clearGuestSelection() {
    setGuestId(null)
    setDuplicates(null)
    setSuggestions([])
    setShowSug(false)
    setForm((f) => ({
      ...f,
      guest_name: '',
      guest_type: 'local',
      nationality: nationalityForType('local'),
      contact_number: '',
      email: '',
      address: '',
    }))
  }

  // A stay that's already over is saved checked out, which takes no deposit.
  const offersDeposit = !editing && !rebooking && !isWalkIn && canDeposit && !pastEnded

  // Only a booking still to come is held: not a walk-in or a stay already begun.
  const offersHold = editing ? reservation.status === 'booked' : !isWalkIn && !isPast

  function buildPayload(extra = {}) {
    const payload = { ...form, ...extra }
    // On an edit, left out unless changed, so a passed hold never blocks a save.
    const holdChanged = editing ? form.hold_until !== holdInput(reservation.hold_until) : form.hold_until !== ''
    if (offersHold && holdChanged) payload.hold_until = holdValue(form.hold_until)
    else delete payload.hold_until
    if (reasonNeeded) payload.reason = reason.trim()
    if (!payload.referral) payload.discount_amount = ''
    delete payload.referral
    // Only a channel has paperwork; its discount is sent blank to clear it.
    if (!isChannelSource(payload.source)) {
      payload.booking_reference = ''
      payload.sold_rate = ''
    }
    if (!isChannelSource(payload.source) || !payload.channel_discount_type) {
      payload.channel_discount_type = ''
      payload.channel_discount_value = ''
    }
    // Always sent, so an edit that removed the last beneficiary clears them
    // rather than leaving the old rows in place.
    payload.total_guests = totalGuests
    payload.discount_beneficiaries = beneficiaries.map((b) => ({
      discount_type: b.discount_type, name: b.name.trim(), id_number: b.id_number.trim(),
    }))
    // Always sent too, so unticking the last one clears them.
    payload.extra_charges = pickedExtras.map((x) => ({ extra_charge_id: x.id, quantity: x.quantity }))
    if (guestId) {
      payload.guest_id = guestId
      delete payload.guest_name
      if ((payload.nationality ?? '') === pickedNationality) delete payload.nationality
    }
    if (offersDeposit) {
      const amount = depositAmount(deposit, estTotal, suggestedPercent)
      if (amount > 0) payload.deposit = depositBody(deposit, amount, depositKey)
    }
    return payload
  }

  // The values on screen, to start a Rebook from.
  const rebookValues = () => ({
    form: {
      ...form,
      hold_until: form.hold_until && new Date(form.hold_until) > new Date() ? form.hold_until : '',
    },
    beneficiaries,
    totalGuests,
    extraQty,
    picked: pickedExtras.map((x) => ({ id: x.id, name: x.name })),
  })

  // The reservation as the dialog knows it now: a deposit recorded here counts.
  const asNow = () => ({ ...reservation, deposits, deposit_total: depositsOnHand({ deposits }) })

  // The other side of a Rebook.
  const [opening, setOpening] = useState(null)
  const [openError, setOpenError] = useState(null)
  async function openLinked(id) {
    setOpening(id)
    setOpenError(null)
    try {
      const found = await findReservationById(id, propertyId)
      if (found) onOpen(found)
      else setOpenError(`Reservation #${id} is not in the list.`)
    } catch (ex) {
      setOpenError(describeError(ex, `Could not open reservation #${id}.`))
    } finally {
      setOpening(null)
    }
  }

  const { run, busy, err } = useSubmit(async () => {
    const force = forceNewGuest.current
    if (rebooking) {
      const payload = buildPayload()
      // The guest is kept and deposits move: the request carries neither.
      for (const field of ['guest_id', 'guest_name', 'guest_type', 'nationality', 'contact_number', 'email', 'address']) {
        delete payload[field]
      }
      let result = null
      try {
        result = await rebookReservation(rebookOf.id, payload, propertyId)
      } catch (ex) {
        if (!ALREADY_REBOOKED.test(ex?.response?.data?.message ?? '')) throw ex
      }
      onSaved()
      return { rebook: true, result }
    }
    if (editing) {
      const saved = await updateReservation(reservation.id, buildPayload())
      onSaved()
      return { saved, added: false }
    }
    // Warn about a duplicate only when creating a new (typed) guest.
    if (!force && !guestId && form.guest_name.trim()) {
      const matches = await matchGuests(
        { full_name: form.guest_name, email: form.email, contact_number: form.contact_number },
        propertyId,
      )
      if (matches.length) { setDuplicates(matches); return null }
    }
    const payload = buildPayload()
    if (force && !guestId) {
      payload.new_guest_force = true
      payload.new_guest_reason = newGuestReason.trim()
    }
    const saved = await createReservation(payload, propertyId)
    onSaved()
    return { saved, added: true }
  }, {
    notice: (r) => r && (r.rebook
      ? DESK_NOTICES.rebooked(r.result, rebookOf)
      : DESK_NOTICES.reservationSaved(r.saved, r.added, reservation)),
  })
  // The edit the server turned down because only a Rebook can make it.
  const needsRebook = editing && /use Rebook/i.test(err?.message ?? String(err ?? ''))

  function book(force) {
    forceNewGuest.current = force
    run()
  }

  return (
    <>
    <Modal show={!confirmDelete && !depositDialog} onHide={onClose} centered size="xl" scrollable locked={busy}>
      <Form onSubmit={(e) => { e.preventDefault(); if (!readOnly) book(false) }}>
        <Modal.Header closeButton>
          <Modal.Title>
            {readOnly ? 'Reservation details' : editing ? 'Edit reservation' : rebooking ? 'Rebook' : 'New reservation'}
          </Modal.Title>
        </Modal.Header>
        <Modal.Body className="p-0">
         {readOnly && (
          <div className="border-b border-line bg-subtle px-4 py-3 text-sm">
            <span className="font-medium">{reservationStatus(reservation)}</span>
            {' · '}{BILLING_STATE[reservation.billing_state]?.label ?? 'Not billed'}
            <span className="text-muted"> — view only. {readOnlyReason}</span>
            {reservation.room_charge_invoice && (
              <div className="mt-1 text-xs text-muted">
                The billed amounts are on the guest’s invoice (Invoices tab); the estimate below is
                re-quoted from today’s rates.
              </div>
            )}
          </div>
         )}
         {/* A disabled fieldset makes every control inside inert at once, so a
             read-only view can't drift from the editable form it mirrors. */}
         <fieldset disabled={readOnly} className="m-0 min-w-0 border-0 p-0">
         <div className="flex flex-col md:flex-row">
          {/* The rail is the booking type. Unlike tabs over one required
              form, hiding the channel fields for a walk-in is correct: a
              walk-in has no channel, so those fields don't exist for it —
              they're not skipped, they don't apply. */}
          <div className="w-full shrink-0 border-b border-line p-4 md:w-60 md:border-b-0 md:border-r">
           {/* Pinned while the form beside it scrolls, so the booking type
               and the estimate stay in view (the rail itself keeps its full
               height, and with it the divider). */}
           <div className="md:sticky md:top-4">
            <div className="mb-2 text-xs font-medium uppercase tracking-[0.04em] text-muted">
              Booking type
            </div>
            <div
              role="radiogroup"
              aria-label="Booking type"
              className="flex gap-2 md:flex-col"
            >
              {BOOKING_TYPES.map((t) => {
                const selected = bookingType === t.id
                const blocked = editing || (rebooking && t.id === WALK_IN) || (t.id === ONLINE && !hasChannels)
                return (
                  <button
                    key={t.id}
                    type="button"
                    role="radio"
                    aria-checked={selected}
                    disabled={blocked}
                    onClick={() => setBookingType(t.id)}
                    className={`flex-1 rounded-lg border px-3 py-2 text-left text-sm font-medium transition-colors md:flex-none ${
                      selected
                        ? 'border-ink bg-subtle text-body'
                        : 'border-line text-muted hover:bg-subtle hover:text-body'
                    } ${blocked ? 'pointer-events-none opacity-50' : ''}`}
                  >
                    {t.label}
                    <span className="mt-0.5 block text-xs font-normal text-muted">{t.hint}</span>
                  </button>
                )
              })}
            </div>
            {!hasChannels && (
              <p className="mt-2 mb-0 text-xs text-muted">
                No booking sources yet — a Manager adds one by setting a promo rate in Settings → Promo rates.
              </p>
            )}
            {editing && (
              <p className="mt-2 mb-0 text-xs text-muted">
                A booking can&apos;t change type after it&apos;s made.
              </p>
            )}
            <div className="mt-4 hidden border-t border-line pt-3 md:block">
              <div className="text-xs font-medium uppercase tracking-[0.04em] text-muted">
                Est. total
              </div>
              <EstimateBreakdown {...estimate} />
            </div>
           </div>
          </div>

          {/* No scroll area of its own: the dialog body is the one scroll
              area, so the footer's Book/Save stays in view. */}
          <div className="min-w-0 flex-1 p-4">
          {err && <Alert variant="danger">{err}</Alert>}
          {needsRebook && (mayRebook ? (
            <div className="mb-4">
              <Button size="sm" variant="primary" onClick={() => onRebook(asNow(), rebookValues())}>
                Rebook with these values
              </Button>
            </div>
          ) : reservation.status !== 'booked' && (
            <p className="mb-4 text-sm text-muted">Rebook is only for a booking that has not checked in.</p>
          ))}
          {rebooking && (
            <Alert variant="info">
              Room {rebookOf.room?.room_number ?? '—'}, {rebookOf.check_in} → {rebookOf.check_out}, is closed and
              this new booking is made at today’s prices. The guest is kept and the deposit moves to it: nothing is
              refunded or retained.
            </Alert>
          )}
          {(editing || rebooking) && (
            <div className="mb-4 flex items-center gap-2">
              <span className="text-sm text-muted">Guest:</span>
              <span className="font-semibold">{(reservation ?? rebookOf).guest?.full_name ?? '—'}</span>
              {(reservation ?? rebookOf).guest && (
                <Badge bg="light" className="font-normal">{(reservation ?? rebookOf).guest.guest_type}</Badge>
              )}
            </div>
          )}
          <section id="stay" data-section>
            <h3 className="mb-3 text-xs font-semibold uppercase tracking-[0.04em] text-muted">Stay</h3>
          <div className="grid grid-cols-1 gap-x-6 md:grid-cols-12">
            <Form.Group className="mb-4 md:col-span-6">
              <Form.Label>Room</Form.Label>
              <Form.Select value={form.room_id} onChange={set('room_id')} required>
                {rooms.map((r) => (
                  <option key={r.id} value={r.id} disabled={!stayEnded && !sellable(r) && r.id !== (reservation ?? rebookOf)?.room_id}>
                    {r.room_number} — {r.room_type ?? 'Room'}
                    {r.status === 'occupied' ? ` (${roomStatusLabel('occupied')})`
                      : !inService(r) ? ` (${roomServiceLabel(r.service_status)})` : ''}
                  </option>
                ))}
              </Form.Select>
            </Form.Group>
            <Form.Group className="mb-4 md:col-span-3">
              <Form.Label>Check-in</Form.Label>
              <Form.Control type="date" value={form.check_in} onChange={set('check_in')}
                min={canBackdate && !rebooking ? undefined : todayStr()}
                // An admin may backdate a walk-in, but not move one ahead —
                // nor move a stay that's begun to after today.
                max={(isWalkIn && canBackdate && !editing) || isStay ? todayStr() : undefined}
                required disabled={isWalkIn && !editing && !canBackdate} />
              {isWalkIn && !editing && !isPast && <Form.Text muted>Today — the guest is here.</Form.Text>}
            </Form.Group>
            <Form.Group className="mb-4 md:col-span-3">
              <Form.Label>Check-out</Form.Label>
              <Form.Control type="date" value={form.check_out} onChange={set('check_out')}
                min={form.check_in || todayStr()}
                max={reservation?.status === 'checked_out' ? todayStr() : undefined} required />
            </Form.Group>
          </div>
          {offersHold && (
            <div className="grid grid-cols-1 gap-x-4 md:grid-cols-12">
              <Form.Group className="mb-4 md:col-span-6">
                <Form.Label>Hold until (optional)</Form.Label>
                <Form.Control type="datetime-local" value={form.hold_until} onChange={set('hold_until')} />
                <Form.Text muted>
                  {holdRules && form.check_in
                    ? `Latest allowed: ${fmtHold(latestHold(form.check_in, holdRules))}. `
                    : ''}
                  A passed hold is flagged; the room stays held.
                </Form.Text>
              </Form.Group>
            </div>
          )}
          {/* No "extra beds" count here: an extra bed is an Extra Charge the
              admin prices, picked under Pricing, so it's actually billed. */}
          {isPast ? (
            <div className="-mt-2 mb-4">
              <Form.Text muted>
                {pastEnded
                  ? 'Past stay — saved as checked out. Find it under “All” to post its room charge.'
                  : 'Started before today — saved as checked in.'}
              </Form.Text>
            </div>
          ) : isWalkIn && !editing && (
            <div className="-mt-2 mb-4">
              <Form.Text muted>Arriving now — checks in as soon as you save.</Form.Text>
            </div>
          )}

          {/* The channel's own paperwork. Only an online booking has any of
              it, which is why these appear with the type rather than sitting
              greyed out for every walk-in. */}
          {isChannel && (
            <div className="grid grid-cols-1 gap-x-6 md:grid-cols-12">
              <Form.Group className="mb-4 md:col-span-4">
                <Form.Label>Booking source</Form.Label>
                <Form.Select value={form.source} onChange={set('source')} required>
                  {bookingSources.map((bs) => <option key={bs.id} value={bs.code}>{bs.name}</option>)}
                </Form.Select>
              </Form.Group>
              <Form.Group className="mb-4 md:col-span-4">
                <Form.Label>Booking ID <span className="font-normal text-muted">(optional)</span></Form.Label>
                <Form.Control value={form.booking_reference} onChange={set('booking_reference')}
                  maxLength={100} placeholder="e.g. 4821993077" />
                <Form.Text muted>
                  The channel&apos;s confirmation number. Don&apos;t have it yet? Leave it blank and add
                  it later; the booking shows “Booking ID missing” until then.
                </Form.Text>
              </Form.Group>
              <Form.Group className="mb-4 md:col-span-4">
                <Form.Label>Channel&apos;s sold rate</Form.Label>
                <Form.Control type="number" min={0.01} step="0.01" value={form.sold_rate}
                  onChange={set('sold_rate')} placeholder="Optional" />
                <Form.Text muted>
                  What the channel sold the night for, before commission — recorded for
                  reconciliation, not used to bill the guest.
                </Form.Text>
              </Form.Group>
            </div>
          )}
          </section>

          {!editing && !rebooking && (
          <section id="guest" data-section className="mt-6 border-t border-line pt-5">
          <div className="mb-3 flex items-center justify-between">
            <h3 className="text-xs font-semibold uppercase tracking-[0.04em] text-muted">Guest</h3>
            {guestId && (
              <span className="flex items-center gap-2">
                <Badge bg="success">Using existing guest</Badge>
                <button type="button" className="text-xs text-red-600 hover:underline dark:text-red-400"
                  onClick={clearGuestSelection}>
                  Wrong guest? Clear
                </button>
              </span>
            )}
          </div>

          {duplicates?.length > 0 && (
            <Alert variant="warning">
              <div className="mb-1 font-semibold">A matching guest already exists</div>
              <ListGroup className="mb-2">
                {duplicates.map((d) => (
                  <ListGroup.Item key={d.id} className="flex items-center justify-between bg-transparent px-0 py-1">
                    <span>
                      {d.full_name}
                      <span className="ml-2 text-xs text-muted">
                        {[d.contact_number, d.email].filter(Boolean).join(' · ')}
                      </span>
                    </span>
                    <Button size="sm" variant="outline-success" onClick={() => pickGuest(d)}>Use this guest</Button>
                  </ListGroup.Item>
                ))}
              </ListGroup>
              <Form.Control as="textarea" rows={2} className="mb-2" value={newGuestReason} maxLength={500}
                onChange={(e) => setNewGuestReason(e.target.value)}
                placeholder="Why a new guest record? e.g. a different person with the same name" />
              <Button size="sm" variant="warning" disabled={busy || newGuestReason.trim().length < 5}
                onClick={() => book(true)}>
                Book with a new guest anyway
              </Button>
            </Alert>
          )}

          <div className="grid grid-cols-1 gap-x-6 md:grid-cols-12">
            <Form.Group className="mb-4 md:col-span-5">
              <Form.Label>Guest name</Form.Label>
              <div className="relative">
                <Form.Control value={form.guest_name} autoComplete="off"
                  onChange={(e) => {
                    const name = e.target.value
                    // Dropping a picked guest to type a new name starts a new guest: type and nationality go back to the defaults.
                    setForm((f) => (guestId
                      ? { ...f, guest_name: name, guest_type: 'local', nationality: nationalityForType('local') }
                      : { ...f, guest_name: name }))
                    setGuestId(null); setShowSug(true)
                  }}
                  onFocus={() => setShowSug(true)}
                  onBlur={() => setTimeout(() => setShowSug(false), 150)}
                  placeholder="Search a returning guest, or type a new name" />
                {searching && !guestId && (
                  <Spinner size="sm" className="absolute right-2 top-1/2 -translate-y-1/2" />
                )}
                {showSug && !guestId && (searching || suggestions.length > 0) && (
                  <div className="absolute z-10 mt-1 max-h-[220px] w-full overflow-y-auto rounded-lg border border-line bg-surface shadow-md"
                    onMouseDown={(e) => e.preventDefault()}>
                    {suggestions.length === 0 && searching && (
                      <div className="px-3 py-2 text-xs text-muted">Searching…</div>
                    )}
                    {suggestions.map((g) => (
                      <button type="button" key={g.id}
                        className="flex w-full flex-col px-3 py-2 text-left hover:bg-subtle"
                        onClick={() => pickGuest(g)}>
                        <span className="text-sm font-semibold">{g.full_name}</span>
                        <span className="text-xs text-muted">
                          {[g.contact_number, g.email].filter(Boolean).join(' · ') || 'No contact on file'}
                        </span>
                      </button>
                    ))}
                  </div>
                )}
              </div>
              {guestId && (
                <Form.Text muted>
                  Filling any blank field below completes this guest&apos;s record.
                </Form.Text>
              )}
            </Form.Group>
            <Form.Group className="mb-4 md:col-span-3">
              <Form.Label>Guest type</Form.Label>
              <Form.Select value={form.guest_type}
                onChange={(e) => { const t = e.target.value; setForm((f) => ({ ...f, guest_type: t, nationality: guestId ? f.nationality : nationalityForType(t, f.nationality) })) }}>
                <option value="local">Local</option>
                <option value="foreign">Foreign</option>
              </Form.Select>
            </Form.Group>
            <Form.Group className="mb-4 md:col-span-4">
              <Form.Label>Nationality</Form.Label>
              <NationalityField value={form.nationality} locked={form.guest_type === 'local' && (!guestId || form.nationality === LOCAL_NATIONALITY)}
                onChange={(v) => setForm((f) => ({ ...f, nationality: v }))} />
            </Form.Group>
          </div>
          <div className="grid grid-cols-1 gap-x-6 md:grid-cols-12">
            <Form.Group className="mb-4 md:col-span-4">
              <Form.Label>Contact number</Form.Label>
              <Form.Control value={form.contact_number} onChange={set('contact_number')} placeholder="Optional" />
            </Form.Group>
            <Form.Group className="mb-4 md:col-span-4">
              <Form.Label>Email</Form.Label>
              <Form.Control type="email" value={form.email} onChange={set('email')} placeholder="Optional" />
            </Form.Group>
            <Form.Group className="mb-4 md:col-span-4">
              <Form.Label>Address</Form.Label>
              <Form.Control value={form.address} onChange={set('address')} placeholder="Optional" />
            </Form.Group>
          </div>
          </section>
          )}

          <section id="pricing" data-section className="mt-6 border-t border-line pt-5">
            <h3 className="mb-3 text-xs font-semibold uppercase tracking-[0.04em] text-muted">Pricing</h3>
            <div className="grid grid-cols-1 gap-x-6 md:grid-cols-12">
              <Form.Group className="mb-4 md:col-span-6">
                <Form.Label>Guests in the room</Form.Label>
                <Form.Control type="number" min={Math.max(1, beneficiaries.length)}
                  value={totalGuests}
                  onChange={(e) => setTotalGuests(
                    Math.max(beneficiaries.length || 1, parseInt(e.target.value, 10) || 1),
                  )}
                  required />
                <Form.Text muted>
                  What a Senior/PWD discount is shared over — each beneficiary&apos;s 20% covers
                  their own share of the room, not the whole room.
                </Form.Text>
              </Form.Group>
              <Form.Group className="mb-4 md:col-span-6">
                <Form.Label>Promo rate</Form.Label>
                <Form.Control value={promoRate !== null ? formatMoney(promoRate) : ''}
                  disabled readOnly
                  placeholder={isChannel ? 'Not set' : '—'} />
                {promoRate !== null && (
                  <Form.Text muted>
                    ×{multiplier} of {formatMoney(baseRate)} original rate
                  </Form.Text>
                )}
                {isChannel && multiplier === null && (
                  <Form.Text muted>
                    No {sourceLabel(bookingSources, form.source)} multiplier is set — the original room rate applies.
                  </Form.Text>
                )}
                {isChannel && multiplier !== null && baseRate <= 0 && (
                  <Form.Text muted>
                    This room has no rate yet — a Manager sets it in Settings → Rates.
                  </Form.Text>
                )}
              </Form.Group>
            </div>
            {/* Only an online booking has a channel to have promised the
                guest a deal — same reason the booking ID sits with the type. */}
            {isChannel && (
              <Form.Group className="mb-4">
                <Form.Label>
                  {sourceLabel(bookingSources, form.source)} discount{' '}
                  <span className="font-normal text-muted">(optional — the channel&apos;s promotion)</span>
                </Form.Label>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-12">
                  <Form.Select className="sm:col-span-5" value={form.channel_discount_type}
                    onChange={(e) => setForm({
                      ...form,
                      channel_discount_type: e.target.value,
                      channel_discount_value: e.target.value ? form.channel_discount_value : '',
                    })}>
                    <option value="">No discount</option>
                    <option value="percent">Percentage (%)</option>
                    <option value="fixed">Fixed amount (₱)</option>
                  </Form.Select>
                  {form.channel_discount_type && (
                    <InputGroup className="sm:col-span-7">
                      {form.channel_discount_type === 'fixed' && <InputGroup.Text>₱</InputGroup.Text>}
                      <Form.Control type="number" min={0.01} step="0.01"
                        max={form.channel_discount_type === 'percent' ? 100 : undefined}
                        value={form.channel_discount_value} onChange={set('channel_discount_value')}
                        required placeholder={form.channel_discount_type === 'percent' ? 'e.g. 10' : 'e.g. 300'} />
                      {form.channel_discount_type === 'percent' && <InputGroup.Text>%</InputGroup.Text>}
                    </InputGroup>
                  )}
                </div>
                {estChannelDiscount > 0 ? (
                  <Form.Text muted>
                    −{formatMoney(estChannelDiscount)} off the room, before any Senior/PWD or referral discount.
                  </Form.Text>
                ) : (
                  <Form.Text muted>
                    A percentage of the room total, or a fixed amount off the whole stay.
                  </Form.Text>
                )}
              </Form.Group>
            )}
            <Form.Group className="mb-4">
              <div className="mb-1 flex items-center justify-between">
                <Form.Label className="mb-0">
                  Senior/PWD discount{' '}
                  <span className="font-normal text-muted">(optional — one per qualified guest)</span>
                </Form.Label>
                <Button size="sm" variant="outline-secondary" onClick={addBeneficiary}>
                  + Add beneficiary
                </Button>
              </div>
              {beneficiaries.length === 0 && (
                <Form.Text muted>
                  Add one for each Senior Citizen or PWD staying in the room — their name and ID
                  are recorded against the discount.
                </Form.Text>
              )}
              {beneficiaries.map((b) => (
                <div key={b.key} className="mb-1 flex items-center gap-1">
                  <Form.Select size="sm" style={{ width: 90 }} value={b.discount_type}
                    onChange={setBeneficiaryField(b.key, 'discount_type')}>
                    <option value="senior">Senior</option>
                    <option value="pwd">PWD</option>
                  </Form.Select>
                  <Form.Control size="sm" value={b.name} onChange={setBeneficiaryField(b.key, 'name')}
                    placeholder="Beneficiary name" required />
                  <Form.Control size="sm" value={b.id_number} onChange={setBeneficiaryField(b.key, 'id_number')}
                    placeholder="ID number" required />
                  <button type="button" title="Remove"
                    className="px-1 text-red-600 hover:text-red-700 dark:text-red-400 dark:hover:text-red-300"
                    onClick={() => removeBeneficiary(b.key)}>×</button>
                </div>
              ))}
              {qualifying > 0 && estSubtotal > 0 && (
                <Form.Text muted>
                  −{formatMoney(estStatutoryDiscount)} — {qualifying} of {totalGuests}{' '}
                  guest{totalGuests === 1 ? '' : 's'} qualify, 20% of their own share.
                </Form.Text>
              )}
            </Form.Group>
            <Form.Group className="mb-4">
              <Form.Check type="checkbox" label="Referral discount"
                checked={form.referral}
                onChange={(e) => setForm({ ...form, referral: e.target.checked })} />
              {form.referral && (
                <>
                  <Form.Control className="mt-2" type="number" min={0.01} step="0.01" value={form.discount_amount}
                    onChange={set('discount_amount')} required autoFocus placeholder="e.g. 500" />
                  <Form.Text muted>
                    Flat amount off the room total, on top of any senior/PWD discount above
                    {estRemaining > 0 ? ` (max ${formatMoney(estRemaining)})` : ''}.
                  </Form.Text>
                </>
              )}
            </Form.Group>
            {droppedExtras.length > 0 && (
              <Alert variant="warning">
                No longer offered, so not on the new booking: {droppedExtras.map((x) => x.name).join(', ')}.
              </Alert>
            )}
            {extraOptions.length > 0 && (
              <Form.Group className="mb-4">
                <Form.Label>Extra charges</Form.Label>
                {extraOptions.map((o) => {
                  const qty = extraQty[o.id] ?? 0
                  return (
                    <div key={o.id} className="mb-2 flex min-h-9 items-center gap-3">
                      <Form.Check type="checkbox" className="flex-1"
                        label={`${o.name} — ${formatMoney(o.amount)}`}
                        checked={qty > 0}
                        onChange={(e) => setExtra(o.id, e.target.checked ? 1 : 0)} />
                      {qty > 0 && (
                        <div className="w-20 shrink-0">
                          <Form.Control type="number" min={1} max={99} value={qty}
                            aria-label={`${o.name} quantity`}
                            onChange={(e) => setExtra(o.id, Math.min(99, Math.max(1, Number(e.target.value) || 1)))} />
                        </div>
                      )}
                    </div>
                  )
                })}
                <Form.Text muted>
                  Added on top of the room after its discounts, and billed with the room charge.
                </Form.Text>
              </Form.Group>
            )}
            {/* The rail carries this on wider screens, where it stays in view;
                on a phone the rail is gone, so it belongs here instead. */}
            {estSubtotal > 0 && (
              <div className="mb-4 border-t border-line pt-3 md:hidden">
                <span className="text-xs font-medium uppercase tracking-[0.04em] text-muted">
                  Est. total
                </span>
                <EstimateBreakdown {...estimate} />
              </div>
            )}
          </section>

          {offersDeposit && (
            <section id="deposit" data-section className="mt-6 border-t border-line pt-5">
              <h3 className="mb-3 text-xs font-semibold uppercase tracking-[0.04em] text-muted">Deposit</h3>
              <DepositFields value={deposit} onChange={setDeposit} total={estTotal}
                suggestedPercent={suggestedPercent} />
              <p className="mb-0 text-xs text-muted">
                A deposit needs a guest on file and registered Sales Invoice and Official Receipt
                booklets. Enter 0 to book without one.
              </p>
            </section>
          )}

          {rebooking && (
            <section id="move" data-section className="mt-6 border-t border-line pt-5">
              <h3 className="mb-3 text-xs font-semibold uppercase tracking-[0.04em] text-muted">Deposit</h3>
              <DepositSummary rows={[['New total (estimate)', estTotal], ['Deposit moving', moving]]} />
              {estSubtotal > 0 && estTotal < moving && (
                <Alert variant="warning" className="mt-3 mb-0">
                  The new stay costs less than the deposit. A Manager refunds the deposit first.
                </Alert>
              )}
            </section>
          )}

          {/* One reason covers the whole save, so it ends the form, right
              above Book/Save, rather than sitting beside whichever field
              asked for it. */}
          {reasonNeeded && !readOnly && (
            <section id="reason" data-section className="mt-6 border-t border-line pt-5">
              <Form.Group className="mb-0">
                <Form.Label htmlFor="reservation-reason">Reason</Form.Label>
                <Form.Control id="reservation-reason" as="textarea" rows={2} maxLength={REASON_MAX}
                  required minLength={5} className="resize-y"
                  aria-describedby="reservation-reason-help reservation-reason-count"
                  value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Why this is being done" />
                <div className="mt-1 flex items-start justify-between gap-3">
                  <Form.Text id="reservation-reason-help" className="mt-0">
                    Needed because {reasonNeeded.toLowerCase()}. Saved with the change and can’t be edited later.
                  </Form.Text>
                  <span id="reservation-reason-count" className="shrink-0 text-xs tabular-nums text-muted">
                    {reason.length} / {REASON_MAX}
                  </span>
                </div>
              </Form.Group>
            </section>
          )}
          </div>
         </div>
         </fieldset>
          {editing && (
            <div className="px-4 pb-4">
              {rebooked && (
                <div className="mt-4 space-y-2 border-t border-line pt-4 text-sm">
                  {[
                    [reservation.rebooked_from_id, 'Replaces reservation'],
                    [reservation.rebooked_to_id, 'Rebooked as reservation'],
                  ].map(([id, label]) => id && (
                    <div key={label} className="flex flex-wrap items-center gap-2">
                      <span>{label} #{id}</span>
                      <Button size="sm" variant="outline-secondary" busy={opening === id} busyText="Opening…"
                        disabled={opening !== null || busy} onClick={() => openLinked(id)}>
                        Open #{id}
                      </Button>
                    </div>
                  ))}
                  {openError && <Alert variant="danger" className="mb-0">{openError}</Alert>}
                </div>
              )}
              {received > 0 && reservation.expected_deposit !== undefined && (
                <div className="mt-4 border-t border-line pt-4">
                  <DepositSummary rows={[
                    ['Total (saved)', Number(reservation.quote?.total ?? 0)],
                    ['Expected deposit', Number(reservation.expected_deposit)],
                    ['Deposit received', received],
                  ]} />
                </div>
              )}
              {(reservation.source !== WALK_IN || deposits.length > 0) && (
                <DepositList deposits={deposits}
                  onRecord={mayRecordDeposit ? () => setDepositDialog({ type: 'record' }) : undefined}
                  onRefund={canRefundDeposit ? (d) => setDepositDialog({ type: 'refund', deposit: d }) : undefined}
                  onVoid={canVoidDeposit ? (d) => setDepositDialog({ type: 'void', deposit: d }) : undefined} />
              )}
              <ReservationPrice reservationId={reservation.id} rooms={rooms} rates={rates} />
              <ReservationHistory key={depositChanges} reservationId={reservation.id} rooms={rooms} />
            </div>
          )}
        </Modal.Body>
        <Modal.Footer>
          {readOnly ? (
            <Button variant="secondary" onClick={onClose}>Close</Button>
          ) : (
            <>
              {mayRebook && (
                <Button variant="outline-secondary" className={canDelete && !rebooked ? '' : 'mr-auto'}
                  disabled={busy || deleting} onClick={() => onRebook(asNow(), rebookValues())}>
                  Rebook…
                </Button>
              )}
              {editing && canDelete && !rebooked && (
                <Button variant="outline-danger" className="mr-auto" disabled={busy || deleting}
                  onClick={() => setConfirmDelete(true)}>
                  Delete
                </Button>
              )}
              <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
              <Button type="submit" busy={busy} busyText="Saving…" disabled={deleting}>
                {editing ? 'Save changes' : rebooking ? 'Rebook' : 'Book'}
              </Button>
            </>
          )}
        </Modal.Footer>
      </Form>
    </Modal>
    {depositDialog?.type === 'record' && (
      <RecordDepositModal reservation={reservation} due={depositDue} onReload={reloadDeposits}
        onHide={() => setDepositDialog(null)}
        onRecorded={(saved) => depositsChanged(saved?.deposits ?? deposits)} />
    )}
    {depositDialog?.type === 'void' && (
      <VoidDepositModal deposit={depositDialog.deposit} reservation={reservation}
        onHide={() => setDepositDialog(null)}
        onVoided={(saved) => depositsChanged(
          deposits.map((d) => (d.id === saved?.id ? { ...d, ...saved } : d)),
        )} />
    )}
    {depositDialog?.type === 'refund' && (
      <RefundDepositModal deposit={liveDeposit(depositDialog.deposit)} reservation={reservation}
        onReload={reloadDeposits}
        onHide={() => setDepositDialog(null)}
        onRefunded={(saved) => depositsChanged(
          deposits.map((d) => (d.id === saved?.id ? { ...d, ...saved } : d)),
        )} />
    )}
    <ReasonModal show={confirmDelete}
      title="Delete reservation"
      description="Use this only for a reservation entered by mistake. It disappears from every list, but it and its history are kept, and it can’t be restored. To undo a real booking, cancel it instead."
      confirmLabel="Delete reservation"
      onHide={() => setConfirmDelete(false)}
      onConfirm={async (deleteReason) => {
        await deleteReservation(reservation.id, deleteReason)
        notify(DESK_NOTICES.reservationDeleted(reservation))
        setConfirmDelete(false)
        onSaved()
      }} />
    </>
  )
}

