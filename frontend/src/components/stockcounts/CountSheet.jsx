import { useMemo, useState } from 'react'
import { Alert, Badge, Button, Card, Form, Modal } from '../ui'
import { useAuth } from '../../context/AuthContext'
import { useSubmit } from '../../hooks/useSubmit'
import { saveCountLine, submitStockCount } from '../../api/stockCounts'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import { COUNT_NOTICES, COUNT_STALE, categoryName, fmtQty, isCounted, scopeText } from '../../utils/stockCounts'
import { P } from '../../auth/permissions'

const NUMBER = /^\d+(\.\d+)?$|^\.\d+$/

// One item. Blind: this row never reads or shows an expected quantity, even for an approver who is counting.
function LineRow({ count, line, locked, onSaved, onStale }) {
  const [val, setVal] = useState(isCounted(line) ? fmtQty(line.counted_quantity) : '')
  const [note, setNote] = useState(line.note ?? '')
  const [state, setState] = useState(isCounted(line) ? 'saved' : 'idle') // idle | saving | saved | error
  const [error, setError] = useState(null)

  const save = async (nextVal, nextNote) => {
    const text = nextVal.trim().replace(',', '.')
    if (text === '') { setError(null); return }
    if (!NUMBER.test(text)) { setState('error'); setError('Enter a number, for example 12 or 2.5.'); return }
    if (isCounted(line) && Number(text) === Number(line.counted_quantity) && (nextNote.trim() === (line.note ?? ''))) {
      setState('saved'); setError(null); return
    }
    setState('saving'); setError(null)
    try {
      const body = { counted_quantity: Number(text) }
      if (nextNote.trim()) body.note = nextNote.trim()
      const res = await saveCountLine(count, line, body)
      setState('saved')
      onSaved(res.line)
    } catch (ex) {
      if (ex?.response?.status === 409) {
        notify({ kind: 'error', text: COUNT_STALE })
        onStale()
        return
      }
      const e = describeError(ex, 'Could not save this line.')
      setState('error'); setError(e.message)
    }
  }

  const none = () => { setVal('0'); save('0', note) }
  const counted = state === 'saved' || state === 'saving'
  return (
    <div id={`line-${line.item_id}`} className="border-t border-line px-4 py-3 first:border-t-0">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <div className="font-medium">{line.item_name}{line.item_deleted && <span className="ml-2 text-xs text-muted">(deleted)</span>}</div>
          <div className="text-sm text-muted">
            {line.unit}{line.tracking_type === 'reusable' ? ' · On the shelf' : ''}
          </div>
        </div>
        <span className="shrink-0 text-xs text-muted" aria-live="polite">
          {state === 'saving' ? 'Saving…' : counted ? 'Saved ✓' : 'Not counted'}
        </span>
      </div>
      <div className="mt-2 flex flex-wrap items-center gap-2">
        <Form.Control
          id={`count-${line.item_id}`}
          aria-label={`Counted ${line.item_name}`}
          inputMode="decimal"
          autoComplete="off"
          className="!w-32 !text-lg"
          value={val}
          disabled={locked}
          onChange={(e) => { setVal(e.target.value); if (state !== 'saving') setState(isCounted(line) ? 'saved' : 'idle') }}
          onBlur={() => save(val, note)}
          onKeyDown={(e) => { if (e.key === 'Enter') e.currentTarget.blur() }}
        />
        <Button variant="outline-secondary" disabled={locked || state === 'saving'} onClick={none}>None on shelf</Button>
      </div>
      {(counted || note) && (
        <Form.Control
          aria-label={`Note for ${line.item_name}`}
          size="sm"
          className="mt-2"
          placeholder="Note (optional)"
          maxLength={200}
          value={note}
          disabled={locked}
          onChange={(e) => setNote(e.target.value)}
          onBlur={() => save(val, note)}
        />
      )}
      {error && <div className="mt-1 text-sm text-danger" role="alert">{error}</div>}
    </div>
  )
}

function SubmitDialog({ show, count, selfApproval, onHide, onDone }) {
  const { run, busy, err, setErr } = useSubmit(async () => {
    const res = await submitStockCount(count)
    onDone(res)
    return res
  }, { notice: COUNT_NOTICES.submitted })
  const close = () => { if (!busy) { setErr(null); onHide() } }
  return (
    <Modal show={show} onHide={close} locked={busy}>
      <Modal.Header closeButton><Modal.Title>Submit for approval</Modal.Title></Modal.Header>
      <Modal.Body>
        {err && <Alert variant="danger">{err}</Alert>}
        <p className="mb-2">Editing stops once this is submitted.</p>
        <p className="mb-0 text-muted">
          {selfApproval
            ? 'Approval by someone else is switched off for this property. If you approve this count yourself, it is recorded as self-approved.'
            : 'You will not be able to approve this count yourself.'}
        </p>
      </Modal.Body>
      <Modal.Footer>
        <Button variant="secondary" onClick={close} disabled={busy}>Back</Button>
        <Button busy={busy} busyText="Submitting…" onClick={run}>Submit</Button>
      </Modal.Footer>
    </Modal>
  )
}

