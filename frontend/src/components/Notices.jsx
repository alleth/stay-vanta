import { useEffect, useState, useSyncExternalStore } from 'react'
import { currentNotice, dismissNotice, subscribeNotice } from '../utils/notify'

// The app-wide notice (UI-016 section 6), mounted once in Layout. Success and
// information go in a polite live region and fade after ~5 s (longer while
// hovered or focused); an error stays until closed, with its reference.
// Focus is never moved here. Bottom right on desktop, top on a phone, above
// dialogs. Colours are the same status pairs Alert uses, so dark mode works.
const KINDS = {
  success: {
    box: 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
    icon: 'M5 13l4 4L19 7',
  },
  info: {
    box: 'border-sky-200 bg-sky-50 text-sky-900 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-100',
    icon: 'M12 8h.01M11 12h1v4h1',
  },
  error: {
    box: 'border-red-200 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200',
    icon: 'M12 9v4m0 4h.01',
  },
}
const SHOW_MS = 5000

export default function Notices() {
  const notice = useSyncExternalStore(subscribeNotice, currentNotice)
  const [held, setHeld] = useState(false) // hovered or focused: keep it up

  useEffect(() => {
    if (!notice || notice.kind === 'error' || held) return undefined
    const t = setTimeout(() => dismissNotice(notice.id), SHOW_MS)
    return () => clearTimeout(t)
  }, [notice, held])

  const kind = KINDS[notice?.kind] ?? KINDS.info
  const assertive = notice?.kind === 'error'
  return (
    <div className="pointer-events-none fixed inset-x-0 top-3 z-[60] flex justify-center px-3 sm:inset-x-auto sm:bottom-4 sm:right-4 sm:top-auto sm:justify-end"
      role={assertive ? 'alert' : 'status'} aria-live={assertive ? 'assertive' : 'polite'}>
      {notice && (
        <div key={notice.id}
          className={`pointer-events-auto flex w-full max-w-sm items-start gap-2.5 rounded-lg border px-3.5 py-2.5 text-sm shadow-lg ${kind.box}`}
          onMouseEnter={() => setHeld(true)} onMouseLeave={() => setHeld(false)}
          onFocus={() => setHeld(true)} onBlur={() => setHeld(false)}>
          <svg aria-hidden="true" viewBox="0 0 24 24" className="mt-0.5 h-4 w-4 shrink-0" fill="none"
            stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round">
            <path d={kind.icon} />
          </svg>
          <div className="min-w-0 flex-1">
            <div>{notice.text}</div>
            {notice.requestId && (
              <div className="mt-0.5 text-xs opacity-75">
                Reference: <span className="font-mono">{notice.requestId.slice(0, 8)}</span>
              </div>
            )}
          </div>
          <button type="button" aria-label="Close notice" onClick={() => dismissNotice(notice.id)}
            className="-mr-1 rounded px-1.5 text-lg leading-none opacity-60 hover:opacity-100">
            ×
          </button>
        </div>
      )}
    </div>
  )
}
