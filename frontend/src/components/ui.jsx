// Tailwind-only UI kit. These components mirror the (small) subset of the
// react-bootstrap API the pages were written against — variant/size props,
// Modal show/onHide, Form.* compound components — so the call sites keep
// their shape, but every style below is a plain Tailwind class. Bootstrap's
// CSS is not loaded anywhere.
import { Children, createContext, useContext, useEffect, useMemo, useRef, useState } from 'react'
import { isDescribedError } from '../utils/apiError'

const cx = (...parts) => parts.filter(Boolean).join(' ')

// Apply a default utility only when the caller didn't pass a conflicting one
// (plain class concatenation can't reliably resolve Tailwind conflicts).
const unless = (className, re, def) => (re.test(className) ? '' : def)
const PAD = /(^|\s)p[xytrbl]?-/
const MB = /(^|\s)mb-/
const MT = /(^|\s)mt-/
const B0 = /(^|\s)border-0(\s|$)/

/* ---------------------------------------------------------------- Button */

// Solid fills (success/danger) keep white-on-saturated in both themes — that
// reads fine on a dark surface, so only the *outline* variants, which tint
// themselves against the page, need a dark pair.
const BUTTON_VARIANTS = {
  primary: 'border-transparent bg-ink text-on-ink hover:bg-ink-hover',
  secondary: 'border-line bg-subtle text-body hover:bg-line',
  success: 'border-transparent bg-emerald-600 text-white hover:bg-emerald-700',
  danger: 'border-transparent bg-red-600 text-white hover:bg-red-700',
  warning: 'border-transparent bg-accent text-on-ink hover:bg-accent-hover',
  'outline-primary': 'border-line bg-transparent text-ink hover:bg-subtle',
  'outline-secondary': 'border-line bg-transparent text-body hover:bg-subtle',
  'outline-success':
    'border-emerald-300 bg-transparent text-emerald-700 hover:bg-emerald-50 ' +
    'dark:border-emerald-800 dark:text-emerald-300 dark:hover:bg-emerald-950',
  'outline-danger':
    'border-red-300 bg-transparent text-red-600 hover:bg-red-50 ' +
    'dark:border-red-900 dark:text-red-300 dark:hover:bg-red-950',
  link: 'border-transparent bg-transparent text-ink hover:underline',
}

// `busy` is the "working" state of an action (UI-016): the button is disabled
// and shows a spinner and `busyText` ("Saving…") in place of its label. Both
// texts share one grid cell, so the button keeps its width and the dialog
// doesn't jump.
export function Button({
  variant = 'primary', size, as: Comp = 'button', type, disabled, busy = false, busyText,
  className = '', children, ...rest
}) {
  const off = disabled || busy
  return (
    <Comp
      type={Comp === 'button' ? type ?? 'button' : type}
      disabled={off}
      aria-busy={busy || undefined}
      className={cx(
        'inline-flex items-center justify-center gap-1.5 border font-medium transition-colors',
        size === 'sm' ? 'rounded-md px-2.5 py-1 text-sm' : 'rounded-lg px-3.5 py-2 text-sm',
        BUTTON_VARIANTS[variant] ?? BUTTON_VARIANTS.primary,
        off && 'pointer-events-none opacity-60',
        className,
      )}
      {...rest}
    >
      {busy ? (
        <span className="inline-grid items-center justify-items-center">
          <span className="invisible col-start-1 row-start-1">{children}</span>
          <span className="col-start-1 row-start-1 inline-flex items-center gap-1.5">
            <Spinner size="sm" />{busyText}
          </span>
        </span>
      ) : children}
    </Comp>
  )
}

/* --------------------------------------------------------------- Spinner */

export function Spinner({ size, className = '' }) {
  return (
    <span
      role="status"
      aria-label="loading"
      className={cx(
        'inline-block animate-spin rounded-full border-2 border-current border-r-transparent align-[-0.125em]',
        size === 'sm' ? 'h-4 w-4' : 'h-6 w-6',
        className,
      )}
    />
  )
}

/* ----------------------------------------------------------------- Badge */

