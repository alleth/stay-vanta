import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, ButtonGroup, Card, Form, Modal } from '../ui'
import { SkeletonCards } from '../Skeleton'
import ReasonModal from '../ReasonModal'
import CleanlinessChip from './Chip'
import { useTaskAction } from '../../hooks/useTaskAction'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import {
  housekeepingTasks, housekeepingAssignees, assignTask, startTask, cleanTask, inspectTask, sendBackTask, voidTask,
} from '../../api/housekeeping'
import { describeError } from '../../utils/apiError'
import { notify } from '../../utils/notify'
import { HK_NOTICES, ageText } from '../../utils/housekeeping'
import { formatDay } from '../../utils/hotelTime'

// One task as a card: room number large, one primary button for the next step.
// `mode` 'clean' is the housekeeper's list; 'inspect' the Manager's queue of cleaned rooms.
function TaskCard({ task, mode, busyId, readOnly, onAct, onAssign, onFail, onVoid, nowMs }) {
  const { user, can } = useAuth()
  const mine = task.assigned_to?.id === user?.id
  const busy = busyId === task.id
  const lock = readOnly || (busyId && !busy)
  const ownCleaning = task.cleaned_by?.id === user?.id
  return (
    <Card>
      <Card.Body>
        <div className="flex items-start justify-between gap-2">
          <div>
            <div className="text-3xl font-bold leading-none">{task.room_number}</div>
            <div className="mt-1 text-sm text-muted">After check-out</div>
          </div>
          <div className="flex flex-wrap justify-end gap-1">
            {task.arrival_today && <Badge bg="danger">Arriving today</Badge>}
            {task.status === 'void' ? <Badge bg="secondary">Void</Badge> : <CleanlinessChip value={task.cleanliness} short />}
          </div>
        </div>
        <div className="mt-2 text-sm text-muted">
          {mode === 'inspect'
            ? `Cleaned by ${task.cleaned_by?.name ?? '—'}${task.cleaned_at ? `, ${ageText(task.cleaned_at, nowMs)} ago` : ''}`
            : `${task.assigned_to ? task.assigned_to.name : 'Unassigned'} · dirty for ${ageText(task.created, nowMs)}`}
          {task.next_arrival_date && !task.arrival_today && ` · next arrival ${formatDay(task.next_arrival_date)}`}
        </div>
        <div className="mt-3 flex flex-wrap items-center gap-2">
          {mode === 'clean' && task.status === 'dirty' && !task.assigned_to && can(P.ROOMS_HOUSEKEEPING_CLEAN) && (
            <Button busy={busy} busyText="Working…" disabled={lock} onClick={() => onAct(task, () => assignTask(task, user.id), HK_NOTICES.taken)}>Take it</Button>
          )}
          {mode === 'clean' && task.status === 'dirty' && mine && can(P.ROOMS_HOUSEKEEPING_CLEAN) && (
            <>
              <Button busy={busy} busyText="Working…" disabled={lock} onClick={() => onAct(task, () => startTask(task), HK_NOTICES.started)}>Start cleaning</Button>
              <Button variant="outline-secondary" disabled={lock || busy} onClick={() => onAct(task, () => cleanTask(task), HK_NOTICES.cleaned)}>Mark cleaned</Button>
            </>
          )}
          {mode === 'clean' && task.status === 'in_progress' && mine && can(P.ROOMS_HOUSEKEEPING_CLEAN) && (
            <Button busy={busy} busyText="Working…" disabled={lock} onClick={() => onAct(task, () => cleanTask(task), HK_NOTICES.cleaned)}>Mark cleaned</Button>
          )}
          {mode === 'clean' && task.status === 'cleaned' && <span className="text-sm text-muted">Waiting for inspection</span>}
          {mode === 'inspect' && can(P.ROOMS_HOUSEKEEPING_INSPECT) && !ownCleaning && (
            <Button busy={busy} busyText="Working…" disabled={lock} onClick={() => onAct(task, () => inspectTask(task), HK_NOTICES.inspected)}>Pass</Button>
          )}
          {mode === 'inspect' && ownCleaning && (
            <span className="text-sm text-muted">Another person has to inspect this room: you cleaned it.</span>
          )}
          {mode === 'inspect' && can(P.ROOMS_HOUSEKEEPING_SEND_BACK) && !ownCleaning && (
            <Button variant="outline-secondary" disabled={lock || busy} onClick={() => onFail(task)}>Fail</Button>
          )}
          {mode === 'clean' && task.assigned_to && !mine && !['cleaned', 'inspected'].includes(task.status) && !can(P.ROOMS_HOUSEKEEPING_ASSIGN) && (
            <span className="text-sm text-muted">With {task.assigned_to.name}</span>
          )}
          {can(P.ROOMS_HOUSEKEEPING_ASSIGN) && ['dirty', 'in_progress'].includes(task.status) && mode === 'clean' && (
            <Button size="sm" variant="outline-secondary" disabled={lock || busy} onClick={() => onAssign(task)}>Assign</Button>
          )}
          {can(P.ROOMS_HOUSEKEEPING_VOID) && ['dirty', 'in_progress', 'cleaned'].includes(task.status) && (
            <Button size="sm" variant="outline-danger" disabled={lock || busy} onClick={() => onVoid(task)}>Void</Button>
          )}
        </div>
      </Card.Body>
    </Card>
  )
}

