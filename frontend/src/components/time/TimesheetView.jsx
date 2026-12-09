import { useCallback, useEffect, useState } from 'react'
import { Alert, Button, Card, Modal } from '../ui'
import { SkeletonTable } from '../Skeleton'
import { StatCard } from '../StatCard'
import ReasonModal from '../ReasonModal'
import { EntriesTable, EntryDialog } from './EntryParts'
import { StatusBadge } from './periods'
import { periodText } from '../../utils/timesheets'
import { useSubmit } from '../../hooks/useSubmit'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import {
  timesheetOf, submitTimesheet, approveTimesheet, reopenTimesheet,
} from '../../api/time'
import { describeError } from '../../utils/apiError'
import { formatDay, formatMinutes, hotelDay } from '../../utils/hotelTime'
import { TIME_NOTICES } from '../../utils/timeNotices'
import { notify } from '../../utils/notify'

// One person's timesheet for one pay period: totals, shifts and what you may do with it.
// Never-own: the server refuses your own approval or reopening, so no button is offered
// and a line says why. `onChanged` tells the host to reload its list.
export default function TimesheetView({ userId, start, tz, propertyId, onChanged }) {
  const { user, can } = useAuth()
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [open, setOpen] = useState(null)
  const [confirm, setConfirm] = useState(false)
  const [reopening, setReopening] = useState(false)

  const load = useCallback(() => timesheetOf(userId, start, propertyId)
    .then((r) => { setData(r); setError(null) })
    .catch((ex) => setError(describeError(ex, 'Could not load this timesheet.'))), [userId, start, propertyId])

  useEffect(() => {
    let active = true
    timesheetOf(userId, start, propertyId)
      .then((r) => { if (active) { setData(r); setError(null) } })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load this timesheet.')) })
    return () => { active = false }
  }, [userId, start, propertyId])

  const after = (fn) => async () => {
    const sheet = await fn()
    await load()
    onChanged?.()
    return sheet
  }
  const sheet = data?.timesheet
  const submitS = useSubmit(after(async () => { const r = await submitTimesheet(userId, start); setConfirm(false); return r }), { notice: () => TIME_NOTICES.timesheetSubmitted() })
  const approveS = useSubmit(after(() => approveTimesheet(userId, start, sheet.version)), { notice: (s) => TIME_NOTICES.timesheetApproved({ ...sheet, ...s }) })

  if (error && !data) return <Alert variant="danger">{error}</Alert>
  if (!data) return <SkeletonTable rows={4} />

  const isOwn = sheet.user_id === user?.id
  const canApprove = can(P.STAFF_TIMESHEET_APPROVE)
  const ended = sheet.period_end < hotelDay(tz, 0)
  const editable = sheet.status === 'open' || sheet.status === 'reopened'
  const canSubmit = editable && (isOwn ? can(P.STAFF_TIME_CLOCK) : canApprove)
  const blocked = !ended ? `Period ends ${formatDay(sheet.period_end)}`
    : sheet.open_entries > 0 ? `${sheet.open_entries === 1 ? '1 shift is' : `${sheet.open_entries} shifts are`} still open`
      : sheet.entry_count === 0 ? 'Nothing to submit' : null
  const preparedByMe = sheet.submitted_by?.user_id === user?.id
  const canApproveNow = sheet.status === 'submitted' && canApprove && !isOwn && !preparedByMe
  const canReopen = (sheet.status === 'submitted' || sheet.status === 'approved') && canApprove && !isOwn
  const unpaid = sheet.unpaid_break_minutes

  return (
    <div>
      {error && <Alert variant="danger">{error}</Alert>}
      <div className="mb-3 flex flex-wrap items-center gap-3">
        <div className="text-lg font-semibold">{periodText(sheet.period_start, sheet.period_end)}</div>
        <StatusBadge status={sheet.status} />
        <div className="ml-auto flex flex-wrap items-center gap-2">
          {canSubmit && (
            <Button disabled={!!blocked} onClick={() => setConfirm(true)}>
              {isOwn ? 'Submit timesheet' : `Submit for ${sheet.user_name}`}
            </Button>
          )}
          {canApproveNow && (
            <Button busy={approveS.busy} busyText="Approving…" onClick={approveS.run}>Approve</Button>
          )}
          {canReopen && <Button variant="outline-secondary" onClick={() => setReopening(true)}>Reopen</Button>}
        </div>
      </div>
      {canSubmit && blocked && <p className="mb-3 text-sm text-muted">{blocked}</p>}
      {approveS.err && <Alert variant="danger">{approveS.err}</Alert>}
      {sheet.status === 'reopened' && (
        <Alert variant="warning">Reopened. Entries can be corrected; submit again after.</Alert>
      )}
      {sheet.status === 'submitted' && isOwn && (
        <p className="mb-3 text-sm text-muted">
          Locked. {canApprove ? 'Waiting for another approver.' : 'A Manager can reopen it with a reason.'}
        </p>
      )}
      {sheet.status === 'submitted' && !isOwn && preparedByMe && (
        <p className="mb-3 text-sm text-muted">You prepared this timesheet, so someone else has to approve it.</p>
      )}
      {sheet.status === 'approved' && sheet.approved_by && (
        <p className="mb-3 text-sm text-muted">Approved by {sheet.approved_by.name}. Locked.</p>
      )}
      {sheet.submitted_on_behalf && sheet.submitted_by && (
        <p className="mb-3 text-sm text-muted">Submitted for {sheet.user_name} by {sheet.submitted_by.name}.</p>
      )}

      <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
        <StatCard label="Worked" value={formatMinutes(sheet.worked_minutes)} size="sm" />
        <StatCard label="Unpaid breaks" value={formatMinutes(unpaid)} size="sm" />
        <StatCard label="Shifts" value={sheet.entry_count} size="sm" />
      </div>

      <Card>
        {data.entries.length === 0 ? (
          <Card.Body className="text-sm text-muted">No shifts in this pay period.</Card.Body>
        ) : (
          <EntriesTable entries={data.entries} tz={tz} onOpen={setOpen} />
        )}
      </Card>
      {open && <EntryDialog entry={open} tz={tz} propertyId={propertyId} onHide={() => setOpen(null)} onChanged={() => { load(); onChanged?.() }} />}

      <Modal show={confirm} onHide={() => !submitS.busy && setConfirm(false)} centered locked={submitS.busy}>
        <Modal.Header closeButton><Modal.Title>Submit timesheet</Modal.Title></Modal.Header>
        <Modal.Body>
          {submitS.err && <Alert variant="danger">{submitS.err}</Alert>}
          <p className="mb-0">
            You are submitting{isOwn ? '' : ` for ${sheet.user_name}`}: {sheet.entry_count} shift{sheet.entry_count === 1 ? '' : 's'},{' '}
            {formatMinutes(sheet.worked_minutes)}. Entries will be locked.
          </p>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" disabled={submitS.busy} onClick={() => setConfirm(false)}>Cancel</Button>
          <Button busy={submitS.busy} busyText="Submitting…"
            onClick={submitS.run}>Submit</Button>
        </Modal.Footer>
      </Modal>

      <ReasonModal show={reopening} title="Reopen timesheet" confirmLabel="Reopen"
        description="Its entries can be corrected again and it can be submitted again."
        onHide={() => setReopening(false)}
        onConfirm={async (reason) => {
          const s = await reopenTimesheet(userId, start, sheet.version, reason)
          await load()
          onChanged?.()
          setReopening(false)
          notify(TIME_NOTICES.timesheetReopened({ ...sheet, ...s }))
        }} />
    </div>
  )
}
