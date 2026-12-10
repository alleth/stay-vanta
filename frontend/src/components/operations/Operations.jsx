import { useCallback, useEffect, useState } from 'react'
import {
  Alert, Badge, Button, ButtonGroup, Card, ListGroup, Modal, Spinner, Table, Tabs, Tab,
} from '../ui'
import { SummaryGroup, SummaryRow } from '../StatCard'
import { formatMoney } from '../../utils/format'
import { staffActivity } from '../../api/operations'
import { timeStatus } from '../../api/time'
import { useProperty } from '../../context/PropertyContext'
import { formatClock, formatDay } from '../../utils/hotelTime'
import { roleLabel, roomServiceLabel } from '../../utils/roles'
import { SkeletonTable } from '../Skeleton'
import { describeError } from '../../utils/apiError'
import { refundMethodLabel } from '../../utils/refunds'
import { actorLabel } from '../../utils/actors'
import { eventLabel, fieldLabel, formatValue, subjectText } from '../../utils/configChanges'
import { accessLabel, accessDetail } from '../../utils/accessEvents'
import { guestEventDetails, guestEventLabel } from '../../utils/guestEvents'
import { basisDone } from '../../utils/voids'

// The Operations page's panels (Manager + Front Desk Staff), drawn from one
// GET /operations/today payload. Every figure is today's, on the hotel's
// clock; trends are the trailing seven days. See backend/API.md.

