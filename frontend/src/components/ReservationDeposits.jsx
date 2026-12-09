import { useCallback, useEffect, useState } from 'react'
import { Alert, Badge, Button, Form, Modal } from './ui'
import DepositFields from './DepositFields'
import { ExportWarning } from './DepositDate'
import ReasonModal from './ReasonModal'
import RefundMethodSelect from './RefundMethodSelect'
import RecentRecordWarning from './RecentRecordWarning'
import { useSubmit } from '../hooks/useSubmit'
import { useRecheck } from '../hooks/useRecheck'
import { checkDepositDate, recordDeposit, refundDeposit, reservationHistory, voidDeposit } from '../api/frontdesk'
import { depositsReturned, depositsTaken, recentMatch } from '../utils/recentRecords'
import { formatMoney } from '../utils/format'
import { newRefundKey, refundMethodLabel } from '../utils/refunds'
import { DEPOSIT_STATE, depositAmount, depositBody, emptyDeposit, fmtDay, isWallet } from '../utils/deposits'
import { NOTICES } from '../utils/notices'
import { notify } from '../utils/notify'

const fmtWhen = (s) => (s ? new Date(s).toLocaleString() : '—')

// A retained deposit can be refunded in part; a held one only in full (it was
// recorded by mistake). An applied one is on the bill and isn't refundable here.
const refundableHere = (d) => (d.state === 'held' || d.state === 'retained') && Number(d.refundable) > 0

// The deposits on one reservation, inside its dialog. The dialogs it opens are
// owned by the host (a form can't nest in the reservation form).
export function DepositList({ deposits, onRecord, onRefund, onVoid }) {
  return (
    <section className="mt-6 border-t border-line pt-4">
      <div className="mb-3 flex items-center justify-between gap-3">
        <h3 className="mb-0 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Deposits</h3>
        {onRecord && <Button size="sm" variant="outline-primary" onClick={onRecord}>Record deposit</Button>}
      </div>
      {deposits.length === 0 && <p className="mb-0 text-sm text-muted">No deposit.</p>}
      {deposits.map((d) => (
        <div key={d.id} className="flex flex-wrap items-center justify-between gap-2 border-b border-dashed border-line py-2">
          <div className="min-w-0">
            <div className="text-sm">
              <span className="font-semibold tabular-nums">{formatMoney(d.amount)}</span>
              {' · '}{refundMethodLabel(d.method)}
              <Badge bg={DEPOSIT_STATE[d.state]?.bg ?? 'secondary'} className="ml-2">
                {DEPOSIT_STATE[d.state]?.label ?? d.state}
              </Badge>
            </div>
            <div className="text-xs text-muted">
              {d.backdated
                ? <>Received {fmtDay(d.received_on)} · recorded {fmtWhen(d.recorded_at)}</>
                : <>Received {fmtWhen(d.received_at)}</>}
              {d.transaction_reference && <> · Ref. {d.transaction_reference}</>}
            </div>
            {d.backdated && d.received_reason && <div className="text-xs text-muted">“{d.received_reason}”</div>}
          </div>
          <div className="flex flex-wrap gap-2">
            {onVoid && d.voidable && (
              <Button size="sm" variant="outline-secondary" onClick={() => onVoid(d)}>Void</Button>
            )}
            {onRefund && refundableHere(d) && (
              <Button size="sm" variant="outline-danger" onClick={() => onRefund(d)}>Refund deposit</Button>
            )}
          </div>
        </div>
      ))}
    </section>
  )
}

// The reservation's deposit history and its deposit list, read again together.
function useDepositRecheck(reservationId, onReload) {
  const [history, setHistory] = useState([])
  const load = useCallback(() => Promise.all([
    reservationHistory(reservationId).then((r) => setHistory(r.history ?? [])),
    onReload(),
  ]), [reservationId, onReload])
  return { history, ...useRecheck(load) }
}