// Tinted chips are the one place the status colours sit on a *light* fill, so
// each needs its dark counterpart (a 100-level fill stays white-ish in dark
// mode and blows out the card). `dark`/`light` used to be raw Tailwind grays,
// which is exactly what didn't flip.
const BADGE_VARIANTS = {
  primary: 'bg-ink text-on-ink',
  secondary: 'bg-subtle text-muted',
  success: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
  danger: 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300',
  warning: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
  info: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
  dark: 'bg-ink text-on-ink',
  light: 'bg-subtle text-muted',
}

export function Badge({ bg = 'secondary', className = '', children }) {
  return (
    <span className={cx(
      'inline-block whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium',
      BADGE_VARIANTS[bg] ?? BADGE_VARIANTS.secondary,
      className,
    )}>
      {children}
    </span>
  )
}

/* ------------------------------------------------------------------ Card */

export function Card({ className = '', style, children }) {
  return (
    <div style={style} className={cx('rounded-xl border border-line bg-surface shadow-sm', className)}>
      {children}
    </div>
  )
}

function CardHeader({ className = '', children }) {
  return (
    <div className={cx('border-b border-line font-semibold', unless(className, PAD, 'px-4 py-3'), className)}>
      {children}
    </div>
  )
}

function CardBody({ className = '', style, children }) {
  return <div style={style} className={cx(unless(className, PAD, 'p-4'), className)}>{children}</div>
}

function CardFooter({ className = '', children }) {
  return (
    <div className={cx('border-t border-line', unless(className, PAD, 'px-4 py-3'), className)}>
      {children}
    </div>
  )
}

Card.Header = CardHeader
Card.Body = CardBody
Card.Footer = CardFooter

/* ----------------------------------------------------------------- Table */

// Cell/heading styles live on .sv-table in index.css so every <th>/<td>
// doesn't need its own class soup. `responsive` is implied (always scrolls).
export function Table({ hover, className = '', children }) {
  return (
    <div className="overflow-x-auto rounded-[inherit]">
      <table className={cx('sv-table', hover && 'sv-table-hover', className)}>{children}</table>
    </div>
  )
}

/* ----------------------------------------------------------------- Modal */

const ModalCtx = createContext({ onHide: undefined, scrollable: false })

// `scrollable`: the dialog never grows past the screen. Header and footer
// stay in place and only the body scrolls, so a long form keeps its actions
// in view. Off by default: the backdrop scrolls a dialog that's taller than
// the screen. A <form> directly inside the dialog is laid out as a column
// too, so the usual <Form><Modal.Header/><Modal.Body/><Modal.Footer/></Form>
// works as is.
// `locked` (UI-016): a request is running, so Escape, ✕ and a click outside
// are ignored and the dialog says so instead of closing under the request.
export function Modal({ show = true, onHide, size, scrollable = false, locked = false, children }) {
  const [nudged, setNudged] = useState(false)
  const dismiss = useMemo(() => {
    if (!locked) return onHide
    return () => setNudged(true)
  }, [locked, onHide])
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (!locked) setNudged(false)
  }, [locked])
  const ctx = useMemo(() => ({ onHide: dismiss, scrollable, locked }), [dismiss, scrollable, locked])
  useEffect(() => {
    if (!show) return undefined
    const onKey = (e) => { if (e.key === 'Escape') dismiss?.() }
    document.addEventListener('keydown', onKey)
    const prev = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    return () => {
      document.removeEventListener('keydown', onKey)
      document.body.style.overflow = prev
    }
  }, [show, dismiss])

  if (!show) return null
  const width = size === 'xl' ? 'max-w-5xl' : size === 'lg' ? 'max-w-3xl' : 'max-w-lg'

  return (
    <ModalCtx.Provider value={ctx}>
      <div className={cx('fixed inset-0 z-50 bg-black/40', scrollable ? 'overflow-hidden' : 'overflow-y-auto')}>
        <div
          className={cx('flex items-center justify-center p-4', scrollable ? 'h-full' : 'min-h-full')}
          onMouseDown={(e) => { if (e.target === e.currentTarget) dismiss?.() }}
        >
          <div className={cx(
            'w-full rounded-xl bg-surface shadow-xl',
            scrollable && 'flex max-h-full flex-col overflow-hidden [&>form]:flex [&>form]:min-h-0 [&>form]:flex-1 [&>form]:flex-col',
            width,
          )}>
            {children}
          </div>
          {nudged && locked && (
            <p role="status" className="fixed inset-x-0 bottom-6 flex justify-center">
              <span className="rounded-full bg-ink px-4 py-1.5 text-sm font-medium text-on-ink shadow-lg">
                Working… please wait.
              </span>
            </p>
          )}
        </div>
      </div>
    </ModalCtx.Provider>
  )
}

