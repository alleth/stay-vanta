import { useEffect, useState } from 'react'
import { Alert, Badge, Button, Card, Form } from '../ui'
import { SkeletonCards } from '../Skeleton'
import ReasonModal from '../ReasonModal'
import FileOvertimeDialog from './FileOvertimeDialog'
import { useSubmit } from '../../hooks/useSubmit'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { overtimeList, approveOvertime, declineOvertime, revokeOvertime } from '../../api/overtime'
import { listStaff } from '../../api/staff'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import { formatDay } from '../../utils/hotelTime'
import { OT_STATUS, OT_WORDS, hoursText, outcomeText } from '../../utils/overtime'

const FILTERS = [['pending', 'Filed'], ['approved', 'Approved'], ['declined', 'Declined'], ['', 'All']]
const day = (ymd) => formatDay(ymd).slice(0, -5)

// Staff → Time → Overtime (OT2): everyone's requests. Buttons follow the server's flags (never your own
// request, never one you filed for someone, the period open); this screen decides nothing itself.
const VALID = ['pending', 'approved', 'declined', '']
export default function OvertimeApprovals({ propertyId, tz, initialStatus = 'pending' }) {
  const { can, user } = useAuth()
  const canApprove = can(P.STAFF_OVERTIME_APPROVE)
  const canViewAll = can(P.STAFF_OVERTIME_VIEW_ALL)
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const write = !user?.support
  // A read-only subscription narrows approve and file-on-behalf away: show them disabled, not gone.
  const showApprove = write && (canApprove || (readOnly && canViewAll))
  const canBehalf = write && (can(P.STAFF_OVERTIME_FILE_ON_BEHALF) || (readOnly && canViewAll))
  const [status, setStatus] = useState(VALID.includes(initialStatus) ? initialStatus : 'pending')
  const [person, setPerson] = useState('')
  const [people, setPeople] = useState([])
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [bump, setBump] = useState(0)
  const [reasoning, setReasoning] = useState(null) // {row, kind: 'decline' | 'revoke'}
  const [filing, setFiling] = useState(false)
  const [stale, setStale] = useState(false)

  useEffect(() => {
    let live = true
    listStaff(propertyId).then((u) => { if (live) setPeople(u) }).catch(() => {})
    return () => { live = false }
  }, [propertyId])

  useEffect(() => {
    let live = true
    overtimeList(propertyId, { ...(status ? { status } : {}), ...(person ? { staff_id: person } : {}) })
      .then((d) => { if (live) { setData(d); setError(null) } })
      .catch((ex) => { if (live) setError(describeError(ex, 'Could not load overtime requests.')) })
    return () => { live = false }
  }, [propertyId, status, person, bump])
  const reload = () => setBump((n) => n + 1)
  const counts = data?.counts_by_status

  // A 409 means someone else decided it first: say so and reload.
  const afterError = (ex) => {
    if (ex?.response?.status === 409) { setStale(true); reload() }
  }

  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        {FILTERS.map(([key, label]) => (
          <Button key={key || 'all'} size="sm" variant={status === key ? 'primary' : 'outline-secondary'}
            onClick={() => { setStatus(key); setStale(false) }}>
            {label}{key && counts?.[key] ? ` (${counts[key]})` : ''}
          </Button>
        ))}
        <Form.Select className="w-auto" aria-label="Person" value={person} onChange={(e) => setPerson(e.target.value)}>
          <option value="">Everyone</option>
          {people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </Form.Select>
        {canBehalf && (
          <Button size="sm" className="ms-auto" disabled={readOnly || !data?.filing?.today} onClick={() => setFiling(true)}>
            File on someone’s behalf
          </Button>
        )}
      </div>
      {canBehalf && readOnly && <p className="mb-2 text-xs text-muted">{OT_WORDS.readOnly}</p>}
      {stale && <Alert variant="info">Someone else decided this request. It has been reloaded.</Alert>}
      {error && <Alert variant="danger">{error}</Alert>}
      {!data && !error && <SkeletonCards count={3} />}
      {data && data.overtime.length === 0 && (
        <Card><Card.Body className="text-sm text-muted">No overtime requests here.</Card.Body></Card>
      )}
      {data && data.overtime.length > 0 && (
        <div className="grid gap-2 md:grid-cols-2">
          {data.overtime.map((r) => (
            <RequestCard key={r.id} row={r} tz={tz} controls={showApprove} readOnly={readOnly} me={user?.id}
              onChanged={reload} onError={afterError} onReason={(kind) => setReasoning({ row: r, kind })} />
          ))}
        </div>
      )}
      {reasoning && (
        <ReasonModal show
          title={reasoning.kind === 'decline' ? 'Decline overtime' : 'Take back this approval'}
          description={reasoning.kind === 'decline'
            ? `Why is this declined? ${reasoning.row.staff.name} sees the reason.`
            : `Why is this approval taken back? ${reasoning.row.staff.name} sees the reason.`}
          confirmLabel={reasoning.kind === 'decline' ? 'Decline' : 'Revoke'}
          onHide={() => setReasoning(null)}
          onConfirm={async (reason) => {
            const { row, kind } = reasoning
            try {
              await (kind === 'decline' ? declineOvertime : revokeOvertime)(row.id, row.version, reason)
            } catch (ex) { afterError(ex); if (ex?.response?.status === 409) setReasoning(null); throw ex }
            setReasoning(null)
            reload()
            notify({ kind: 'success', text: kind === 'decline' ? `Overtime declined: ${row.staff.name}, ${day(row.work_date)}` : `Overtime approval revoked: ${row.staff.name}, ${day(row.work_date)}` })
          }} />
      )}
      {filing && (
        <FileOvertimeDialog onBehalf propertyId={propertyId} seed={data?.filing?.today}
          onHide={() => setFiling(false)} onDone={(row) => { setStatus(row?.status === 'approved' ? 'approved' : 'pending'); reload() }} onOpen={() => { setFiling(false); setStatus('') }} />
      )}
    </div>
  )
}

