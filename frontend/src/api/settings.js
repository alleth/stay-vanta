import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// The configuration change log (step 9, Manager): newest first, 50 a page →
// { changes, page, has_more }. Filters: entity_type, entity_id (one row's
// history), impact, event; latest=1 keeps each row's most recent match
// (impact=price&latest=1: where each current price came from).
export const configChanges = (propertyId, params = {}) =>
  client.get('/config-changes', { params: withProp(params, propertyId) }).then((r) => r.data)

// Role definitions (step 10b, Manager): the presets and their permissions,
// read-only → [{ code, name, preset, permissions }].
export const listRoles = () =>
  client.get('/roles').then((r) => r.data.roles)

// Every change to a role definition (G7), newest first → { events, page, has_more }. Managers.
export const roleHistory = (page = 1) =>
  client.get('/roles/history', { params: { page } }).then((r) => r.data)

// How late a booking may be held → {hold_latest_days_before, hold_latest_time,
// defaults}. Changing them (Manager) needs a reason.
export const reservationRules = (propertyId) =>
  client.get('/reservation-rules', { params: withProp({}, propertyId) }).then((r) => r.data.reservation_rules)

export const saveReservationRules = (data, propertyId) =>
  client.patch('/reservation-rules', withProp(data, propertyId)).then((r) => r.data.reservation_rules)

// The property's limits on dating a deposit earlier → {max_days_back,
// previous_month_until_day, defaults, today, earliest_date}. Changing them
// (Manager) needs a reason.
export const depositDateRules = (propertyId) =>
  client.get('/deposit-date-rules', { params: withProp({}, propertyId) }).then((r) => r.data.deposit_date_rules)

export const saveDepositDateRules = (data, propertyId) =>
  client.patch('/deposit-date-rules', withProp(data, propertyId)).then((r) => r.data.deposit_date_rules)

// Time keeping settings (T1, Manager): the hotel's time zone, breaks on/off and paid,
// the pay period in force and one that starts later → {timezone, breaks_enabled,
// breaks_paid, version, pay_period, pending_pay_period}. Saving needs a reason.
export const timeSettings = (propertyId) =>
  client.get('/time-settings', { params: withProp({}, propertyId) }).then((r) => r.data.time_settings)

export const saveTimeSettings = (data, propertyId) =>
  client.put('/time-settings', withProp(data, propertyId)).then((r) => r.data.time_settings)

// The pay periods a schedule cuts between two dates (YYYY-MM-DD), at most 24 →
// {configured, periods: [{start, end, schedule_effective_from}]}.
export const payPeriods = (propertyId, params = {}) =>
  client.get('/pay-periods', { params: withProp(params, propertyId) }).then((r) => r.data)

// The Property Owner's "overtime needs approval" switch (OT1) → time_settings. Needs a reason and
// the overtime block's version (none before the first save).
export const saveOvertimeApproval = (data, propertyId) =>
  client.put('/time-settings/overtime-approval', withProp(data, propertyId)).then((r) => r.data.time_settings)
