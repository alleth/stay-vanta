// Deposits (Reservation Types phase 3): money taken for a reservation before
// its bill is settled. API: backend/API.md, POST /reservations/{id}/deposits.

// `amount: null` means untouched: the field then follows the suggestion as the
// estimate changes, and stops following once staff type their own figure.
// `date: ''` means received today.
export const emptyDeposit = { amount: null, method: 'cash', reference: '', date: '', dateReason: '' }

/** The amount the fields currently show, as a number (0 = no deposit). */
export function depositAmount(value, total, suggestedPercent = 0) {
  if (value.amount !== null) return Number(value.amount) || 0
  return Math.round(total * suggestedPercent) / 100
}

export const isWallet = (method) => method !== '' && method !== 'cash'

/** The request body for one deposit; `key` makes a repeat of it refused. */
export const depositBody = (value, amount, key) => ({
  amount,
  method: value.method,
  ...(isWallet(value.method) ? { transaction_reference: value.reference.trim() } : {}),
  ...(value.date ? { received_date: value.date, received_reason: value.dateReason.trim() } : {}),
  deposit_key: key,
})

const sum = (rows) => rows.reduce((s, d) => s + Number(d.amount), 0)

/** Money still held for a reservation or applied to its bill: what a cancel splits 90/10. */
export const depositsOnHand = (r) =>
  sum((r?.deposits ?? []).filter((d) => d.state === 'held' || d.state === 'applied'))

export const DEPOSIT_STATE = {
  held: { label: 'Held', bg: 'info' },
  applied: { label: 'Applied to invoice', bg: 'success' },
  refunded: { label: 'Refunded', bg: 'secondary' },
  retained: { label: 'Retained', bg: 'warning' },
  voided: { label: 'Voided', bg: 'secondary' },
}

/** A hotel day (YYYY-MM-DD) as people read it, without shifting it by time zone. */
export const fmtDay = (day) => (day
  ? new Date(`${day}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })
  : '—')