function ModalHeader({ closeButton, className = '', children }) {
  const { onHide, scrollable, locked } = useContext(ModalCtx)
  return (
    <div className={cx(
      'flex items-center justify-between gap-3',
      scrollable && 'shrink-0',
      unless(className, PAD, 'px-4 py-3'),
      unless(className, B0, 'border-b border-line'),
      className,
    )}>
      <div className="min-w-0">{children}</div>
      {closeButton && (
        <button
          type="button"
          aria-label="Close"
          onClick={onHide}
          aria-disabled={locked || undefined}
          className={cx(
            '-mr-1 rounded-md px-2 py-0.5 text-xl leading-none text-muted hover:bg-subtle hover:text-body',
            locked && 'cursor-not-allowed opacity-50',
          )}
        >
          ×
        </button>
      )}
    </div>
  )
}

function ModalTitle({ className = '', children }) {
  return <h2 className={cx('text-lg font-semibold', className)}>{children}</h2>
}

function ModalBody({ className = '', children }) {
  const { scrollable } = useContext(ModalCtx)
  return (
    <div className={cx(
      scrollable && 'min-h-0 flex-1 overflow-y-auto overscroll-contain',
      unless(className, PAD, 'p-4'),
      className,
    )}>
      {children}
    </div>
  )
}

function ModalFooter({ className = '', children }) {
  const { scrollable } = useContext(ModalCtx)
  return (
    <div className={cx(
      'flex items-center justify-end gap-2',
      scrollable && 'shrink-0',
      unless(className, PAD, 'px-4 py-3'),
      unless(className, B0, 'border-t border-line'),
      className,
    )}>
      {children}
    </div>
  )
}

Modal.Header = ModalHeader
Modal.Title = ModalTitle
Modal.Body = ModalBody
Modal.Footer = ModalFooter

/* ------------------------------------------------------------------ Form */

export function Form({ className = '', children, ...rest }) {
  return <form className={className} {...rest}>{children}</form>
}

function FormGroup({ className = '', children }) {
  return <div className={className}>{children}</div>
}

function FormLabel({ className = '', children, ...rest }) {
  return (
    <label className={cx('block text-sm font-medium', unless(className, MB, 'mb-1'), className)} {...rest}>
      {children}
    </label>
  )
}

const CONTROL =
  'block w-full rounded-lg border border-line bg-surface text-body placeholder:text-muted ' +
  'focus:border-accent focus:outline-none focus:ring-[3px] focus:ring-accent/15 ' +
  'disabled:bg-subtle disabled:text-muted'

function FormControl({ as, size, type = 'text', className = '', ...rest }) {
  const pad = size === 'sm' ? 'px-2.5 py-1.5 text-sm' : 'px-3 py-2 text-sm'
  if (as === 'textarea') return <textarea className={cx(CONTROL, pad, className)} {...rest} />
  return <input type={type} className={cx(CONTROL, pad, className)} {...rest} />
}

function FormSelect({ size, className = '', children, ...rest }) {
  return (
    <select
      className={cx(CONTROL, size === 'sm' ? 'px-2 py-1.5 text-sm' : 'px-3 py-2 text-sm', className)}
      {...rest}
    >
      {children}
    </select>
  )
}

function FormCheck({ type = 'checkbox', id, label, className = '', ...rest }) {
  return (
    <label htmlFor={id} className={cx('inline-flex items-center gap-2 text-sm', className)}>
      <input id={id} type={type} className="h-4 w-4 rounded border-line accent-ink" {...rest} />
      {label}
    </label>
  )
}

function FormText({ muted, className = '', children, ...rest }) {
  return (
    <div className={cx(
      'text-xs',
      unless(className, MT, 'mt-1'),
      (muted || !/(^|\s)text-(red|amber|emerald|sky|gray)/.test(className)) && 'text-muted',
      className,
    )} {...rest}>
      {children}
    </div>
  )
}

