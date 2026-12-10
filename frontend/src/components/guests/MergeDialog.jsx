import { useEffect, useState } from 'react'
import { Alert, Button, Card, Form, Modal } from '../ui'
import { Skeleton } from '../Skeleton'
import { useSubmit } from '../../hooks/useSubmit'
import { listGuestsPage, mergePreview, mergeGuest } from '../../api/guests'
import { describeError } from '../../utils/apiError'
import { guestFieldLabel, mergeLeavesAlone } from '../../utils/guestEvents'

const MIN_REASON = 5

const detail = (g) => [g.nationality, g.email, g.contact_number].filter(Boolean).join(' · ') || 'No contact details'

function GuestCard({ guest, label, onPick, pickLabel = 'Keep this one' }) {
  return (
    <Card>
      <Card.Body>
        {label && <div className="text-xs font-semibold uppercase tracking-[0.04em] text-muted">{label}</div>}
        <div className="font-medium">{guest.full_name}</div>
        <div className="text-sm text-muted">{detail(guest)}</div>
        {guest.address && <div className="text-sm text-muted">{guest.address}</div>}
        {onPick && <Button size="sm" className="mt-2" variant="outline-primary" onClick={() => onPick(guest)}>{pickLabel}</Button>}
      </Card.Body>
    </Card>
  )
}

// Step 1: find the record to keep. The guest you started from is the one that goes away.
function Pick({ from, propertyId, onPick }) {
  const [q, setQ] = useState('')
  const [results, setResults] = useState(null)
  const [error, setError] = useState(null)
  useEffect(() => {
    const text = q.trim()
    if (text.length < 2) return undefined
    let active = true
    const t = setTimeout(() => {
      listGuestsPage(propertyId, { q: text, limit: 8 })
        .then((d) => { if (active) { setResults((d.guests ?? []).filter((g) => g.id !== from.id)); setError(null) } })
        .catch((ex) => { if (active) setError(describeError(ex, 'Could not search guests.')) })
    }, 300)
    return () => { active = false; clearTimeout(t) }
  }, [q, propertyId, from.id])
  const shown = q.trim().length < 2 ? null : results
  return (
    <div>
      <GuestCard guest={from} label="Hiding this guest" />
      <Form.Group className="mt-3">
        <Form.Label htmlFor="merge-search">Find the record to keep</Form.Label>
        <Form.Control id="merge-search" autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Name" />
        <Form.Text>Type at least 2 letters.</Form.Text>
      </Form.Group>
      {error && <Alert variant="danger" className="mt-3">{error}</Alert>}
      {shown && shown.length === 0 && <p className="mt-3 mb-0 text-sm text-muted">No other guest matches.</p>}
      <div className="mt-3 space-y-2">
        {(shown ?? []).map((g) => <GuestCard key={g.id} guest={g} onPick={onPick} pickLabel="Keep this guest" />)}
      </div>
    </div>
  )
}