// Room statuses, in the order the bar and legend read. Solid saturated fills
// read correctly in both themes; the tinted chips carry their dark pairs.
// Colours match Front Desk's Rooms card (occupied red, available green,
// maintenance amber); "reserved" adds sky.
const ROOM_STATUS = [
  { key: 'occupied', label: 'Occupied', dot: 'bg-red-500',
    chip: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300' },
  { key: 'reserved', label: 'Reserved', dot: 'bg-sky-500',
    chip: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300' },
  { key: 'available', label: 'Vacant', dot: 'bg-emerald-500',
    chip: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' },
  { key: 'maintenance', label: 'Maintenance', dot: 'bg-amber-500',
    chip: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' },
  // G4: off sale until further notice.
  { key: 'out_of_service', label: 'Out of service', dot: 'bg-slate-500',
    chip: 'bg-slate-200 text-slate-800 dark:bg-slate-800 dark:text-slate-200' },
]

const plural = (n, word, many = `${word}s`) => `${n} ${n === 1 ? word : many}`

// `walk_in` → "Walk-in"; a booking source code → its words.
const sourceLabel = (code) => (code === 'walk_in'
  ? 'Walk-in'
  : code === 'direct' ? 'Direct Booking' : (code ?? '').replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()))

const shortDate = (ymd) => (ymd
  ? new Date(`${ymd}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
  : '—')

// A timestamp as the time if it's today, else the short date + time.
function when(iso) {
  if (!iso) return ''
  const d = new Date(iso)
  const time = d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })
  return d.toDateString() === new Date().toDateString()
    ? time
    : `${d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}, ${time}`
}

export function SectionTitle({ children, aside }) {
  return (
    <div className="mb-3 flex items-baseline justify-between gap-3">
      <h2 className="text-xs font-semibold uppercase tracking-[0.04em] text-muted">{children}</h2>
      {aside && <div className="text-xs text-muted">{aside}</div>}
    </div>
  )
}

// A quiet line for a list with nothing in it — a card that disappears reads
// as "didn't load", so an empty list says so.
// `good` marks an empty list that is good news ("No arrivals due today"): a green tick, not grey.
function Empty({ children, good = false }) {
  return (
    <p className={`px-4 py-6 text-center text-sm ${good ? '' : 'text-muted'}`}>
      {good && <span aria-hidden className="mr-1.5 text-emerald-700 dark:text-emerald-400">✓</span>}
      {children}
    </p>
  )
}

/* ------------------------------------------------------------ KPI row */

function TodayKpi({ guests, onPick }) {
  const { arrivals, departures } = guests
  const left = (g) => g.total - g.done
  return (
    <SummaryGroup label="Today">
      <SummaryRow value={arrivals.total} label={`check-ins · ${arrivals.done} arrived, ${left(arrivals)} to come`}
        variant="primary" onClick={() => onPick('arrivals')} title="Show today's arrivals" />
      <SummaryRow value={departures.total} label={`check-outs · ${departures.done} done, ${left(departures)} to go`}
        variant="primary" onClick={() => onPick('departures')} title="Show today's departures" />
      <SummaryRow value={guests.in_house.total}
        label={`stays in-house · ${plural(guests.in_house.guests, 'guest')}`}
        variant="secondary" onClick={() => onPick('in_house')} title="Show in-house guests" />
    </SummaryGroup>
  )
}

// Operations' one money card: Net collected today (cash in less refunds,
// build step 7c; the collection report's definition), split into POS sales,
// settled invoices and, when there are any, refunds. Anything further —
// what's owed, invoices, periods — is in Finance.
function CollectedTodayKpi({ revenue, pos }) {
  const yesterday = pos.yesterday_paid
  const delta = yesterday > 0 ? Math.round(((pos.today.paid - yesterday) / yesterday) * 100) : null
  return (
    <SummaryGroup label="Net collected today">
      <div className="sv-serif text-[1.75rem] font-bold leading-none tabular-nums">
        {formatMoney(revenue.net)}
      </div>
      <div className="mt-1 text-xs text-muted">
        {revenue.refunded > 0 ? `${formatMoney(revenue.collected)} collected less refunds` : 'collected'}
      </div>
      <div className="mt-3 space-y-1 border-t border-line pt-2 text-sm">
        <div className="flex items-baseline justify-between gap-2">
          <span className="text-muted">
            POS sales · {plural(pos.today.orders, 'order')}
            {delta !== null && (
              <Badge bg={delta >= 0 ? 'success' : 'danger'} className="ml-1.5">
                {delta >= 0 ? '↑' : '↓'} {Math.abs(delta)}%
              </Badge>
            )}
          </span>
          <span className="tabular-nums">{formatMoney(revenue.pos)}</span>
        </div>
        <div className="flex items-baseline justify-between gap-2">
          <span className="text-muted">Invoices settled</span>
          <span className="tabular-nums">{formatMoney(revenue.invoices)}</span>
        </div>
        {revenue.deposits > 0 && (
          <div className="flex items-baseline justify-between gap-2">
            <span className="text-muted">Deposits</span>
            <span className="tabular-nums">{formatMoney(revenue.deposits)}</span>
          </div>
        )}
        {revenue.refunded > 0 && (
          <div className="flex items-baseline justify-between gap-2">
            <span className="text-muted">Refunded</span>
            <span className="tabular-nums text-red-700 dark:text-red-300">−{formatMoney(revenue.refunded)}</span>
          </div>
        )}
      </div>
    </SummaryGroup>
  )
}

// The top of the page: Rooms overview (two thirds) beside Today and Collected today
// stacked — what's visible on login without scrolling. With a dozen-odd rooms
// the two sides come out about the same height.
export function TopRow({ data, onPickGuests, roomFilter, onRoomFilter, roomsRef }) {
  return (
    <div className="mb-8 grid grid-cols-1 gap-3 lg:grid-cols-3">
      <div ref={roomsRef} tabIndex={-1} className="scroll-mt-4 outline-none lg:col-span-2">
        <RoomsOverview rooms={data.rooms} filter={roomFilter} onFilter={onRoomFilter} />
      </div>
      <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-1">
        <TodayKpi guests={data.guests} onPick={onPickGuests} />
        <CollectedTodayKpi revenue={data.revenue_today} pos={data.pos} />
      </div>
    </div>
  )
}

/* ------------------------------------------------------- Needs attention */

// The computed notification panel: nothing is stored or marked read — each
// line is a live count, shown only while it's non-zero. "Now" holds only guests
// already past their date; everything else is "Today", most important first.
// A line says where it leads; acting on it stays in the module that owns it.
const SEVERITY = {
  danger: 'bg-red-500',
  warning: 'bg-amber-500',
  info: 'bg-sky-500',
}

// On a phone, Today shows this many lines until "Show more" is tapped.
const TODAY_LINES_ON_PHONE = 3

function attentionItems(a, { onPickGuests, onPickRooms, onPickInventory, onOpenPos, onOpenHolds, onOpenTime, onOpenApprovals, onOpenHousekeeping, onOpenWorkOrders, onOpenCounts, onOpenVoids, onOpenVoidReview, onOpenOrders, onOpenOvertime }) {
  const arrivals = { hint: 'Arrivals', onClick: () => onPickGuests('arrivals') }
  const departures = { hint: 'Departures', onClick: () => onPickGuests('departures') }
  const inventory = { hint: 'Inventory', onClick: onPickInventory }
  const items = [
    { key: 'late', group: 'now', n: a.late_arrivals, sev: 'danger', text: (n) => `${plural(n, 'late arrival')} not checked in`, ...arrivals },
    { key: 'overdue', group: 'now', n: a.overdue_departures, sev: 'danger', text: (n) => `${plural(n, 'overdue check-out')}`, ...departures },
    { key: 'out', group: 'today', n: a.out_of_stock, sev: 'danger', text: (n) => `${plural(n, 'item')} out of stock`, ...inventory },
    { key: 'off', group: 'today', n: a.out_of_service_rooms, sev: 'warning', text: (n) => `${plural(n, 'room')} out of service`, hint: 'Rooms', onClick: () => onPickRooms('out_of_service') },
    { key: 'low', group: 'today', n: a.low_stock, sev: 'warning', text: (n) => `${plural(n, 'item')} at or below reorder level`, ...inventory },
    { key: 'in', group: 'today', n: a.arrivals_pending - a.late_arrivals, sev: 'info', text: (n) => `${plural(n, 'arrival')} due today`, ...arrivals },
    { key: 'leaving', group: 'today', n: a.departures_pending - a.overdue_departures, sev: 'info', text: (n) => `${plural(n, 'check-out')} due today`, ...departures },
    { key: 'holds', group: 'today', n: a.holds_expired, sev: 'warning', text: (n) => `${plural(n, 'hold')} past ${n === 1 ? 'its' : 'their'} time`, hint: 'Front Desk', onClick: onOpenHolds },
    // Plain text for anyone who can't open POS (a custom role, for example).
    { key: 'orders', group: 'today', n: a.open_food_orders, sev: 'info', text: (n) => `${plural(n, 'food order')} still open`, hint: 'POS', onClick: onOpenPos },
    { key: 'overtime', group: 'today', n: a.overtime_waiting?.count, sev: 'warning', text: (n) => `${plural(n, 'overtime request')} waiting for approval${a.overtime_waiting?.oldest_days > 0 ? `, oldest ${plural(a.overtime_waiting.oldest_days, 'day')}` : ''}`, hint: 'Staff', onClick: onOpenOvertime },
    { key: 'sheets', group: 'today', n: a.timesheets_to_approve, sev: 'warning', text: (n) => `${plural(n, 'timesheet')} waiting for approval`, hint: 'Staff', onClick: onOpenApprovals },
    { key: 'openshift', group: 'now', n: a.open_past_clockouts, sev: 'danger', text: (n) => `${plural(n, 'shift')} still open from earlier`, hint: 'Staff', onClick: onOpenTime },
    // Rooms R3: null (no view permission) shows nothing; no link when the tab can't be opened.
    { key: 'urgentwo', group: 'today', n: a.urgent_work_orders, sev: 'danger', text: (n) => `${plural(n, 'urgent work order')}`, hint: 'Work orders', onClick: onOpenWorkOrders },
    { key: 'toclean', group: 'today', n: a.rooms_to_clean, sev: 'warning', text: (n) => `${plural(n, 'room')} to clean`, hint: 'Housekeeping', onClick: onOpenHousekeeping },
    { key: 'toinspect', group: 'today', n: a.rooms_to_inspect, sev: 'info', text: (n) => `${plural(n, 'room')} waiting for inspection`, hint: 'Housekeeping', onClick: onOpenHousekeeping },
    { key: 'openwo', group: 'today', n: a.open_work_orders, sev: 'info', text: (n) => `${plural(n, 'open work order')}`, hint: 'Work orders', onClick: onOpenWorkOrders },
    // Stock counts: null (no approve permission) shows nothing.
    { key: 'voidtoapprove', group: 'today', n: a.voids_to_approve, sev: 'warning', text: (n) => `${plural(n, 'void request')} waiting for approval`, hint: 'Finance', onClick: onOpenVoids },
    { key: 'voidreview', group: 'today', n: a.voids_to_review, sev: 'info', text: (n) => `${plural(n, 'void')} to review`, hint: 'Finance', onClick: onOpenVoidReview },
    { key: 'openreplace', group: 'today', n: a.open_replacements, sev: 'info', text: (n) => `${plural(n, 'replacement invoice')} not settled yet`, hint: 'Finance', onClick: onOpenVoids },
    { key: 'tocount', group: 'today', n: a.counts_to_approve, sev: 'warning', text: (n) => `${plural(n, 'stock count')} waiting for approval`, hint: 'Inventory', onClick: onOpenCounts },
    { key: 'opencount', group: 'today', n: a.counts_to_approve > 0 || !a.open_count_since ? 0 : 1, sev: 'info', text: () => `Stock count open since ${new Date(a.open_count_since).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}`, hint: 'Inventory', onClick: onOpenCounts },
    // Purchasing: null (no permission) shows nothing.
    { key: 'toapprove', group: 'today', n: a.orders_to_approve, sev: 'warning', text: (n) => `${plural(n, 'purchase order')} waiting for approval`, hint: 'Inventory', onClick: onOpenOrders },
    { key: 'awaiting', group: 'today', n: a.orders_awaiting_delivery?.count, sev: 'info', text: (n) => `${plural(n, 'purchase order')} awaiting delivery${a.orders_awaiting_delivery?.oldest_expected_on ? `, oldest due ${new Date(`${a.orders_awaiting_delivery.oldest_expected_on}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}` : ''}`, hint: 'Inventory', onClick: onOpenOrders },
    { key: 'repair', group: 'today', n: a.maintenance_rooms, sev: 'info', text: (n) => `${plural(n, 'room')} under maintenance`, hint: 'Rooms', onClick: () => onPickRooms('maintenance') },
  ]
  return items.filter((i) => i.n > 0)
}

function GroupTitle({ tone = 'text-muted', children }) {
  return <h3 className={`px-4 pb-1 pt-3 text-xs font-semibold uppercase tracking-[0.04em] ${tone}`}>{children}</h3>
}

function AttentionLine({ item, className = 'flex' }) {
  const row = `${className} min-h-11 w-full items-start gap-3 px-4 py-2.5 text-left text-sm sm:min-h-0`
  const body = (
    <>
      <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${SEVERITY[item.sev]}`} />
      <span className="min-w-0 flex-1">{item.text(item.n)}</span>
      {item.onClick && (
        <span className="shrink-0 text-xs leading-5 text-muted">{item.hint} <span aria-hidden="true">›</span></span>
      )}
    </>
  )
  return item.onClick ? (
    <button type="button" onClick={item.onClick} className={`${row} transition-colors hover:bg-subtle`}>{body}</button>
  ) : (
    <div className={row}>{body}</div>
  )
}

export function AttentionPanel({ attention, onPickGuests, onPickRooms, onPickInventory, onOpenPos, onOpenHolds, onOpenTime, onOpenApprovals, onOpenHousekeeping, onOpenWorkOrders, onOpenCounts, onOpenVoids, onOpenVoidReview, onOpenOrders, onOpenOvertime }) {
  const [showAll, setShowAll] = useState(false)
  const items = attentionItems(attention, { onPickGuests, onPickRooms, onPickInventory, onOpenPos, onOpenHolds, onOpenTime, onOpenApprovals, onOpenHousekeeping, onOpenWorkOrders, onOpenCounts, onOpenVoids, onOpenVoidReview, onOpenOrders, onOpenOvertime })
  const now = items.filter((i) => i.group === 'now')
  const today = items.filter((i) => i.group === 'today')
  const hiddenOnPhone = today.length - TODAY_LINES_ON_PHONE
  const newBookings = attention.new_bookings > 0 && (
    <span className="text-xs text-muted">{plural(attention.new_bookings, 'new booking')} today</span>
  )

  if (items.length === 0) {
    return (
      <Card className="mb-6">
        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-4 py-3">
          <div className="text-sm">
            <span className="font-semibold">Needs attention</span>
            <span className="ml-3 text-muted">
              <span className="text-emerald-700 dark:text-emerald-400">✓</span> All clear — nothing waiting on you.
            </span>
          </div>
          {newBookings}
        </div>
      </Card>
    )
  }

  return (
    <Card className={`mb-6 ${now.length > 0 ? 'ring-1 ring-accent' : ''}`}>
      <Card.Header className="flex flex-wrap items-center justify-between gap-2">
        <span>Needs attention</span>
        <span className="flex gap-1.5">
          {now.length > 0 && <Badge bg="danger">{now.length} now</Badge>}
          {today.length > 0 && <Badge>{today.length} today</Badge>}
        </span>
      </Card.Header>
      <div className="grid grid-cols-1 lg:grid-cols-3">
        <section className="border-b border-line pb-2 lg:border-b-0 lg:border-r">
          <GroupTitle tone={now.length > 0 ? 'text-red-700 dark:text-red-300' : 'text-muted'}>Needs action now</GroupTitle>
          {now.length === 0
            ? <p className="px-4 py-2.5 text-sm text-muted">Nothing overdue.</p>
            : now.map((i) => <AttentionLine key={i.key} item={i} />)}
        </section>
        <section className="pb-2 lg:col-span-2">
          <GroupTitle>Today</GroupTitle>
          {today.length === 0 ? (
            <p className="px-4 py-2.5 text-sm text-muted">Nothing else due today.</p>
          ) : (
            <div className="grid grid-cols-1 sm:grid-cols-2">
              {today.map((i, index) => (
                <AttentionLine key={i.key} item={i}
                  className={!showAll && index >= TODAY_LINES_ON_PHONE ? 'hidden sm:flex' : 'flex'} />
              ))}
            </div>
          )}
          {hiddenOnPhone > 0 && (
            <button type="button" aria-expanded={showAll} onClick={() => setShowAll((s) => !s)}
              className="min-h-11 w-full px-4 py-2.5 text-left text-sm font-medium text-ink transition-colors hover:bg-subtle sm:hidden">
              {showAll ? 'Show fewer' : `Show ${hiddenOnPhone} more`}
            </button>
          )}
        </section>
      </div>
      {newBookings && <div className="border-t border-line px-4 py-2">{newBookings}</div>}
    </Card>
  )
}

/* -------------------------------------------------------- Rooms overview */

// What a room needs today (from the API's `flag`). Urgent ones ring the tile
// in red; the rest only change its caption.
const ROOM_FLAG = {
  overdue_checkout: { label: 'Overdue out', urgent: true },
  late_arrival: { label: 'Late arrival', urgent: true },
  departing: { label: 'Leaving today', urgent: false },
  arriving: { label: 'Arriving today', urgent: false },
}

// All room monitoring in one card: the summary (occupancy, total, the four
// status counts) on top, every room as a colour-coded tile below. The status
// counts double as the grid's legend and filter, so nothing is shown twice.
// Now and Today narrow the grid to flagged rooms, in the panel's words; they
// count rooms, while the panel counts stays, so the two can differ.
function RoomsOverview({ rooms, filter, onFilter }) {
  const status = Object.fromEntries(ROOM_STATUS.map((s) => [s.key, s]))
  const flagNow = rooms.map.filter((r) => ROOM_FLAG[r.flag]?.urgent)
  const flagToday = rooms.map.filter((r) => r.flag && !ROOM_FLAG[r.flag]?.urgent)
  const shown = filter === 'now'
    ? flagNow
    : filter === 'today'
      ? flagToday
      : filter ? rooms.map.filter((r) => r.status === filter) : rooms.map
  const toggle = (key) => onFilter(filter === key ? null : key)
  const pct = (n) => (rooms.total > 0 ? `${(n / rooms.total) * 100}%` : '0%')
  const chip = (active) => `flex items-center gap-2 rounded-lg border px-2.5 py-1.5 text-left transition-colors ${
    active ? 'border-ink bg-subtle' : 'border-line hover:bg-subtle'}`
  // A chip stays while it's the active filter, so a refresh that empties it
  // can't leave the grid filtered with no way back.
  const flagChips = [
    { key: 'now', label: 'Now', rows: flagNow, dot: 'ring-2 ring-red-500' },
    { key: 'today', label: 'Today', rows: flagToday, dot: 'bg-sky-500' },
  ].filter((c) => c.rows.length > 0 || filter === c.key)

  return (
    <Card className="h-full">
      <Card.Body className="border-b border-line">
        <div className="mb-2 flex flex-wrap items-baseline justify-between gap-2">
          <span className="text-xs font-medium uppercase tracking-[0.04em] text-muted">Rooms overview</span>
          {flagChips.length > 0 && (
            <div className="flex flex-wrap gap-1.5">
              {flagChips.map((c) => (
                <button key={c.key} type="button" aria-pressed={filter === c.key} onClick={() => toggle(c.key)}
                  className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors ${
                    filter === c.key ? 'border-ink bg-subtle text-body' : 'border-line text-muted hover:bg-subtle hover:text-body'}`}>
                  <span className={`h-2 w-2 rounded-full ${c.dot}`} />{c.label} · {plural(c.rows.length, 'room')}
                </button>
              ))}
            </div>
          )}
        </div>
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center">
          <div className="sm:w-44 sm:shrink-0">
            <div className="flex items-baseline gap-2">
              <span className="sv-serif text-[1.75rem] font-bold leading-none tabular-nums">
                {Math.round(rooms.occupancy_rate)}%
              </span>
              <span className="text-sm text-muted">occupancy</span>
            </div>
            <div className="mt-2 flex h-2 overflow-hidden rounded-full bg-subtle" role="img"
              aria-label={ROOM_STATUS.map((s) => `${rooms[s.key]} ${s.label.toLowerCase()}`).join(', ')}>
              {ROOM_STATUS.map((s) => <div key={s.key} className={s.dot} style={{ width: pct(rooms[s.key]) }} />)}
            </div>
            <div className="mt-1.5 text-xs text-muted tabular-nums">{plural(rooms.total, 'room')} in total</div>
          </div>
          <div className="grid flex-1 grid-cols-2 gap-2 sm:grid-cols-4">
            {ROOM_STATUS.map((s) => (
              <button key={s.key} type="button" aria-pressed={filter === s.key}
                title={`Show only ${s.label.toLowerCase()} rooms`}
                onClick={() => toggle(s.key)} className={chip(filter === s.key)}>
                <span className={`h-2.5 w-2.5 shrink-0 rounded-full ${s.dot}`} />
                <span className="min-w-0 flex-1 truncate text-xs text-muted">{s.label}</span>
                <span className="sv-serif text-lg font-bold leading-none tabular-nums">{rooms[s.key]}</span>
              </button>
            ))}
          </div>
        </div>
      </Card.Body>
      <Card.Body>
        {rooms.total === 0 ? (
          <p className="mb-0 text-sm text-muted">No rooms set up yet — add them on Front Desk.</p>
        ) : shown.length === 0 ? (
          <p className="mb-0 text-sm text-muted">
            {filter === 'now' && 'No rooms need action now.'}
            {filter === 'today' && 'No rooms are arriving or leaving today.'}
            {status[filter] && `No rooms are ${status[filter].label.toLowerCase()}.`}
          </p>
        ) : (
          <div className="grid grid-cols-[repeat(auto-fill,minmax(6.5rem,1fr))] gap-2">
            {shown.map((r) => {
              const s = status[r.status]
              const f = ROOM_FLAG[r.flag]
              return (
                <div key={r.id}
                  title={[`Room ${r.number}`, r.type, s?.label, f?.label].filter(Boolean).join(' · ')}
                  className={`rounded-lg px-2.5 py-2 ${s?.chip ?? 'bg-subtle'} ${
                    f?.urgent ? 'ring-2 ring-red-500 ring-offset-1 ring-offset-surface' : ''}`}>
                  <div className="flex items-center gap-1.5">
                    <span className={`h-2 w-2 shrink-0 rounded-full ${s?.dot ?? 'bg-line'}`} />
                    <span className="truncate text-sm font-bold tabular-nums">{r.number}</span>
                  </div>
                  <div className={`mt-0.5 truncate text-[0.7rem] ${f ? 'font-semibold' : 'opacity-80'}`}>
                    {f ? f.label : s?.label}
                  </div>
                </div>
              )
            })}
          </div>
        )}
      </Card.Body>
    </Card>
  )
}

