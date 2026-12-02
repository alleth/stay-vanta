---
name: frontend-design
description: Use when building or modifying any UI in frontend/src (pages, modals, cards, tables, forms, loading states) — encodes StayVanta's pure-Tailwind v4 design system so new UI matches the existing app instead of introducing ad hoc styles, a new component library, or Bootstrap-era patterns.
---

# StayVanta frontend design

This app is **pure Tailwind v4** — Bootstrap's CSS is not loaded. `frontend/src/components/ui.jsx`
is a small hand-rolled kit that mirrors the react-bootstrap API surface the pages were originally
written against (`variant`, `size`, `show`/`onHide`, compound components like `Card.Body`), but
every style inside it is a plain Tailwind class. Before writing new UI, check this skill instead
of reaching for raw HTML + ad hoc classes, a new npm UI library, or remembered react-bootstrap
class names (`btn btn-primary` etc. do not exist here).

## Rule 1 — build with the kit, not raw elements

Import from `../components/ui`: `Button`, `Spinner`, `Badge`, `Card` (+ `.Header/.Body/.Footer`),
`Table`, `Modal` (+ `.Header/.Title/.Body/.Footer`), `Form` (+ `.Group/.Label/.Control/.Select/.Check/.Text`),
`Alert`, `Tabs`/`Tab`, `InputGroup` (+ `.Text`), `ButtonGroup`, `Pagination` (+ `.Prev/.Next`), `ListGroup` (+ `.Item`).

A raw `<button>`, `<input>`, `<table>`, or a hand-built modal overlay in a page file is a signal
you should be using one of these instead — check `ui.jsx` for the component before writing new
markup for something that looks like a button, card, form field, table, dialog, alert, or tab strip.

- `Button`: `variant` is one of `primary | secondary | success | danger | warning | outline-primary
  | outline-secondary | outline-success | outline-danger | link`; `size="sm"` for compact. Default
  `type="button"` (forms must opt in explicitly if a button should submit).
- `Card`: plain `<Card>` + `Card.Header`/`Card.Body`/`Card.Footer`. Body defaults to `p-4` padding
  unless the className already sets `p*-`. Carries `shadow-sm` by default — don't re-add it.
- `Table`: wraps in its own horizontal-scroll container and applies `.sv-table` styling (see Rule 2)
  — pass `hover` for row-hover highlighting. Don't add your own `overflow-x-auto` wrapper.
- `Modal`: controlled via `show`/`onHide` (not a portal-managed open state of its own); `size` is
  `undefined | 'lg' | 'xl'`. Handles Escape-to-close and body-scroll-lock already — don't re-implement.
  For a long form, pass `scrollable`: the dialog is capped at the screen height, header and footer
  stay in place and only `Modal.Body` scrolls, so Save/Book stays visible. A `<Form>` placed directly
  inside the dialog is laid out for it automatically. Don't add your own `max-h-*`/`overflow-y-auto`
  inside the body: one scroll area per dialog.
- `Form.Control`/`Form.Select`: `size="sm"` for compact controls (used throughout filter bars).
- `Alert`: `variant` is `danger | success | warning | info | secondary`; pass `dismissible` +
  `onClose` for a close button.
- `Tabs`/`Tab`: tab state lives in the *parent* page (`Tabs` just reads `eventKey`/`title` off each
  `<Tab>` child) — don't add separate state management inside a page for which tab is active if
  `Tabs` already owns it via `defaultActiveKey`.

Icons: hand-rolled inline SVGs in `components/icons.jsx` (24x24, stroke-based, `className`-sized)
— reuse one of these or add a new one there in the same style before reaching for an icon npm
library. `src/nav.js` pairs each Hub module with its icon; see Rule 3 for the Hub itself.

## Rule 2 — use the design tokens, not arbitrary colors

Tokens live in `frontend/src/index.css`'s `@theme` block and are themselves Tailwind utilities —
never hardcode a hex value or an arbitrary Tailwind gray/slate shade for something a token already
covers:

