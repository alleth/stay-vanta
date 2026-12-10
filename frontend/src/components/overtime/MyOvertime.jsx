import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Card } from '../ui'
import { SkeletonCards } from '../Skeleton'
import FileOvertimeDialog from './FileOvertimeDialog'
import { useSubmit } from '../../hooks/useSubmit'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { overtimeList, withdrawOvertime } from '../../api/overtime'
import { describeError } from '../../utils/apiError'
import { formatDay, hotelDay } from '../../utils/hotelTime'
import { OT_STATUS, OT_WORDS, hoursText, outcomeText } from '../../utils/overtime'

const FILTERS = [
  ['pending', 'Filed'],
  ['approved', 'Approved'],
  ['declined', 'Declined'],
  ['', 'All'],
]

// My overtime (OT2): file overtime and see what happened to each request. Buttons follow the
// server's flags; a read-only subscription disables them, a support session hides them.
export default function MyOvertime({ propertyId, tz }) {
  const { can, user } = useAuth()
  const canFile = can(P.STAFF_OVERTIME_FILE)
  const canView = can(P.STAFF_OVERTIME_VIEW)
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const [status, setStatus] = useState('pending')
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [dialog, setDialog] = useState(null) // {prefill}
  const [highlight, setHighlight] = useState(null)
  const [bump, setBump] = useState(0)

  // One loader: status or bump changes re-run it, and a late answer for an old status is dropped.
  // staff_id keeps a Manager's own list to their own requests (view_all would return everyone's).
  useEffect(() => {
    if (!canView) return undefined
    let live = true
    overtimeList(propertyId, { staff_id: user.id, ...(status ? { status } : {}) })
      .then((d) => { if (live) { setData(d); setError(null) } })
      .catch((ex) => { if (live) setError(describeError(ex, 'Could not load your overtime.')) })
    return () => { live = false }
  }, [propertyId, status, bump, canView, user.id])
  const load = useCallback(() => setBump((n) => n + 1), [])
  const seed = data?.filing?.today ?? (tz ? hotelDay(tz) : null)

  if (!canFile && !canView) return null
  // A read-only subscription narrows staff.overtime.file away: show the controls disabled, not gone.
  const showWrite = !user?.support && (canFile || (readOnly && canView))
  const counts = data?.counts_by_status

  return (
    <section className="mb-6" aria-label="Overtime">
      <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
        <h2 className="mb-0 text-lg font-semibold">Overtime</h2>
        {showWrite && (
          <Button size="sm" disabled={readOnly || !seed} onClick={() => setDialog({ prefill: null })}>File overtime</Button>
        )}
      </div>
      {showWrite && readOnly && <p className="mb-2 text-xs text-muted">{OT_WORDS.readOnly}</p>}
      {canView && (
        <>
          <div className="mb-3 flex flex-wrap gap-2" role="group" aria-label="Overtime status">
            {FILTERS.map(([key, label]) => (
              <Button key={key || 'all'} size="sm" variant={status === key ? 'primary' : 'outline-secondary'}
                onClick={() => setStatus(key)}>
                {label}{key && counts?.[key] ? ` (${counts[key]})` : ''}
              </Button>
            ))}
          </div>
          {error && <Alert variant="danger">{error}</Alert>}
          {!data && !error && <SkeletonCards count={2} />}
          {data && data.overtime.length === 0 && (
            <Card><Card.Body className="text-sm text-muted">{OT_WORDS.empty}</Card.Body></Card>
          )}
          {data && data.overtime.length > 0 && (
            <div className="grid gap-2">
              {data.overtime.map((r) => (
                <OvertimeCard key={r.id} row={r} tz={tz} readOnly={readOnly} canFile={showWrite} highlight={highlight === r.id}
                  onChanged={load} onFileAgain={() => setDialog({ prefill: r })} />
              ))}
            </div>
          )}
        </>
      )}
      {dialog && (
        <FileOvertimeDialog propertyId={propertyId} seed={seed} prefill={dialog.prefill} onHide={() => setDialog(null)}
          onDone={(row) => { setStatus(row?.status === 'approved' ? 'approved' : 'pending'); load() }}
          onOpen={(id) => { setDialog(null); setStatus(''); setHighlight(id); load() }} />
      )}
    </section>
  )
}

function OvertimeCard({ row, tz, readOnly, canFile, highlight, onChanged, onFileAgain }) {
  const st = OT_STATUS[row.status] ?? { label: row.status, bg: 'secondary' }
  const outcome = outcomeText(row, tz)
  const w = useSubmit(() => withdrawOvertime(row.id, row.version).then((r) => { onChanged(); return r }),
    { notice: OT_WORDS.withdrawn })
  return (
    <Card className={highlight ? 'ring-2 ring-accent' : ''}>
      <Card.Body>
        <div className="flex items-start justify-between gap-2">
          <div className="font-medium">{formatDay(row.work_date).slice(0, -5)} · {hoursText(row.hours)}
            {row.kind === 'planned' && <span className="ms-2 text-xs text-muted">Planned</span>}
          </div>
          <Badge bg={st.bg}>{st.label}</Badge>
        </div>
        {row.note && <p className="mt-1 mb-0 text-sm text-muted">{row.note}</p>}
        {row.filed_by && <p className="mt-1 mb-0 text-xs text-muted">Filed by {row.filed_by.name}</p>}
        {outcome && <p className="mt-1 mb-0 text-sm">{outcome}</p>}
        {w.err && <Alert variant="danger" className="mt-2">{w.err}</Alert>}
        {canFile && (row.can_withdraw || row.status === 'declined' || (readOnly && row.status === 'pending')) && (
          <div className="mt-2 flex flex-wrap gap-2">
            {(row.can_withdraw || (readOnly && row.status === 'pending')) && (
              <Button size="sm" variant="outline-secondary" busy={w.busy} busyText="Withdrawing…" disabled={readOnly} onClick={w.run}>Withdraw</Button>
            )}
            {row.status === 'declined' && (
              <Button size="sm" variant="outline-secondary" disabled={readOnly} onClick={onFileAgain}>File again</Button>
            )}
          </div>
        )}
      </Card.Body>
    </Card>
  )
}
