import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// Rooms R2: work orders (backend/API.md "Work orders"). A change sends the order's `version`
// (409 when stale).

// → {work_orders, counts: {open, in_progress, done, void}, total, page}
export const workOrders = (propertyId, params = {}) =>
  client.get('/work-orders', { params: withProp(params, propertyId) }).then((r) => r.data)

export const workOrderAssignees = (propertyId) =>
  client.get('/work-orders/assignees', { params: withProp({}, propertyId) }).then((r) => r.data.assignees)

export const workOrderHistory = (id, propertyId) =>
  client.get(`/work-orders/${id}/history`, { params: withProp({}, propertyId) }).then((r) => r.data.history)

// body: {room_id | location, title, description?, priority?}
export const reportWorkOrder = (body, propertyId) =>
  client.post('/work-orders', body, { params: withProp({}, propertyId) }).then((r) => r.data.work_order)

const step = (path) => (order, body = {}) =>
  client.post(`/work-orders/${order.id}/${path}`, { ...body, version: order.version }).then((r) => r.data.work_order)

export const assignWorkOrder = (order, assignedTo) => step('assign')(order, { assigned_to: assignedTo })
export const startWorkOrder = step('start')
export const completeWorkOrder = step('complete')
export const voidWorkOrder = (order, reason) => step('void')(order, { reason })
export const reopenWorkOrder = (order, reason) => step('reopen')(order, { reason })
export const linkServiceStatus = (order, serviceStatus, reason) =>
  step('link-service')(order, { service_status: serviceStatus, ...(reason ? { reason } : {}) })

export const workOrder = (id, propertyId) =>
  client.get(`/work-orders/${id}`, { params: withProp({}, propertyId) }).then((r) => r.data.work_order)