Form.Group = FormGroup
Form.Label = FormLabel
Form.Control = FormControl
Form.Select = FormSelect
Form.Check = FormCheck
Form.Text = FormText

/* ----------------------------------------------------------------- Alert */

const ALERT_VARIANTS = {
  danger: 'border-red-200 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950/60 dark:text-red-200',
  success:
    'border-emerald-200 bg-emerald-50 text-emerald-800 ' +
    'dark:border-emerald-900 dark:bg-emerald-950/60 dark:text-emerald-200',
  warning:
    'border-amber-200 bg-amber-50 text-amber-900 ' +
    'dark:border-amber-900 dark:bg-amber-950/60 dark:text-amber-100',
  info: 'border-sky-200 bg-sky-50 text-sky-900 dark:border-sky-900 dark:bg-sky-950/60 dark:text-sky-100',
  secondary: 'border-line bg-subtle text-body',
}

// A failed API call described by describeError(): its message, plus the
// request's reference (X-Request-Id) to quote to support, with a copy button.
function DescribedError({ error }) {
  const [copied, setCopied] = useState(false)
  const copy = () => {
    navigator.clipboard?.writeText(error.requestId).then(() => setCopied(true), () => {})
  }
  return (
    <>
      <div>{error.message}</div>
      <div className="mt-1 flex items-center gap-2 text-xs opacity-75">
        {error.requestId ? (
          <>
            <span>
              Reference: <span className="font-mono">{error.requestId.slice(0, 8)}</span>
            </span>
            <button type="button" onClick={copy} className="underline underline-offset-2 hover:opacity-100">
              {copied ? 'Copied' : 'Copy'}
            </button>
          </>
        ) : (
          <span>No reference: the request didn’t reach the server.</span>
        )}
      </div>
    </>
  )
}

export function Alert({ variant = 'info', dismissible, onClose, className = '', children }) {
  return (
    <div
      role="alert"
      className={cx(
        'rounded-lg border text-sm',
        unless(className, PAD, 'px-4 py-3'),
        unless(className, MB, 'mb-4'),
        ALERT_VARIANTS[variant] ?? ALERT_VARIANTS.info,
        dismissible && 'relative pr-10',
        className,
      )}
    >
      {isDescribedError(children) ? <DescribedError error={children} /> : children}
      {dismissible && (
        <button
          type="button"
          aria-label="Close"
          onClick={onClose}
          className="absolute right-2 top-2 rounded-md px-1.5 text-lg leading-none opacity-60 hover:opacity-100"
        >
          ×
        </button>
      )}
    </div>
  )
}

/* ------------------------------------------------------------- Tabs / Tab */

// <Tab> is a marker: Tabs reads eventKey/title off each child and renders
// only the active tab's children (tab state lives in the parent pages, so
// nothing is lost when switching).
export function Tab({ children }) {
  return children
}

// Uncontrolled by default (`defaultActiveKey`); pass `activeKey` + `onSelect`,
// as with react-bootstrap, when something outside the tab strip needs to switch
// tabs (e.g. a summary card jumping to the list it counts).
export function Tabs({ defaultActiveKey, activeKey, onSelect, className = '', children }) {
  const items = Children.toArray(children)
  const [inner, setInner] = useState(defaultActiveKey ?? items[0]?.props?.eventKey)
  const active = activeKey ?? inner
  const setActive = (key) => { setInner(key); onSelect?.(key) }
  const current = items.find((t) => t.props.eventKey === active) ?? items[0]
  return (
    <div>
      <div role="tablist" className={cx('flex flex-wrap gap-1 border-b border-line', className)}>
        {items.map((t) => (
          <button
            key={t.props.eventKey}
            role="tab"
            type="button"
            aria-selected={active === t.props.eventKey}
            onClick={() => setActive(t.props.eventKey)}
            className={cx(
              '-mb-px border-b-2 px-3.5 py-2 text-sm font-medium transition-colors',
              active === t.props.eventKey
                ? 'border-ink text-body'
                : 'border-transparent text-muted hover:text-body',
            )}
          >
            {t.props.title}
          </button>
        ))}
      </div>
      <div>{current?.props?.children}</div>
    </div>
  )
}

/* ------------------------------------------------------------ InputGroup */

