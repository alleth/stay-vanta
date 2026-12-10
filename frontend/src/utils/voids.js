// Words for Void & Reissue. "Void" is the one word; never "cancel invoice", "credit memo" or "debit memo".
export const invoiceNo = (id) => `#${String(id).padStart(4, '0')}`

export const REQUEST_STATUS = {
  pending: { label: 'Pending', bg: 'warning' },
  approved: { label: 'Approved', bg: 'success' },
  rejected: { label: 'Rejected', bg: 'danger' },
  withdrawn: { label: 'Withdrawn', bg: 'secondary' },
}

// The viewer's own basis (from the server) before they click.
export const MY_BASIS = {
  HIGHER: 'You are approving as a higher approver.',
  PEER: 'You are approving as a peer: another person at your level.',
  PEER_AFTER_WAIT: 'You are approving as a peer, because the request has waited.',
  SELF_APPROVED_NO_HIGHER_APPROVER: 'You are the only person who can approve this. It will be recorded as self-approved and reported.',
}
// A recorded basis, after the fact.
export const BASIS_DONE = {
  HIGHER: 'Approved by a higher approver',
  PEER: 'Approved by a peer',
  PEER_AFTER_WAIT: 'Approved by a peer after waiting',
  SELF_APPROVED_NO_HIGHER_APPROVER: 'Self-approved (nobody else could approve)',
}
export const basisDone = (b) => BASIS_DONE[b] ?? (b ? b.replaceAll('_', ' ').toLowerCase() : '')

export const CATEGORIES = [
  ['OFF_DUTY', 'Off duty'], ['ABSENT', 'Absent'], ['ENGAGED', 'Engaged'], ['OTHER', 'Other'],
]

export const REVIEW_KINDS = {
  SELF_APPROVED: 'Self-approved voids',
  PEER_AFTER_WAIT: 'Approved by a peer after waiting',
  SAME_USER_APPROVED_AND_SETTLED_NO_OTHER_SETTLER: 'Same person approved and settled: nobody else could',
  SAME_USER_APPROVED_AND_SETTLED_DECLARED_UNAVAILABLE: 'Same person approved and settled: others declared unavailable',
  UNAVAILABLE_OTHER: '“Other” declarations',
  DIFFERENCE_DIFFERS_FROM_INTENDED: 'Settled for a different amount than intended',
  PENDING_LONG: 'Waiting a long time',
}

export const MIN_REQUEST = 15
export const MIN_NOTE = 5
export const MIN_UNAVAILABLE = 15
export const MIN_OTHER = 40

export const VOID_NOTICES = {
  requested: () => ({ kind: 'success', text: 'Void requested. It waits for an approver.' }),
  withdrawn: () => ({ kind: 'success', text: 'Request withdrawn' }),
  approved: (r) => ({ kind: 'success', text: `Invoice voided. Replacement ${invoiceNo(r.replacement?.id)} is open. It is not settled yet.` }),
  rejected: () => ({ kind: 'success', text: 'Request rejected' }),
}
export const STALE = 'Someone else decided this request. It has been reloaded.'

/** The money line under the request form; display only (the server works out the real difference). */
export function differenceText(settledTotal, intendedTotal, money) {
  const d = Math.round((Number(intendedTotal) - Number(settledTotal)) * 100) / 100
  if (!Number.isFinite(d)) return null
  if (d < 0) return `Settled: ${money(settledTotal)} · Intended: ${money(intendedTotal)} · The guest is owed ${money(-d)} back`
  if (d > 0) return `Settled: ${money(settledTotal)} · Intended: ${money(intendedTotal)} · The guest owes ${money(d)} more`
  return `Settled: ${money(settledTotal)} · Intended: ${money(intendedTotal)} · No difference`
}