/* --------------------------------------------------------- Guest monitor */

const GUEST_STATE = {
  due: { bg: 'info', label: 'due today' },
  late: { bg: 'danger', label: 'late' },
  arrived: { bg: 'success', label: 'arrived' },
  overdue: { bg: 'danger', label: 'overdue' },
  departed: { bg: 'secondary', label: 'checked out' },
}

function GuestRows({ list, empty, dateCol, good = false }) {
  if (list.rows.length === 0) return <Empty good={good}>{empty}</Empty>
  return (
    <>
      <Table hover>
        <thead>
          <tr>
            <th>Room</th>
            <th>Guest</th>
            <th className="text-right">Pax</th>
            <th>Source</th>
            <th>{dateCol === 'in' ? 'Check-in' : 'Check-out'}</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          {list.rows.map((r) => (
            <tr key={`${r.id}-${r.state}`}>
              <td className="font-semibold tabular-nums">{r.room ?? '—'}</td>
              <td>{r.guest ?? <span className="text-muted">No guest on file</span>}</td>
              <td className="text-right tabular-nums">{r.guests}</td>
              <td className="text-muted">{sourceLabel(r.source)}</td>
              <td className="tabular-nums">{shortDate(dateCol === 'in' ? r.check_in : r.check_out)}</td>
              <td>
                {GUEST_STATE[r.state]
                  ? <Badge bg={GUEST_STATE[r.state].bg}>{GUEST_STATE[r.state].label}</Badge>
                  : <span className="text-xs text-muted">until {shortDate(r.check_out)}</span>}
              </td>
            </tr>
          ))}
        </tbody>
      </Table>
      {list.total > list.rows.length && (
        <p className="border-t border-line px-4 py-2 text-xs text-muted">
          Showing {list.rows.length} of {list.total} — the full list is on Front Desk.
        </p>
      )}
    </>
  )
}

