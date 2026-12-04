// Words for the success notices (UI-016 section 6), one entry per action, like
// accessEvents.js and configChanges.js: the same action reads the same
// everywhere. One line: what was done, then to what, past tense, in the terms
// of CLAUDE.md. Built from what the server returned, never from what was
// typed, and with no contact details, reasons or actor names.
//
import { formatMoney } from './format'

// Each entry takes the API's response and the row it acted on, and returns a
// notice for notify(): { kind, text }.

const stay = (row) => [
  row?.room?.room_number != null ? `Room ${row.room.room_number}` : null,
  row?.guest?.full_name ?? null,
].filter(Boolean).join(' · ')

const ORDER_STATE = { paid: 'Paid', charge_to_room: 'Charged to room', unpaid: 'Unpaid' }

const done = (what, name) => ({ kind: 'success', text: [what, name].filter(Boolean).join(': ') })
const money = (amount) => (amount != null ? formatMoney(amount) : null)

export const NOTICES = {
  // A reservation's deposit: `amount` is what the server accepted.
  depositRecorded: (amount, row) => ({
    kind: 'success',
    text: `Deposit recorded: ${formatMoney(amount)}${stay(row) ? ` · ${stay(row)}` : ''}`,
  }),

  depositRefunded: (deposit, amount, row) => ({
    kind: 'success',
    text: `Deposit refunded: ${formatMoney(amount)}${stay(row) ? ` · ${stay(row)}` : ''}`,
  }),

  depositVoided: (amount, row) => ({
    kind: 'success',
    text: `Deposit voided: ${formatMoney(amount)}${stay(row) ? ` · ${stay(row)}` : ''}`,
  }),

  depositRulesSaved: () => ({ kind: 'success', text: 'Deposit date limits saved' }),

  // POS → New order: `order` is the sale the API returned.
  orderPlaced: (order) => (order?.repeat ? {
    kind: 'info',
    text: 'This order was already recorded; nothing was added again. Check the sales list: changes made after the first try were not saved.',
  } : {
    kind: 'success',
    text: ['Sale recorded', [
      order?.total != null ? formatMoney(order.total) : null,
      ORDER_STATE[order?.payment_status] ?? null,
    ].filter(Boolean).join(' · ')].filter(Boolean).join(': '),
  }),

  // Inventory → a stock movement: `saved` is {movement, item} from the API,
  // `action` the button's own label ("Restock", "Issue", …).
  stockMoved: (saved, row, action) => (saved?.repeat ? {
    kind: 'info',
    text: `Stock movement already recorded (${action}): ${row.name}. Nothing moved again; changes made after the first try were not saved.`,
  } : {
    kind: 'success',
    text: `Stock movement recorded (${action}): ${saved?.item?.name ?? row.name}`
      + (saved?.item?.quantity != null
        ? ` · ${Number(saved.item.quantity)} ${saved.item.unit ?? ''} ${row.tracking_type === 'reusable' ? 'available' : 'on hand'}`.replace('  ', ' ')
        : ''),
  }),

  // Settings: `saved` is the row the API returned, `added` whether it is new.
  roomSaved: (saved, added) => done(added ? 'Room added' : 'Room saved', saved?.room_number),
  rateSaved: (saved, added) => done(added ? 'Rate added' : 'Rate saved', money(saved?.base_rate)),
  promoRateSaved: (saved, added) => done(added ? 'Promo rate added' : 'Promo rate saved',
    saved?.multiplier != null ? `×${Number(saved.multiplier)}` : null),
  chargeSaved: (saved, added) => done(added ? 'Charge added' : 'Charge saved', saved?.name),
  // A deletion answers no record: the row that was deleted names it.
  deleted: (what, name) => done(`${what} deleted`, name),

  // Inventory
  categoryAdded: (saved) => done('Category added', saved?.name),
  // A repeat of a new item (409) means the first try created it.
  itemSaved: (saved, added) => (saved?.repeat ? {
    kind: 'info',
    text: 'This item was already created; nothing was added again. Check the item list: changes made after the first try were not saved.',
  } : done(added ? 'Item added' : 'Item saved', saved?.name)),

  // POS: the menu and a sale's later steps.
  menuItemSaved: (saved, added) => done(added ? 'Menu item added' : 'Menu item saved', saved?.name),
  orderServed: (order, row) => done('Order served', `#${order?.id ?? row.id}`),
  orderCancelled: (order, row) => done('Order cancelled', `#${order?.id ?? row.id}`),
  saleRefunded: (order, row) => done('Refund recorded', `order #${order?.id ?? row.id}`),

  supportEnded: () => done('Support access ended'),

  // Front Desk → Add Booking ID: `saved` is the reservation the API returned.
  // `listStale`: the save went through but the list could not be refreshed.
  bookingIdAdded: (saved, row, listStale = false) => ({
    kind: 'success',
    text: `Booking ID ${saved?.booking_reference ?? ''} added${stay(row) ? `: ${stay(row)}` : ''}`.replace('  ', ' ')
      + (listStale ? '. The list could not be refreshed; reload the page to see it.' : ''),
  }),
}
