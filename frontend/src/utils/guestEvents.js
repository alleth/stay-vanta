// Words for guest events (final review G3): the guest's history and
// Operations → Activity describe them the same way.

export const GUEST_EVENT_LABELS = {
  registered: 'Registered',
  registered_despite_matches: 'Registered despite look-alike guests',
  details_updated: 'Details changed',
  renamed: 'Renamed',
  details_completed: 'Details filled in from a booking',
  imported: 'On record when guest history began',
  merged_away: 'Merged into another guest',
  merge_received: 'Another guest merged in',
  unmerged: 'Merge undone',
}

const VIA = { guests: 'from Guests', reservation: 'from a reservation', walk_in: 'from a walk-in booking' }

const FIELD_LABELS = {
  full_name: 'Name',
  nationality: 'Nationality',
  address: 'Address',
  contact_number: 'Phone',
  email: 'Email',
  guest_type: 'Type',
}

export const guestFieldLabel = (f) => FIELD_LABELS[f] ?? f.replaceAll('_', ' ')

export const guestEventLabel = (event) => GUEST_EVENT_LABELS[event] ?? event

const show = (v) => (v === null || v === undefined || v === '' ? '—' : v)

// Contact values are cleared from guest history after 24 months (G5, P1);
// the event and which field changed stay.
const CLEARABLE = new Set(['contact_number', 'email', 'address', 'nationality'])

/** The lines an event carries: where it came from, each field's before → after, the matches it overrode. */
export function guestEventDetails(e) {
  const c = e.changes ?? {}
  const lines = []
  if (c.via) lines.push(VIA[c.via] ?? c.via)
  if (Array.isArray(c.matches) && c.matches.length) {
    lines.push(`Look-alikes: ${c.matches.map((m) => `${m.name} #${m.guest_id}`).join(', ')}`)
  }
  for (const [field, label] of Object.entries(FIELD_LABELS)) {
    const v = c[field]
    if (v && typeof v === 'object' && ('before' in v || 'after' in v)) {
      if (e.redacted_at && CLEARABLE.has(field)) {
        lines.push(`${label}: changed (value cleared after 24 months)`)
        continue
      }
      lines.push(e.event === 'details_completed' ? `${label}: ${show(v.after)}` : `${label}: ${show(v.before)} → ${show(v.after)}`)
    }
  }
  // A7: a merge names the other record, and says which values it took, put back or left alone.
  if (e.event === 'merged_away' && c.into?.name) lines.push(`Merged into ${c.into.name}`)
  if (e.event === 'merge_received' && c.from?.name) lines.push(`${c.from.name} merged in`)
  if (e.event === 'unmerged' && c.from?.name) lines.push(`Separate from ${c.from.name} again`)
  if (e.event === 'merged_away' && c.kept && typeof c.kept === 'object') {
    for (const [field, how] of Object.entries(c.kept)) {
      lines.push(`${guestFieldLabel(field)}: ${how === 'filled' ? 'added to the kept record' : how === 'retired' ? 'taken from this record' : 'kept the other record’s value'}`)
    }
  }
  if (e.event === 'unmerged') {
    if (Array.isArray(c.restored) && c.restored.length) lines.push(`Put back: ${c.restored.map(guestFieldLabel).join(', ')}`)
    if (Array.isArray(c.left_as_is) && c.left_as_is.length) lines.push(`Changed since, left as they are: ${c.left_as_is.map(guestFieldLabel).join(', ')}`)
  }
  if (e.redacted_at && c.after) lines.push('Contact details cleared after 24 months')
  if (e.event === 'imported' && e.snapshot?.changed_since_registration) {
    lines.push('Changed after registration by someone not recorded')
  }
  return lines
}

/** One sentence in one place (Q5 may change it): what a merge leaves alone. */
export const mergeLeavesAlone = (retiredName, keptName) =>
  `Nothing already recorded changes: stays, invoices, sales and deposits stay as recorded, under the name ${retiredName}; they appear on ${keptName}’s history.`
