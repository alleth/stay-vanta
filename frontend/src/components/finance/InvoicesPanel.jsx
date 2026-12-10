import { useCallback, useEffect, useMemo, useState } from 'react'
import { Card, Table, Button, Badge, Modal, Form, Alert } from '../ui'
import { formatMoney } from '../../utils/format'
import { listInvoices, getInvoice, settleInvoice, reverseInvoiceLine, refundInvoice } from '../../api/food'
import { SkeletonTableRows, Skeleton } from '../Skeleton'
import { describeError } from '../../utils/apiError'
import { useAuth } from '../../context/AuthContext'
import { P } from '../../auth/permissions'
import ReasonModal from '../ReasonModal'
import { useSubmit } from '../../hooks/useSubmit'
import { notify } from '../../utils/notify'
import { DESK_NOTICES } from '../../utils/deskNotices'
import RecentRecordWarning from '../RecentRecordWarning'
import { useRecheck } from '../../hooks/useRecheck'
import { recentMatch } from '../../utils/recentRecords'
import RefundMethodSelect from '../RefundMethodSelect'
import { newRefundKey, refundMethodLabel } from '../../utils/refunds'
import { fmtDay } from '../../utils/deposits'
import { VoidSection } from './VoidParts'
import { CATEGORIES, MIN_OTHER, MIN_UNAVAILABLE, invoiceNo } from '../../utils/voids'
// Who did it, from the invoice's ledger; imported history names nobody.
import { actorLabel, byActor } from '../../utils/actors'

// The guests' invoices — the list, the folio view and Settle — as one panel,
// rendered as a tab by Front Desk and Finance. Settling is where
// a stay's money actually counts as collected (and where the SI/OR booklet
// numbers are stamped), and it's the front desk that takes the payment at
// check-out, so it belongs there as much as next to food. One component so
// the two tabs can't drift apart.

// Philippines standard VAT, assumed already included in prices (shown as a
// breakdown on invoices/receipts, not added on top).
const VAT_RATE = 0.12
const vatBreakdown = (total) => {
  const vatable = Number(total) / (1 + VAT_RATE)
  return { vatable, vat: Number(total) - vatable }
}

// Today on the device's own clock (the hotel's), not UTC.
const todayStr = () => new Date().toLocaleDateString('en-CA')
const fmtDateTime = (s) => (s ? new Date(s).toLocaleString() : '—')

const EVENT_LABELS = {
  opened: 'Invoice opened',
  line_added: 'Line added',
  line_reversed: 'Line reversed',
  line_reversed_on_cancel: 'Reversed on cancellation',
  settled: 'Settled',
  settled_on_creation: 'Settled on creation',
  refund_recorded: 'Refund recorded (before 7c)',
  refunded: 'Refunded',
  refunded_on_cancel: 'Downpayment refunded on cancellation',
}

