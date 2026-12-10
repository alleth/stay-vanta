import { useCallback, useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import {
  Card, Table, Button, Badge, Modal, Form, Alert, ButtonGroup, InputGroup, Pagination, Dropdown,
} from '../components/ui'
import { useAuth } from '../context/AuthContext'
import { P } from '../auth/permissions'
import { useProperty } from '../context/PropertyContext'
import { useSubmit } from '../hooks/useSubmit'
import { NOTICES } from '../utils/notices'
import { notify } from '../utils/notify'
import { newRequestKey, sendOnce } from '../utils/requestKeys'
import { SkeletonTable, SkeletonTableRows } from '../components/Skeleton'
import {
  listCategories, createCategory, deleteCategory,
  listItems, listItemsPage, createItem, updateItem, deleteItem, listMovements, recordMovement,
} from '../api/inventory'
import ReasonModal from '../components/ReasonModal'
import ConfigHistory from '../components/settings/ConfigHistory'
import CountsTab from '../components/stockcounts/CountsTab'
import OrdersTab from '../components/purchasing/OrdersTab'

const KINDS = ['food_stock', 'hygiene', 'linen', 'utensil', 'other']

// Stock actions. Consumables deplete (In/Out); reusables are issued out and
// returned (available moves only), or acquired/retired (owned total moves too).
const CONSUMABLE_ACTIONS = {
  in: { label: 'In', direction: 'in', affects_total: false, variant: 'outline-success', reason: 'restock' },
  out: { label: 'Out', direction: 'out', affects_total: false, variant: 'outline-danger', reason: 'consumed' },
}
const REUSABLE_ACTIONS = {
  issue: { label: 'Issue', direction: 'out', affects_total: false, variant: 'outline-danger', reason: 'issued' },
  return: { label: 'Return', direction: 'in', affects_total: false, variant: 'outline-success', reason: 'returned' },
  acquire: { label: '+ Stock', direction: 'in', affects_total: true, variant: 'outline-primary', reason: 'acquired' },
  retire: { label: '− Stock', direction: 'out', affects_total: true, variant: 'outline-secondary', reason: 'retired' },
}

const trackingOf = (it) => (it.tracking_type === 'reusable' ? 'reusable' : 'consumable')

const fmtDate = (s) =>
  s ? new Date(s).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—'
const fmtDateTime = (s) =>
  s ? new Date(s).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—'

const ITEMS_PER_PAGE = 20

export default function Inventory() {
  const { can } = useAuth()
  const { propertyId } = useProperty()
  // Front Desk Staff use the catalogue read-only: no category creation, no
  // manual stock moves, no edits. Stock leaves via POS orders instead.
  const canManageItems = can(P.INVENTORY_ITEM_MANAGE)
  const canManageCategories = can(P.INVENTORY_CATEGORY_MANAGE)
  const canAdjustStock = can(P.INVENTORY_STOCK_ADJUST)
  const [categories, setCategories] = useState([])
  const [movements, setMovements] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState(null)
  // Operations' stock cards open this page filtered: ?stock=out|low&type=consumable|reusable (UI-009).
  const [params, setParams] = useSearchParams()
  const stock = ['out', 'low'].includes(params.get('stock')) ? params.get('stock') : null
  const [view, setView] = useState(() => (can(P.INVENTORY_COUNT_VIEW) && params.get('tab') === 'counts' ? 'counts' : can(P.INVENTORY_PURCHASING_VIEW) && params.get('tab') === 'orders' ? 'orders' : params.get('type') === 'reusable' ? 'reusable' : 'consumable')) // consumable | reusable | counts
  const [expanded, setExpanded] = useState(() => new Set()) // parent items with sub-items open

  // The Consumables/Reusables table is server-paginated and searchable (the
  // catalogue can grow large). `children` maps a top-level consumable's id to
  // its own sub-items, riding along with its page — see listItemsPage.
  const [items, setItems] = useState([])
  const [itemsChildren, setItemsChildren] = useState({})
  const [itemsTotal, setItemsTotal] = useState(0)
  const [itemsLoading, setItemsLoading] = useState(false)
  const [itemsPage, setItemsPage] = useState(1)
  const [itemsSearch, setItemsSearch] = useState('') // raw input, debounced below
  const [itemsQ, setItemsQ] = useState('') // debounced value actually sent to the server

  const [modal, setModal] = useState(null) // 'category' | 'categories' | 'item' | 'move'
  const [moveTarget, setMoveTarget] = useState(null)
  const [editTarget, setEditTarget] = useState(null) // item being edited (null = new)

  const loadBase = useCallback(async () => {
    if (!propertyId) return
    try {
      const [c, m] = await Promise.all([
        listCategories(propertyId),
        listMovements(propertyId),
      ])
      setCategories(c)
      setMovements(m)
      setError(null)
    } catch {
      setError('Could not load inventory.')
    } finally {
      setLoading(false)
    }
  }, [propertyId])

  const loadItems = useCallback(async () => {
    if (!propertyId || view === 'counts' || view === 'orders') return
    setItemsLoading(true)
    try {
      const params = { tracking_type: view, page: itemsPage, limit: ITEMS_PER_PAGE }
      if (stock) params.stock = stock
      else if (view === 'consumable') params.top_level = 1
      if (itemsQ) params.q = itemsQ
      const data = await listItemsPage(propertyId, params)
      setItems(data.items ?? [])
      setItemsChildren(data.children ?? {})
      setItemsTotal(data.total ?? 0)
      setError(null)
    } catch {
      setError('Could not load inventory items.')
    } finally {
      setItemsLoading(false)
    }
  }, [propertyId, view, itemsPage, itemsQ, stock])

  useEffect(() => {
    // loadBase()/loadItems() only update state after awaiting the network,
    // but the lint rule can't see through the async boundary. Safe
    // data-loading effects.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadBase()
  }, [loadBase])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    loadItems()
  }, [loadItems])

  // Debounce the search box; jump back to page 1 whenever the effective
  // search text changes.
  useEffect(() => {
    const t = setTimeout(() => { setItemsQ(itemsSearch.trim()); setItemsPage(1) }, 300)
    return () => clearTimeout(t)
  }, [itemsSearch])

  // Switching tabs resets paging/search/expansion immediately. Not a
  // network-triggering effect (no async boundary), so the setState-in-effect
  // rule applies for real here — these mirror derived state off `view`
  // rather than syncing with an external system, which is what the rule
  // actually guards against; disabling is the documented escape hatch.
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setItemsPage(1)
    setItemsSearch('')
    setItemsQ('')
    setExpanded(new Set())
  }, [view])

  // Deleting the last item on a page (other than the first) would otherwise
  // strand the view on an empty page.
  useEffect(() => {
    if (!itemsLoading && items.length === 0 && itemsPage > 1) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setItemsPage((p) => p - 1)
    }
  }, [itemsLoading, items, itemsPage])

  function refresh() {
    loadBase()
    loadItems()
  }

  const reusable = view === 'reusable'
  const itemsTotalPages = Math.max(1, Math.ceil(itemsTotal / ITEMS_PER_PAGE))

  const toggleExpanded = (id) =>
    setExpanded((prev) => {
      const next = new Set(prev)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })

  const openMove = (item, action) => { setMoveTarget({ item, action }); setModal('move') }

  // Deleting asks why, and is refused while a menu item, recipe or option
  // still uses the item: the dialog then lists them (inventory follow-up).
  const [deletingItem, setDeletingItem] = useState(null)
  const doDeleteItem = (item) => setDeletingItem(item)

  if (!propertyId)
    return <Alert variant="info">Select or create a property to manage inventory.</Alert>

  return (
    <div>
      <div className="mb-4 flex items-center justify-between">
        <div>
          <h1 className="mb-0 text-2xl font-bold">Inventory</h1>
          <small className="text-muted">
            Every in/out movement records the acting receptionist.
          </small>
        </div>
        {view !== 'counts' && view !== 'orders' && (canManageCategories || canManageItems) && (
          <div className="flex flex-wrap gap-2">
            {canManageCategories && (
              <>
                <Button variant="outline-secondary" onClick={() => setModal('categories')}>
                  Manage categories
                </Button>
                <Button variant="outline-secondary" onClick={() => setModal('category')}>
                  New category
                </Button>
              </>
            )}
            {canManageItems && (
              <Button onClick={() => { setEditTarget(null); setModal('item') }} disabled={categories.length === 0}>
                New item
              </Button>
            )}
          </div>
        )}
      </div>

      {error && <Alert variant="danger">{error}</Alert>}

      {stock && view !== 'counts' && view !== 'orders' && (
        <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
          <Badge bg={stock === 'out' ? 'danger' : 'warning'}>
            {stock === 'out' ? 'Out of stock' : 'Low stock'}
          </Badge>
          <span className="text-muted">Showing only items {stock === 'out' ? 'with none left' : 'at or below their low-stock threshold'}.</span>
          <Button size="sm" variant="outline-secondary" onClick={() => setParams({})}>Show all</Button>
        </div>
      )}

      <ButtonGroup className="mb-4">
        {[['consumable', 'Consumables'], ['reusable', 'Reusables'], ...(can(P.INVENTORY_COUNT_VIEW) ? [['counts', 'Counts']] : []), ...(can(P.INVENTORY_PURCHASING_VIEW) ? [['orders', 'Orders']] : [])].map(([val, label]) => (
          <Button
            key={val}
            variant={view === val ? 'primary' : 'outline-secondary'}
            onClick={() => setView(val)}
          >
            {label}
          </Button>
        ))}
      </ButtonGroup>

      {view === 'orders' ? (
        <OrdersTab propertyId={propertyId} initialStatus={params.get('status')} />
      ) : view === 'counts' ? (
        <CountsTab propertyId={propertyId} initialId={Number(params.get('count')) || null} />
      ) : loading ? (
        <SkeletonTable rows={6} />
      ) : (
        <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
          <div className="lg:col-span-8">
            <Card>
              <Card.Header className="flex flex-wrap items-center gap-2">
                <span>{reusable ? 'Reusable items (issued & returned)' : 'Consumable items'}</span>
                <InputGroup className="ml-auto" style={{ maxWidth: 260 }}>
                  <InputGroup.Text>Search</InputGroup.Text>
                  <Form.Control
                    value={itemsSearch}
                    onChange={(e) => setItemsSearch(e.target.value)}
                    placeholder="Item name"
                  />
                </InputGroup>
                <span className="text-sm font-normal text-muted">{itemsTotal} item(s)</span>
              </Card.Header>
              <Table hover>
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Category</th>
                    {reusable ? (
                      <>
                        <th className="text-right">Available</th>
                        <th className="text-right">In use</th>
                        <th className="text-right">Total</th>
                      </>
                    ) : (
                      <th className="text-right">On hand</th>
                    )}
                    <th>Date added</th>
                    <th>Last moved by</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  {itemsLoading && <SkeletonTableRows rows={5} cols={reusable ? 8 : 6} />}
                  {!itemsLoading && items.length === 0 && (
                    <tr>
                      <td colSpan={reusable ? 8 : 6} className="py-6 text-center text-muted">
                        {itemsQ
                          ? 'No items match your search.'
                          : `No ${reusable ? 'reusable' : 'consumable'} items yet.`}
                      </td>
                    </tr>
                  )}
                  {!itemsLoading && items
                    .flatMap((p) => [
                      { it: p, isChild: false },
                      ...(!reusable && !itemsQ && !stock && expanded.has(p.id)
                        ? (itemsChildren[p.id] ?? []).map((c) => ({ it: c, isChild: true }))
                        : []),
                    ])
                    .map(({ it, isChild }) => {
                    const kids = (!reusable && !itemsQ && !stock) ? (itemsChildren[it.id] ?? []) : []
                    const isOpen = expanded.has(it.id)
                    const available = Number(it.quantity)
                    const total = Number(it.total_quantity ?? 0)
                    const inUse = Math.max(0, total - available)
                    const low = available <= Number(it.reorder_level)
                    return (
                      <tr key={it.id}>
                        <td className="font-semibold">
                          {isChild ? (
                            <span className="inline-flex items-center">
                              <span className="mr-2 ml-1 text-muted">↳</span>
                              {it.name}
                            </span>
                          ) : kids.length > 0 ? (
                            <button
                              type="button"
                              className="inline-flex items-center gap-1.5"
                              title={isOpen ? 'Hide sub-items' : 'Show sub-items'}
                              onClick={() => toggleExpanded(it.id)}
                            >
                              <span className="text-[10px] text-muted">{isOpen ? '▼' : '▶'}</span>
                              {it.name}
                              <Badge bg="secondary">{kids.length}</Badge>
                            </button>
                          ) : (
                            <>
                              {it.parent_id && itemsQ && (
                                <span className="mr-1.5 text-[10px] text-muted" title="Sub-item">↳</span>
                              )}
                              {it.name}
                            </>
                          )}
                        </td>
                        <td>{it.inventory_category?.name ?? '—'}</td>
                        {reusable ? (
                          <>
                            <td className="text-right">
                              {available} {low && <Badge bg="warning">low</Badge>}
                            </td>
                            <td className="text-right">{inUse}</td>
                            <td className="text-right">{total}</td>
                          </>
                        ) : (
                          <td className="text-right">
                            {available} {it.unit}{' '}
                            {low && <Badge bg="warning">low</Badge>}
                          </td>
                        )}
                        <td className="whitespace-nowrap text-xs text-muted">
                          {fmtDate(it.created)}
                        </td>
                        <td className="text-xs text-muted">
                          {it.last_receptionist?.name ?? '—'}
                        </td>
                        <td className="whitespace-nowrap text-right">
                          {(canAdjustStock || canManageItems) && (
                            <Dropdown align="end">
                              {canAdjustStock && Object.entries(reusable ? REUSABLE_ACTIONS : CONSUMABLE_ACTIONS).map(([key, a]) => (
                                <Dropdown.Item key={key} onClick={() => openMove(it, key)}>
                                  <span className={a.direction === 'in'
                                    ? 'text-emerald-600 dark:text-emerald-400'
                                    : 'text-red-600 dark:text-red-400'}>
                                    {a.direction === 'in' ? '↓' : '↑'}
                                  </span>
                                  {a.label}
                                </Dropdown.Item>
                              ))}
                              {canAdjustStock && canManageItems && <Dropdown.Divider />}
                              {canManageItems && (
                                <>
                                  <Dropdown.Item onClick={() => { setEditTarget(it); setModal('item') }}>
                                    Edit
                                  </Dropdown.Item>
                                  <Dropdown.Item danger onClick={() => doDeleteItem(it)}>
                                    Delete
                                  </Dropdown.Item>
                                </>
                              )}
                            </Dropdown>
                          )}
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </Table>
              {itemsTotalPages > 1 && (
                <Card.Footer className="flex items-center justify-between px-4 py-3">
                  <span className="text-sm text-muted">
                    Page {itemsPage} of {itemsTotalPages} · {itemsTotal} item(s)
                  </span>
                  <Pagination>
                    <Pagination.Prev disabled={itemsPage <= 1 || itemsLoading}
                      onClick={() => setItemsPage((p) => Math.max(1, p - 1))} />
                    <Pagination.Next disabled={itemsPage >= itemsTotalPages || itemsLoading}
                      onClick={() => setItemsPage((p) => Math.min(itemsTotalPages, p + 1))} />
                  </Pagination>
                </Card.Footer>
              )}
            </Card>
          </div>

          <div className="lg:col-span-4">
            <Card>
              <Card.Header>Recent movements</Card.Header>
              <Card.Body className="max-h-[460px] overflow-y-auto p-0">
                {movements.length === 0 ? (
                  <p className="mb-0 p-4 text-sm text-muted">No movements yet.</p>
                ) : (
                  <ul className="divide-y divide-line">
                    {movements.map((m) => (
                      <li key={m.id} className="px-4 py-2.5">
                        <div className="flex items-start justify-between gap-2">
                          <div className="min-w-0 flex-1">
                            <div className="truncate text-sm font-semibold">{m.inventory_item?.name}</div>
                            {m.note && (
                              <div className="mt-0.5 inline-block rounded-md bg-accent-soft px-2 py-0.5 text-xs text-accent">
                                {m.note}
                              </div>
                            )}
                            <div className="mt-0.5 text-xs text-muted">
                              {m.receptionist?.name} · {m.reason ?? 'movement'}
                            </div>
                          </div>
                          <div className="shrink-0 text-right">
                            <Badge bg={m.direction === 'in' ? 'success' : 'danger'}>
                              {m.direction === 'in' ? '+' : '−'}{Number(m.quantity)}
                            </Badge>
                            <div className="mt-1 whitespace-nowrap text-[11px] leading-tight text-muted">
                              {fmtDateTime(m.created)}
                            </div>
                          </div>
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </Card.Body>
            </Card>
          </div>
        </div>
      )}

      <ReasonModal show={deletingItem !== null}
        title={deletingItem ? `Delete ${deletingItem.name}` : ''}
        description="It disappears from inventory; its stock history stays, and its sub-items move to the top level. If a menu item, recipe or option still uses it, remove those links in POS first."
        confirmLabel="Delete item"
        onHide={() => setDeletingItem(null)}
        onConfirm={async (reason) => {
          await deleteItem(deletingItem.id, reason)
          notify(NOTICES.deleted('Item', deletingItem.name))
          setDeletingItem(null)
          refresh()
        }} />

      {modal === 'category' && (
        <CategoryModal
          propertyId={propertyId}
          onClose={() => setModal(null)}
          onSaved={() => { setModal(null); refresh() }}
        />
      )}
      {modal === 'categories' && (
        <CategoriesModal
          categories={categories}
          propertyId={propertyId}
          onClose={() => setModal(null)}
          onChanged={refresh}
        />
      )}
      {modal === 'item' && (
        <ItemModal
          propertyId={propertyId}
          categories={categories}
          item={editTarget}
          defaultTracking={view === 'reusable' ? 'reusable' : 'consumable'}
          onClose={() => { setModal(null); setEditTarget(null) }}
          onSaved={() => { setModal(null); setEditTarget(null); refresh() }}
        />
      )}
      {modal === 'move' && moveTarget && (
        <MoveModal
          propertyId={propertyId}
          target={moveTarget}
          onClose={() => setModal(null)}
          onSaved={() => { setModal(null); refresh() }}
        />
      )}
    </div>
  )
}

function CategoryModal({ propertyId, onClose, onSaved }) {
  const [name, setName] = useState('')
  const [kind, setKind] = useState('food_stock')
  const { run, busy, err } = useSubmit(async () => {
    const saved = await createCategory({ name, kind }, propertyId)
    onSaved()
    return saved
  }, { notice: NOTICES.categoryAdded })
  return (
    <Modal show onHide={onClose} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>New category</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <Form.Group className="mb-4">
            <Form.Label>Name</Form.Label>
            <Form.Control value={name} onChange={(e) => setName(e.target.value)} required autoFocus />
          </Form.Group>
          <Form.Group>
            <Form.Label>Kind</Form.Label>
            <Form.Select value={kind} onChange={(e) => setKind(e.target.value)}>
              {KINDS.map((k) => <option key={k} value={k}>{k.replace('_', ' ')}</option>)}
            </Form.Select>
          </Form.Group>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" busy={busy} busyText="Saving…">Create</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

function CategoriesModal({ categories, propertyId, onClose, onChanged }) {
  // Per-category item counts: fetched once when the modal opens (rather than
  // kept loaded on every Inventory page view) since the catalogue can grow
  // large. Capped at the same generous, effectively-unpaginated window
  // listItems() always returns.
  const [itemCounts, setItemCounts] = useState({})
  const [countsLoading, setCountsLoading] = useState(true)

  useEffect(() => {
    let cancelled = false
    listItems(propertyId)
      .then((rows) => {
        if (cancelled) return
        const counts = {}
        for (const r of rows) counts[r.inventory_category_id] = (counts[r.inventory_category_id] ?? 0) + 1
        setItemCounts(counts)
      })
      .catch(() => {})
      .finally(() => { if (!cancelled) setCountsLoading(false) })
    return () => { cancelled = true }
  }, [propertyId])

  const countFor = (id) => itemCounts[id] ?? 0

  // Deleting a category asks why (step 9); the change log keeps its values.
  const [deleting, setDeleting] = useState(null)

  return (
    <>
    <Modal show={deleting === null} onHide={onClose} centered>
      <Modal.Header closeButton><Modal.Title>Manage categories</Modal.Title></Modal.Header>
      <Modal.Body>
        {categories.length === 0 ? (
          <p className="mb-0 text-muted">No categories yet.</p>
        ) : (
          <ul className="divide-y divide-line">
            {categories.map((c) => {
              const used = countFor(c.id)
              return (
                <li key={c.id} className="flex items-center justify-between py-3">
                  <span>
                    <span className="font-semibold">{c.name}</span>
                    <span className="ml-2 text-sm text-muted">{c.kind?.replace('_', ' ')}</span>
                    {!countsLoading && used > 0 && <span className="ml-2 text-sm text-muted">· {used} item(s)</span>}
                  </span>
                  <Button size="sm" variant="outline-danger" disabled={countsLoading || used > 0}
                    title={used > 0 ? 'Move or delete its items first' : 'Delete category'}
                    onClick={() => setDeleting(c)}>
                    Delete
                  </Button>
                </li>
              )
            })}
          </ul>
        )}
      </Modal.Body>
      <Modal.Footer>
        <Button variant="secondary" onClick={onClose}>Close</Button>
      </Modal.Footer>
    </Modal>
    <ReasonModal show={deleting !== null}
      title={deleting ? `Delete category “${deleting.name}”` : ''}
      description="It leaves the category lists; the change log keeps its values."
      confirmLabel="Delete"
      onHide={() => setDeleting(null)}
      onConfirm={async (reason) => {
        await deleteCategory(deleting.id, reason)
        notify(NOTICES.deleted('Category', deleting.name))
        setDeleting(null)
        await onChanged()
      }} />
    </>
  )
}

function ItemModal({ propertyId, categories, item, defaultTracking, onClose, onSaved }) {
  const editing = Boolean(item)
  // The item's history: who changed what, and when (Managers only).
  const { can } = useAuth()
  const [form, setForm] = useState({
    inventory_category_id: item?.inventory_category_id ?? categories[0]?.id ?? '',
    parent_id: item?.parent_id ?? '',
    name: item?.name ?? '',
    tracking_type: item?.tracking_type ?? defaultTracking ?? 'consumable',
    unit: item?.unit ?? 'pcs',
    reorder_level: item?.reorder_level ?? 0,
    quantity: 0,
  })
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value })
  const [requestKey] = useState(newRequestKey) // one dialog, one new item
  const reusable = form.tracking_type === 'reusable'
  const typeChanged = editing && form.tracking_type !== item.tracking_type
  const hasChildren = editing && Boolean(item.has_children)

  // Valid parents: top-level consumables (one level deep), never itself. The
  // catalogue can grow large, so this is fetched once when the modal opens
  // rather than kept loaded on every Inventory page view.
  const [parentOptions, setParentOptions] = useState([])
  useEffect(() => {
    let cancelled = false
    listItems(propertyId, { tracking_type: 'consumable', top_level: 1 })
      .then((rows) => {
        if (!cancelled) setParentOptions(rows.filter((i) => i.id !== item?.id))
      })
      .catch(() => {})
    return () => { cancelled = true }
  }, [propertyId, item?.id])

  const { run, busy, err } = useSubmit(async () => {
    const payload = { ...form, parent_id: reusable ? null : form.parent_id || null }
    if (editing) delete payload.quantity // never edit quantity directly
    const saved = editing
      ? await updateItem(item.id, payload)
      : await sendOnce(() => createItem({ ...payload, request_key: requestKey }, propertyId))
    onSaved()
    return saved
  }, { notice: (saved) => NOTICES.itemSaved(saved, !editing) })
  return (
    <Modal show onHide={onClose} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton><Modal.Title>{editing ? 'Edit item' : 'New item'}</Modal.Title></Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <Form.Group className="mb-4">
            <Form.Label>Type</Form.Label>
            <Form.Select value={form.tracking_type} onChange={set('tracking_type')}>
              <option value="consumable">Consumable (depletes when used)</option>
              <option value="reusable">Reusable (issued out & returned)</option>
            </Form.Select>
            {typeChanged && (
              <Form.Text className="text-amber-600 dark:text-amber-400">
                {reusable
                  ? 'Switching to reusable: current on-hand becomes the owned total.'
                  : 'Switching to consumable: the owned-total tracking is dropped.'}
              </Form.Text>
            )}
          </Form.Group>
          <Form.Group className="mb-4">
            <Form.Label>Category</Form.Label>
            <Form.Select value={form.inventory_category_id} onChange={set('inventory_category_id')} required>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Form.Select>
          </Form.Group>
          {!reusable && !hasChildren && (
            <Form.Group className="mb-4">
              <Form.Label>
                Under item <span className="font-normal text-muted">(optional — makes this a sub-item)</span>
              </Form.Label>
              <Form.Select value={form.parent_id} onChange={set('parent_id')}>
                <option value="">None — top-level item</option>
                {parentOptions.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </Form.Select>
            </Form.Group>
          )}
          <Form.Group className="mb-4">
            <Form.Label>Name</Form.Label>
            <Form.Control value={form.name} onChange={set('name')} required autoFocus />
          </Form.Group>
          <div className={`grid gap-x-6 ${editing ? 'grid-cols-2' : 'grid-cols-3'}`}>
            <Form.Group className="mb-4">
              <Form.Label>Unit</Form.Label>
              <Form.Control value={form.unit} onChange={set('unit')} />
            </Form.Group>
            <Form.Group className="mb-4">
              <Form.Label>Reorder level</Form.Label>
              <Form.Control type="number" min={0} value={form.reorder_level} onChange={set('reorder_level')} />
            </Form.Group>
            {!editing && (
              <Form.Group className="mb-4">
                <Form.Label>{reusable ? 'Units owned' : 'Opening qty'}</Form.Label>
                <Form.Control type="number" min={0} value={form.quantity} onChange={set('quantity')} />
              </Form.Group>
            )}
          </div>
          {editing && can(P.SETTINGS_CHANGE_LOG_VIEW) && (
            <ConfigHistory entityType="inventory_item" entityId={item.id} propertyId={propertyId} />
          )}
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" busy={busy} busyText="Saving…">{editing ? 'Save' : 'Create'}</Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}

function MoveModal({ propertyId, target, onClose, onSaved }) {
  const { item, action } = target
  const reusable = trackingOf(item) === 'reusable'
  const a = (reusable ? REUSABLE_ACTIONS : CONSUMABLE_ACTIONS)[action]
  const [requestKey] = useState(newRequestKey) // one dialog, one movement
  const [quantity, setQuantity] = useState(1)
  const [reason, setReason] = useState('')
  const [note, setNote] = useState('')
  const available = Number(item.quantity)
  const total = Number(item.total_quantity ?? 0)
  const inUse = Math.max(0, total - available)
  // Adding stock (restock / acquire) can carry details of what exactly came in.
  const isAddingStock = action === 'in' || action === 'acquire'
  const { run, busy, err } = useSubmit(async () => {
    const saved = await sendOnce(() => recordMovement(
      {
        request_key: requestKey,
        inventory_item_id: item.id,
        direction: a.direction,
        quantity: Number(quantity),
        affects_total: a.affects_total,
        reason: reason || a.reason,
        note: note.trim() || undefined,
      },
      propertyId,
    ))
    onSaved()
    return saved
  }, { notice: (saved) => NOTICES.stockMoved(saved, item, a.label) })
  return (
    <Modal show onHide={onClose} centered locked={busy}>
      <Form onSubmit={run}>
        <Modal.Header closeButton>
          <Modal.Title>{a.label} — {item.name}</Modal.Title>
        </Modal.Header>
        <Modal.Body>
          {err && <Alert variant="danger">{err}</Alert>}
          <p className="text-sm text-muted">
            {reusable
              ? `Available: ${available} · In use: ${inUse} · Total owned: ${total}.`
              : `On hand: ${available} ${item.unit}.`}{' '}
            This movement is recorded against you.
          </p>
          <Form.Group className="mb-4">
            <Form.Label>Quantity</Form.Label>
            <Form.Control
              type="number" min={1} value={quantity}
              onChange={(e) => setQuantity(e.target.value)} required autoFocus
            />
          </Form.Group>
          {isAddingStock && (
            <Form.Group className="mb-4">
              <Form.Label>Details of what was added <span className="font-normal text-muted">(optional)</span></Form.Label>
              <Form.Control
                value={note} onChange={(e) => setNote(e.target.value)}
                placeholder="e.g. hotdog, chorizo — 2 packs each"
              />
              <Form.Text muted>Shown in Recent movements so anyone can see what came in.</Form.Text>
            </Form.Group>
          )}
          <Form.Group>
            <Form.Label>
              {reusable && (action === 'issue' || action === 'return') ? 'Room / note (optional)' : 'Reason (optional)'}
            </Form.Label>
            <Form.Control
              value={reason} onChange={(e) => setReason(e.target.value)}
              placeholder={reusable ? 'e.g. Room 203' : 'e.g. minibar restock'}
            />
          </Form.Group>
        </Modal.Body>
        <Modal.Footer>
          <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" variant={a.direction === 'in' ? 'success' : 'danger'}
            busy={busy} busyText="Saving…">
            {a.label}
          </Button>
        </Modal.Footer>
      </Form>
    </Modal>
  )
}