export function GuestMonitor({ guests, tab, onTab, className = '' }) {
  const title = (label, list) => `${label} (${list.total})`
  return (
    <Card className={className}>
      <Tabs activeKey={tab} onSelect={onTab} className="px-2 pt-1">
        <Tab eventKey="arrivals" title={title('Arrivals', guests.arrivals)}>
          <GuestRows list={guests.arrivals} dateCol="in" empty="No arrivals due today." good />
        </Tab>
        <Tab eventKey="departures" title={title('Departures', guests.departures)}>
          <GuestRows list={guests.departures} dateCol="out" empty="No check-outs due today." good />
        </Tab>
        <Tab eventKey="in_house" title={title('In-house', guests.in_house)}>
          <GuestRows list={guests.in_house} dateCol="in" empty="No guests are checked in." />
        </Tab>
      </Tabs>
    </Card>
  )
}

/* ------------------------------------------------------------------- POS */

// A seven-day sparkline: the shape of the week, not a chart to read values
// off — the exact figures are in its title and the KPI card. Drawn in the
// accent via currentColor, so it themes itself.
function Sparkline({ trend }) {
  const W = 160
  const H = 40
  const max = Math.max(...trend.map((d) => d.total), 0)
  const x = (i) => (trend.length > 1 ? (i / (trend.length - 1)) * W : W / 2)
  const y = (v) => (max > 0 ? H - 2 - (v / max) * (H - 6) : H - 2)
  const points = trend.map((d, i) => `${x(i).toFixed(1)},${y(d.total).toFixed(1)}`).join(' ')
  const last = trend[trend.length - 1]
  return (
    <svg viewBox={`0 0 ${W} ${H}`} className="h-10 w-40 text-accent" role="img"
      aria-label={`Paid sales, last ${trend.length} days: ${trend.map((d) => formatMoney(d.total)).join(', ')}`}>
      <polygon points={`0,${H} ${points} ${W},${H}`} fill="currentColor" opacity="0.15" />
      <polyline points={points} fill="none" stroke="currentColor" strokeWidth="2"
        strokeLinejoin="round" strokeLinecap="round" />
      {last && <circle cx={x(trend.length - 1)} cy={y(last.total)} r="3" fill="currentColor" />}
    </svg>
  )
}

const ORDER_PAY = {
  paid: { bg: 'success', label: 'Paid' },
  charge_to_room: { bg: 'info', label: 'Charged to room' },
  unpaid: { bg: 'warning', label: 'Unpaid' },
}

