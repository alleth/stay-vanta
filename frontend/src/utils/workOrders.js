// Words for the Work orders screens: one map each, like the other utils.
export const WO_STATUS = {
  open: { label: 'Open', bg: 'warning' },
  in_progress: { label: 'In progress', bg: 'info' },
  done: { label: 'Done', bg: 'success' },
  void: { label: 'Void', bg: 'secondary' },
}

export const WO_PRIORITY = {
  low: { label: 'Low', bg: 'secondary' },
  normal: { label: 'Normal', bg: 'secondary' },
  urgent: { label: 'Urgent', bg: 'danger' },
}

export const WO_NOTICES = {
  reported: (o) => ({ kind: 'success', text: `Work order reported: ${o.title}` }),
  assigned: (o) => ({ kind: 'success', text: `Work order assigned${o.assigned_to ? ` to ${o.assigned_to.name}` : ''}` }),
  started: () => ({ kind: 'success', text: 'Work started' }),
  completed: () => ({ kind: 'success', text: 'Work order marked done' }),
  voided: () => ({ kind: 'success', text: 'Work order voided' }),
  reopened: () => ({ kind: 'success', text: 'Work order reopened' }),
  linked: (o, status) => ({ kind: 'success', text: `Room ${o.room_number}: ${SERVICE_WORDS[status] ?? 'status changed'}` }),
}

const SERVICE_WORDS = {
  maintenance: 'now under maintenance',
  out_of_service: 'now out of service',
  in_service: 'back in service',
}

export const STALE = 'Someone else changed this work order. The list has been reloaded.'

// History event words (the API's events, past tense).
export const WO_EVENTS = {
  reported: 'Reported',
  reported_urgent: 'Reported as urgent',
  updated: 'Details changed',
  assigned: 'Assigned',
  started: 'Work started',
  completed: 'Marked done',
  voided: 'Voided',
  reopened: 'Reopened',
  room_linked: 'Room status changed',
}

export const woEventLabel = (e) => WO_EVENTS[e] ?? e.replaceAll('_', ' ')

/** Where the work is: "Room 204" or the common-area text. */
export const woPlace = (o) => (o.room_number ? `Room ${o.room_number}` : o.location || 'Common area')
