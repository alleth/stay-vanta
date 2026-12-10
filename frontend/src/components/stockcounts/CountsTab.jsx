import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Card, Form, Modal } from '../ui'
import { SkeletonCards } from '../Skeleton'
import CountSheet from './CountSheet'
import CountReview from './CountReview'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import { useSubmit } from '../../hooks/useSubmit'
import { listCategories } from '../../api/inventory'
import { stockCounts, stockCount, startStockCount } from '../../api/stockCounts'
import { describeError } from '../../utils/apiError'
import { COUNT_CHIPS, COUNT_NOTICES, COUNT_STATUS, scopeText } from '../../utils/stockCounts'

const fmtWhen = (s) => (s ? new Date(s).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')
const fmtDay = (s) => (s ? new Date(s).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : '')


function StartDialog({ show, propertyId, onHide, onStarted }) {
  const [categories, setCategories] = useState([])
  const [scope, setScope] = useState('')
  const [note, setNote] = useState('')
  useEffect(() => {
    if (!show) return undefined
    let active = true
    listCategories(propertyId).then((c) => { if (active) setCategories(c) }).catch(() => {})
    return () => { active = false }
  }, [show, propertyId])
  const { run, busy, err, setErr } = useSubmit(async () => {
    const body = {}
    if (scope) body.scope_category_id = Number(scope)
    if (note.trim()) body.note = note.trim()
    const data = await startStockCount(body, propertyId)
    setScope(''); setNote('')
    onStarted(data.count)
    return data
  }, { notice: COUNT_NOTICES.started })
  const close = () => { if (!busy) { setErr(null); onHide() } }
  return (
    <Modal show={show} onHide={close} locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Start a count</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <Form.Group className="mb-3">
            <Form.Label htmlFor="count-scope">What to count</Form.Label>
            <Form.Select id="count-scope" value={scope} onChange={(e) => setScope(e.target.value)}>
              <option value="">Whole property</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Form.Select>
            <Form.Text>A category includes its sub-categories.</Form.Text>
          </Form.Group>
          <Form.Group>
            <Form.Label htmlFor="count-note">Note (optional)</Form.Label>
            <Form.Control id="count-note" maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />
          </Form.Group>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={close} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Starting…">Start</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

function CountCard({ count, onOpen, canApprove }) {
  const st = COUNT_STATUS[count.status] ?? { label: count.status, bg: 'secondary' }
  let progress = ''
  if (count.status === 'open') progress = `${count.lines_counted ?? 0} of ${count.lines_total ?? 0} counted`
  else if (count.status === 'submitted') progress = 'Waiting for approval'
  else if (count.status === 'approved' && count.differences !== undefined) {
    progress = `${count.differences} ${Number(count.differences) === 1 ? 'difference' : 'differences'}`
  }
  return (
    <Card>
      <Card.Body>
        <div className="flex items-start justify-between gap-2">
          <div className="min-w-0">
            <div className="truncate text-lg font-bold leading-tight">{scopeText(count)}</div>
            <div className="mt-1 text-sm text-muted">
              Started by {count.started_by?.name ?? '—'} · {fmtWhen(count.started_at)}
            </div>
          </div>
          <div className="flex shrink-0 flex-wrap justify-end gap-1">
            <Badge bg={st.bg}>{st.label}</Badge>
          </div>
        </div>
        {progress && <div className="mt-2 text-sm">{progress}</div>}
        {count.status === 'approved' && count.decided_by && (
          <div className="mt-1 text-sm text-muted">Approved by {count.decided_by.name} · {fmtWhen(count.decided_at)}</div>
        )}
        <div className="mt-3">
          <Button size="sm" variant="outline-secondary" onClick={() => onOpen(count)}>
            {count.status === 'submitted' && canApprove ? 'Review' : 'Open'}
          </Button>
        </div>
      </Card.Body>
    </Card>
  )
}

// Inventory → Counts. The list of counts, starting one, the counting sheet (blind) and the approver's review.
export default function CountsTab({ propertyId, initialId = null }) {
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const canStart = can(P.INVENTORY_COUNT_START)
  const canApprove = can(P.INVENTORY_COUNT_APPROVE)
  const [status, setStatus] = useState('all')
  const [data, setData] = useState(null)
  const [error, setError] = useState(null)
  const [dialog, setDialog] = useState(false)
  const [current, setCurrent] = useState(initialId ? { id: initialId } : null)

  const load = useCallback(async () => {
    try {
      setData(await stockCounts(propertyId, { status }))
      setError(null)
    } catch (ex) {
      setError(describeError(ex, 'Could not load the counts.'))
    }
  }, [propertyId, status])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    load()
  }, [load])

  if (current) {
    const back = () => { setCurrent(null); load() }
    return <CountScreen id={current.id} propertyId={propertyId} readOnly={readOnly} onBack={back} />
  }

  const counts = data?.counts ?? []
  const byStatus = data?.counts_by_status ?? {}
  // One open count per property: while one is open or submitted, starting another is replaced by it.
  const active = counts.find((c) => c.status === 'open' || c.status === 'submitted')

  return (
    <div>
      {error && <Alert variant="danger">{error}</Alert>}
      {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}
      {active ? (
        <Alert variant="info">
          <div className="flex flex-wrap items-center gap-2">
            <span>A count is already {active.status === 'open' ? 'open' : 'waiting for approval'} (started by {active.started_by?.name ?? '—'} on {fmtDay(active.started_at)}).</span>
            <Button size="sm" variant="outline-secondary" onClick={() => setCurrent(active)}>Open</Button>
          </div>
        </Alert>
      ) : canStart && (
        <div className="mb-4">
          <Button disabled={readOnly} onClick={() => setDialog(true)}>Start a count</Button>
        </div>
      )}
      <div className="mb-4 flex flex-wrap gap-2">
        {COUNT_CHIPS.map(([k, l]) => (
          <Button key={k} size="sm" variant={status === k ? 'secondary' : 'outline-secondary'} onClick={() => setStatus(k)}>
            {l}{k !== 'all' && byStatus[k] !== undefined ? ` (${byStatus[k]})` : ''}
          </Button>
        ))}
      </div>
      {!data && !error && <SkeletonCards count={3} />}
      {data && counts.length === 0 && <p className="text-muted">No counts yet.</p>}
      <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
        {counts.map((c) => <CountCard key={c.id} count={c} canApprove={canApprove} onOpen={setCurrent} />)}
      </div>
      <StartDialog show={dialog} propertyId={propertyId} onHide={() => setDialog(false)}
        onStarted={(c) => { setDialog(false); setCurrent(c) }} />
    </div>
  )
}

// Loads one count and picks the screen: the counter's sheet while it is open and you may count, else the review.
function CountScreen({ id, propertyId, readOnly, onBack }) {
  const { can } = useAuth()
  const [state, setState] = useState(null) // {count, lines}
  const [error, setError] = useState(null)
  const [epoch, setEpoch] = useState(0)
  const reload = useCallback(async () => {
    try {
      setState(await stockCount(id, propertyId))
      setError(null)
      setEpoch((n) => n + 1)
    } catch (ex) {
      setError(describeError(ex, 'Could not load the count.'))
    }
  }, [id, propertyId])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    reload()
  }, [reload])
  const apply = useCallback((next) => {
    if (next?.count && next?.lines) setState(next)
    else reload()
  }, [reload])

  return (
    <div>
      <Button size="sm" variant="outline-secondary" className="mb-3" onClick={onBack}>← All counts</Button>
      {error && <Alert variant="danger">{error}</Alert>}
      {!state && !error && <SkeletonCards count={2} />}
      {state && state.count.status === 'open' && can(P.INVENTORY_COUNT_START) && (
        <CountSheet key={epoch} propertyId={propertyId} count={state.count} lines={state.lines} readOnly={readOnly}
          onReload={reload} onChanged={apply} />
      )}
      {state && !(state.count.status === 'open' && can(P.INVENTORY_COUNT_START)) && (
        <CountReview propertyId={propertyId} count={state.count} lines={state.lines} readOnly={readOnly}
          onReload={reload} onChanged={apply} onBack={onBack} />
      )}
    </div>
  )
}
