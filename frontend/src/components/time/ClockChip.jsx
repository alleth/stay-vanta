import { useCallback, useEffect, useState } from 'react'
import { createPortal } from 'react-dom'
import { Modal, Button } from '../ui'
import ClockCard from './ClockCard'
import { ClockIcon } from '../icons'
import { useAuth } from '../../context/AuthContext'
import { useProperty } from '../../context/PropertyContext'
import { P } from '../../auth/permissions'
import { timeStatus } from '../../api/time'
import { formatMinutes } from '../../utils/hotelTime'

// The header's clock chip (T1, Q-A): "Clock in" when off shift, "On shift 3 h 12 min" when on,
// "On break" on a break. It is an action, not navigation: it opens the same Clock card as My time
// in a dialog. Compact on a phone: icon and status dot only (the words stay for screen readers).
// The server decides every time; elapsed time ticks from the server's own clock.
export default function ClockChip() {
  const { can, scope } = useAuth()
  const { propertyId } = useProperty()
  const allowed = scope === 'property' && can(P.STAFF_TIME_CLOCK)
  const [status, setStatus] = useState(null)
  const [base, setBase] = useState({ server: 0, local: 0, now: 0 })
  const [open, setOpen] = useState(false)

  const load = useCallback(() => timeStatus(propertyId)
    .then((s) => {
      const local = Date.now()
      setBase({ server: Date.parse(s.now), local, now: local })
      setStatus(s)
    })
    .catch(() => {}), [propertyId])

  useEffect(() => { if (allowed) load() }, [allowed, load])
  useEffect(() => {
    if (!allowed) return undefined
    const again = () => { if (document.visibilityState === 'visible') load() }
    document.addEventListener('visibilitychange', again)
    const t = setInterval(() => setBase((b) => ({ ...b, now: Date.now() })), 30000)
    return () => { document.removeEventListener('visibilitychange', again); clearInterval(t) }
  }, [allowed, load])

  if (!allowed || !status) return null
  const entry = status.entry
  const onBreak = !!status.on_break
  const elapsed = entry
    ? Math.max(0, Math.floor((base.server + (base.now - base.local) - Date.parse(entry.clocked_in_at)) / 60000))
    : 0
  const label = !entry ? 'Clock in' : onBreak ? 'On break' : `On shift ${formatMinutes(elapsed)}`
  const dot = !entry ? 'bg-muted' : onBreak ? 'bg-amber-500' : 'bg-emerald-500'

  return (
    <>
      <button type="button" onClick={() => setOpen(true)} aria-label={`${label}. Open your clock`}
        className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full border border-line bg-subtle px-2.5 text-sm font-medium text-body transition-colors hover:bg-line">
        <span className="relative flex">
          <ClockIcon className="h-4 w-4" />
          <span className={`absolute -right-1 -top-1 h-2 w-2 rounded-full ring-2 ring-surface ${dot}`} />
        </span>
        <span className="hidden whitespace-nowrap sm:inline">{label}</span>
      </button>
      {/* A portal: the sticky, blurred header would otherwise be the dialog's containing block and clip it. */}
      {open && createPortal(
        <Modal show onHide={() => { setOpen(false); load() }} centered>
          <Modal.Header closeButton><Modal.Title>Your clock</Modal.Title></Modal.Header>
          <Modal.Body>
            <ClockCard embedded propertyId={propertyId} onChange={load} />
          </Modal.Body>
          <Modal.Footer>
            <Button variant="secondary" onClick={() => { setOpen(false); load() }}>Close</Button>
          </Modal.Footer>
        </Modal>,
        document.body,
      )}
    </>
  )
}
