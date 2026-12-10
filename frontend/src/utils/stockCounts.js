// Words for the Stock counts screens: one map each, like the other utils. Units only, never pesos.
export const COUNT_STATUS = {
  open: { label: 'Open', bg: 'warning' },
  submitted: { label: 'Submitted', bg: 'info' },
  approved: { label: 'Approved', bg: 'success' },
  void: { label: 'Void', bg: 'secondary' },
}

export const COUNT_CHIPS = [['all', 'All'], ['open', 'Open'], ['submitted', 'Submitted'], ['approved', 'Approved'], ['void', 'Void']]

export const REASON_CATEGORIES = {
  damaged: 'Damaged',
  expired: 'Expired',
  spoiled: 'Spoiled',
  lost: 'Lost',
  found: 'Found',
  miscount: 'Miscount',
  other: 'Other',
}

export const MIN_OTHER = 3

export const COUNT_STALE = 'Someone else changed this count. It has been reloaded.'
export const COUNT_DEADLOCK = 'Stock changed while approving. Try again.'

export const COUNT_NOTICES = {
  started: () => ({ kind: 'success', text: 'Count started' }),
  submitted: () => ({ kind: 'success', text: 'Count submitted for approval' }),
  approved: (n) => ({ kind: 'success', text: `Count approved: ${n} ${n === 1 ? 'change' : 'changes'} posted` }),
  rejected: () => ({ kind: 'success', text: 'Count sent back for recounting' }),
  voided: () => ({ kind: 'success', text: 'Count voided' }),
  settings: (on) => ({ kind: 'success', text: on ? 'A second person must approve counts' : 'A person may approve their own count' }),
}

// History event words (the API's events, past tense).
export const COUNT_EVENTS = {
  started: 'Started',
  line_counted: 'Counted a line',
  submitted: 'Submitted',
  approved: 'Approved',
  rejected: 'Rejected',
  voided: 'Voided',
}
export const countEventLabel = (e) => COUNT_EVENTS[e] ?? e.replaceAll('_', ' ')

/** A quantity as people read it: no trailing zeros ("2.50" → "2.5"). */
export function fmtQty(n) {
  if (n === null || n === undefined || n === '') return '—'
  const v = Number(n)
  return Number.isFinite(v) ? String(Math.round(v * 1e6) / 1e6) : String(n)
}

/** Signed difference: "+2", "−2", "0". */
export function fmtDiff(n) {
  const v = Number(n)
  if (!Number.isFinite(v) || v === 0) return '0'
  return `${v > 0 ? '+' : '−'}${fmtQty(Math.abs(v))}`
}

export const categoryName = (c) => (c && typeof c === 'object' ? c.name : c) || 'Other items'

export const isCounted = (line) => line.counted_quantity !== null && line.counted_quantity !== undefined
export const hasDifference = (line) => line.difference !== undefined && line.difference !== null && Number(line.difference) !== 0

/** True when the person started, submitted or counted any line (C4: they cannot approve it). */
export function touchedBy(count, lines, userId) {
  return count.started_by?.id === userId || count.submitted_by?.id === userId
    || lines.some((l) => l.counted_by?.id === userId)
}

/** A reason is complete when it has a category (and text for "other"). */
export const reasonDone = (r) => !!r?.category && (r.category !== 'other' || (r.text ?? '').trim().length >= MIN_OTHER)

export const scopeText = (c) => c.scope_category || 'Whole property'
