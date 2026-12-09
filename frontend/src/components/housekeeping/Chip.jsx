import { Badge } from '../ui'
import { CLEANLINESS } from '../../utils/housekeeping'

// The cleanliness chip; nothing for a room that never had a task (`cleanliness` null).
export default function CleanlinessChip({ value, short = false }) {
  const c = value && CLEANLINESS[value]
  if (!c) return null
  return <Badge bg={c.bg}>{short && c.short ? c.short : c.label}</Badge>
}