function RequestCard({ row, tz, me, controls, readOnly, onChanged, onError, onReason }) {
  const st = OT_STATUS[row.status] ?? { label: row.status, bg: 'secondary' }
  const outcome = outcomeText(row, tz, row.staff?.id === me)
  // Never offered on your own request or one you filed for someone, even read-only (the server says the same).
  const notMine = row.staff?.id !== me && row.filed_by?.id !== me
  const approve = useSubmit(() => approveOvertime(row.id, row.version).catch((ex) => { onError(ex); throw ex }).then((r) => { onChanged(); return r }),
    { notice: () => ({ kind: 'success', text: `Overtime approved: ${row.staff.name}, ${day(row.work_date)}, ${hoursText(row.hours)}` }) })
  const canDecide = row.can_approve || row.can_decline
  const showDecide = controls && row.status === 'pending' && (canDecide || (readOnly && notMine))
  const showRevoke = controls && row.status === 'approved' && (row.can_revoke || (readOnly && notMine))
  return (
    <Card>
      <Card.Body>
        <div className="flex items-start justify-between gap-2">
          <div>
            <div className="font-medium">{row.staff.name}</div>
            <div className="text-sm">{day(row.work_date)} · {hoursText(row.hours)}
              {row.kind === 'planned' && <span className="ms-2 text-xs text-muted">Planned</span>}
            </div>
          </div>
          <Badge bg={st.bg}>{st.label}</Badge>
        </div>
        {row.note && <p className="mt-1 mb-0 text-sm text-muted">{row.note}</p>}
        {row.filed_by && <p className="mt-1 mb-0 text-xs text-muted">Filed by {row.filed_by.name}</p>}
        {Number(row.worked_hours) > 0 && (
          <p className="mt-1 mb-0 text-xs text-muted">Worked {hoursText(row.worked_hours)} that day
            {row.over_threshold_hours != null && Number(row.over_threshold_hours) > 0 && `, ${hoursText(row.over_threshold_hours)} over the daily threshold`}</p>
        )}
        {outcome && <p className="mt-1 mb-0 text-sm">{outcome}</p>}
        {controls && !readOnly && row.blocked_reason && ((row.status === 'pending' && !canDecide) || (row.status === 'approved' && !row.can_revoke)) && (
          <p className="mt-1 mb-0 text-sm text-muted">{row.blocked_reason}</p>
        )}
        {approve.err && <Alert variant="danger" className="mt-2">{approve.err}</Alert>}
        {(showDecide || showRevoke) && (
          <div className="mt-2 flex flex-wrap gap-2">
            {showDecide && (
              <>
                <Button size="sm" busy={approve.busy} busyText="Approving…" disabled={readOnly || !row.can_approve} onClick={approve.run}>Approve</Button>
                <Button size="sm" variant="outline-secondary" disabled={readOnly || !row.can_decline || approve.busy} onClick={() => onReason('decline')}>Decline</Button>
              </>
            )}
            {showRevoke && (
              <Button size="sm" variant="outline-secondary" disabled={readOnly || !row.can_revoke} onClick={() => onReason('revoke')}>Revoke</Button>
            )}
          </div>
        )}
        {controls && readOnly && (showDecide || showRevoke) && <p className="mt-1 mb-0 text-xs text-muted">{OT_WORDS.readOnly}</p>}
      </Card.Body>
    </Card>
  )
}
