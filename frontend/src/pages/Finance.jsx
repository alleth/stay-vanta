import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Alert, Tab, Tabs } from '../components/ui'
import { useAuth } from '../context/AuthContext'
import { P } from '../auth/permissions'
import { useProperty } from '../context/PropertyContext'
import { collections } from '../api/finance'
import { CollectionsReport } from '../components/finance/CollectionsReport'
import { Receivables } from '../components/finance/Receivables'
import { InvoicesPanel } from '../components/finance/InvoicesPanel'
import { FinanceAnalytics } from '../components/finance/FinanceAnalytics'
import { ReceiptBooklets } from '../components/finance/ReceiptBooklets'
import VoidsPanel from '../components/finance/VoidsPanel'
import ExportButton from '../components/ExportButton'

// Finance: the property's money — what was collected (Collections), what's
// owed (Receivables), the invoices themselves (Invoices — the same panel Front
// Desk embeds for checkout), the receipt booklets settling draws numbers from
// (moved from Inventory in step 9) and, for a Manager, Analytics. Front Desk Staff
// get the single-day collection report only; the backend enforces the same.
export default function Finance() {
  const { can } = useAuth()
  const { propertyId } = useProperty()
  const [params] = useSearchParams()
  const canVoids = can(P.FINANCE_INVOICE_VOID_VIEW) || can(P.FINANCE_INVOICE_VOID_APPROVE)
  const [tab, setTab] = useState(() => (params.get('tab') === 'voids' && (can(P.FINANCE_INVOICE_VOID_VIEW) || can(P.FINANCE_INVOICE_VOID_APPROVE)) ? 'voids' : 'collections'))
  // The outstanding balance, for the Receivables tab's title and card;
  // re-read after an invoice is settled so the figure follows.
  const [outstanding, setOutstanding] = useState(null)
  const [settledAt, setSettledAt] = useState(0)

  useEffect(() => {
    let active = true
    collections()
      .then((c) => { if (active) setOutstanding(c.outstanding) })
      .catch(() => { if (active) setOutstanding(null) })
    return () => { active = false }
  }, [settledAt])

  if (!propertyId) return <Alert variant="info">Select a property to view its finances.</Alert>

  return (
    <div>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
        <h1 className="mb-0 text-2xl font-bold">Finance</h1>
        <div className="flex flex-wrap gap-2">
          {can(P.FINANCE_COLLECTIONS_EXPORT) && (
            <ExportButton what="collections" dateLabel="day" path="/finance/collections/export" dataset="collections" />
          )}
          {can(P.FINANCE_INVOICE_EXPORT) && (
            <ExportButton what="invoices" dateLabel="opening date" path="/invoices/export" dataset="invoices" />
          )}
        </div>
      </div>
      <Tabs activeKey={tab} onSelect={setTab} className="mb-4">
        <Tab eventKey="collections" title="Collections">
          <CollectionsReport allowMonthly={can(P.FINANCE_COLLECTIONS_VIEW_RANGE)} />
        </Tab>
        <Tab eventKey="receivables"
          title={outstanding?.count > 0 ? `Receivables (${outstanding.count})` : 'Receivables'}>
          <Receivables propertyId={propertyId} outstanding={outstanding}
            onOpenInvoices={() => setTab('invoices')} />
        </Tab>
        <Tab eventKey="invoices" title="Invoices">
          <InvoicesPanel propertyId={propertyId} onSettled={() => setSettledAt(Date.now())} />
        </Tab>
        <Tab eventKey="booklets" title="Receipt booklets">
          <ReceiptBooklets propertyId={propertyId} canManage={can(P.FINANCE_RECEIPT_SERIES_MANAGE)}
            canSeeHistory={can(P.SETTINGS_CHANGE_LOG_VIEW)} />
        </Tab>
        {canVoids && (
          <Tab eventKey="voids" title="Voids">
            <VoidsPanel initialView={params.get('view') === 'review' && can(P.FINANCE_INVOICE_VOID_APPROVE) ? 'review' : 'pending'} />
          </Tab>
        )}
        {can(P.FINANCE_ANALYTICS_VIEW) && (
          <Tab eventKey="analytics" title="Analytics">
            <FinanceAnalytics />
          </Tab>
        )}
      </Tabs>
    </div>
  )
}