| Token | Utility classes | Use for |
|---|---|---|
| `--color-canvas` | `bg-canvas` | app background |
| `--color-surface` | `bg-surface` | cards, modals, inputs |
| `--color-line` | `border-line` | hairline borders/dividers |
| `--color-subtle` | `bg-subtle` | quiet fills — chips, active nav, hover rows |
| `--color-body` | `text-body` | primary text |
| `--color-muted` | `text-muted` | secondary/caption text |
| `--color-ink` / `--color-ink-hover` | `bg-ink` / `hover:bg-ink-hover`, `text-ink` | primary actions (buttons, links) |
| `--color-on-ink` | `text-on-ink` | text/icons **on** a `bg-ink` or `bg-accent` fill — never `text-white`, which stays white when ink flips light in dark mode |
| `--color-accent` / `--color-accent-hover` | `text-accent`, `bg-accent`, `border-accent`, `hover:bg-accent-hover` (+ `focus:ring-accent/…`) | the one accent (amber) — sparing use: focus rings, highlights, the boot splash |
| `--color-accent-soft` | `bg-accent-soft` | amber tint background |

**Light/dark.** Every token above is redefined under `:root[data-theme='dark']` in `index.css`, so
anything built from these utilities themes itself — that's the whole reason to use them. The theme
is an explicit user choice (`src/context/ThemeContext.jsx` + the header's `ThemeToggle`), so `dark:`
is wired to that attribute via `@custom-variant`, **not** `prefers-color-scheme`. Two rules follow:

- Reach for a **token** first. If you hardcode `bg-gray-100` or `text-slate-700`, it will sit there
  light-grey on a dark card — that's exactly the bug this palette exists to prevent.
- The semantic status colors (`emerald`/`red`/`amber`/`sky`) are *not* tokens, so anywhere you use a
  **tinted fill or coloured text** it needs an explicit dark pair: `bg-red-100 text-red-700
  dark:bg-red-950 dark:text-red-300`, `text-amber-600 dark:text-amber-400`. A **solid** saturated
  fill (`bg-red-600 text-white`) is the exception — it reads correctly in both themes as-is.
  `Badge`/`Alert`/`Button` variants already carry their pairs; reuse the variant and you get it free.

Semantic (non-token) Tailwind colors are still fine for status/severity — `emerald-*` (success),
`red-*` (danger), `amber-*` (warning), `sky-*` (info) — `Badge`/`Alert`/`Button` variants already
encode these; reuse the variant rather than picking a shade by hand.

Custom utility classes from `index.css` `@layer components` (use these, don't recreate them):
- `.sv-serif` — bold, tight letter-spacing display heading treatment (see Rule 3).
- `.sv-accent` — text in the accent color.
- `.sv-table` / `.sv-table-hover` — applied automatically by `<Table>`; don't hand-style `<td>`/`<th>`.
- `.sv-group` — seams a row of inputs/buttons into one bordered control (used by `InputGroup`,
  `ButtonGroup`) — collapses inner radii and overlaps borders. Reuse this instead of hand-rolling
  a joined-control look.

## Rule 3 — page layout conventions

**Page title.** The five domain-module pages (Inventory, Front Desk, Guests, Food & Orders, Staff)
use the plain form — match this for any new module page:
```jsx
<h1 className="mb-0 text-2xl font-bold">Page Name</h1>
```
Dashboard, Login, Subscribers, and the post-login Hub (`src/pages/Hub.jsx`) use a heavier hero
treatment instead — only reach for this on a landing/auth-style screen, not a routine module page:
```jsx
<h1 className="sv-serif mb-1 text-[2rem] font-bold">Page Name</h1>
<p className="mb-6 text-muted">One-line subtitle.</p>
```

**No persistent tab nav** — the app navigates through `Hub.jsx`'s icon-tile grid (`src/nav.js`
lists the modules), not a header tab bar. `Layout.jsx`'s header holds only the brand (the link
back to `/`), the theme toggle and the user chip; the way back is a two-level breadcrumb
(`Home / <module>`) that `Layout.jsx` renders at the top of the **page body**, above each page's
own `<h1>` — page-level context stays out of the global header. Don't add cross-module links
inside a page, and don't deepen the crumb trail for a tab or modal within a module (those are
in-page state, not routes) — that's the one thing this pattern intentionally doesn't offer.

