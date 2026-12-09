import { useId, useMemo, useRef, useState } from 'react'
import { NATIONALITIES } from '../utils/nationalities'

const CONTROL =
  'block w-full rounded-lg border border-line bg-surface px-3 py-2 text-sm text-body placeholder:text-muted ' +
  'focus:border-accent focus:outline-none focus:ring-[3px] focus:ring-accent/15 ' +
  'disabled:bg-subtle disabled:text-muted'

/**
 * Nationality: type to filter, arrows + Enter or a click to pick, Escape to
 * close. The saved value is whatever `value` holds, including an older free
 * text value that is not in the list: leaving the box with text that matches
 * nothing puts the saved value back, and an empty box clears it.
 * `locked` shows the value and disables the box (Guest type Local).
 */
export default function NationalityField({ value, onChange, locked = false, placeholder = 'Optional' }) {
  const id = useId()
  const [text, setText] = useState(null) // null = not typing: show `value`
  const [open, setOpen] = useState(false)
  const [active, setActive] = useState(0)
  const listRef = useRef(null)

  const query = (text ?? '').trim().toLowerCase()
  const options = useMemo(() => {
    if (!query) return NATIONALITIES
    const starts = NATIONALITIES.filter((n) => n.toLowerCase().startsWith(query))
    const rest = NATIONALITIES.filter((n) => !n.toLowerCase().startsWith(query) && n.toLowerCase().includes(query))
    return [...starts, ...rest]
  }, [query])

  const close = () => { setOpen(false); setText(null) }
  const pick = (n) => { onChange(n); close() }

  function onKeyDown(e) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault()
      if (!open) { setOpen(true); return }
      const next = (active + (e.key === 'ArrowDown' ? 1 : -1) + options.length) % Math.max(options.length, 1)
      setActive(next)
      listRef.current?.children[next]?.scrollIntoView({ block: 'nearest' })
    } else if (e.key === 'Enter') {
      if (open) {
        e.preventDefault() // never submits the form while the list is open
        if (options[active]) pick(options[active])
      }
    } else if (e.key === 'Escape') {
      if (open) { e.preventDefault(); e.stopPropagation(); close() } // keep the dialog open
    }
  }

  function onBlur() {
    if (text !== null) {
      const typed = text.trim()
      if (typed === '') onChange('')
      else {
        const hit = NATIONALITIES.find((n) => n.toLowerCase() === typed.toLowerCase())
        if (hit) onChange(hit)
      }
    }
    close()
  }

  return (
    <div className="relative">
      <input
        type="text"
        role="combobox"
        aria-expanded={open}
        aria-controls={`${id}-list`}
        aria-autocomplete="list"
        aria-activedescendant={open && options[active] ? `${id}-${active}` : undefined}
        autoComplete="off"
        className={CONTROL}
        value={text ?? value ?? ''}
        placeholder={placeholder}
        disabled={locked}
        onChange={(e) => { setText(e.target.value); setOpen(true); setActive(0) }}
        onFocus={() => setActive(0)}
        onClick={() => !locked && setOpen(true)}
        onKeyDown={onKeyDown}
        onBlur={onBlur}
      />
      {open && !locked && (
        <ul id={`${id}-list`} role="listbox" ref={listRef}
          className="absolute z-30 mt-1 max-h-56 w-full overflow-y-auto rounded-lg border border-line bg-surface py-1 text-sm shadow-lg">
          {options.length === 0 && <li className="px-3 py-2 text-muted">No match. Keep typing or clear the box.</li>}
          {options.map((n, i) => (
            <li key={n} id={`${id}-${i}`} role="option" aria-selected={n === value}
              onMouseDown={(e) => { e.preventDefault(); pick(n) }}
              onMouseEnter={() => setActive(i)}
              className={`cursor-pointer px-3 py-2 ${i === active ? 'bg-subtle' : ''} ${n === value ? 'font-semibold' : ''}`}>
              {n}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
