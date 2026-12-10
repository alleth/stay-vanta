import { useEffect, useMemo, useState } from 'react'
import { Alert, Badge, Button, Card, Form, ListGroup } from '../ui'
import ReasonModal from '../ReasonModal'
import { Skeleton } from '../Skeleton'
import { useAuth } from '../../context/AuthContext'
import { useSubmit } from '../../hooks/useSubmit'
import { P } from '../../auth/permissions'
import {
  approveStockCount, rejectStockCount, voidStockCount, stockCountHistory,
} from '../../api/stockCounts'
import { describeError } from '../../utils/apiError'
import { actorWithRole } from '../../utils/actors'
import { notify } from '../../utils/notify'
import {
  COUNT_NOTICES, COUNT_STATUS, REASON_CATEGORIES, categoryName, countEventLabel, fmtDiff, fmtQty,
  hasDifference, isCounted, reasonDone, scopeText, touchedBy,
} from '../../utils/stockCounts'

const fmtWhen = (s) => (s ? new Date(s).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')

function History({ id, propertyId, version }) {
  const [events, setEvents] = useState(null)
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    stockCountHistory(id, propertyId).then((h) => { if (active) setEvents(h) })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load the history.')) })
    return () => { active = false }
  }, [id, propertyId, version])
  if (error) return <Alert variant="danger">{error}</Alert>
  if (!events) return <Skeleton className="h-5 w-2/3" />
  if (events.length === 0) return <p className="mb-0 text-sm text-muted">Nothing recorded.</p>
  return (
    <ListGroup>
      {events.map((e) => (
        <ListGroup.Item key={e.id} className="px-0 py-3">
          <div className="flex flex-wrap items-center gap-2">
            <span className="font-medium">{countEventLabel(e.event)}{e.item ? ` · ${e.item}` : ''}</span>
            <span className="ml-auto text-xs text-muted">{new Date(e.at).toLocaleString()}</span>
          </div>
          <div className="text-sm text-muted">{actorWithRole(e)}</div>
          {e.reason && <div className="text-sm">“{e.reason}”</div>}
        </ListGroup.Item>
      ))}
    </ListGroup>
  )
}

