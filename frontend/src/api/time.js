import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// Your own clock (T1): the server decides every time, so these send no body.
// status → {entry|null, on_break, breaks_enabled, breaks_paid, timezone, now}
export const timeStatus = (propertyId) =>
  client.get('/time/status', { params: withProp({}, propertyId) }).then((r) => r.data.status)

const act = (path) => () => client.post(`/time/${path}`, {}).then((r) => r.data.entry)

export const clockIn = act('clock-in')
export const clockOut = act('clock-out')
export const breakStart = act('break-start')
export const breakEnd = act('break-end')

// Time entries, newest first → {time_entries, total, page, limit}. No user_id: your
// own, or everyone's with staff.time.view_all. status: open | closed | voided | all.
export const timeEntries = (propertyId, params = {}) =>
  client.get('/time-entries', { params: withProp(params, propertyId) }).then((r) => r.data)

export const timeEntryHistory = (id, propertyId) =>
  client.get(`/time-entries/${id}/history`, { params: withProp({}, propertyId) }).then((r) => r.data.history)

// Timesheets (T1 slice 3). One row per person per pay period; `period_start` is the
// first day of a period (YYYY-MM-DD). Several 400s carry words to show as they are.
// → {total, counts: {open, submitted, approved, reopened}, timesheets}
export const timesheets = (propertyId, params = {}) =>
  client.get('/timesheets', { params: withProp(params, propertyId) }).then((r) => r.data)

// → {timesheet, entries}
export const timesheetOf = (userId, periodStart, propertyId) =>
  client.get(`/timesheets/${userId}/${periodStart}`, { params: withProp({}, propertyId) }).then((r) => r.data)

export const timesheetHistory = (userId, periodStart, propertyId) =>
  client.get(`/timesheets/${userId}/${periodStart}/history`, { params: withProp({}, propertyId) })
    .then((r) => r.data.history)

const sheetPost = (action) => (userId, periodStart, body = {}) =>
  client.post(`/timesheets/${userId}/${periodStart}/${action}`, body).then((r) => r.data.timesheet)

export const submitTimesheet = sheetPost('submit')
export const approveTimesheet = (userId, periodStart, version) => sheetPost('approve')(userId, periodStart, { version })
export const reopenTimesheet = (userId, periodStart, version, reason) =>
  sheetPost('reopen')(userId, periodStart, { version, reason })

// Corrections (staff.time.correct; every call needs `reason`, edits and voids need `version`).
export const timeEntry = (id, propertyId) =>
  client.get(`/time-entries/${id}`, { params: withProp({}, propertyId) }).then((r) => r.data.time_entry)

export const addTimeEntry = (body, propertyId) =>
  client.post('/time-entries', withProp(body, propertyId)).then((r) => r.data.time_entry)

export const correctTimeEntry = (id, body) =>
  client.patch(`/time-entries/${id}`, body).then((r) => r.data.time_entry)

export const voidTimeEntry = (id, version, reason) =>
  client.post(`/time-entries/${id}/void`, { version, reason }).then((r) => r.data.time_entry)
