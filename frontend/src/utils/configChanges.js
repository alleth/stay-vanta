import { BEFORE_RECORDING, actorLabel } from './actors'
import { formatMoney } from './format'

// Words for configuration changes (build step 9): the Settings change log,
// each row's history, a booking's price view and Operations → Activity all
// describe a change the same way.

export const ENTITY_LABELS = {
  room_rate: 'Room rate',
  promo_rate: 'Promo rate',
  extra_charge: 'Extra charge',
  booking_source: 'Booking source',
  room: 'Room',
  receipt_series: 'Receipt booklet',
  menu_item: 'Menu item',
  inventory_category: 'Inventory category',
  inventory_item: 'Inventory item',
  property: 'Property',
  deposit_date_rule: 'Deposit date limits',
  reservation_rule: 'Hold rules',
  time_settings: 'Breaks',
  pay_period: 'Pay period',
  stock_count_settings: 'Stock count approval',
  supplier: 'Supplier',
  purchasing_settings: 'Purchase order approval',
  overtime_setting: 'Overtime settings',
}

export const EVENT_LABELS = {
  created: 'Added',
  updated: 'Changed',
  deleted: 'Deleted',
  baseline_recorded: 'On record when the audit began',
}

// Impact: why a change matters, highest first (a change takes its most
// important field's).
export const IMPACTS = {
  price: { label: 'Price', variant: 'warning' },
  booking: { label: 'Booking', variant: 'info' },
  operational: { label: 'Operational', variant: 'secondary' },
  administrative: { label: 'Administrative', variant: 'secondary' },
}

const FIELD_LABELS = {
  base_rate: 'Nightly rate',
  room_id: 'Applies to',
  description: 'Amenities & bed',
  multiplier: 'Multiplier',
  source: 'Source',
  amount: 'Amount',
  is_active: 'Active',
  name: 'Name',
  code: 'Code',
  room_number: 'Room number',
  room_type: 'Room type',
  price: 'Price',
  is_available: 'Available',
  type: 'Type',
  inventory_item_id: 'Linked stock',
  prefix: 'Prefix',
  start_number: 'First number',
  end_number: 'Last number',
  pad_length: 'Digits',
  kind: 'Kind',
  parent_id: 'Parent',
  unit: 'Unit',
  reorder_level: 'Low-stock threshold',
  inventory_category_id: 'Category',
  tracking_type: 'Stock type',
  deleted_at: 'Deleted on',
  subscription_fee: 'Subscription fee',
  subscription_status: 'Subscription',
  subscription_expires_at: 'Subscription ends',
  recipe: 'Recipe',
  options: 'Options',
  option_prices: 'Option prices',
  max_days_back: 'Days back',
  previous_month_until_day: 'Previous month open until day',
  hold_latest_days_before: 'Latest hold, days before check-in',
  hold_latest_time: 'Latest hold time',
  breaks_enabled: 'Staff can record breaks',
  breaks_paid: 'Breaks are paid',
  period_type: 'Period type',
  cutoff_1: 'First cut-off day',
  cutoff_2: 'Second cut-off day',
  week_start: 'Week starts on',
  anchor_date: 'First day of a period',
  effective_from: 'Starts',
  approval_required: 'A second person must approve',
  filing_days: 'Filing window, days',
  threshold_hours: 'Daily threshold, hours',
  requires_approval: 'Overtime needs approval',
  contact_person: 'Contact person',
}

const MONEY = new Set(['base_rate', 'amount', 'price', 'subscription_fee'])
// What a creation or baseline shows of the row: the fields that say what it is.
const SUMMARY_FIELDS = ['base_rate', 'multiplier', 'amount', 'price', 'subscription_fee', 'room_type', 'is_active',
  'max_days_back', 'previous_month_until_day', 'hold_latest_days_before', 'hold_latest_time',
  'breaks_enabled', 'breaks_paid', 'period_type', 'cutoff_1', 'cutoff_2', 'week_start', 'anchor_date', 'effective_from',
  'filing_days', 'threshold_hours', 'requires_approval']

const PERIOD_TYPES = { semi_monthly: 'Semi-monthly', monthly: 'Monthly', weekly: 'Weekly', biweekly: 'Biweekly' }
const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']

export const entityLabel = (type) => ENTITY_LABELS[type] ?? type
export const eventLabel = (event) => EVENT_LABELS[event] ?? event
export const fieldLabel = (field) => FIELD_LABELS[field] ?? field.replaceAll('_', ' ')

/** One value as people read it. `roomName(id)` names a room. */
export function formatValue(field, value, roomName = (id) => `#${id}`) {
  if (value === null || value === undefined || value === '') {
    return field === 'room_id' ? 'All rooms' : '—'
  }
  if (MONEY.has(field)) return formatMoney(value)
  if (field === 'multiplier') return `×${Number(value)}`
  if (field === 'room_id') return `Room ${roomName(value)}`
  if (typeof value === 'boolean') return value ? 'yes' : 'no'
  if (field === 'breaks_enabled' || field === 'breaks_paid' || field === 'approval_required' || field === 'requires_approval') return Number(value) ? 'yes' : 'no'
  if (field === 'period_type') return PERIOD_TYPES[value] ?? String(value)
  if (field === 'week_start') return WEEKDAYS[Number(value)] ?? String(value)
  if ((field === 'cutoff_1' || field === 'cutoff_2') && Number(value) === 31) return 'Last day of the month'
  if (Array.isArray(value)) return value.length === 0 ? 'none' : `${value.length} item(s)`
  if (typeof value === 'object') return 'changed'
  return String(value)
}

/**
 * Lines describing a change: "Nightly rate: ₱1,000.00 → ₱1,200.00" for an
 * update; the row's main values for a creation, deletion or baseline.
 */
export function changeLines(change, roomName) {
  const changes = change.changes ?? {}
  const whole = changes.after ?? changes.before
  if (whole && (change.event !== 'updated')) {
    return SUMMARY_FIELDS.filter((f) => f in whole)
      .map((f) => `${fieldLabel(f)}: ${formatValue(f, whole[f], roomName)}`)
  }
  return Object.entries(changes)
    .filter(([, c]) => c && typeof c === 'object' && 'before' in c)
    .map(([field, c]) => {
      const nested = typeof c.before === 'object' || typeof c.after === 'object'
      return nested && !Array.isArray(c.before) && !Array.isArray(c.after)
        ? `${fieldLabel(field)} changed`
        : `${fieldLabel(field)}: ${formatValue(field, c.before, roomName)} → ${formatValue(field, c.after, roomName)}`
    })
}

/** The row a change is about: "Room rate “Standard”". */
export const subjectText = (change) =>
  `${entityLabel(change.entity_type)}${change.label ? ` “${change.label}”` : ''}`

/**
 * Who did it, as a line can say it. When the API hides who changed the
 * configuration (Front Desk, `shows_actors`), no name is returned; an imported
 * row still says it came from before recording began, which names nobody.
 * "System" stays here only (UI-004: no new uses).
 */
export function actorText(change, showsActors = true) {
  if (!showsActors) return change.recorded === false ? BEFORE_RECORDING : null
  if (!change.actor && change.source === 'system') return 'System'
  return actorLabel(change.actor, change.recorded)
}

/** True when the API refused a save because a reason was missing (a form then asks for one). */
export const asksForReason = (err) => /reason/i.test(err?.message ?? '')
