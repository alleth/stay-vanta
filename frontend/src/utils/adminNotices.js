// Success notices (UI-016 section 6) for Guests, Staff, receipt booklets and the
// Platform Owner's screens, in the same form as utils/notices.js: one line, what
// was done then to what, past tense, with no contact details or reasons. A
// separate file only so it could be added without touching that one.

const ok = (...parts) => ({ kind: 'success', text: parts.filter(Boolean).join(': ') })

export const ADMIN_NOTICES = {
  guestAdded: (guest) => ok('Guest added', guest?.full_name),
  guestSaved: (guest) => ok('Guest saved', guest?.full_name),
  staffCreated: (name) => ok('Account created', name),
  staffSwitched: (name, active) => ok(active ? 'Account reactivated' : 'Account deactivated', name),
  roleChanged: (name) => ok('Role changed', name),
  seriesRegistered: (label) => ok('Booklet series registered', label),
  seriesSwitched: (label, active) => ok(active ? 'Booklet series activated' : 'Booklet series deactivated', label),
  seriesDeleted: (label) => ok('Booklet series deleted', label),
  subscriberCreated: (name) => ok('Subscriber created', name),
  subscriptionSwitched: (name, active) => ok(active ? 'Subscription activated' : 'Subscription deactivated', name),
  supportStarted: (name) => ok('Support access started', name),
  enforcementChanged: (phase) => ok('Enforcement phase set', phase),
  roleCreated: (name) => ok('Role created', name),
  roleSaved: (name) => ok('Role saved', name),
  permissionDecided: (added, name) => ok(added ? 'Permission added' : 'Permission declined', name),
  roleArchived: (name, archived) => ok(archived ? 'Role archived' : 'Role restored', name),
}
