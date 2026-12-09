// The one place a screen says "that worked" (UI-016 stage A). A tiny store
// outside React so the shared action hook can call notify() from anywhere;
// <Notices> (mounted once in Layout) renders it. One notice at a time: a new
// one replaces the one showing. Nothing is stored beyond the page's life.
//
// A notice is { kind: 'success' | 'info' | 'error', text, requestId? }. Build
// it with the wording map in utils/notices.js, never by hand in a screen.

let current = null
let nextId = 1
const listeners = new Set()

export function notify(notice) {
  if (!notice) return
  current = { ...notice, id: nextId++ }
  listeners.forEach((l) => l())
}

export function dismissNotice(id) {
  if (current && (id === undefined || current.id === id)) {
    current = null
    listeners.forEach((l) => l())
  }
}

export function subscribeNotice(listener) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export const currentNotice = () => current
