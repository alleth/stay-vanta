import { useEffect, useState } from 'react'
import { Alert, Button, Form, Modal } from '../ui'
import { useSubmit } from '../../hooks/useSubmit'
import { listStaff } from '../../api/staff'
import { addTimeEntry, correctTimeEntry, timeEntry } from '../../api/time'
import { formatDay, hotelParts, hotelToIso } from '../../utils/hotelTime'
import { TIME_NOTICES } from '../../utils/timeNotices'
import { useAuth } from '../../context/AuthContext'

const MIN_REASON = 5
const DAY_MS = 86400000
const STALE = 'Someone else changed this shift. Reload to see it.'
const addDay = (ymd) => new Date(Date.parse(`${ymd}T00:00:00Z`) + DAY_MS).toISOString().slice(0, 10)

// A break is typed as clock times only; it belongs to the shift's first day, and a time
// earlier than the one before it is the next day (a break after midnight on a night shift).
function breakIsos(inIso, list, tz) {
  let ref = inIso
  let date = hotelParts(inIso, tz).date
  const place = (time) => {
    let iso = hotelToIso(date, time, tz)
    if (iso < ref) { date = addDay(date); iso = hotelToIso(date, time, tz) }
    ref = iso
    return iso
  }
  return list.map((b) => ({ ...b, startIso: b.start ? place(b.start) : null, endIso: b.end ? place(b.end) : null }))
}

function PartsInput({ label, value, onChange, disabled }) {
  return (
    <Form.Group className="mb-3">
      <Form.Label>{label}</Form.Label>
      <div className="grid grid-cols-2 gap-2">
        <Form.Control type="date" required disabled={disabled} aria-label={`${label} date`} value={value.date}
          onChange={(e) => onChange({ ...value, date: e.target.value })} />
        <Form.Control type="time" required disabled={disabled} aria-label={`${label} time`} value={value.time}
          onChange={(e) => onChange({ ...value, time: e.target.value })} />
      </div>
    </Form.Group>
  )
}

function ReasonField({ value, onChange }) {
  return (
    <Form.Group className="mb-3">
      <Form.Label>Reason</Form.Label>
      <Form.Control as="textarea" rows={2} maxLength={500} required minLength={MIN_REASON} value={value}
        onChange={(e) => onChange(e.target.value)} placeholder="Why is this being changed? The person sees it." />
      <p className="mt-1 mb-0 text-xs text-muted">Saved with the change. The person it is about can read it, with your name.</p>
    </Form.Group>
  )
}

