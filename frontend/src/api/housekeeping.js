import client from './client'

const withProp = (params, propertyId) =>
  propertyId ? { ...params, property_id: propertyId } : params

// Rooms R1: cleaning tasks (backend/API.md "Housekeeping"). Everything is room numbers and
// dates, never a guest. A change sends the task's `version` (409 when stale).

// → {rooms, inspection_required, counts}
export const housekeepingBoard = (propertyId) =>
  client.get('/housekeeping/board', { params: withProp({}, propertyId) }).then((r) => r.data)

// → {tasks, counts: {dirty, in_progress, cleaned, inspected, void, waived}, total, page}
export const housekeepingTasks = (propertyId, params = {}) =>
  client.get('/housekeeping/tasks', { params: withProp(params, propertyId) }).then((r) => r.data)

export const housekeepingAssignees = (propertyId) =>
  client.get('/housekeeping/assignees', { params: withProp({}, propertyId) }).then((r) => r.data.assignees)

export const taskHistory = (id, propertyId) =>
  client.get(`/housekeeping/tasks/${id}/history`, { params: withProp({}, propertyId) }).then((r) => r.data.history)

const step = (path) => (task, body = {}) =>
  client.post(`/housekeeping/tasks/${task.id}/${path}`, { ...body, version: task.version }).then((r) => r.data.task)

export const assignTask = (task, assignedTo) => step('assign')(task, { assigned_to: assignedTo })
export const startTask = step('start')
export const cleanTask = (task, note) => step('clean')(task, note ? { note } : {})
export const inspectTask = step('inspect')
export const sendBackTask = (task, reason) => step('send-back')(task, { reason })
export const voidTask = (task, reason) => step('void')(task, { reason })

// → {housekeeping_settings: {inspection_required, version}}
export const housekeepingSettings = (propertyId) =>
  client.get('/housekeeping-settings', { params: withProp({}, propertyId) }).then((r) => r.data.housekeeping_settings)

export const saveHousekeepingSettings = (body) =>
  client.put('/housekeeping-settings', body).then((r) => r.data.housekeeping_settings)