export function PosOverview({ pos }) {
  const weekTotal = pos.trend.reduce((s, d) => s + d.total, 0)
  const topQty = Math.max(...pos.top_sellers.map((s) => s.quantity), 1)
  return (
    <Card className="h-full">
      <Card.Body className="flex flex-wrap items-end justify-between gap-3 border-b border-line">
        <div>
          <div className="text-xs font-medium uppercase tracking-[0.04em] text-muted">Paid sales · 7 days</div>
          <div className="sv-serif mt-1 text-xl font-bold tabular-nums">{formatMoney(weekTotal)}</div>
        </div>
        <Sparkline trend={pos.trend} />
      </Card.Body>
      <Card.Body className="border-b border-line">
        <div className="mb-2 text-xs font-medium uppercase tracking-[0.04em] text-muted">Top sellers · 7 days</div>
        {pos.top_sellers.length === 0 ? (
          <p className="text-sm text-muted">No menu items sold this week.</p>
        ) : (
          <ol className="space-y-2">
            {pos.top_sellers.map((s) => (
              <li key={s.name} className="text-sm">
                <div className="flex items-baseline justify-between gap-2">
                  <span className="min-w-0 truncate">{s.name}</span>
                  <span className="shrink-0 tabular-nums text-muted">{s.quantity} sold</span>
                </div>
                <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-subtle">
                  <div className="h-full rounded-full bg-accent" style={{ width: `${(s.quantity / topQty) * 100}%` }} />
                </div>
              </li>
            ))}
          </ol>
        )}
      </Card.Body>
      <div className="px-4 pt-3 text-xs font-medium uppercase tracking-[0.04em] text-muted">Recent orders</div>
      {pos.recent.length === 0 ? (
        <Empty>No orders yet.</Empty>
      ) : (
        <ListGroup>
          {pos.recent.map((o) => (
            <ListGroup.Item key={o.id} className="flex items-center gap-3 px-4 py-2">
              <span className="w-14 shrink-0 font-semibold tabular-nums">#{o.id}</span>
              <span className="min-w-0 flex-1 truncate text-muted">
                {o.room ? `Room ${o.room}` : o.guest ?? 'Walk-up'} · {when(o.created)}
              </span>
              {o.status === 'cancelled'
                ? <Badge bg="secondary">cancelled</Badge>
                : ORDER_PAY[o.payment_status] && (
                  <Badge bg={ORDER_PAY[o.payment_status].bg}>{ORDER_PAY[o.payment_status].label}</Badge>
                )}
              <span className="w-24 shrink-0 text-right tabular-nums">{formatMoney(o.total)}</span>
            </ListGroup.Item>
          ))}
        </ListGroup>
      )}
    </Card>
  )
}

/* ------------------------------------------------------------- Inventory */

const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 2 })

// `onOpen(tracking_type)`, when given, opens Inventory filtered to this list (UI-009); plain text without it.
function StockList({ title, rows, total, tone, emptyText, onOpen = null }) {
  return (
    <div>
      <div className="mb-2 flex items-baseline justify-between">
        <span className="text-xs font-medium uppercase tracking-[0.04em] text-muted">{title}</span>
        <span className={`text-sm font-semibold tabular-nums ${total > 0 ? tone : 'text-muted'}`}>{total}</span>
      </div>
      {rows.length === 0 ? (
        <p className="text-sm"><span aria-hidden className="mr-1.5 text-emerald-700 dark:text-emerald-400">✓</span>{emptyText}</p>
      ) : (
        <ul className="space-y-1.5">
          {rows.map((it) => {
            const body = (
              <>
                <span className="min-w-0 truncate">{it.name}</span>
                <span className="shrink-0 tabular-nums text-muted">
                  <span className={tone}>{qty(it.quantity)}</span> / {qty(it.reorder_level)} {it.unit}
                </span>
              </>
            )
            return (
              <li key={it.id}>
                {onOpen ? (
                  <button type="button" onClick={() => onOpen(it.tracking_type)}
                    className="flex min-h-11 w-full items-baseline justify-between gap-2 rounded text-left text-sm hover:bg-subtle sm:min-h-0">{body}</button>
                ) : (
                  <div className="flex items-baseline justify-between gap-2 text-sm">{body}</div>
                )}
              </li>
            )
          })}
          {total > rows.length && (
            <li className="text-xs text-muted">
              {onOpen
                ? <button type="button" className="underline" onClick={() => onOpen(rows[0]?.tracking_type)}>+{total - rows.length} more on Inventory</button>
                : <>+{total - rows.length} more on Inventory</>}
            </li>
          )}
        </ul>
      )}
    </div>
  )
}

// `onOpenStock(stock, tracking_type)` opens Inventory filtered; null without Inventory permission.
export function InventoryMonitor({ inventory, onOpenStock = null }) {
  const topUsed = Math.max(...inventory.most_used.map((u) => u.quantity), 1)
  return (
    <Card className="@container h-full">
      <Card.Body className="flex flex-wrap items-end justify-between gap-3 border-b border-line">
        <div>
          <div className="text-xs font-medium uppercase tracking-[0.04em] text-muted">Items tracked</div>
          <div className="sv-serif mt-1 text-xl font-bold tabular-nums">{inventory.items}</div>
        </div>
        <div className="flex gap-2">
          {inventory.out_of_stock_count > 0 && <Badge bg="danger">{inventory.out_of_stock_count} out</Badge>}
          {inventory.low_stock_count > 0 && <Badge bg="warning">{inventory.low_stock_count} low</Badge>}
          {inventory.out_of_stock_count + inventory.low_stock_count === 0 && <Badge bg="success">All stocked</Badge>}
        </div>
      </Card.Body>
      <Card.Body className="grid gap-5 border-b border-line @md:grid-cols-2">
        <StockList title="Out of stock" rows={inventory.out_of_stock} total={inventory.out_of_stock_count}
          tone="text-red-600 dark:text-red-400" emptyText="Nothing is out of stock."
          onOpen={onOpenStock && ((t) => onOpenStock('out', t))} />
        <StockList title="Low stock" rows={inventory.low_stock} total={inventory.low_stock_count}
          tone="text-amber-600 dark:text-amber-400" emptyText="Nothing at or below its reorder level."
          onOpen={onOpenStock && ((t) => onOpenStock('low', t))} />
      </Card.Body>
      <Card.Body>
        <div className="mb-2 text-xs font-medium uppercase tracking-[0.04em] text-muted">Most used · 7 days</div>
        {inventory.most_used.length === 0 ? (
          <p className="text-sm text-muted">No stock went out this week.</p>
        ) : (
          <ul className="space-y-2">
            {inventory.most_used.map((u) => (
              <li key={u.name} className="text-sm">
                <div className="flex items-baseline justify-between gap-2">
                  <span className="min-w-0 truncate">{u.name}</span>
                  <span className="shrink-0 tabular-nums text-muted">{qty(u.quantity)} {u.unit}</span>
                </div>
                <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-subtle">
                  <div className="h-full rounded-full bg-ink/60" style={{ width: `${(u.quantity / topUsed) * 100}%` }} />
                </div>
              </li>
            ))}
          </ul>
        )}
      </Card.Body>
    </Card>
  )
}

/* ----------------------------------------------------------------- Staff */

