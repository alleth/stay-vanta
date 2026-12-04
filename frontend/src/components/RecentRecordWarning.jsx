import { Alert } from './ui'
import { formatMoney } from '../utils/format'
import { refundMethodLabel } from '../utils/refunds'

const ago = (minutes) => (minutes < 1 ? 'less than a minute ago' : `${minutes} minute${minutes === 1 ? '' : 's'} ago`)

// Warns, never blocks: two equal payments minutes apart can be real.
// `done` is what already happened: "recorded as a deposit", "refunded".
export default function RecentRecordWarning({ match, done, check }) {
  if (match) {
    return (
      <Alert variant="warning">
        {formatMoney(Math.abs(Number(match.amount)))} by {refundMethodLabel(match.method)} was already {done}{' '}
        {ago(match.minutes)} ({new Date(match.at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}).
        Save only if this is a second one.
      </Alert>
    )
  }
  if (check !== 'failed') return null
  return <Alert variant="warning">Couldn’t check what is already recorded. Look at the list before saving.</Alert>
}
