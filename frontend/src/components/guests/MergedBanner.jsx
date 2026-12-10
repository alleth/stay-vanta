import { useEffect, useState } from 'react'
import { Alert, Button } from '../ui'
import ReasonModal from '../ReasonModal'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { guestHistory, unmergeGuest } from '../../api/guests'
import { notify } from '../../utils/notify'

/**
 * Shown on a merged (hidden) guest: "Merged into X" and a link for everyone. Who, when and why only for people
 * who may read the record history (the reason is free text and can hold guest details). Unmerge needs its own permission.
 */
export default function MergedBanner({ guest, onOpen, onUnmerged }) {
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const [event, setEvent] = useState(null)
  const [asking, setAsking] = useState(false)
  const history = can(P.GUESTS_GUEST_VIEW_HISTORY)
  useEffect(() => {
    if (!history) return undefined
    let active = true
    guestHistory(guest.id, 1).then((d) => { if (active) setEvent(d.events.find((e) => e.event === 'merged_away' && e.guest_id === guest.id) ?? null) })
      .catch(() => {})
    return () => { active = false }
  }, [guest.id, history])
  const into = guest.merged_into
  return (
    <Alert variant="warning">
      <div className="font-semibold">Merged into {into.name}</div>
      {history && event && (
        <div className="text-sm">
          on {new Date(event.at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })} by {event.actor ?? 'someone'}
          {event.reason ? ` · “${event.reason}”` : ''}
        </div>
      )}
      <div className="mt-2 flex flex-wrap gap-2">
        <Button size="sm" variant="outline-secondary" onClick={() => onOpen(into.id)}>Open {into.name}</Button>
        {can(P.GUESTS_GUEST_UNMERGE) && (
          <Button size="sm" variant="outline-danger" disabled={readOnly} onClick={() => setAsking(true)}>Unmerge</Button>
        )}
      </div>
      {readOnly && can(P.GUESTS_GUEST_UNMERGE) && <div className="mt-1 text-xs">Your subscription is read-only.</div>}
      <ReasonModal show={asking} title={`Unmerge ${guest.full_name}`} confirmLabel="Unmerge"
        description={`Details the merge added to ${into.name} are put back unless they were changed since; changed ones are listed in the history. Records made on ${into.name} after the merge stay with it.`}
        onHide={() => setAsking(false)}
        onConfirm={async (reason) => {
          await unmergeGuest(guest.id, reason)
          setAsking(false)
          notify({ kind: 'success', text: `${guest.full_name} is a separate guest again` })
          onUnmerged()
        }} />
    </Alert>
  )
}