// Invoice events (build step 6) read as what happened to the invoice.
function invoiceText(e) {
  const inv = `Invoice #${e.invoice_id}`
  const guest = e.guest ? ` · ${e.guest}` : ''
  const amount = e.amount ?? e.total
  const money = amount != null ? ` · ${formatMoney(amount)}` : ''
  const why = e.reason ? ` · “${e.reason}”` : ''
  switch (e.event) {
    case 'settled': {
      const numbers = [e.invoice_number && `SI ${e.invoice_number}`, e.or_number && `OR ${e.or_number}`]
        .filter(Boolean).join(' / ')
      return `Settled ${inv}${money}${numbers ? ` · ${numbers}` : ''}${guest}`
    }
    case 'settled_on_creation':
      return `Downpayment collected · ${inv}${money}${guest}`
    case 'line_reversed':
      return `Reversed “${e.line ?? 'a line'}” on ${inv}${money}${why}`
    case 'line_reversed_on_cancel':
      return `Reversed “${e.line ?? 'a line'}” on ${inv} (cancelled)${money}`
    case 'refund_recorded':
      return `Downpayment refunded · ${inv}${money}${guest}`
    case 'refunded':
      return `Refunded ${inv}${money}${method(e)}${guest}${why}`
    case 'void_requested':
      return `Void requested · ${inv}${money}${guest}${why}`
    case 'void_approved':
      return `Void approved · ${inv}${guest}${e.approval_basis ? ` · ${basisDone(e.approval_basis).toLowerCase()}` : ''}${why}`
    case 'void_rejected':
      return `Void rejected · ${inv}${guest}${why}`
    case 'voided':
      return `Invoice voided · ${inv}${guest}${e.approval_basis ? ` · ${basisDone(e.approval_basis).toLowerCase()}` : ''}${why}`
    case 'refunded_on_cancel':
      return `Downpayment refunded (booking cancelled) · ${inv}${money}${method(e)}${guest}`
    default:
      return `${inv} · ${e.event}`
  }
}

// " · by GCash" for a refund's method (build step 7c).
const method = (e) => (e.method ? ` · by ${refundMethodLabel(e.method)}` : '')

// Reservation lines (build step 8): what happened to whose stay, in which
// room, and why when a reason was given.
const RESERVATION_TEXT = {
  booked: 'Booked',
  walked_in: 'Walk-in checked in',
  backdated: 'Past stay entered',
  corrected: 'Corrected stay',
  discount_changed: 'Changed discount',
  checked_in: 'Checked in',
  checked_out: 'Checked out',
  cancelled: 'Cancelled reservation',
  cancelled_after_payment: 'Cancelled reservation (after payment)',
  deleted: 'Deleted reservation',
  marked_no_show: 'Marked no-show',
  rebooked: 'Rebooked',
}

function reservationText(e) {
  const guest = e.guest ?? 'guest'
  const room = e.room ? ` · Room ${e.room}` : ''
  const dates = e.check_in ? ` · ${e.check_in} → ${e.check_out ?? '?'}` : ''
  const after = e.backdated_entry ? ' · entered after the stay' : ''
  const why = e.reason ? ` · “${e.reason}”` : ''
  const link = e.rebooked_to ? ` · replaced by #${e.rebooked_to}`
    : e.rebooked_from ? ` · replaces #${e.rebooked_from}` : ''
  return `${RESERVATION_TEXT[e.event] ?? e.event} · ${guest}${room}${dates}${link}${after}${why}`
}

// Configuration lines (build step 9): price changes and deletions only —
// "Changed Room rate “Standard” · Nightly rate: ₱1,000.00 → ₱1,200.00 ·
// “Peak season”". Every other change is in Settings → Change log.
function configText(e) {
  const fields = Object.entries(e.fields ?? {})
    .map(([field, c]) => `${fieldLabel(field)}: ${formatValue(field, c.before)} → ${formatValue(field, c.after)}`)
  const why = e.reason ? ` · “${e.reason}”` : ''
  return [`${eventLabel(e.event)} ${subjectText(e)}`, ...fields].join(' · ') + why
}

// Account administration (build step 10): "Account deactivated · Ana Cruz
// (Front Desk Staff) · “Left the hotel”". Sign-ins never appear here.
function accessText(e) {
  const person = e.person ? ` · ${e.person}${e.person_role ? ` (${e.person_role_name ?? roleLabel(e.person_role)})` : ''}` : ''
  const detail = accessDetail(e)
  return `${accessLabel(e.event)}${person}${detail ? ` · ${detail}` : ''}${e.reason ? ` · “${e.reason}”` : ''}`
}

// Guests (G3, GU4): "Renamed · Eve Santos → Eva Santos · “Legal name per passport”".
function guestText(e) {
  // A7: merges and unmerges name the other record.
  const c = e.changes ?? {}
  const why = e.reason ? ` · “${e.reason}”` : ''
  if (e.event === 'merged_away') return `Guest merged · ${e.guest ?? 'guest'} into ${c.into?.name ?? 'another guest'}${why}`
  if (e.event === 'merge_received') return `Guest merged in · ${c.from?.name ?? 'a guest'} into ${e.guest ?? 'guest'}${why}`
  if (e.event === 'unmerged') return `Guest unmerged · ${e.guest ?? 'guest'}${c.from?.name ? ` from ${c.from.name}` : ''}${why}`
  const details = guestEventDetails(e).filter((l) => !l.startsWith('from '))
  return [`${guestEventLabel(e.event)} · ${e.guest ?? 'guest'}`, ...details].join(' · ') + (e.reason ? ` · “${e.reason}”` : '')
}

// Room service (G4, R2): "Maintenance started · Room 101 · In service → Maintenance · “Leaking tap”".
const ROOM_EVENT_LABELS = {
  maintenance_started: 'Maintenance started',
  maintenance_completed: 'Maintenance completed',
  taken_out_of_service: 'Taken out of service',
  returned_to_service: 'Returned to service',
}
function roomText(e) {
  const change = e.before ? ` · ${roomServiceLabel(e.before)} → ${roomServiceLabel(e.after)}` : ''
  return `${ROOM_EVENT_LABELS[e.event] ?? e.event} · Room ${e.room ?? '?'}${change}${e.reason ? ` · “${e.reason}”` : ''}`
}

// Time keeping (T1): a Manager's changes to someone's time, and timesheet steps.
const TIME_TEXT = {
  entry_added_by_manager: 'Added a time entry for',
  entry_corrected: 'Corrected a time entry of',
  entry_voided: 'Voided a time entry of',
}
const SHEET_TEXT = { submitted: 'Submitted the timesheet of', approved: 'Approved the timesheet of', reopened: 'Reopened the timesheet of' }

function timeText(e) {
  const reason = e.reason ? ` · “${e.reason}”` : ''
  if (e.type === 'timesheet') {
    const behalf = e.event === 'submitted' && e.on_behalf ? ' (on their behalf)' : ''
    return `${SHEET_TEXT[e.event] ?? `Timesheet ${e.event} for`} ${e.person ?? 'a staff member'} · period from ${e.period_start}${behalf}${reason}`
  }
  return `${TIME_TEXT[e.event] ?? `Time entry ${e.event} for`} ${e.person ?? 'a staff member'}${reason}`
}

const DEPOSIT_TEXT = {
  received: 'Deposit received',
  refunded: 'Deposit refunded',
  refunded_on_cancel: 'Deposit refunded (booking cancelled)',
  retained: 'Deposit retained',
  voided: 'Deposit voided',
}

