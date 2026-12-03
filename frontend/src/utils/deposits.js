// `amount: null` means untouched: the field then follows the suggestion as the
// estimate changes, and stops following once staff type their own figure.
export const emptyDeposit = { amount: null, method: 'cash', reference: '' }

/** The amount the fields currently show, as a number (0 = no deposit). */
export function depositAmount(value, total, suggestedPercent) {
  if (value.amount !== null) return Number(value.amount) || 0
  return Math.round(total * suggestedPercent) / 100
}