// The counting sheet (375 px first). Counts save as you go; nothing here shows what the system expects.
export default function CountSheet({ count, lines: initial, readOnly, onReload, onChanged }) {
  const { can } = useAuth()
  const [lines, setLines] = useState(initial)
  const [q, setQ] = useState('')
  const [filter, setFilter] = useState('all') // all | todo | done
  const [collapsed, setCollapsed] = useState(() => new Set())
  const [confirm, setConfirm] = useState(false)

  const total = lines.length
  const done = lines.filter(isCounted).length
  const canSubmit = can(P.INVENTORY_COUNT_SUBMIT) && !readOnly && total > 0 && done === total

  const groups = useMemo(() => {
    const needle = q.trim().toLowerCase()
    const out = new Map()
    for (const l of lines) {
      if (needle && !(l.item_name ?? '').toLowerCase().includes(needle)) continue
      if (filter === 'todo' && isCounted(l)) continue
      if (filter === 'done' && !isCounted(l)) continue
      const k = categoryName(l.category)
      if (!out.has(k)) out.set(k, [])
      out.get(k).push(l)
    }
    return [...out.entries()]
  }, [lines, q, filter])

  const saved = (line) => setLines((ls) => ls.map((l) => (l.item_id === line.item_id ? { ...l, ...line } : l)))
  const nextTodo = () => {
    const l = lines.find((x) => !isCounted(x))
    if (!l) return
    setCollapsed((s) => { const n = new Set(s); n.delete(categoryName(l.category)); return n })
    setFilter('all'); setQ('')
    setTimeout(() => {
      const el = document.getElementById(`count-${l.item_id}`)
      el?.scrollIntoView({ block: 'center' })
      el?.focus()
    }, 0)
  }
  const toggle = (k) => setCollapsed((s) => { const n = new Set(s); if (n.has(k)) n.delete(k); else n.add(k); return n })

  return (
    <div>
      <div className="mb-3">
        <h2 className="mb-1 text-xl font-bold">Counting: {scopeText(count)}</h2>
        {count.note && <p className="mb-1 text-sm text-muted">{count.note}</p>}
      </div>
      {count.rejection_reason && (
        <Alert variant="warning">Sent back for recounting: “{count.rejection_reason}”</Alert>
      )}
      {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}
      <div className="mb-3">
        <div className="mb-1 flex justify-between text-sm"><span>{done} of {total} counted</span></div>
        <div className="h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" aria-valuemin={0} aria-valuemax={total} aria-valuenow={done}>
          <div className="h-full bg-accent" style={{ width: total ? `${(done / total) * 100}%` : '0%' }} />
        </div>
      </div>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <Form.Control aria-label="Search items" placeholder="Search items" value={q} onChange={(e) => setQ(e.target.value)} className="!w-full sm:!w-56" />
        {[['all', 'All'], ['todo', 'Not counted'], ['done', 'Counted']].map(([k, l]) => (
          <Button key={k} size="sm" variant={filter === k ? 'secondary' : 'outline-secondary'} onClick={() => setFilter(k)}>{l}</Button>
        ))}
        <Button size="sm" variant="outline-secondary" disabled={done === total} onClick={nextTodo}>Next not counted</Button>
      </div>

      {groups.length === 0 && <p className="text-muted">Nothing matches.</p>}
      {groups.map(([cat, rows]) => (
        <Card key={cat} className="mb-3">
          <button type="button" className="flex w-full items-center justify-between px-4 py-3 text-left" aria-expanded={!collapsed.has(cat)} onClick={() => toggle(cat)}>
            <span className="font-semibold">{cat}</span>
            <Badge bg="secondary">{rows.filter(isCounted).length} / {rows.length}</Badge>
          </button>
          {!collapsed.has(cat) && rows.map((l) => (
            <LineRow key={l.item_id} count={count} line={l} locked={readOnly} onSaved={saved} onStale={onReload} />
          ))}
        </Card>
      ))}

      <div className="mt-4 flex flex-wrap items-center gap-3">
        {can(P.INVENTORY_COUNT_SUBMIT) && (
          <Button disabled={!canSubmit} onClick={() => setConfirm(true)}>Submit for approval</Button>
        )}
        {done < total && <span className="text-sm text-muted">{total - done} not counted yet. Enter 0 for an item that is not there.</span>}
      </div>
      <SubmitDialog show={confirm} count={count} selfApproval={count.approval_required === false}
        onHide={() => setConfirm(false)} onDone={(res) => { setConfirm(false); onChanged(res) }} />
    </div>
  )
}
