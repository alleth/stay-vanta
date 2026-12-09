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