**Section labels** inside a page (grouping a block of cards/tables under a heading), per
`Dashboard.jsx`'s `SectionTitle`:
```jsx
<h2 className="mb-4 text-sm font-semibold uppercase tracking-[0.04em] text-muted">Section Name</h2>
```

**Stat/summary tiles** (dashboard cards, count cards): use `StatCard` from
`frontend/src/components/StatCard.jsx` — `<StatCard label="Occupied rooms" value={n}
variant="danger" />`. It owns the whole treatment (compact `p-4` card, `text-xs uppercase
tracking-[0.04em] text-muted` label, `sv-serif tabular-nums text-2xl font-bold` value) plus the
per-variant number tint (`success | danger | warning | info | primary | secondary | dark`);
`size="sm"` drops the value to `text-xl` for long values like a formatted peso figure. Don't
hand-roll a `Card` + label + number: Front Desk and Guests each used to keep their own copy and
they drifted. Lay them out in a `grid gap-3` row (`grid-cols-2 lg:grid-cols-4`; money tiles go
`grid-cols-1 sm:grid-cols-2 lg:grid-cols-4` so a full peso amount fits on a phone) — see
`Dashboard.jsx`'s `Tiles`, `FrontDesk.jsx` and `Guests.jsx`.

## Rule 4 — loading states: skeletons, not spinners

For **initial page/table/card data loads**, use the Tailwind skeleton placeholders from
`frontend/src/components/Skeleton.jsx` — never a spinner for this case:
- `SkeletonTable` — a card-style loading table (heading bar + row bars).
- `SkeletonTableRows` — loading `<tr>`s to drop inside an already-rendered `<table>`'s `<tbody>`
  (matches column count via `cols`).
- `SkeletonCards` — a grid of card-shaped loading blocks (dashboards, stat rows).
- `Skeleton` — the raw bar primitive if none of the above fit.

Reserve `<Spinner size="sm" />` for **inline action feedback** only — a button mid-submit, a
search-as-you-type combobox waiting on a debounced lookup (see `FrontDesk.jsx`'s guest search).
If you're about to render a spinner for a whole page or table's first load, use a Skeleton instead.

## Rule 5 — forms

Use `useSubmit` (`frontend/src/hooks/useSubmit.js`) to wrap a modal/page form's async submit
handler instead of hand-rolling `busy`/`error` state: `const { run, busy, err } = useSubmit(async () => { ... })`,
wire `<Form onSubmit={run}>`, disable the submit `Button` on `busy` (optionally showing `<Spinner
size="sm" />` inside it), and render `err` in an `Alert variant="danger"`. It already extracts a
readable message from CakePHP's `{ errors: { field: { rule: message } } }` validation-error shape,
so don't re-implement that parsing.

Every action that calls the API uses the shared hook and confirms success with a notice (UI-016):
pass `{ notice: (result) => NOTICES.something(result, row) }` as `useSubmit`'s second argument (wording in
`utils/notices.js`, one entry per action, built from the API's response, never from what was typed),
put `busy`/`busyText="Saving…"` on the submit `Button` instead of a bare spinner, and give the dialog's
`Modal` `locked={busy}` so Escape, ✕ and a click outside can't close it mid-request. No screen builds
its own success message; `<Notices>` in `Layout` shows it. Screens not yet moved onto this (stage B) keep
their current pattern until they are.

Name who did something with `actorLabel` / `byActor` / `actorWithRole` from
`frontend/src/utils/actors.js` ("Before recording began" for imported history, "Unknown user"
when a recorded person can't be found) — never write a local fallback like `actor ?? 'Unknown'`.
Don't add new "System" labels: only sign-in history and the Settings change log show one.

Format money with `formatMoney` from `frontend/src/utils/format.js` (Philippine peso) — never
hand-format currency with `toFixed`/`toLocaleString` inline.

## Before finishing UI work

Run `npm run lint` from `frontend/` — flags unused vars/imports and hook-dependency issues, both
common when copying a pattern from another page. Then actually look at the rendered page (dev
server + browser, or ask the user to check) rather than relying on lint alone — lint doesn't catch
a broken layout or a variant that renders but looks wrong.