export function RecordDepositModal({ reservation, due, onHide, onRecorded, onReload }) {
  const [value, setValue] = useState(emptyDeposit)
  const [key] = useState(newRefundKey)
  const amount = depositAmount(value, due)
  const { history, state, recheck } = useDepositRecheck(reservation.id, onReload)
  const checking = state === 'checking'
  const ready = !checking && amount > 0 && (!isWallet(value.method) || value.reference.trim() !== '')
  const { run, busy, err } = useSubmit(async () => {
    if (!ready) return null
    let saved
    try {
      saved = await recordDeposit(reservation.id, depositBody(value, amount, key))
    } catch (ex) {
      recheck()
      throw ex
    }
    onRecorded(saved)
    return { amount }
  }, { notice: (r) => r && NOTICES.depositRecorded(r.amount, reservation) })

  return (
    <Modal show onHide={onHide} centered size="lg" locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>Record deposit</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="mb-3 text-sm text-muted">
            {reservation.guest?.full_name ?? 'This booking'} · Room {reservation.room?.room_number ?? '—'}
            {' · '}up to {formatMoney(due)}. It counts as collected on the day it was received.
          </p>
          <RecentRecordWarning match={recentMatch(depositsTaken(history), amount, value.method)}
            done="recorded as a deposit" check={state} />
          <DepositFields value={value} onChange={setValue} total={due} />
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onHide} disabled={busy}>Cancel</Button>
          <Button type="submit" busy={busy} busyText="Saving…" disabled={!ready}>Record deposit</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

// A wrong entry, cancelled: no money moves, and it then counts on no day.
export function VoidDepositModal({ deposit, reservation, onHide, onVoided }) {
  const [exported, setExported] = useState([])
  useEffect(() => {
    let active = true
    // Only a warning: if it can't be checked, the void is still allowed.
    checkDepositDate(deposit.received_on, { forVoid: true })
      .then((r) => { if (active) setExported(r?.exports ?? []) })
      .catch(() => {})
    return () => { active = false }
  }, [deposit.received_on])

  return (
    <ReasonModal show
      title="Void deposit"
      description={`${formatMoney(deposit.amount)} received ${fmtDay(deposit.received_on)} was entered wrongly. `
        + 'It stops counting as collected on that day. No money goes back; record it again if it was received.'}
      confirmLabel="Void deposit"
      onHide={onHide}
      onConfirm={async (reason) => {
        const saved = await voidDeposit(deposit.id, reason)
        onVoided(saved)
        notify(NOTICES.depositVoided(deposit.amount, reservation))
      }}>
      <ExportWarning date={deposit.received_on} exports={exported} effect="A file made after the deposit was recorded still counts it." />
    </ReasonModal>
  )
}

export function RefundDepositModal({ deposit, reservation, onHide, onRefunded, onReload }) {
  const full = deposit.state === 'held'
  const [form, setForm] = useState({
    amount: String(deposit.refundable), method: '', reference: '',
  })
  const [key] = useState(newRefundKey)
  const amount = Number(form.amount)
  const { history, state, recheck } = useDepositRecheck(reservation.id, onReload)
  const ready = state !== 'checking' && refundableHere(deposit)
    && amount > 0 && amount <= Number(deposit.refundable) && form.method !== ''
    && (!isWallet(form.method) || form.reference.trim() !== '')

  return (
    <ReasonModal show
      title="Refund deposit"
      description={`Money returned to ${reservation.guest?.full_name ?? 'the guest'}. It counts as cash out today.`}
      confirmLabel="Refund deposit"
      ready={ready}
      onHide={onHide}
      onConfirm={async (reason) => {
        let saved
        try {
          saved = await refundDeposit(deposit.id, {
            amount,
            method: form.method,
            ...(isWallet(form.method) ? { transaction_reference: form.reference.trim() } : {}),
            reason,
            refund_key: key,
          })
        } catch (ex) {
          recheck()
          throw ex
        }
        onRefunded(saved)
        notify(NOTICES.depositRefunded(saved, amount, reservation))
      }}>
      <RecentRecordWarning match={recentMatch(depositsReturned(history), amount, form.method)}
        done="refunded" check={state} />
      <Form.Group className="mb-3">
        <Form.Label>Amount returned</Form.Label>
        <Form.Control type="number" min="0.01" step="0.01" max={deposit.refundable} value={form.amount}
          readOnly={full} onChange={(e) => setForm({ ...form, amount: e.target.value })} />
        <Form.Text muted>
          {full ? 'A held deposit is refunded in full (use this for one recorded by mistake).'
            : `Up to ${formatMoney(deposit.refundable)}.`}
        </Form.Text>
      </Form.Group>
      <RefundMethodSelect id="deposit-refund-method" value={form.method}
        onChange={(method) => setForm({ ...form, method })} />
      {isWallet(form.method) && (
        <Form.Group className="mb-3">
          <Form.Label>Reference number</Form.Label>
          <Form.Control value={form.reference} maxLength={100}
            onChange={(e) => setForm({ ...form, reference: e.target.value })} />
        </Form.Group>
      )}
    </ReasonModal>
  )
}
