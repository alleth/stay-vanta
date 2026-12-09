import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Card } from '../ui'
import { SkeletonCards } from '../Skeleton'
import { useSubmit } from '../../hooks/useSubmit'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { timeStatus, clockIn, clockOut, breakStart, breakEnd } from '../../api/time'
import { describeError } from '../../utils/apiError'
import { formatClock, formatMinutes } from '../../utils/hotelTime'
import { TIME_NOTICES } from '../../utils/timeNotices'

// Your own clock (T1): Clock in / Clock out, and breaks when the property records them.
// The server decides every time. Elapsed time ticks from the server's own clock, so a
// wrong device clock does not show wrong hours. `onChange` tells the page to reload its list.
export default function ClockCard({ propertyId, onChange, onZone, embedded = false }) {
  const { can, user } = useAuth()
  const canClock = can(P.STAFF_TIME_CLOCK)
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const [status, setStatus] = useState(null)
  const [error, setError] = useState(null)
  // The server's clock at the last read, the device's at the same moment, and the device's now.
  const [base, setBase] = useState({ server: 0, local: 0, now: 0 })

  const load = useCallback(() => timeStatus(propertyId)
    .then((s) => {
      const local = Date.now()
      setBase({ server: Date.parse(s.now), local, now: local })
      setStatus(s)
      setError(null)
      onZone?.(s.timezone)
    })
    .catch((ex) => setError(describeError(ex, 'Could not load your clock.'))), [propertyId, onZone])

  useEffect(() => { load() }, [load])

  // Reload when the page is open again: people leave it open for hours.
  useEffect(() => {
    const again = () => { if (document.visibilityState === 'visible') load() }
    document.addEventListener('visibilitychange', again)
    return () => document.removeEventListener('visibilitychange', again)
  }, [load])

  useEffect(() => {
    const t = setInterval(() => setBase((b) => ({ ...b, now: Date.now() })), 30000)
    return () => clearInterval(t)
  }, [])

  // Every action: send, then re-read the real state (another tab or device may have changed it).
  const after = (fn) => async () => {
    const entry = await fn()
    await load()
    onChange?.()
    return entry
  }
  const inS = useSubmit(after(clockIn), { notice: (e) => TIME_NOTICES.clockedIn(e, status?.timezone) })
  const outS = useSubmit(after(clockOut), { notice: (e) => TIME_NOTICES.clockedOut(e, status?.timezone) })
  const startS = useSubmit(after(breakStart), { notice: () => TIME_NOTICES.breakStarted() })
  const endS = useSubmit(after(breakEnd), { notice: () => TIME_NOTICES.breakEnded() })
  const cardClass = embedded ? '' : 'mb-6'
  const subs = [inS, outS, startS, endS]
  const anyBusy = subs.some((x) => x.busy)
  const actionError = subs.find((x) => x.err)?.err

  if (!canClock && !can(P.STAFF_TIME_VIEW)) return null
  if (error) {
    return (
      <Card className={cardClass}><Card.Body>
        <Alert variant="danger">{error}</Alert>
        <Button variant="outline-secondary" onClick={load}>Try again</Button>
      </Card.Body></Card>
    )
  }
  if (!status) return <SkeletonCards count={1} />

  const tz = status.timezone
  const entry = status.entry
  const elapsed = entry
    ? Math.max(0, Math.floor((base.server + (base.now - base.local) - Date.parse(entry.clocked_in_at)) / 60000))
    : 0
  const openBreak = entry?.breaks?.find((b) => !b.ended_at && !b.voided)
  const onBreak = !!status.on_break

  return (
    <Card className={cardClass}>
      <Card.Body>
        <div role="status" className="mb-1 text-lg font-semibold">
          {!entry && 'Not clocked in'}
          {entry && !onBreak && `Clocked in at ${formatClock(entry.clocked_in_at, tz)}`}
          {entry && onBreak && `On break since ${formatClock(openBreak?.started_at, tz)}`}
        </div>
        {entry && (
          <div className="mb-3 text-sm text-muted" aria-live="off">
            Elapsed {formatMinutes(elapsed)}
            {entry.breaks?.filter((b) => !b.voided).length > 0 && ` · ${entry.breaks.filter((b) => !b.voided).length} break(s)`}
          </div>
        )}
        {entry?.open_past_day && (
          <Alert variant="warning">
            This shift has been open for {formatMinutes(elapsed)}. Clock out now if you are done, or ask a Manager to fix the times.
          </Alert>
        )}
        {status.breaks_enabled && (
          <div className="mb-3 text-sm text-muted">
            {status.breaks_paid ? 'Breaks are paid' : 'Breaks are unpaid'}
            {onBreak && openBreak && <Badge bg="info" className="ml-2">{openBreak.paid ? 'Paid' : 'Unpaid'}</Badge>}
          </div>
        )}
        {actionError && <Alert variant="danger">{actionError}</Alert>}
        {readOnly && !entry && <div className="mb-3 text-sm text-muted">Your subscription is read-only.</div>}
        {canClock && (
          <div className="flex flex-wrap gap-2">
            {!entry && (
              <Button className="min-h-11" busy={inS.busy} busyText="Working…" disabled={readOnly || anyBusy}
                onClick={inS.run}>Clock in</Button>
            )}
            {entry && onBreak && (
              <Button className="min-h-11" busy={endS.busy} busyText="Working…" disabled={anyBusy}
                onClick={endS.run}>End break</Button>
            )}
            {entry && (
              <Button className="min-h-11" variant={onBreak ? 'outline-secondary' : 'primary'} busy={outS.busy} busyText="Working…"
                disabled={onBreak || anyBusy}
                onClick={outS.run}>Clock out</Button>
            )}
            {entry && !onBreak && status.breaks_enabled && (
              <Button className="min-h-11" variant="outline-secondary" busy={startS.busy} busyText="Working…" disabled={readOnly || anyBusy}
                onClick={startS.run}>Start break</Button>
            )}
          </div>
        )}
        {onBreak && <div className="mt-2 text-sm text-muted">End your break first.</div>}
        {entry && readOnly && <div className="mt-2 text-sm text-muted">Your subscription is read-only: you can still clock out and end a break.</div>}
      </Card.Body>
    </Card>
  )
}