// `onSettled` lets the host page refresh whatever depends on an invoice being
// settled (e.g. Front Desk's "invoice not settled" flag).
export function InvoicesPanel({ propertyId, onSettled }) {
  // Date-filtered, but open tabs always show.
  const [invoices, setInvoices] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState(null)
  const [date, setDate] = useState(todayStr)
  const [all, setAll] = useState(false)
  const [modal, setModal] = useState(null) // {type:'invoice'|'settle', id}

  const load = useCallback(async () => {
    if (!propertyId) return
    setLoading(true)
    try {
      setInvoices(await listInvoices(propertyId, { date: all ? 'all' : date }))
      setError(null)
    } catch {
      setError('Could not load invoices.')
    } finally {
      setLoading(false)
    }
  }, [propertyId, date, all])

  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => { load() }, [load])

  return (
    <>
      {error && <Alert variant="danger" dismissible onClose={() => setError(null)}>{error}</Alert>}
      <Card className="mb-2">
        <Card.Body className="flex flex-wrap items-end gap-4 p-4">
          <Form.Group>
            <Form.Label className="mb-1 text-muted">Date</Form.Label>
            <Form.Control type="date" size="sm" value={date} disabled={all} style={{ width: 'auto' }}
              onChange={(e) => setDate(e.target.value)} />
          </Form.Group>
          <Form.Check type="checkbox" label="All dates" className="mb-1" checked={all}
            onChange={(e) => setAll(e.target.checked)} />
          <span className="mb-1 text-sm text-muted">Open tabs always show.</span>
        </Card.Body>
      </Card>
      <Card>
        <Table hover>
          <thead>
            <tr>
              <th>#</th><th>Guest</th><th>Opened</th><th>Charges</th>
              <th className="text-right">Total</th><th>Status</th>
              <th className="text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {loading && <SkeletonTableRows rows={4} cols={7} />}
            {!loading && invoices.length === 0 && (
              <tr><td colSpan={7} className="py-6 text-center text-muted">No invoices to show.</td></tr>
            )}
            {!loading && invoices.map((inv) => (
              <tr key={inv.id}>
                <td className="text-muted">
                  {String(inv.id).padStart(4, '0')}
                  {inv.invoice_number && (
                    <div className="whitespace-nowrap text-[11px]">SI {inv.invoice_number}</div>
                  )}
                  {inv.or_number && (
                    <div className="whitespace-nowrap text-[11px]">OR {inv.or_number}</div>
                  )}
                </td>
                <td className="font-semibold">{inv.guest?.full_name ?? '—'}</td>
                <td className="whitespace-nowrap text-xs text-muted">{fmtDateTime(inv.created)}</td>
                <td className="max-w-[260px]">
                  <span className="block truncate text-xs text-muted">
                    {inv.invoice_lines?.length
                      ? `${inv.invoice_lines.length} line(s) · ${inv.invoice_lines.map((l) => l.description).join(', ')}`
                      : 'No charges yet'}
                  </span>
                </td>
                <td className="text-right font-semibold">
                  {formatMoney(inv.total)}
                  {Number(inv.deposits_applied) > 0 && (
                    <div className="whitespace-nowrap text-xs font-normal text-muted">
                      {inv.status === 'settled' ? 'Paid' : 'Balance'} {formatMoney(inv.balance_due)}
                    </div>
                  )}
                </td>
                <td>
                  <Badge bg={inv.status === 'open' ? 'warning' : 'success'}>{inv.status}</Badge>
                  {inv.void_state === 'voided' && <Badge bg="secondary" className="ml-1">Voided</Badge>}
                  {inv.void_state === 'replacement' && <Badge bg="info" className="ml-1">Replacement</Badge>}
                  {inv.void_pending && <Badge bg="warning" className="ml-1">Void requested</Badge>}
                  {inv.settled_at && (
                    <div className="mt-0.5 whitespace-nowrap text-[11px] text-muted">
                      {fmtDateTime(inv.settled_at)}
                    </div>
                  )}
                  {inv.settled_by && (
                    <div className="whitespace-nowrap text-[11px] text-muted">{byActor(inv.settled_by.name, inv.settled_by.recorded)}</div>
                  )}
                </td>
                <td className="whitespace-nowrap text-right">
                  <Button size="sm" variant="outline-secondary" className="mr-1"
                    onClick={() => setModal({ type: 'invoice', id: inv.id })}>View</Button>
                  {inv.status === 'open' && (
                    <Button size="sm" variant="outline-success"
                      onClick={() => setModal({ type: 'settle', id: inv.id })}>
                      Settle
                    </Button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </Table>
      </Card>

      {modal?.type === 'invoice' && (
        <InvoiceModal id={modal.id} onClose={() => setModal(null)} onChanged={load} />
      )}
      {modal?.type === 'settle' && (
        <SettleModal id={modal.id} onClose={() => setModal(null)}
          onSettled={() => { load(); onSettled?.() }} />
      )}
    </>
  )
}

// Charge groups shown on the invoice, in display order. The `downpayment`
// group collects all downpayment lines: the collection itself, the credit
// applied at check-out, and any cancellation refund.
const LINE_GROUPS = {
  reservation: 'Room & stay',
  downpayment: 'Downpayment',
  early_check_in: 'Extra charges',
  food_order: 'POS',
  other: 'Other charges',
}

function InvoiceModal({ id, onClose, onChanged }) {
  const { can, user } = useAuth()
  const [invoice, setInvoice] = useState(null)
  const [error, setError] = useState(null)
  const [reversing, setReversing] = useState(null) // the line a Manager is reversing

  useEffect(() => {
    getInvoice(id).then(setInvoice).catch((ex) => setError(describeError(ex, 'Could not load the invoice.')))
  }, [id])

  // The ledger event that put each line on the invoice (added, or the
  // reversal that created a negative line), and which lines were reversed.
  const { eventForLine, reversedBy } = useMemo(() => {
    const eventForLine = {}
    for (const e of invoice?.history ?? []) {
      if (e.line_id !== null) eventForLine[e.line_id] = e
    }
    const reversedBy = {}
    for (const l of invoice?.invoice_lines ?? []) {
      if (l.reverses_line_id) reversedBy[l.reverses_line_id] = l
    }
    return { eventForLine, reversedBy }
  }, [invoice])

  // Group lines by source_type so the invoice reads like a folio; a reversal
  // sits in its original's group, right after it.
  const groups = useMemo(() => {
    const lines = invoice?.invoice_lines ?? []
    const byId = Object.fromEntries(lines.map((l) => [l.id, l]))
    const kindOf = (l) => (l.reverses_line_id && byId[l.reverses_line_id]
      ? byId[l.reverses_line_id].source_type : l.source_type)
    const known = ['reservation', 'early_check_in', 'food_order']
    const isDownpayment = (l) => kindOf(l).startsWith('downpayment')
    const ordered = lines.filter((l) => !l.reverses_line_id || !byId[l.reverses_line_id])
      .flatMap((l) => (reversedBy[l.id] ? [l, reversedBy[l.id]] : [l]))
    return Object.entries(LINE_GROUPS)
      .map(([key, label]) => {
        const rows = key === 'other'
          ? ordered.filter((l) => !known.includes(kindOf(l)) && !isDownpayment(l))
          : key === 'downpayment'
            ? ordered.filter(isDownpayment)
            : ordered.filter((l) => kindOf(l) === key)
        return { key, label, rows, subtotal: rows.reduce((s, l) => s + Number(l.amount), 0) }
      })
      .filter((g) => g.rows.length > 0)
  }, [invoice, reversedBy])

  const settled = invoice?.status === 'settled'
  // Elevated: a Manager, with a reason, on an open invoice. The backend
  // refuses everything else the same way.
  const canReverse = can(P.FINANCE_INVOICE_REVERSE) && invoice?.status === 'open'

  // Money back on a settled invoice (build step 7c): a Manager, with a reason
  // and method; recorded as its own event, the invoice never changes.
  const canRefund = can(P.FINANCE_INVOICE_REFUND) && settled && Number(invoice?.refundable ?? 0) > 0
  const [refunding, setRefunding] = useState(false)
  const reload = useCallback(() => getInvoice(id).then(setInvoice), [id])

  function refunded(updated) {
    setRefunding(false)
    setInvoice(updated)
    onChanged?.()
  }

  async function reverse(reason) {
    await reverseInvoiceLine(invoice.id, reversing.id, reason)
    notify(DESK_NOTICES.lineReversed(reversing))
    setReversing(null)
    setInvoice(await getInvoice(id))
    onChanged?.()
  }

  return (
    <>
    <Modal show={reversing === null && !refunding} onHide={onClose} centered size="lg">
      <Modal.Header closeButton className="border-0 px-6 pt-4 pb-0" />
      <Modal.Body className="px-6 pt-0 pb-6">
        {error && <Alert variant="danger">{error}</Alert>}
        {!invoice && !error && (
          <div className="space-y-3">
            <Skeleton className="h-8 w-1/3" />
            <Skeleton className="h-5 w-1/2" />
            <Skeleton className="h-5 w-full" />
            <Skeleton className="h-5 w-full" />
            <Skeleton className="h-5 w-2/3" />
          </div>
        )}
        {invoice && (
          <div>
            {/* ---- Heading: number + status ---- */}
            <div className="flex items-start justify-between gap-3">
              <div>
                <div className="text-[11px] font-semibold uppercase tracking-[0.18em] text-muted">
                  Invoice
                </div>
                <div className="text-2xl font-bold tracking-tight">
                  #{String(invoice.id).padStart(4, '0')}
                </div>
              </div>
              <span className={`rounded-full px-3 py-1 text-xs font-semibold ${
                settled
                  ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300'
                  : 'bg-accent-soft text-accent'
              }`}>
                {settled ? 'Settled' : 'Open tab'}
              </span>
            </div>

            <VoidSection invoice={invoice} readOnly={['read_only', 'suspended'].includes(user?.subscription?.enforced)}
              onChanged={() => { reload(); onChanged?.() }} />

            {/* ---- Meta: billed to + dates ---- */}
            <div className="mt-6 grid grid-cols-1 gap-4 rounded-xl border border-line bg-subtle p-4 sm:grid-cols-3">
              <div>
                <div className="text-[11px] font-semibold uppercase tracking-wide text-muted">Billed to</div>
                <div className="mt-0.5 text-sm font-semibold">{invoice.guest?.full_name ?? 'Walk-in guest'}</div>
                {(invoice.guest?.contact_number || invoice.guest?.email) && (
                  <div className="text-xs text-muted">
                    {[invoice.guest.contact_number, invoice.guest.email].filter(Boolean).join(' · ')}
                  </div>
                )}
              </div>
              <div>
                <div className="text-[11px] font-semibold uppercase tracking-wide text-muted">Opened</div>
                <div className="mt-0.5 text-sm">{fmtDateTime(invoice.created)}</div>
              </div>
              <div>
                <div className="text-[11px] font-semibold uppercase tracking-wide text-muted">Settled</div>
                <div className="mt-0.5 text-sm">{invoice.settled_at ? fmtDateTime(invoice.settled_at) : '—'}</div>
                {(invoice.invoice_number || invoice.or_number) && (
                  <div className="mt-0.5 text-xs text-muted">
                    {invoice.invoice_number && <div>Sales Invoice {invoice.invoice_number}</div>}
                    {invoice.or_number && <div>Official Receipt {invoice.or_number}</div>}
                  </div>
                )}
              </div>
            </div>

            {/* ---- Charges, grouped ---- */}
            {groups.length === 0 && (
              <p className="mt-6 mb-0 text-sm text-muted">No charges on this invoice yet.</p>
            )}
            {groups.map((g) => (
              <div key={g.key} className="mt-6">
                <div className="flex items-baseline justify-between border-b border-line pb-1">
                  <span className="text-[11px] font-semibold uppercase tracking-wide text-muted">
                    {g.label}
                  </span>
                  <span className="text-xs text-muted">{g.rows.length} item(s)</span>
                </div>
                {g.rows.map((l) => {
                  const ev = eventForLine[l.id]
                  const isReversal = Boolean(l.reverses_line_id)
                  const reversed = Boolean(reversedBy[l.id])
                  return (
                    <div key={l.id} className={`flex items-center justify-between gap-3 border-b border-dashed border-line py-2 ${isReversal ? 'pl-4' : ''}`}>
                      <div className="min-w-0">
                        <div className={`text-sm ${reversed ? 'text-muted line-through' : ''}`}>
                          {l.description}
                          {reversed && <Badge bg="secondary" className="ml-2 no-underline">Reversed</Badge>}
                        </div>
                        <div className="text-[11px] text-muted">
                          {fmtDateTime(ev?.at ?? l.created)}
                          {ev && <> · {isReversal ? 'reversed' : 'added'} {byActor(ev.actor, ev.recorded)}</>}
                        </div>
                        {isReversal && ev?.reason && (
                          <div className="text-[11px] text-muted">Reason: {ev.reason}</div>
                        )}
                      </div>
                      <div className="flex shrink-0 items-center gap-2">
                        <span className="text-sm tabular-nums">{formatMoney(l.amount)}</span>
                        {canReverse && !isReversal && !reversed && (
                          <Button size="sm" variant="outline-danger" onClick={() => setReversing(l)}>Reverse</Button>
                        )}
                      </div>
                    </div>
                  )
                })}
                <div className="flex justify-between pt-1.5 text-xs text-muted">
                  <span>Subtotal — {g.label}</span>
                  <span className="tabular-nums">{formatMoney(g.subtotal)}</span>
                </div>
              </div>
            ))}

            {/* ---- VAT breakdown (12%, already included in the total) ---- */}
            {Number(invoice.total) > 0 && (() => {
              const { vatable, vat } = vatBreakdown(invoice.total)
              return (
                <div className="mt-4 flex flex-col gap-1 border-t border-line pt-3 text-xs text-muted">
                  <div className="flex justify-between"><span>VATable Sales</span><span className="tabular-nums">{formatMoney(vatable)}</span></div>
                  <div className="flex justify-between"><span>VAT (12%)</span><span className="tabular-nums">{formatMoney(vat)}</span></div>
                </div>
              )
            })()}

            {/* ---- Grand total ---- */}
            <div className="mt-4 flex items-center justify-between rounded-xl bg-ink px-4 py-3 text-on-ink">
              <span className="text-sm font-medium opacity-80">
                {Number(invoice.deposits_applied) > 0 ? 'Total (VAT-inclusive)' : 'Total due (VAT-inclusive)'}
              </span>
              <span className="text-xl font-bold tabular-nums">{formatMoney(invoice.total)}</span>
            </div>
            {Number(invoice.deposits_applied) > 0 && (
              <div className="mt-2 overflow-hidden rounded-xl border border-line">
                {Number(invoice.deposits_applied) > 0 && (
                  <>
                    <div className="flex justify-between px-3 py-2 text-sm">
                      <span className="text-muted">Deposits applied</span>
                      <span className="tabular-nums">−{formatMoney(invoice.deposits_applied)}</span>
                    </div>
                    <div className="flex justify-between bg-subtle px-3 py-2 font-bold">
                      <span>{invoice.status === 'settled' ? 'Paid at settlement' : 'Balance due'}</span>
                      <span className="tabular-nums">{formatMoney(invoice.balance_due)}</span>
                    </div>
                  </>
                )}
                {(invoice.deposits ?? []).map((d) => (
                  <div key={d.id} className="border-t border-line px-3 py-1.5 text-xs text-muted">
                    Deposit {formatMoney(d.amount)} · {refundMethodLabel(d.method)} ·{' '}
                    {d.backdated
                      // Dated earlier: only the day is known; the stored time is a placeholder.
                      ? <>received {fmtDay(d.received_on)} · recorded {fmtDateTime(d.recorded_at)}</>
                      : <>received {fmtDateTime(d.received_at)}</>}
                    {d.transaction_reference && <> · Ref. {d.transaction_reference}</>}
                  </div>
                ))}
              </div>
            )}
            {settled && (
              <p className="mt-2 mb-0 text-center text-xs text-muted">
                Paid in full · settled {fmtDateTime(invoice.settled_at)}
                {invoice.settled_by && <> {byActor(invoice.settled_by.name, invoice.settled_by.recorded)}</>}
              </p>
            )}

            {/* ---- Refunds: money returned, each its own record (step 7c) ---- */}
            {(invoice.refunds ?? []).length > 0 && (
              <div className="mt-6">
                <div className="flex items-baseline justify-between border-b border-line pb-1">
                  <span className="text-[11px] font-semibold uppercase tracking-wide text-muted">Refunds</span>
                  <span className="text-xs text-muted">Cash out on the day recorded; the invoice is unchanged</span>
                </div>
                {invoice.refunds.map((r) => (
                  <div key={r.id} className="flex items-center justify-between gap-3 border-b border-dashed border-line py-2">
                    <div className="min-w-0">
                      <div className="text-sm">
                        {EVENT_LABELS[r.event] ?? r.event} · {refundMethodLabel(r.method)}
                      </div>
                      <div className="text-[11px] text-muted">
                        {fmtDateTime(r.at)} · {byActor(r.actor, r.recorded)}
                        {r.reason && <> · {r.reason}</>}
                      </div>
                    </div>
                    <span className="shrink-0 text-sm tabular-nums text-red-700 dark:text-red-300">
                      {formatMoney(r.amount)}
                    </span>
                  </div>
                ))}
                <div className="flex justify-between pt-1.5 text-xs text-muted">
                  <span>Still refundable</span>
                  <span className="tabular-nums">{formatMoney(invoice.refundable ?? 0)}</span>
                </div>
              </div>
            )}

            {/* ---- History: the invoice's ledger, oldest first ---- */}
            {(invoice.history ?? []).length > 0 && (
              <details className="mt-6">
                <summary className="cursor-pointer text-[11px] font-semibold uppercase tracking-wide text-muted">
                  History ({invoice.history.length})
                </summary>
                <ol className="mt-2 mb-0 list-none space-y-1.5 p-0">
                  {invoice.history.map((e) => (
                    <li key={e.id} className="flex justify-between gap-3 text-xs">
                      <div className="min-w-0">
                        <span className="font-semibold">{EVENT_LABELS[e.event] ?? e.event}</span>
                        <span className="text-muted"> · {actorLabel(e.actor, e.recorded)} · {fmtDateTime(e.at)}</span>
                        {e.reason && <div className="text-muted">Reason: {e.reason}</div>}
                        {(e.invoice_number || e.or_number) && (
                          <div className="text-muted">
                            {[e.invoice_number && `SI ${e.invoice_number}`, e.or_number && `OR ${e.or_number}`].filter(Boolean).join(' · ')}
                          </div>
                        )}
                      </div>
                      {e.amount !== null && <span className="shrink-0 tabular-nums">{formatMoney(e.amount)}</span>}
                    </li>
                  ))}
                </ol>
              </details>
            )}
          </div>
        )}
      </Modal.Body>
      <Modal.Footer className="border-0 px-6 pt-0 pb-6">
        {canRefund && (
          <Button variant="outline-danger" className="mr-auto"
            onClick={() => setRefunding(true)}>
            Record refund
          </Button>
        )}
        <Button variant="secondary" onClick={onClose}>Close</Button>
      </Modal.Footer>
    </Modal>
      {refunding && invoice && (
        <InvoiceRefundModal invoice={invoice} onReload={reload}
          onHide={() => setRefunding(false)} onRefunded={refunded} />
      )}
      <ReasonModal show={reversing !== null}
        title="Reverse invoice line"
        description={reversing && `Adds a reversal of “${reversing.description}” (${formatMoney(reversing.amount)}). `
          + 'The original line stays on the invoice; the total goes down by its amount.'}
        confirmLabel="Reverse line"
        onHide={() => setReversing(null)}
        onConfirm={reverse} />
    </>
  )
}

// Money returned against a settled invoice. The invoice is read again when this
// opens and after a failed save, so a refund already recorded shows.
function InvoiceRefundModal({ invoice, onReload, onHide, onRefunded }) {
  const [form, setForm] = useState({ amount: '', method: '' })
  const [key] = useState(newRefundKey)
  const { state, recheck } = useRecheck(onReload)
  const amount = Number(form.amount)
  const ready = state !== 'checking' && form.method !== '' && amount > 0
    && amount <= Number(invoice.refundable ?? 0)

  return (
    <ReasonModal show
      title="Record refund"
      description={`Money returned to ${invoice.guest?.full_name ?? 'the guest'} against invoice #${String(invoice.id).padStart(4, '0')}. `
        + 'It counts as cash out today. The settled invoice and its receipt numbers stay as they are.'}
      confirmLabel="Record refund"
      ready={ready}
      onHide={onHide}
      onConfirm={async (reason) => {
        let updated
        try {
          updated = await refundInvoice(invoice.id, { amount, method: form.method, reason, refundKey: key })
        } catch (ex) {
          recheck()
          throw ex
        }
        notify(DESK_NOTICES.invoiceRefunded(amount, updated ?? invoice))
        onRefunded(updated)
      }}>
      <RecentRecordWarning match={recentMatch(invoice.refunds, amount, form.method)}
        done="refunded" check={state} />
      <Form.Group className="mb-3">
        <Form.Label>Amount returned</Form.Label>
        <Form.Control id="invoice-refund-amount" type="number" min="0.01" step="0.01"
          max={invoice.refundable ?? undefined} value={form.amount}
          onChange={(e) => setForm({ ...form, amount: e.target.value })} />
        <Form.Text>Up to {formatMoney(invoice.refundable ?? 0)}.</Form.Text>
      </Form.Group>
      <RefundMethodSelect id="invoice-refund-method" value={form.method}
        onChange={(method) => setForm({ ...form, method })} />
    </ReasonModal>
  )
}

// Settling shows the itemized charges first, and lets staff mark
// which physical document was issued — the next number from the registered
// booklet series (Inventory → Receipt Booklets) is stamped onto the invoice.
function SettleModal({ id, onClose, onSettled }) {
  const { can } = useAuth()
  const [refundKey] = useState(newRefundKey)
  const [refund, setRefund] = useState({ method: '', reason: '' })
  const [declare, setDeclare] = useState(false) // asked for after the server says this person approved the void
  const [decl, setDecl] = useState({ category: '', text: '' })
  const [invoice, setInvoice] = useState(null)
  const [error, setError] = useState(null)
  const [useInvoiceDoc, setUseInvoiceDoc] = useState(false)
  const [useOr, setUseOr] = useState(false)
  const [settled, setSettled] = useState(null) // the invoice as the server settled it

  useEffect(() => {
    getInvoice(id).then(setInvoice).catch((ex) => setError(describeError(ex, 'Could not load the invoice.')))
  }, [id])

  // Stays open once settled, so the receipt numbers can be copied to the
  // printed booklets.
  const refundDue = Number(invoice?.refund_due ?? 0)
  const isReplacement = !!invoice?.void?.replaces
  const mayRefund = can(P.FINANCE_INVOICE_REFUND)
  const { run: settle, busy, err } = useSubmit(async () => {
    const body = { use_invoice: useInvoiceDoc, use_or: useOr }
    if (refundDue > 0) Object.assign(body, { method: refund.method, reason: refund.reason.trim(), refund_key: refundKey })
    if (declare) Object.assign(body, { unavailable_category: decl.category, unavailable_text: decl.text.trim() })
    try {
      setSettled(await settleInvoice(id, body))
    } catch (ex) {
      // The server says when this person approved the void and others can settle: ask for the declaration, once.
      if (ex?.response?.status === 400 && /You approved this void/.test(ex?.response?.data?.message ?? '')) setDeclare(true)
      throw ex
    }
    onSettled()
  })
  const declMin = decl.category === 'OTHER' ? MIN_OTHER : MIN_UNAVAILABLE
  const declOk = !declare || (decl.category && decl.text.trim().length >= declMin)
  const refundOk = refundDue <= 0 || (mayRefund && refund.method && refund.reason.trim().length >= 5)

  return (
    <Modal show onHide={onClose} centered locked={busy}>
      <Modal.Header closeButton>
        <Modal.Title>Settle invoice #{String(id).padStart(4, '0')}</Modal.Title>
      </Modal.Header>
      <Modal.Body>
        {(err || error) && <Alert variant="danger">{err || error}</Alert>}
        {settled && (
          <div role="status">
            <Alert variant="success" className="mb-0">
              <div className="font-semibold">Invoice settled: {formatMoney(settled.total)}</div>
              <div>Sales Invoice no. <strong>{settled.invoice_number ?? 'not issued'}</strong></div>
              <div>Official Receipt no. <strong>{settled.or_number ?? 'not issued'}</strong></div>
            </Alert>
          </div>
        )}
        {!settled && !invoice && !error && (
          <div className="space-y-2">
            <Skeleton className="h-5 w-3/4" />
            <Skeleton className="h-5 w-full" />
            <Skeleton className="h-5 w-2/3" />
          </div>
        )}
        {!settled && invoice && (
          <>
            <div className="mb-2 text-sm text-muted">
              Billed to <span className="font-semibold text-body">{invoice.guest?.full_name ?? 'Walk-in guest'}</span>
            </div>
            <div className="mb-4 overflow-hidden rounded-lg border border-line">
              {(invoice.invoice_lines ?? []).map((l) => (
                <div key={l.id} className="flex justify-between gap-3 border-b border-line px-3 py-2 text-sm">
                  <span className="min-w-0">{l.description}</span>
                  <span className="shrink-0 tabular-nums">{formatMoney(l.amount)}</span>
                </div>
              ))}
              {(invoice.invoice_lines ?? []).length === 0 && (
                <div className="border-b border-line px-3 py-2 text-sm text-muted">No charges on this invoice.</div>
              )}
              {Number(invoice.total) > 0 && (() => {
                const { vatable, vat } = vatBreakdown(invoice.total)
                return (
                  <div className="flex flex-col gap-0.5 border-b border-line px-3 py-2 text-xs text-muted">
                    <div className="flex justify-between"><span>VATable Sales</span><span className="tabular-nums">{formatMoney(vatable)}</span></div>
                    <div className="flex justify-between"><span>VAT (12%)</span><span className="tabular-nums">{formatMoney(vat)}</span></div>
                  </div>
                )
              })()}
              <div className="flex justify-between bg-subtle px-3 py-2 font-bold">
                <span>Total (VAT-inclusive)</span><span className="tabular-nums">{formatMoney(invoice.total)}</span>
              </div>
              {Number(invoice.deposits_applied) > 0 && (
                <>
                  <div className="flex justify-between border-t border-line px-3 py-2 text-sm">
                    <span className="text-muted">Deposits applied</span>
                    <span className="tabular-nums">−{formatMoney(invoice.deposits_applied)}</span>
                  </div>
                  <div className="flex justify-between bg-subtle px-3 py-2 font-bold">
                    <span>{invoice.status === 'settled' ? 'Paid at settlement' : 'Balance due'}</span>
                    <span className="tabular-nums">{formatMoney(invoice.balance_due)}</span>
                  </div>
                </>
              )}
            </div>
            {isReplacement && (
              <Alert variant="info">
                Replacement for invoice {invoiceNo(invoice.void.replaces.id)}.{' '}
                {refundDue > 0 ? `Refund ${formatMoney(refundDue)} to the guest.` : Number(invoice.balance_due) > 0 ? `Collect ${formatMoney(invoice.balance_due)}.` : 'No difference.'}
              </Alert>
            )}
            {refundDue > 0 && !mayRefund && <Alert variant="warning">A Manager has to settle this: it includes a refund.</Alert>}
            {refundDue > 0 && mayRefund && (
              <div className="mb-3 space-y-2">
                <RefundMethodSelect id="settle-refund-method" value={refund.method} onChange={(v) => setRefund((r) => ({ ...r, method: v }))} />
                <Form.Label htmlFor="settle-refund-reason">Reason</Form.Label>
                <Form.Control id="settle-refund-reason" value={refund.reason} maxLength={300} onChange={(e) => setRefund((r) => ({ ...r, reason: e.target.value }))} />
              </div>
            )}
            {declare && (
              <div className="mb-3 space-y-2">
                <Alert variant="warning" className="mb-2">If nobody else can settle, say why. This is recorded and reported.</Alert>
                <Form.Label htmlFor="settle-decl-cat">Why are others not available?</Form.Label>
                <Form.Select id="settle-decl-cat" value={decl.category} onChange={(e) => setDecl((d) => ({ ...d, category: e.target.value }))}>
                  <option value="">Choose</option>
                  {CATEGORIES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                </Form.Select>
                <Form.Control as="textarea" rows={2} aria-label="Explain" value={decl.text} maxLength={500} onChange={(e) => setDecl((d) => ({ ...d, text: e.target.value }))} />
                <Form.Text muted>{Math.min(decl.text.trim().length, declMin)} of {declMin} characters</Form.Text>
              </div>
            )}
            <div className="space-y-2">
              <Form.Check label="Issued a physical Sales Invoice (stamps the next invoice number)"
                checked={useInvoiceDoc} onChange={(e) => setUseInvoiceDoc(e.target.checked)} />
              <Form.Check label="Issued an Official Receipt (stamps the next OR number)"
                checked={useOr} onChange={(e) => setUseOr(e.target.checked)} />
            </div>
            <p className="mt-2 mb-0 text-xs text-muted">
              Numbers come from the active booklet series registered in Inventory → Receipt Booklets.
            </p>
          </>
        )}
      </Modal.Body>
      <Modal.Footer>
        <Button variant="secondary" onClick={onClose} disabled={busy}>{settled ? 'Close' : 'Cancel'}</Button>
        {!settled && (
          <Button variant="success" busy={busy} busyText="Settling…" disabled={!invoice || !declOk || !refundOk} onClick={settle}>
            {refundDue > 0 ? `Settle and refund ${formatMoney(refundDue)}` : Number(invoice?.deposits_applied) > 0 || isReplacement ? `Settle ${formatMoney(invoice.balance_due)}` : 'Settle'}
          </Button>
        )}
      </Modal.Footer>
    </Modal>
  )
}
