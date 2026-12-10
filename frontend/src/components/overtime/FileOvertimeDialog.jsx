import { useEffect, useRef, useState } from 'react'
import { Alert, Button, Form, Modal } from '../ui'
import { useSubmit } from '../../hooks/useSubmit'
import { fileOvertime, fileOvertimeOnBehalf, overtimeDay } from '../../api/overtime'
import { listStaff } from '../../api/staff'
import { useAuth } from '../../context/AuthContext'
import { describeError } from '../../utils/apiError'
import { formatDay } from '../../utils/hotelTime'
import { OT_WORDS, hoursText, isQuarter } from '../../utils/overtime'

const addDays = (ymd, n) => new Date(Date.parse(`${ymd}T00:00:00Z`) + n * 86400000).toISOString().slice(0, 10)

// File overtime for yourself (OT2). The window, today's date and the approval switch come from
// GET /overtime/day (hotel time, never the device clock). `prefill` carries a declined request to file again.
export default function FileOvertimeDialog({ propertyId, seed, onBehalf = false, prefill = null, onHide, onDone, onOpen }) {
  const [day, setDay] = useState(prefill?.work_date ?? seed)
  const [info, setInfo] = useState(null)
  const [loadErr, setLoadErr] = useState(null)
  const [hours, setHours] = useState(prefill ? String(prefill.hours) : '')
  const [kind, setKind] = useState(prefill?.kind ?? 'worked')
  const [note, setNote] = useState(prefill?.note ?? '')
  const [dupe, setDupe] = useState(null)
  const synced = useRef(false)
  const { user } = useAuth()
  const [people, setPeople] = useState(null)
  const [person, setPerson] = useState('')
  const [reason, setReason] = useState('')
  useEffect(() => {
    if (!onBehalf) return undefined
    let live = true
    listStaff(propertyId).then((u) => { if (live) setPeople(u.filter((x) => x.id !== user?.id)) }).catch(() => { if (live) setPeople([]) })
    return () => { live = false }
  }, [onBehalf, propertyId, user?.id])

  // First read (no date: the server answers with today) then each date change.
  useEffect(() => {
    let live = true
    // On someone's behalf nothing is looked up until a person is chosen (the lookup is theirs, not the filer's).
    if (!day || (onBehalf && !person)) return undefined
    const key = `${day}|${person}`
    overtimeDay(propertyId, day, onBehalf && person ? Number(person) : undefined)
      .then((d) => {
        if (!live) return
        setInfo({ ...d, key })
        setLoadErr(null)
        // The server's hotel date is the truth: fix a seed taken from the device.
        if (!prefill && !synced.current && day !== d.today) { synced.current = true; setDay(d.today) }
        synced.current = true
      })
      .catch((ex) => { if (live) setLoadErr(describeError(ex, 'Could not load this day.')) })
    return () => { live = false }
  }, [propertyId, day, prefill, onBehalf, person])

  const today = info?.today
  const planned = kind === 'planned'
  const min = info?.earliest_date
  const max = today ? (planned ? addDays(today, 1) : today) : undefined
  const canPlan = today && day >= today && day <= addDays(today, 1)
  // Only an answer for this exact day and person counts: a slower old one is ignored.
  const fresh = info?.key === `${day}|${person}`
  const locked = fresh && !!info?.period_locked
  const about = fresh
  const already = about ? (info?.filed ?? null) : null

  const { run, busy, err, setErr } = useSubmit(async () => {
    setDupe(null)
    try {
      const body = {
        work_date: day, hours: Number(hours), kind,
        ...(note.trim() ? { note: note.trim() } : {}),
        ...(prefill ? { refiled_from_id: prefill.id } : {}),
      }
      const row = onBehalf
        ? await fileOvertimeOnBehalf({ ...body, staff_id: Number(person), reason: reason.trim() })
        : await fileOvertime(body)
      onDone?.(row)
      onHide()
      return row
    } catch (ex) {
      if (ex?.response?.status === 409 && ex.response.data?.existing_id) setDupe(ex.response.data.existing_id)
      throw ex
    }
  }, { notice: OT_WORDS.notice })

  const onSubmit = async (e) => {
    e.preventDefault()
    setErr(null)
    if (onBehalf && !person) { setErr('Choose who this is for.'); return }
    if (onBehalf && reason.trim().length < 5) { setErr('Give a reason (at least 5 characters).'); return }
    if (!isQuarter(hours)) { setErr(OT_WORDS.quarters); return }
    await run()
  }

  return (
    <Modal show onHide={() => !busy && onHide()} centered scrollable locked={busy}>
      <Form onSubmit={onSubmit}>
        <Modal.Header closeButton><Modal.Title>{onBehalf ? 'File overtime on someone’s behalf' : 'File overtime'}</Modal.Title></Modal.Header>
        <Modal.Body>
          {loadErr && <Alert variant="danger">{loadErr}</Alert>}
          {err && <Alert variant="danger">{err}</Alert>}
          {dupe && (
            <p className="mb-3 text-sm">
              {onBehalf ? OT_WORDS.alreadyFiledFor : OT_WORDS.alreadyFiled}{' '}
              <button type="button" className="underline" onClick={() => onOpen?.(dupe)}>See it</button>
            </p>
          )}
          {onBehalf && (
            <Form.Group className="mb-3">
              <Form.Label htmlFor="ot-person">Person</Form.Label>
              <Form.Select id="ot-person" required value={person} disabled={!people}
                onChange={(e) => { setPerson(e.target.value); setDupe(null); setErr(null) }}>
                <option value="">{people ? 'Choose a person' : 'Loading…'}</option>
                {(people ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </Form.Select>
            </Form.Group>
          )}
          <Form.Group className="mb-3">
            <Form.Label htmlFor="ot-day">Day</Form.Label>
            <Form.Control id="ot-day" type="date" required value={day} min={min} max={max} disabled={!info || (onBehalf && !person)}
              onChange={(e) => { if (!e.target.value) return; setDay(e.target.value); setDupe(null); setErr(null); if (kind === 'planned' && today && e.target.value < today) setKind('worked') }} />
            {info && about && Number(info.worked_hours) > 0 && (
              <p className="mt-1 mb-0 text-xs text-muted">{onBehalf ? 'They' : 'You'} worked {hoursText(info.worked_hours)} on this day.</p>
            )}
            {info && about && info.over_threshold_hours != null && Number(info.over_threshold_hours) > 0 && (
              <p className="mt-1 mb-0 text-xs text-muted">{hoursText(info.over_threshold_hours)} over the daily threshold.</p>
            )}
            {already && (
              <p className="mt-1 mb-0 text-xs text-muted">{OT_WORDS.alreadyFiled}{' '}
                <button type="button" className="underline" onClick={() => onOpen?.(already.id)}>See it</button></p>
            )}
            {locked && <p className="mt-1 mb-0 text-xs text-muted">{onBehalf ? OT_WORDS.periodLockedManager : OT_WORDS.periodLocked}</p>}
          </Form.Group>
          <Form.Group className="mb-3">
            <Form.Label htmlFor="ot-hours">Hours</Form.Label>
            <Form.Control id="ot-hours" inputMode="decimal" required value={hours} placeholder="1.5" aria-describedby="ot-hours-help"
              onChange={(e) => { setHours(e.target.value.replace(',', '.')); setErr(null) }} />
            <div className="mt-2 flex flex-wrap gap-2">
              {['1', '1.5', '2', '3'].map((h) => (
                <Button key={h} size="sm" variant="outline-secondary" type="button" onClick={() => setHours(h)}>{h}</Button>
              ))}
            </div>
            <p id="ot-hours-help" className="mt-1 mb-0 text-xs text-muted">Quarter hours, from 0.25 to 12.</p>
          </Form.Group>
          <Form.Group className="mb-3">
            <Form.Label>Kind</Form.Label>
            <div className="flex gap-2">
              <Button size="sm" type="button" variant={planned ? 'outline-secondary' : 'primary'} onClick={() => { setKind('worked'); if (today && day > today) setDay(today) }}>Worked</Button>
              <Button size="sm" type="button" variant={planned ? 'primary' : 'outline-secondary'} disabled={!canPlan && !planned}
                onClick={() => setKind('planned')}>Planned</Button>
            </div>
            {planned && <p className="mt-1 mb-0 text-xs text-muted">{OT_WORDS.planned}</p>}
          </Form.Group>
          <Form.Group className="mb-3">
            <Form.Label htmlFor="ot-note">Note (optional)</Form.Label>
            <Form.Control id="ot-note" as="textarea" rows={2} maxLength={255} value={note} onChange={(e) => setNote(e.target.value)} />
          </Form.Group>
          {onBehalf && (
            <Form.Group className="mb-3">
              <Form.Label htmlFor="ot-reason">Why are you filing this for them?</Form.Label>
              <Form.Control id="ot-reason" as="textarea" rows={2} maxLength={500} required value={reason} onChange={(e) => setReason(e.target.value)} />
              <p className="mt-1 mb-0 text-xs text-muted">Saved with the request. They can read it, with your name.</p>
            </Form.Group>
          )}
          {info && (
            <p className="mb-0 text-sm text-muted">{info.requires_approval ? OT_WORDS.willBeDecided : (onBehalf ? OT_WORDS.willAutoApproveFor : OT_WORDS.willAutoApprove)}</p>
          )}
          {info && day && <span className="sr-only">{formatDay(day)}</span>}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="outline-secondary" type="button" onClick={onHide} disabled={busy}>Back</Button>
          <Button type="submit" busy={busy} busyText="Filing…" disabled={!fresh || locked || !!already}>File</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}