// Add a missed shift, or correct one (`entry` given). Only the fields you changed are sent.
export function ShiftFormModal({ entry = null, tz, propertyId, onHide, onDone }) {
  const { user } = useAuth()
  const editing = !!entry
  const [base, setBase] = useState(entry)
  const [people, setPeople] = useState(null)
  const [person, setPerson] = useState('')
  const [from, setFrom] = useState(() => hotelParts(entry?.clocked_in_at, tz))
  const [to, setTo] = useState(() => hotelParts(entry?.clocked_out_at, tz))
  const [breaks, setBreaks] = useState(() => (entry?.breaks ?? []).filter((b) => !b.voided).map((b) => ({
    key: `b${b.id}`, id: b.id, orig: b, start: hotelParts(b.started_at, tz).time, end: b.ended_at ? hotelParts(b.ended_at, tz).time : '', gone: false,
  })))
  const [reason, setReason] = useState('')
  const [local, setLocal] = useState(null)
  const [stale, setStale] = useState(false)
  const [next, setNext] = useState(1)

  useEffect(() => {
    if (editing) return undefined
    let active = true
    listStaff(propertyId).then((u) => { if (active) setPeople(u.filter((x) => x.id !== user?.id)) }).catch(() => { if (active) setPeople([]) })
    return () => { active = false }
  }, [editing, propertyId, user?.id])

  const isOpen = editing && base.status === 'open'

  const { run, busy, err, setErr } = useSubmit(async () => {
    setLocal(null)
    const problem = check()
    if (problem) { setLocal(problem); throw new Error(problem) }
    let saved
    try {
      saved = editing ? await correctTimeEntry(base.id, buildPatch()) : await addTimeEntry(buildAdd(), propertyId)
    } catch (ex) {
      if (ex?.response?.status === 409) setStale(true)
      throw ex
    }
    onDone()
    onHide()
    return saved
  }, { notice: (e) => (editing ? TIME_NOTICES.shiftCorrected(e) : TIME_NOTICES.shiftAdded(e)) })

  const resolved = () => {
    const inIso = hotelToIso(from.date, from.time, tz)
    const outIso = !isOpen && to.date && to.time ? hotelToIso(to.date, to.time, tz) : null
    return { inIso, outIso, list: breakIsos(inIso, breaks.filter((b) => !b.gone), tz) }
  }

  function check() {
    if (!editing && !person) return 'Choose the person.'
    if (!from.date || !from.time) return 'Enter when the shift started.'
    const { inIso, outIso, list } = resolved()
    const now = new Date().toISOString()
    if (inIso > now) return 'The shift can’t start in the future.'
    if (!isOpen) {
      if (!outIso) return 'Enter when the shift ended.'
      if (outIso <= inIso) return 'The shift has to end after it starts.'
      if (outIso > now) return 'The shift can’t end in the future.'
      if (Date.parse(outIso) - Date.parse(inIso) > DAY_MS) return 'A shift can’t be longer than 24 hours.'
    }
    for (const b of list) {
      if (!b.startIso) return 'Each break needs a start.'
      if (!b.endIso && !(b.orig && !b.orig.ended_at)) return 'Each break needs an end.'
      if (b.endIso && b.endIso <= b.startIso) return 'A break has to end after it starts.'
      if (b.startIso < inIso || (outIso && (b.endIso ?? b.startIso) > outIso)) return 'Breaks have to fall inside the shift.'
    }
    if (editing && Object.keys(diff()).length === 0) return 'Nothing changed.'
    if (reason.trim().length < MIN_REASON) return 'Give a reason (at least 5 characters).'
    return null
  }

  const same = (iso, orig) => {
    const a = hotelParts(iso, tz)
    const b = hotelParts(orig, tz)
    return a.date === b.date && a.time === b.time
  }

  function diff() {
    const { inIso, outIso, list } = resolved()
    const out = {}
    if (!same(inIso, base.clocked_in_at)) out.clocked_in_at = inIso
    if (!isOpen && outIso && !same(outIso, base.clocked_out_at)) out.clocked_out_at = outIso
    const changes = []
    for (const b of breaks.filter((x) => x.gone && x.id)) changes.push({ id: b.id, void: true })
    for (const b of list) {
      if (!b.id) { changes.push({ started_at: b.startIso, ended_at: b.endIso }); continue }
      const c = { id: b.id }
      if (!same(b.startIso, b.orig.started_at)) c.started_at = b.startIso
      if (b.endIso && (!b.orig.ended_at || !same(b.endIso, b.orig.ended_at))) c.ended_at = b.endIso
      if (Object.keys(c).length > 1) changes.push(c)
    }
    if (changes.length) out.breaks = changes
    return out
  }

  const buildPatch = () => ({ ...diff(), reason: reason.trim(), version: base.version })

  function buildAdd() {
    const { inIso, outIso, list } = resolved()
    const body = { user_id: Number(person), clocked_in_at: inIso, clocked_out_at: outIso, reason: reason.trim() }
    if (list.length) body.breaks = list.map((b) => ({ started_at: b.startIso, ended_at: b.endIso }))
    return body
  }

  const reload = () => timeEntry(base.id, propertyId).then((fresh) => { setBase(fresh); setStale(false); setErr(null) })
    .catch(() => {})

  const editBreak = (key, patch) => setBreaks((list) => list.map((b) => (b.key === key ? { ...b, ...patch } : b)))
  const shown = breaks.filter((b) => !b.gone)

  return (
    <Modal show onHide={() => !busy && onHide()} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton>
          <Modal.Title>{editing ? `Correct shift: ${base.user_name}, ${formatDay(base.business_date)}` : 'Add missed shift'}</Modal.Title>
        </Modal.Header>
        <Modal.Body className="max-h-[70vh] overflow-y-auto">
          {(local || err) && (
            <Alert variant="danger">{local ?? err}</Alert>
          )}
          {stale && (
            <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
              <span>{STALE}</span>
              <Button size="sm" variant="outline-secondary" type="button" onClick={reload}>Reload</Button>
            </div>
          )}
          {!editing && (
            <Form.Group className="mb-3">
              <Form.Label>Person</Form.Label>
              <Form.Select required value={person} onChange={(e) => setPerson(e.target.value)} disabled={!people}>
                <option value="">{people ? 'Choose a person' : 'Loading…'}</option>
                {(people ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </Form.Select>
            </Form.Group>
          )}
          <p className="mb-3 text-xs text-muted">Times are in the hotel’s time.</p>
          <PartsInput label="Clock in" value={from} onChange={setFrom} />
          {isOpen
            ? <p className="mb-3 text-sm text-muted">This shift is still open. To end it, use Close open shift.</p>
            : <PartsInput label="Clock out" value={to} onChange={setTo} />}
          <div className="mb-3">
            <div className="mb-1 text-sm font-medium">Breaks</div>
            {shown.length === 0 && <p className="mb-2 text-sm text-muted">No breaks.</p>}
            {shown.map((b) => (
              <div key={b.key} className="mb-2 grid grid-cols-[1fr_1fr_auto] items-center gap-2">
                <Form.Control className="min-w-0" type="time" required aria-label="Break start" value={b.start} onChange={(e) => editBreak(b.key, { start: e.target.value })} />
                <Form.Control className="min-w-0" type="time" aria-label="Break end" required={!(b.orig && !b.orig.ended_at)} value={b.end}
                  onChange={(e) => editBreak(b.key, { end: e.target.value })} />
                <Button size="sm" variant="outline-secondary" type="button" aria-label="Remove break"
                  onClick={() => (b.id ? editBreak(b.key, { gone: true }) : setBreaks((l) => l.filter((x) => x.key !== b.key)))}>Remove</Button>
              </div>
            ))}
            <Button size="sm" variant="outline-secondary" type="button"
              onClick={() => { setBreaks((l) => [...l, { key: `n${next}`, id: null, start: '', end: '', gone: false }]); setNext(next + 1) }}>
              Add break
            </Button>
          </div>
          <ReasonField value={reason} onChange={setReason} />
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" type="button" disabled={busy} onClick={onHide}>Cancel</Button>
          <Button type="submit" busy={busy} busyText="Saving…">{editing ? 'Save correction' : 'Add shift'}</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

// Close a forgotten open shift: one clock-out time and a reason, nothing else is sent.
// Still allowed in a read-only subscription.
export function CloseShiftModal({ entry, tz, propertyId, onHide, onDone }) {
  const [base, setBase] = useState(entry)
  const [to, setTo] = useState({ date: hotelParts(entry.clocked_in_at, tz).date, time: '' })
  const [reason, setReason] = useState('')
  const [local, setLocal] = useState(null)
  const [stale, setStale] = useState(false)

  const { run, busy, err, setErr } = useSubmit(async () => {
    setLocal(null)
    const iso = to.date && to.time ? hotelToIso(to.date, to.time, tz) : null
    let problem = null
    if (!iso) problem = 'Enter when the shift ended.'
    else if (iso <= base.clocked_in_at) problem = 'The shift has to end after it started.'
    else if (iso > new Date().toISOString()) problem = 'The shift can’t end in the future.'
    else if (Date.parse(iso) - Date.parse(base.clocked_in_at) > DAY_MS) problem = 'A shift can’t be longer than 24 hours.'
    else if (reason.trim().length < MIN_REASON) problem = 'Give a reason (at least 5 characters).'
    if (problem) { setLocal(problem); throw new Error(problem) }
    let saved
    try {
      saved = await correctTimeEntry(base.id, { clocked_out_at: iso, reason: reason.trim(), version: base.version })
    } catch (ex) {
      if (ex?.response?.status === 409) setStale(true)
      throw ex
    }
    onDone()
    onHide()
    return saved
  }, { notice: (e) => TIME_NOTICES.shiftClosed(e) })

  const reload = () => timeEntry(base.id, propertyId).then((fresh) => { setBase(fresh); setStale(false); setErr(null) }).catch(() => {})

  return (
    <Modal show onHide={() => !busy && onHide()} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Close open shift</Modal.Title></Modal.Header>
        <Modal.Body>
          {(local || err) && <Alert variant="danger">{local ?? err}</Alert>}
          {stale && (
            <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
              <span>{STALE}</span>
              <Button size="sm" variant="outline-secondary" type="button" onClick={reload}>Reload</Button>
            </div>
          )}
          <dl className="mb-3 grid grid-cols-2 gap-y-1 text-sm">
            <dt className="text-muted">Person</dt><dd>{base.user_name}</dd>
            <dt className="text-muted">Clocked in</dt>
            <dd>{formatDay(hotelParts(base.clocked_in_at, tz).date)}, {hotelParts(base.clocked_in_at, tz).time}</dd>
          </dl>
          <PartsInput label="Clock out (hotel time)" value={to} onChange={setTo} />
          <p className="mb-3 text-xs text-muted">A break still open ends at the same time.</p>
          <ReasonField value={reason} onChange={setReason} />
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" type="button" disabled={busy} onClick={onHide}>Cancel</Button>
          <Button type="submit" busy={busy} busyText="Closing…">Close shift</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}
