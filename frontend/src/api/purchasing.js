import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// Purchasing (Inventory; specs/purchasing-contract.md section 10). Quantities only, no prices. A change sends the
// order's `version` (409 when stale). Receiving posts stock on the server in one transaction.

// Suppliers → rows carry order_count; a supplier with orders can be deactivated, not deleted.
export const suppliers = (propertyId) =>
  client.get('/suppliers', { params: withProp({}, propertyId) }).then((r) => r.data.suppliers)
export const createSupplier = (body, propertyId) =>
  client.post('/suppliers', withProp(body, propertyId)).then((r) => r.data.supplier)
export const updateSupplier = (id, body) =>
  client.put(`/suppliers/${id}`, body).then((r) => r.data.supplier)
export const deleteSupplier = (id, reason) =>
  client.delete(`/suppliers/${id}`, { data: { reason } }).then((r) => r.data)

// → {purchase_orders, counts_by_status, total, page}
export const purchaseOrders = (propertyId, params = {}) =>
  client.get('/purchase-orders', { params: withProp(params, propertyId) }).then((r) => r.data)

// → {purchase_order, lines, receipts}
export const purchaseOrder = (id, propertyId) =>
  client.get(`/purchase-orders/${id}`, { params: withProp({}, propertyId) }).then((r) => r.data)

// body: {supplier_id, expected_on?, note?, lines: [{item_id, quantity, note?}]}
export const createOrder = (body, propertyId) =>
  client.post('/purchase-orders', withProp(body, propertyId)).then((r) => r.data)
export const saveOrder = (order, body) =>
  client.put(`/purchase-orders/${order.id}`, { ...body, version: order.version }).then((r) => r.data)

const step = (path) => (order, body = {}) =>
  client.post(`/purchase-orders/${order.id}/${path}`, { ...body, version: order.version }).then((r) => r.data)
export const submitOrder = step('submit')
export const recallOrder = (order, reason) => step('recall')(order, reason ? { reason } : {})
export const approveOrder = (order, note) => step('approve')(order, note ? { reason: note } : {})
export const rejectOrder = (order, reason) => step('reject')(order, { reason })
export const cancelOrder = (order, reason) => step('cancel')(order, { reason })
export const closeOrder = (order, reason) => step('close')(order, { reason })
export const copyOrder = (order) => step('copy')(order)

// body: {key, delivery_note?, note?, lines: [{line_id, quantity, unavailable_reason?}]}
// → {purchase_order, lines, receipts, repeat?}: a repeat of the same key is answered with the stored result.
export const receiveOrder = (order, body) => step('receive')(order, body)

export const orderHistory = (id, propertyId) =>
  client.get(`/purchase-orders/${id}/history`, { params: withProp({}, propertyId) }).then((r) => r.data.history)

// → {approval_required, version}
export const purchasingSettings = (propertyId) =>
  client.get('/purchasing-settings', { params: withProp({}, propertyId) }).then((r) => r.data.purchasing_settings ?? r.data)
export const savePurchasingSettings = (body) =>
  client.put('/purchasing-settings', body).then((r) => r.data.purchasing_settings ?? r.data)
