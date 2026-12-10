import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// Stock counts (Inventory; backend/API.md "Stock counts"). A count never writes a quantity: approving
// it posts one movement per difference. A change sends the count's (or line's) `version`.
// A counter's answers carry no expected quantity or difference: those fields are absent, never null.

// → {counts, counts_by_status, total, page}
export const stockCounts = (propertyId, params = {}) =>
  client.get('/stock-counts', { params: withProp(params, propertyId) }).then((r) => r.data)

// → {count, lines}
export const stockCount = (id, propertyId) =>
  client.get(`/stock-counts/${id}`, { params: withProp({}, propertyId) }).then((r) => r.data)

export const startStockCount = (body, propertyId) =>
  client.post('/stock-counts', withProp(body, propertyId)).then((r) => r.data)

// → {line, counted_lines, total_lines}
export const saveCountLine = (count, line, body) =>
  client.put(`/stock-counts/${count.id}/lines/${line.item_id}`, { ...body, version: line.version }).then((r) => r.data)

const step = (path) => (count, body = {}) =>
  client.post(`/stock-counts/${count.id}/${path}`, { ...body, version: count.version }).then((r) => r.data)

export const submitStockCount = step('submit')
// reasons: [{item_id, category, text?}] for every line with a difference
export const approveStockCount = (count, reasons) => step('approve')(count, { reasons })
export const rejectStockCount = (count, reason) => step('reject')(count, { reason })
export const voidStockCount = (count, reason) => step('void')(count, { reason })

// → [{id, event, at, actor, actor_role_name, item, reason, changes}]
export const stockCountHistory = (id, propertyId) =>
  client.get(`/stock-counts/${id}/history`, { params: withProp({}, propertyId) }).then((r) => r.data.history)

// → {approval_required, version}
export const stockCountSettings = (propertyId) =>
  client.get('/stock-count-settings', { params: withProp({}, propertyId) }).then((r) => r.data.stock_count_settings)

export const saveStockCountSettings = (body) =>
  client.put('/stock-count-settings', body).then((r) => r.data.stock_count_settings)