// .sv-group (index.css) collapses inner radii and overlaps shared borders.
export function InputGroup({ className = '', style, children }) {
  return <div style={style} className={cx('sv-group w-full', className)}>{children}</div>
}

function InputGroupText({ className = '', children }) {
  return (
    <span className={cx('flex items-center border border-line bg-subtle px-3 text-sm text-muted', className)}>
      {children}
    </span>
  )
}

InputGroup.Text = InputGroupText

/* ----------------------------------------------------------- ButtonGroup */

export function ButtonGroup({ className = '', children }) {
  return <div className={cx('sv-group', className)}>{children}</div>
}

/* ------------------------------------------------------------- Dropdown */

// Lightweight kebab-style action menu — a table row's actions collapse behind
// one trigger instead of a row of buttons crowding the column. Click the
// trigger to open; click outside, Escape, or an item closes it. Not
// portal-based (same tradeoff as Modal above) — fine for a menu anchored to
// its own row.
const DropdownCtx = createContext(null)

export function Dropdown({ toggle, align = 'end', disabled, className = '', children }) {
  const [open, setOpen] = useState(false)
  const ref = useRef(null)

  useEffect(() => {
    if (!open) return undefined
    const onDown = (e) => { if (ref.current && !ref.current.contains(e.target)) setOpen(false) }
    const onKey = (e) => { if (e.key === 'Escape') setOpen(false) }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [open])

  return (
    <DropdownCtx.Provider value={() => setOpen(false)}>
      <div ref={ref} className={cx('relative inline-block text-left', className)}>
        <button
          type="button"
          aria-haspopup="menu"
          aria-expanded={open}
          disabled={disabled}
          onClick={() => setOpen((o) => !o)}
          className="inline-flex h-8 w-8 items-center justify-center rounded-md text-muted transition-colors hover:bg-subtle hover:text-body disabled:pointer-events-none disabled:opacity-60"
        >
          {toggle ?? <span className="text-lg leading-none">⋮</span>}
        </button>
        {open && (
          <div
            role="menu"
            className={cx(
              'absolute z-20 mt-1 min-w-[10rem] rounded-lg border border-line bg-surface py-1 shadow-lg',
              align === 'end' ? 'right-0' : 'left-0',
            )}
          >
            {children}
          </div>
        )}
      </div>
    </DropdownCtx.Provider>
  )
}

function DropdownItem({ danger, className = '', onClick, children, ...rest }) {
  const close = useContext(DropdownCtx)
  return (
    <button
      type="button"
      role="menuitem"
      onClick={(e) => { onClick?.(e); close?.() }}
      className={cx(
        'flex w-full items-center gap-2 px-3 py-1.5 text-left text-sm transition-colors',
        danger
          ? 'text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/60'
          : 'text-body hover:bg-subtle',
        className,
      )}
      {...rest}
    >
      {children}
    </button>
  )
}

function DropdownDivider({ className = '' }) {
  return <div className={cx('my-1 border-t border-line', className)} />
}

Dropdown.Item = DropdownItem
Dropdown.Divider = DropdownDivider

/* ------------------------------------------------------------ Pagination */

export function Pagination({ className = '', children }) {
  return <nav className={cx('flex items-center gap-1', className)}>{children}</nav>
}

function PaginationBtn({ children, ...rest }) {
  return (
    <button
      type="button"
      className="rounded-md border border-line bg-surface px-2.5 py-1 text-sm hover:bg-subtle disabled:pointer-events-none disabled:opacity-50"
      {...rest}
    >
      {children}
    </button>
  )
}

function PaginationPrev(props) {
  return <PaginationBtn aria-label="Previous page" {...props}>‹</PaginationBtn>
}

function PaginationNext(props) {
  return <PaginationBtn aria-label="Next page" {...props}>›</PaginationBtn>
}

Pagination.Prev = PaginationPrev
Pagination.Next = PaginationNext

/* ------------------------------------------------------------- ListGroup */

export function ListGroup({ className = '', children }) {
  return <div className={cx('divide-y divide-line', className)}>{children}</div>
}

function ListGroupItem({ className = '', children }) {
  return <div className={cx('text-sm', unless(className, PAD, 'px-4 py-3'), className)}>{children}</div>
}

ListGroup.Item = ListGroupItem
