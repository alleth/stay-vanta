// Words for the Purchasing screens: one map each, like the other utils. Quantities only, never pesos.
// "Purchase order" is always in full; the number reads "Purchase order 000123" (CLAUDE.md terminology).
export const ORDER_STATUS = {
  draft: { label: 'Draft', bg: 'secondary' },
  submitted: { label: 'Submitted', bg: 'info' },
  approved: { label: 'Approved', bg: 'primary' },
  received: { label: 'Received', bg: 'success' },
  closed: { label: 'Closed', bg: 'warning' },
  rejected: { label: 'Rejected', bg: 'danger' },
  cancelled: { label: 'Cancelled', bg: 'secondary' },
}

export const ORDER_CHIPS = [
  ['open', 'Needs a person'], ['draft', 'Draft'], ['submitted', 'Submitted'], ['approved', 'Approved'],
  ['received', 'Received'], ['closed', 'Closed'], ['rejected', 'Rejected'], ['cancelled', 'Cancelled'], ['all', 'All'],
]

export const poLabel = (o) => o.label ?? `Purchase order ${String(o.number ?? o.id).padStart(6, '0')}`

export const ORDER_STALE = 'Someone else changed this purchase order. It has been reloaded.'
export const OVER_RECEIPT = (n, unit) => `Only ${n} ${unit ?? ''} still due. Amend the purchase order or record an adjustment.`.replace('  ', ' ')

export const PO_NOTICES = {
  created: (o) => ({ kind: 'success', text: `${poLabel(o)} saved as a draft` }),
  saved: (o) => ({ kind: 'success', text: `${poLabel(o)} saved` }),
  submitted: (o) => ({ kind: 'success', text: `${poLabel(o)} submitted for approval` }),
  recalled: (o) => ({ kind: 'success', text: `${poLabel(o)} is a draft again` }),
  approved: (o) => ({ kind: 'success', text: `${poLabel(o)} approved` }),
  rejected: (o) => ({ kind: 'success', text: `${poLabel(o)} rejected` }),
  cancelled: (o) => ({ kind: 'success', text: `${poLabel(o)} cancelled` }),
  closed: (o) => ({ kind: 'success', text: `${poLabel(o)} closed short` }),
  copied: (o) => ({ kind: 'success', text: `New draft ${poLabel(o)} made from the rejected one` }),
  received: (n) => ({ kind: 'success', text: `Received ${n} ${n === 1 ? 'line' : 'lines'}: stock added` }),
  repeat: () => ({ kind: 'info', text: 'This delivery was already recorded.' }),
  settings: (on) => ({ kind: 'success', text: on ? 'A second person must approve purchase orders' : 'A person may approve their own purchase order' }),
  supplierSaved: (s) => ({ kind: 'success', text: `Supplier ${s.name} saved` }),
  supplierDeleted: () => ({ kind: 'success', text: 'Supplier deleted' }),
}

export const PO_EVENTS = {
  created: 'Created', edited: 'Edited', submitted: 'Submitted', recalled: 'Recalled to draft', approved: 'Approved',
  rejected: 'Rejected', cancelled: 'Cancelled', received: 'Received', closed_short: 'Closed short',
}
export const poEventLabel = (e) => PO_EVENTS[e] ?? e.replaceAll('_', ' ')

/** A quantity as people read it ("2.50" → "2.5"). */
export function fmtQty(n) {
  if (n === null || n === undefined || n === '') return '—'
  const v = Number(n)
  return Number.isFinite(v) ? String(Math.round(v * 100) / 100) : String(n)
}

/** Quantity still due on a line. */
export const stillDue = (l) => Math.max(0, Number(l.quantity_ordered) - Number(l.quantity_received))
