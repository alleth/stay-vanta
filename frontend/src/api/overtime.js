import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// Overtime filing (OT2). Hours only, never money. The server decides what each request
// allows (`can_*`, `blocked_reason`); every action answers the changed row.
// → {overtime: [row], counts_by_status, filing: {filing_days, requires_approval, today}}
export const overtimeList = (propertyId, params = {}) =>
  client.get('/overtime', { params: withProp(params, propertyId) }).then((r) => r.data)

// A day's worked hours and the filing rules for it (staff.overtime.file; staff never call /time-settings).
export const overtimeDay = (propertyId, date, staffId) =>
  client.get('/overtime/day', { params: withProp({ date, ...(staffId ? { staff_id: staffId } : {}) }, propertyId) })
    .then((r) => r.data)

export const fileOvertime = (body) => client.post('/overtime', body).then((r) => r.data.overtime)
export const fileOvertimeOnBehalf = (body) => client.post('/overtime/file-on-behalf', body).then((r) => r.data.overtime)
export const withdrawOvertime = (id, version) => client.post(`/overtime/${id}/withdraw`, { version }).then((r) => r.data.overtime)
export const approveOvertime = (id, version) => client.post(`/overtime/${id}/approve`, { version }).then((r) => r.data.overtime)
export const declineOvertime = (id, version, reason) => client.post(`/overtime/${id}/decline`, { version, reason }).then((r) => r.data.overtime)
export const revokeOvertime = (id, version, reason) => client.post(`/overtime/${id}/revoke`, { version, reason }).then((r) => r.data.overtime)