// Rooms R3: only the exceptions reach the feed (routine steps stay in each item's history).
const HK_TEXT = { sent_back: 'Room sent back after inspection', voided: 'Cleaning task voided' }
const WO_TEXT = { reported_urgent: 'Urgent problem reported', voided: 'Work order voided', reopened: 'Work order reopened', room_linked: 'Room status changed from a work order' }
function roomsText(e) {
  const reason = e.reason ? ` · “${e.reason}”` : ''
  if (e.type === 'housekeeping') return `${HK_TEXT[e.event] ?? `Cleaning task ${e.event}`} · Room ${e.room ?? '?'}${reason}`
  const where = e.room ? `Room ${e.room}` : (e.location || 'Common area')
  return `${WO_TEXT[e.event] ?? `Work order ${e.event}`} · ${where} · ${e.title ?? 'work order'}${reason}`
}

// Stock counts: only the exceptions reach the feed (routine steps stay in the count's history).
const COUNT_TEXT = { approved: 'Count approved', rejected: 'Count rejected', voided: 'Count voided' }
function countText(e) {
  const reason = e.reason ? ` · “${e.reason}”` : ''
  const head = COUNT_TEXT[e.event] ?? `Count ${e.event}`
  if (e.event === 'approved') {
    const n = Number(e.variance_lines) || 0
    return `${head} · ${plural(n, 'change')}${e.counter?.name ? ` · ${e.counter.name} counted` : ''}${e.self_approved ? ' · self-approved' : ''}${reason}`
  }
  return `${head}${reason}`
}

// Purchasing: only the exceptions reach the feed (routine steps stay in each order's history).
const PO_TEXT = { approved: 'Purchase order approved', rejected: 'Purchase order rejected', cancelled: 'Purchase order cancelled', received: 'Purchase order received', closed_short: 'Purchase order closed short' }
function purchaseText(e) {
  const reason = e.reason ? ` · “${e.reason}”` : ''
  const num = e.number ? ` ${String(e.number).padStart(6, '0')}` : ''
  const head = `${PO_TEXT[e.event] ?? `Purchase order ${e.event}`}${num}`
  const extra = e.event === 'received' ? ` · ${plural(Number(e.lines_total) || 0, 'line')}` : e.event === 'approved' && e.self_approved ? ' · self-approved' : ''
  return `${head}${e.supplier ? ` · ${e.supplier}` : ''}${extra}${reason}`
}

// An event with no actor that the system recorded (approval switched off) is the system's, never "Unknown user".
const feedActor = (e) => (!e.actor && (e.auto || e.source === 'system') ? 'System' : actorLabel(e.actor, e.recorded))

// Overtime: hours only. The exceptions reach the feed; filing and withdrawing stay in the request's history.
const OT_FEED = { filed_on_behalf: 'filed on behalf of', approved: 'approved', approved_automatically: 'approved automatically', declined: 'declined', revoked: 'revoked' }
function overtimeText(e) {
  const hours = Number(e.hours)
  const day = e.work_date ? formatDay(e.work_date).slice(0, -5) : ''
  const who = e.staff ?? 'a staff member'
  const what = `${hours} ${hours === 1 ? 'hour' : 'hours'}`
  const reason = e.reason ? ` · “${e.reason}”` : ''
  if (e.event === 'filed_on_behalf') return `Overtime filed on ${who}'s behalf · ${day} · ${what}${reason}`
  if (e.event === 'approved_automatically') return `Overtime approved automatically (approval is off) · ${who} · ${day} · ${what}${e.responsible ? ` · filed by ${e.responsible}` : ''}`
  return `Overtime ${OT_FEED[e.event]?.split(' ')[0] ?? e.event} · ${who} · ${day} · ${what}${reason}`
}

function activityText(e) {
  if (e.type === 'overtime') return overtimeText(e)
  if (e.type === 'purchase_order') return purchaseText(e)
  if (e.type === 'stock_count') return countText(e)
  if (e.type === 'housekeeping' || e.type === 'work_order') return roomsText(e)
  if (e.type === 'access') return accessText(e)
  if (e.type === 'room') return roomText(e)
  if (e.type === 'time_entry' || e.type === 'timesheet') return timeText(e)
  if (e.type === 'guest') return guestText(e)
  if (e.type === 'config') return configText(e)
  if (e.type === 'invoice') return invoiceText(e)
  if (e.type === 'deposit') {
    return `${DEPOSIT_TEXT[e.event] ?? `Deposit ${e.event}`} · ${formatMoney(e.amount)}${e.method ? ` · ${refundMethodLabel(e.method)}` : ''}`
      + `${e.guest ? ` · ${e.guest}` : ''}${e.reason ? ` · “${e.reason}”` : ''}`
  }
  if (e.type === 'reservation') return reservationText(e)
  if (e.type === 'sale_refund') {
    return `Refunded order #${e.order_id} · ${formatMoney(e.amount)}${method(e)}${e.reason ? ` · “${e.reason}”` : ''}`
  }
  if (e.type === 'stock') {
    const sign = e.direction === 'in' ? '+' : '−'
    return `${sign}${qty(e.quantity)} ${e.unit ?? ''} ${e.item ?? 'item'}${e.reason ? ` · ${e.reason}` : ''}`
  }
  const where = e.room ? ` · Room ${e.room}` : ''
  const state = e.status === 'cancelled' ? 'cancelled' : (ORDER_PAY[e.payment_status]?.label ?? e.payment_status)
  return `Order #${e.order_id}${where} · ${formatMoney(e.total)} · ${state}`
}

// One feed entry: who, what, when. Shared by the card and the full list.
function ActivityItem({ e }) {
  return (
    <ListGroup.Item className="px-4 py-2">
      <div className="flex items-baseline justify-between gap-2">
        <span className="min-w-0 truncate font-medium" title={feedActor(e)}>
          {feedActor(e)}
        </span>
        <span className="shrink-0 text-xs tabular-nums text-muted">{when(e.at)}</span>
      </div>
      <div className="truncate text-muted" title={activityText(e)}>{activityText(e)}</div>
    </ListGroup.Item>
  )
}

const dayLabel = (iso) => {
  const d = new Date(iso)
  const y = new Date()
  y.setDate(y.getDate() - 1)
  if (d.toDateString() === new Date().toDateString()) return 'Today'
  if (d.toDateString() === y.toDateString()) return 'Yesterday'
  return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
}