function ReasonPicker({ line, value, onChange, disabled }) {
  const v = value ?? { category: '', text: '' }
  return (
    <div className="mt-3">
      <Form.Label htmlFor={`reason-${line.item_id}`}>Reason for the difference</Form.Label>
      <Form.Select id={`reason-${line.item_id}`} value={v.category} disabled={disabled}
        onChange={(e) => onChange({ ...v, category: e.target.value })}>
        <option value="">Choose a reason</option>
        {Object.entries(REASON_CATEGORIES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
      </Form.Select>
      {v.category === 'other' && (
        <Form.Control className="mt-2" aria-label={`Other reason for ${line.item_name}`} placeholder="What happened?" maxLength={200}
          value={v.text} disabled={disabled} onChange={(e) => onChange({ ...v, text: e.target.value })} />
      )}
    </div>
  )
}

function VarianceCard({ line, reason, onReason, disabled }) {
  const moved = Number(line.moved_since)
  return (
    <Card className="mb-3">
      <Card.Body>
        <div className="font-medium">{line.item_name}</div>
        <div className="text-sm text-muted">{line.unit} · {categoryName(line.category)}</div>
        <div className="mt-2 grid grid-cols-3 gap-2 text-center">
          <div><div className="text-xs text-muted">Expected</div><div className="text-lg font-bold">{fmtQty(line.expected_quantity)}</div></div>
          <div><div className="text-xs text-muted">Counted</div><div className="text-lg font-bold">{fmtQty(line.counted_quantity)}</div></div>
          <div><div className="text-xs text-muted">Difference</div><div className="text-lg font-bold text-danger">{fmtDiff(line.difference)}</div></div>
        </div>
        <div className="mt-2 text-sm text-muted">
          Expected when counted at {fmtWhen(line.counted_at)} · counted by {line.counted_by?.name ?? '—'}
        </div>
        {Number.isFinite(moved) && moved !== 0 && (
          <div className="text-sm text-muted">Since then {fmtDiff(moved)} moved ({moved < 0 ? 'sold or used' : 'received'}). The difference still applies.</div>
        )}
        {line.note && <div className="mt-1 text-sm">Counter’s note: “{line.note}”</div>}
        {onReason && <ReasonPicker line={line} value={reason} onChange={onReason} disabled={disabled} />}
        {!onReason && line.reason_category && (
          <div className="mt-2 text-sm">Reason: {REASON_CATEGORIES[line.reason_category] ?? line.reason_category}{line.reason_text ? ` · ${line.reason_text}` : ''}</div>
        )}
      </Card.Body>
    </Card>
  )
}

// A read-only list of lines: counted values, and expected/difference when the API sent them.
function LineList({ lines, showExpected }) {
  return (
    <Card>
      {lines.map((l) => (
        <div key={l.item_id} className="flex items-center justify-between gap-3 border-t border-line px-4 py-2 text-sm first:border-t-0">
          <div className="min-w-0">
            <div className="truncate">{l.item_name}</div>
            <div className="text-xs text-muted">{categoryName(l.category)}</div>
          </div>
          <div className="shrink-0 text-right">
            {isCounted(l) ? `${fmtQty(l.counted_quantity)} ${l.unit ?? ''}` : 'Not counted'}
            {showExpected && l.expected_quantity !== undefined && (
              <div className="text-xs text-muted">expected {fmtQty(l.expected_quantity)}</div>
            )}
          </div>
        </div>
      ))}
    </Card>
  )
}

// A submitted, approved or void count, or an open one you may not count: what the viewer is allowed to see.
export default function CountReview({ propertyId, count, lines, readOnly, onReload, onChanged }) {
  const { user, can } = useAuth()
  const canApprove = can(P.INVENTORY_COUNT_APPROVE)
  const st = COUNT_STATUS[count.status] ?? { label: count.status, bg: 'secondary' }
  const showExpected = lines.some((l) => l.expected_quantity !== undefined)
  const variances = useMemo(() => lines.filter(hasDifference), [lines])
  const matches = useMemo(() => lines.filter((l) => !hasDifference(l)), [lines])
  const [reasons, setReasons] = useState({})
  const [showMatches, setShowMatches] = useState(false)
  const [showHistory, setShowHistory] = useState(false)
  const [reject, setReject] = useState(false)
  const [voiding, setVoiding] = useState(false)

  const reviewing = count.status === 'submitted' && canApprove
  const mine = touchedBy(count, lines, user?.id)
  const selfApproval = mine && count.approval_required === false
  const blocked = mine && count.approval_required !== false
  const missing = variances.filter((l) => !reasonDone(reasons[l.item_id])).length

  const { run: approve, busy, err, setErr } = useSubmit(async () => {
    const body = variances.map((l) => {
      const r = reasons[l.item_id]
      return r.category === 'other' ? { item_id: l.item_id, category: r.category, text: r.text.trim() } : { item_id: l.item_id, category: r.category }
    })
    const res = await approveStockCount(count, body)
    onChanged(res)
    return variances.length
  }, { notice: COUNT_NOTICES.approved })

  const selfApproved = count.status === 'approved' && count.decided_by && touchedBy(count, lines, count.decided_by.id)

  return (
    <div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <h2 className="mb-0 text-xl font-bold">{scopeText(count)}</h2>
        <Badge bg={st.bg}>{st.label}</Badge>
        {selfApproved && <Badge bg="warning">Self-approved</Badge>}
      </div>
      <p className="mb-3 text-sm text-muted">
        {lines.length} items · started by {count.started_by?.name ?? '—'} {fmtWhen(count.started_at)}
        {count.submitted_at ? ` · submitted ${fmtWhen(count.submitted_at)}${count.submitted_by ? ` by ${count.submitted_by.name}` : ''}` : ''}
        {count.decided_at ? ` · ${count.status === 'void' ? 'voided' : 'approved'} ${fmtWhen(count.decided_at)}${count.decided_by ? ` by ${count.decided_by.name}` : ''}` : ''}
      </p>
      {count.note && <p className="mb-3 text-sm">{count.note}</p>}
      {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}

      {count.status === 'open' && (
        <Alert variant="info">
          Counting is in progress: {count.lines_counted ?? 0} of {count.lines_total ?? lines.length} counted.
          {count.rejection_reason && <> Sent back for recounting: “{count.rejection_reason}”</>}
        </Alert>
      )}
      {count.status === 'submitted' && !reviewing && <Alert variant="info">Waiting for approval.</Alert>}

      {reviewing && (
        <>
          <p className="mb-3">
            {lines.length} items counted. {variances.length === 0 ? 'Nothing differs.' : `${variances.length} ${variances.length === 1 ? 'differs' : 'differ'}.`}
            {variances.length > 0 && <span className="text-muted"> Reasons are saved when you approve, so a half-filled list is lost if you reload.</span>}
          </p>
          {blocked && <Alert variant="warning">Another person has to approve this count: you counted it.</Alert>}
          {selfApproval && (
            <Alert variant="warning">Approval by someone else is switched off for this property. This will be recorded as self-approved.</Alert>
          )}
          {err && (
            <Alert variant="danger">
              {err}
              <div className="mt-2"><Button size="sm" variant="outline-secondary" onClick={() => { setErr(null); onReload() }}>Reload the count</Button></div>
            </Alert>
          )}
          {variances.map((l) => (
            <VarianceCard key={l.item_id} line={l} reason={reasons[l.item_id]} disabled={busy || blocked}
              onReason={blocked ? null : (r) => setReasons((s) => ({ ...s, [l.item_id]: r }))} />
          ))}
          <div className="mb-3 flex flex-wrap items-center gap-2">
            {!blocked && (
              <Button busy={busy} busyText="Approving…" disabled={readOnly || missing > 0 || lines.some((l) => !isCounted(l))} onClick={approve}>
                {selfApproval ? 'Approve my own count' : 'Approve'}
              </Button>
            )}
            {missing > 0 && !blocked && <span className="text-sm text-muted">{missing} {missing === 1 ? 'reason' : 'reasons'} needed</span>}
            <Button variant="outline-secondary" disabled={readOnly || busy} onClick={() => setReject(true)}>Reject</Button>
            <Button variant="outline-danger" disabled={readOnly || busy} onClick={() => setVoiding(true)}>Void</Button>
          </div>
        </>
      )}

      {!reviewing && count.status === 'approved' && variances.length > 0 && variances.map((l) => (
        <VarianceCard key={l.item_id} line={l} />
      ))}
      {count.status === 'open' && canApprove && !readOnly && (
        <div className="mb-3"><Button variant="outline-danger" onClick={() => setVoiding(true)}>Void this count</Button></div>
      )}

      {(reviewing || count.status === 'approved') && matches.length > 0 && showExpected && (
        <div className="mb-3">
          <Button size="sm" variant="outline-secondary" onClick={() => setShowMatches((s) => !s)}>
            {showMatches ? 'Hide' : 'Show'} {matches.length} that match
          </Button>
          {showMatches && <div className="mt-2"><LineList lines={matches} showExpected /></div>}
        </div>
      )}
      {!(reviewing || count.status === 'approved') && lines.length > 0 && (
        <div className="mb-3"><LineList lines={lines} showExpected={showExpected} /></div>
      )}
      {!reviewing && count.status === 'approved' && !showExpected && <div className="mb-3"><LineList lines={lines} /></div>}

      {can(P.INVENTORY_COUNT_VIEW_HISTORY) && (
        <div className="mt-4">
          <Button size="sm" variant="outline-secondary" onClick={() => setShowHistory((s) => !s)}>{showHistory ? 'Hide history' : 'History'}</Button>
          {showHistory && <div className="mt-2"><History id={count.id} propertyId={propertyId} version={count.version} /></div>}
        </div>
      )}

      <ReasonModal show={reject} title="What needs recounting?" confirmLabel="Send back"
        description="The count returns to the counter with your reason; the entries stay."
        onHide={() => setReject(false)}
        onConfirm={async (reason) => {
          const res = await rejectStockCount(count, reason)
          setReject(false); notify(COUNT_NOTICES.rejected()); onChanged(res)
        }} />
      <ReasonModal show={voiding} title="Void this count" confirmLabel="Void"
        description="This count no longer applies. It stays on record and nothing is posted."
        onHide={() => setVoiding(false)}
        onConfirm={async (reason) => {
          const res = await voidStockCount(count, reason)
          setVoiding(false); notify(COUNT_NOTICES.voided()); onChanged(res)
        }} />
    </div>
  )
}