function AssignDialog({ task, propertyId, onHide, onPick }) {
  const [people, setPeople] = useState(null)
  const [who, setWho] = useState(task.assigned_to?.id ? String(task.assigned_to.id) : '')
  const [error, setError] = useState(null)
  useEffect(() => {
    let active = true
    housekeepingAssignees(propertyId).then((p) => { if (active) setPeople(p) })
      .catch((ex) => { if (active) setError(describeError(ex, 'Could not load who can clean.')) })
    return () => { active = false }
  }, [propertyId])
  return (
    <Modal show onHide={onHide} centered>
      <Modal.Header closeButton><Modal.Title>Assign room {task.room_number}</Modal.Title></Modal.Header>
      <Modal.Body>
        {error && <Alert variant="danger">{error}</Alert>}
        <Form.Select aria-label="Person" value={who} onChange={(e) => setWho(e.target.value)} disabled={!people}>
          <option value="">{people ? 'Choose a person' : 'Loading…'}</option>
          {(people ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </Form.Select>
        {people?.length === 0 && <p className="mt-2 mb-0 text-sm text-muted">Nobody here holds the clean permission yet.</p>}
      </Modal.Body>
      <Modal.Footer>
        <Button variant="secondary" onClick={onHide}>Cancel</Button>
        <Button disabled={!who} onClick={() => onPick(Number(who))}>Assign</Button>
      </Modal.Footer>
    </Modal>
  )
}

// Housekeeping → Tasks (mode 'clean', for rooms.housekeeping.clean) or Inspection (mode 'inspect').
export default function TaskList({ propertyId, mode }) {
  const { user, can } = useAuth()
  const readOnly = ['read_only', 'suspended'].includes(user?.subscription?.enforced)
  const [scope, setScope] = useState(can(P.ROOMS_HOUSEKEEPING_CLEAN) ? 'me' : 'all')
  const [data, setData] = useState(null)
  const [nowMs, setNowMs] = useState(0)
  const [error, setError] = useState(null)
  const [assigning, setAssigning] = useState(null)
  const [failing, setFailing] = useState(null)
  const [voiding, setVoiding] = useState(null)

  const load = useCallback(() => {
    const params = mode === 'inspect' ? { status: 'cleaned' } : {}
    if (mode === 'clean' && scope !== 'all') params.assigned_to = scope
    return housekeepingTasks(propertyId, params)
      .then((r) => { setData(r); setNowMs(Date.now()); setError(null) })
      .catch((ex) => setError(describeError(ex, 'Could not load the tasks.')))
  }, [propertyId, mode, scope])
  useEffect(() => { load() }, [load])
  const { busyId, act } = useTaskAction(load)

  if (error && !data) return <Alert variant="danger">{error}</Alert>
  if (!data) return <SkeletonCards count={3} />
  const c = data.counts
  // A waived task (inspection off) is already Ready: it never waits in the inspection queue.
  const shown = mode === 'inspect' ? data.tasks.filter((t) => !t.inspection_waived) : data.tasks
  return (
    <div>
      {mode === 'clean' && (
        <ButtonGroup className="mb-3">
          {[['me', 'Mine'], ['unassigned', 'Unassigned'], ['all', 'All']].map(([k, l]) => (
            <Button key={k} size="sm" variant={scope === k ? 'secondary' : 'outline-secondary'} onClick={() => setScope(k)}>{l}</Button>
          ))}
        </ButtonGroup>
      )}
      <p className="mb-3 text-sm text-muted">
        {c.dirty} dirty · {c.in_progress} being cleaned · {c.cleaned} awaiting inspection
        {mode === 'clean' && ' · rooms with an arrival today come first, then the oldest.'}
      </p>
      {readOnly && <p className="mb-3 text-sm text-muted">Your subscription is read-only.</p>}
      {error && <Alert variant="danger">{error}</Alert>}
      {shown.length === 0 ? (
        <p className="py-6 text-center text-sm"><span aria-hidden className="mr-1.5 text-emerald-700 dark:text-emerald-400">✓</span>
          {mode === 'inspect' ? 'No rooms are waiting for inspection.' : 'Nothing to clean right now.'}</p>
      ) : (
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
          {shown.map((t) => (
            <TaskCard key={t.id} task={t} mode={mode} busyId={busyId} readOnly={readOnly} nowMs={nowMs}
              onAct={act} onAssign={setAssigning} onFail={setFailing} onVoid={setVoiding} />
          ))}
        </div>
      )}
      {assigning && (
        <AssignDialog task={assigning} propertyId={propertyId} onHide={() => setAssigning(null)}
          onPick={(id) => { const t = assigning; setAssigning(null); act(t, () => assignTask(t, id), (r) => HK_NOTICES.assigned({ ...r, assigned_to: r.assigned_to })) }} />
      )}
      <ReasonModal show={!!failing} title={`Fail inspection: room ${failing?.room_number ?? ''}`} confirmLabel="Send back"
        description="What was missed? The room goes back to dirty and keeps its housekeeper."
        onHide={() => setFailing(null)}
        onConfirm={async (reason) => { const t = failing; await sendBackTask(t, reason); notify(HK_NOTICES.sentBack(t)); setFailing(null); await load() }} />
      <ReasonModal show={!!voiding} title={`Void task: room ${voiding?.room_number ?? ''}`} confirmLabel="Void task"
        description="This room does not need cleaning after all. The task stays on record."
        onHide={() => setVoiding(null)}
        onConfirm={async (reason) => { const t = voiding; await voidTask(t, reason); notify(HK_NOTICES.voided(t)); setVoiding(null); await load() }} />
    </div>
  )
}
