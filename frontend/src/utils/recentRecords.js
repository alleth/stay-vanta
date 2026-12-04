// A refund or deposit whose answer was lost looks unsaved. If staff close the
// dialog and enter it again, the new request key lets it be recorded twice. So
// those dialogs read what is already recorded and warn about a twin.

export const RECENT_MINUTES = 15

const cents = (n) => Math.round(Math.abs(Number(n)) * 100)

/**
 * The newest of `entries` ({amount, method, at}) with the same amount and
 * method recorded in the last RECENT_MINUTES, as {...entry, minutes}, else null.
 * Amounts are compared without their sign (money out is recorded as negative).
 */
export function recentMatch(entries, amount, method, now = Date.now()) {
  if (!(Number(amount) > 0) || !method) return null
  const age = (e) => now - new Date(e.at).getTime()
  const [hit] = (entries ?? [])
    .filter((e) => e.method === method && cents(e.amount) === cents(amount) && age(e) < RECENT_MINUTES * 60000)
    .sort((a, b) => age(a) - age(b))
  return hit ? { ...hit, minutes: Math.max(0, Math.floor(age(hit) / 60000)) } : null
}

/** A reservation's deposits as taken in, from its history; voided ones left out. */
export function depositsTaken(history) {
  const rows = (history ?? []).filter((e) => e.source === 'deposit')
  const voided = new Set(rows.filter((e) => e.event === 'voided').map((e) => e.deposit_id))
  return rows.filter((e) => e.event === 'received' && !voided.has(e.deposit_id))
}

/** Deposit money given back, from a reservation's history. */
export const depositsReturned = (history) => (history ?? [])
  .filter((e) => e.source === 'deposit' && (e.event === 'refunded' || e.event === 'refunded_on_cancel'))
