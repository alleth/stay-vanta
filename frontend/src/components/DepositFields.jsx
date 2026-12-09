import { Form } from './ui'
import DepositDate from './DepositDate'
import { useAuth } from '../context/AuthContext'
import { P } from '../auth/permissions'
import { formatMoney } from '../utils/format'
import { REFUND_METHODS } from '../utils/refunds'
import { depositAmount } from '../utils/deposits'

// Money taken ahead of a stay, entered the same way at booking and afterwards.
export default function DepositFields({ value, onChange, total, suggestedPercent = 0 }) {
  const { can } = useAuth()
  const amount = depositAmount(value, total, suggestedPercent)
  const eWallet = value.method !== 'cash'
  const set = (key) => (e) => onChange({ ...value, [key]: e.target.value })

  return (
    <div className="grid grid-cols-1 gap-x-6 md:grid-cols-12">
      <Form.Group className="mb-4 md:col-span-4">
        <Form.Label>Deposit amount</Form.Label>
        <Form.Control type="number" min={0} step="0.01" max={total > 0 ? total.toFixed(2) : undefined}
          value={value.amount ?? (amount || '')} onChange={set('amount')} placeholder="0.00" />
        <Form.Text muted>
          {amount > 0
            ? `Balance after deposit: ${formatMoney(Math.max(0, total - amount))}`
            : 'No deposit. One can be recorded later.'}
        </Form.Text>
      </Form.Group>
      {amount > 0 && (
        <Form.Group className="mb-4 md:col-span-4">
          <Form.Label>Paid by</Form.Label>
          <Form.Select value={value.method} onChange={set('method')}>
            {REFUND_METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
          </Form.Select>
        </Form.Group>
      )}
      {amount > 0 && eWallet && (
        <Form.Group className="mb-4 md:col-span-4">
          <Form.Label>Reference number</Form.Label>
          <Form.Control value={value.reference} onChange={set('reference')} required maxLength={100}
            placeholder="From the e-wallet receipt" />
        </Form.Group>
      )}
      {amount > 0 && can(P.FINANCE_DEPOSIT_BACKDATE) && <DepositDate value={value} onChange={onChange} />}
    </div>
  )
}