// Step 2: what would change, the choices, the reason.
function Review({ from, into, onSwap, onDone }) {
  const [preview, setPreview] = useState(null)
  const [loadError, setLoadError] = useState(null)
  const [choices, setChoices] = useState({})
  const [reason, setReason] = useState('')
  useEffect(() => {
    let active = true
    mergePreview(from.id, into.id)
      .then((p) => { if (active) { setPreview(p); setLoadError(null) } })
      .catch((ex) => { if (active) setLoadError(describeError(ex, 'Could not check this merge.')) })
    return () => { active = false }
  }, [from.id, into.id])

  const fill = Object.entries(preview?.fill ?? {})
  const conflicts = Object.entries(preview?.conflicts ?? {})
  const unresolved = conflicts.filter(([f]) => !choices[f]).length
  const nameTaken = choices.full_name === 'retired'
  const trimmed = reason.trim()

  const { run, busy, err } = useSubmit(async () => {
    const body = { into_id: into.id, reason: trimmed }
    if (conflicts.length) body.fields = choices
    const survivor = await mergeGuest(from.id, body)
    onDone(survivor)
    return { from, into }
  }, { notice: (r) => ({ kind: 'success', text: `${r.from.full_name} merged into ${r.into.full_name}` }) })

  return (
    <Form onSubmit={run}>
      <p className="mb-3"><strong>Merge {from.full_name} into {into.full_name}.</strong> {from.full_name} will be hidden from the guest list and from search. {mergeLeavesAlone(from.full_name, into.full_name)}</p>
      <div className="mb-3 grid gap-2 sm:grid-cols-2">
        <GuestCard guest={into} label="Keeping" />
        <GuestCard guest={from} label="Hiding" />
      </div>
      <Button size="sm" variant="outline-secondary" className="mb-3" disabled={busy} onClick={onSwap}>Swap</Button>
      {loadError && <Alert variant="danger">{loadError}</Alert>}
      {err && <Alert variant="danger">{err}</Alert>}
      {!preview && !loadError && <Skeleton className="h-5 w-2/3" />}
      {preview && (
        <>
          {fill.length > 0 && (
            <div className="mb-3">
              <h3 className="mb-1 text-sm font-semibold">Added to {into.full_name}</h3>
              <ul className="mb-0 list-disc pl-5 text-sm">
                {fill.map(([f, v]) => <li key={f}>{guestFieldLabel(f)}: {String(v)}</li>)}
              </ul>
            </div>
          )}
          {conflicts.length > 0 && (
            <div className="mb-3">
              <h3 className="mb-1 text-sm font-semibold">Different on both: choose which to keep</h3>
              {conflicts.map(([f, v]) => (
                <fieldset key={f} className="mb-2 rounded-lg border border-line p-3">
                  <legend className="px-1 text-sm font-medium">{guestFieldLabel(f)}</legend>
                  {[['survivor', `${into.full_name}’s: ${String(v.survivor)}`], ['retired', `${from.full_name}’s: ${String(v.retired)}`]].map(([k, label]) => (
                    <label key={k} className="flex items-start gap-2 py-1 text-sm">
                      <input type="radio" name={`conflict-${f}`} checked={choices[f] === k} onChange={() => setChoices((c) => ({ ...c, [f]: k }))} className="mt-1" />
                      <span>{label}</span>
                    </label>
                  ))}
                </fieldset>
              ))}
              {nameTaken && <p className="mb-0 text-sm text-muted">Choosing the other name renames {into.full_name}. The reason below is recorded for the rename too.</p>}
              {unresolved > 0 && <p className="mb-0 text-sm text-muted">{unresolved} {unresolved === 1 ? 'difference' : 'differences'} to choose.</p>}
            </div>
          )}
          {fill.length === 0 && conflicts.length === 0 && <p className="mb-3 text-sm text-muted">Every detail already matches.</p>}
          <Form.Group>
            <Form.Label htmlFor="merge-reason">Reason</Form.Label>
            <Form.Control id="merge-reason" as="textarea" rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. Same person entered twice at the desk" />
            <Form.Text>Saved with this action and can’t be edited later.</Form.Text>
          </Form.Group>
        </>
      )}
      <div className="mt-4 flex justify-end gap-2">
        <Button type="submit" busy={busy} busyText="Merging…" disabled={!preview || unresolved > 0 || trimmed.length < MIN_REASON}>Merge</Button>
      </div>
    </Form>
  )
}

/**
 * Merge two guests (A7). `from` goes away, `into` is kept. `into` may be given (the duplicates finder) or chosen
 * in step 1. Nothing is moved: the server only marks `from` (backend/API.md "Guest merge").
 */
export default function MergeDialog({ propertyId, from: startFrom, into: startInto = null, onClose, onMerged }) {
  const [from, setFrom] = useState(startFrom)
  const [into, setInto] = useState(startInto)
  const swap = () => { setFrom(into); setInto(from) }
  return (
    <Modal show onHide={onClose} centered scrollable>
      <Modal.Header closeButton><Modal.Title>Merge guests</Modal.Title></Modal.Header>
      <Modal.Body>
        {!into
          ? <Pick from={from} propertyId={propertyId} onPick={setInto} />
          : <Review key={`${from.id}-${into.id}`} from={from} into={into} onSwap={swap} onDone={(s) => onMerged(s)} />}
      </Modal.Body>
      <Modal.Footer>
        {into && !startInto && <Button variant="secondary" onClick={() => setInto(null)}>Back</Button>}
        <Button variant="secondary" onClick={onClose}>Close</Button>
      </Modal.Footer>
    </Modal>
  )
}