// "View all activity": the whole feed, 25 at a time, grouped by day. The list
// scrolls inside the dialog, so the dialog stays one screen tall however far
// back someone reads.
function ActivityModal({ onHide }) {
  const [pages, setPages] = useState([])
  const [hasMore, setHasMore] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)

  const fetchPage = useCallback((page) => {
    setBusy(true)
    return staffActivity(page)
      .then((r) => {
        setPages((p) => [...p.slice(0, page - 1), r.activity])
        setHasMore(r.has_more)
        setError(null)
      })
      .catch((err) => setError(describeError(err, 'Could not load the activity.')))
      .finally(() => setBusy(false))
  }, [])

  useEffect(() => {
    const t = setTimeout(() => fetchPage(1), 0)
    return () => clearTimeout(t)
  }, [fetchPage])

  const events = pages.flat()
  const days = []
  for (const e of events) {
    const label = dayLabel(e.at)
    if (days.length === 0 || days[days.length - 1].label !== label) days.push({ label, items: [] })
    days[days.length - 1].items.push(e)
  }

  return (
    <Modal show onHide={onHide} size="lg">
      <Modal.Header closeButton>
        <Modal.Title>Staff activity</Modal.Title>
        <p className="mb-0 text-xs text-muted">
          Sales, stock, invoices, reservations, price changes and staff accounts, with who did each. Every
          setting change is in Settings → Change log; each person's sign-ins are under Staff → History.
        </p>
      </Modal.Header>
      <div className="max-h-[65vh] overflow-y-auto">
        {error && <div className="p-4"><Alert variant="danger" className="mb-0">{error}</Alert></div>}
        {!error && events.length === 0 && (busy ? <SkeletonTable rows={6} /> : <Empty>No activity recorded yet.</Empty>)}
        {days.map((d) => (
          <section key={d.label}>
            <h3 className="sticky top-0 z-10 border-y border-line bg-subtle px-4 py-1.5 text-xs font-semibold uppercase tracking-[0.04em] text-muted">
              {d.label}
            </h3>
            <ListGroup>
              {d.items.map((e) => (
                <ListGroup.Item key={e.id} className="flex items-baseline gap-3 px-4 py-2">
                  <span className="w-16 shrink-0 text-xs tabular-nums text-muted">
                    {new Date(e.at).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}
                  </span>
                  <span className="w-32 shrink-0 truncate font-medium" title={feedActor(e)}>
                    {feedActor(e)}
                  </span>
                  <span className="min-w-0 flex-1 truncate text-muted" title={activityText(e)}>{activityText(e)}</span>
                </ListGroup.Item>
              ))}
            </ListGroup>
          </section>
        ))}
      </div>
      <Modal.Footer className="justify-between">
        <span className="text-xs text-muted">{events.length > 0 && `Showing ${events.length}`}</span>
        <div className="flex gap-2">
          {hasMore && (
            <Button size="sm" variant="outline-secondary" disabled={busy} onClick={() => fetchPage(pages.length + 1)}>
              {busy ? <Spinner size="sm" /> : 'Load older'}
            </Button>
          )}
          <Button size="sm" variant="secondary" onClick={onHide}>Close</Button>
        </div>
      </Modal.Footer>
    </Modal>
  )
}

// Admin only. Activity comes from the two ledgers that record who did each
// thing (stock movements, food orders) — see API.md for why reservations
// aren't in it.
//
// Who is clocked in now (T1), above the staff feed. Plain text unless the viewer can open Staff → Time.
function OnShift({ onShift, onOpen }) {
  const { propertyId } = useProperty()
  const [tz, setTz] = useState(null)
  // The hotel's time zone, for "since 8:02 AM" (Operations carries none).
  useEffect(() => {
    let active = true
    timeStatus(propertyId).then((st) => { if (active) setTz(st.timezone) }).catch(() => {})
    return () => { active = false }
  }, [propertyId])
  const body = (
    <>
      <div className="mb-1 text-xs font-medium uppercase tracking-[0.04em] text-muted">{onShift.count} on shift</div>
      {onShift.people.length === 0 ? (
        <p className="text-sm text-muted">Nobody is clocked in.</p>
      ) : (
        <ul className="space-y-1 text-sm">
          {onShift.people.map((p) => (
            <li key={p.user_id} className="flex items-center gap-2">
              <span className="min-w-0 flex-1 truncate">{p.name}</span>
              {p.on_break && <Badge bg="warning">On break</Badge>}
              <span className="shrink-0 text-xs text-muted">{tz ? `since ${formatClock(p.since, tz)}` : ""}</span>
            </li>
          ))}
        </ul>
      )}
    </>
  )
  return onOpen ? (
    <button type="button" onClick={onOpen} className="block w-full shrink-0 border-b border-line px-4 py-3 text-left hover:bg-subtle">{body}</button>
  ) : (
    <div className="shrink-0 border-b border-line px-4 py-3">{body}</div>
  )
}

// Fixed-height by design: the card fills whatever height its grid slot gives
// it (`h-full`, from the Operations page's grid) and scrolls inside, so a busy
// day's feed or a long staff list never stretches the row or pushes the
// sections below down. Activity and the staff list share one scroll area
// behind a toggle rather than stacking.
// The newest few lines of the activity feed, high on the page where a Manager looks first
// (UI-007). Same data and wording as the Staff card (the `activity` already in the response);
// "View all" opens the whole feed. Manager only: the caller passes nothing without the permission.
export function RecentActivity({ activity, limit = 5 }) {
  const [showAll, setShowAll] = useState(false)
  return (
    <Card className="mb-8">
      <Card.Header className="flex items-center justify-between gap-2">
        <span>Recent activity</span>
        <Button size="sm" variant="link" onClick={() => setShowAll(true)}>View all activity →</Button>
      </Card.Header>
      {activity.length === 0 ? (
        <Empty>No activity recorded yet.</Empty>
      ) : (
        <ListGroup>{activity.slice(0, limit).map((e) => <ActivityItem key={e.id} e={e} />)}</ListGroup>
      )}
      {showAll && <ActivityModal onHide={() => setShowAll(false)} />}
    </Card>
  )
}

export function StaffMonitor({ staff, activity, onShift = null, onOpenTime = null, className = '' }) {
  const [view, setView] = useState('activity')
  const [showAll, setShowAll] = useState(false)
  return (
    <Card className={`flex flex-col overflow-hidden ${className}`}>
      <Card.Header className="flex shrink-0 items-center justify-between gap-2">
        <div className="min-w-0 text-xs font-normal text-muted">
          {staff.active} active · {staff.active_today} busy today
        </div>
        <ButtonGroup>
          <Button size="sm" variant={view === 'activity' ? 'secondary' : 'outline-secondary'}
            onClick={() => setView('activity')}>
            Activity
          </Button>
          <Button size="sm" variant={view === 'staff' ? 'secondary' : 'outline-secondary'}
            onClick={() => setView('staff')}>
            Team ({staff.members.length})
          </Button>
        </ButtonGroup>
      </Card.Header>

      {onShift && <OnShift onShift={onShift} onOpen={onOpenTime} />}

      <div className="min-h-0 flex-1 overflow-y-auto">
        {view === 'activity' ? (
          activity.length === 0 ? (
            <Empty>No stock movements or orders recorded yet.</Empty>
          ) : (
            <ListGroup>
              {activity.map((e) => <ActivityItem key={e.id} e={e} />)}
            </ListGroup>
          )
        ) : staff.members.length === 0 ? (
          <Empty>No active staff accounts.</Empty>
        ) : (
          <ListGroup>
            {staff.members.map((m) => (
              <ListGroup.Item key={m.id} className="flex items-center gap-3 px-4 py-2">
                <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-subtle text-xs font-semibold">
                  {m.name.trim().charAt(0).toUpperCase()}
                </span>
                <span className="min-w-0 flex-1 truncate">{m.name}</span>
                <Badge bg={m.manages_staff ? 'primary' : 'secondary'}>{m.role_name ?? roleLabel(m.role)}</Badge>
                <span className="w-16 shrink-0 text-right text-xs tabular-nums text-muted"
                  title="Stock movements and food orders recorded today">
                  {plural(m.actions_today, 'action')}
                </span>
              </ListGroup.Item>
            ))}
          </ListGroup>
        )}
      </div>

      {view === 'activity' && activity.length > 0 && (
        <Card.Footer className="shrink-0 py-2 text-center">
          <Button size="sm" variant="link" onClick={() => setShowAll(true)}>View all activity →</Button>
        </Card.Footer>
      )}
      {showAll && <ActivityModal onHide={() => setShowAll(false)} />}
    </Card>
  )
}


