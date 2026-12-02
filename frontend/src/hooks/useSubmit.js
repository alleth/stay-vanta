import { useRef, useState } from 'react'
import { describeError } from '../utils/apiError'
import { notify } from '../utils/notify'

/**
 * The shared action hook (UI-016 stage A). Wraps an async action with
 * busy/error state and extracts a readable message from CakePHP's validation
 * error shape ({ errors: { field: { rule: message } } }) or a plain message.
 *
 * - A second call while one runs is ignored at once (a ref, not only a
 *   disabled button), so a double click or a second Enter does nothing.
 * - `busy` goes back to false when the action ends, success or failure. A
 *   modal that stays mounted while hidden (ReasonModal, the CSV export) is
 *   reused, so leaving it busy after a success opened it stuck the next time
 *   (bug B1).
 * - `notice(result)`, when given, builds the success notice from what `fn`
 *   returned (wording: utils/notices.js) and shows it once `fn` succeeds.
 */
export function useSubmit(fn, { notice } = {}) {
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState(null)
  const running = useRef(false)

  async function run(e) {
    e?.preventDefault()
    if (running.current) return
    running.current = true
    setBusy(true)
    setErr(null)
    let result
    let ok = false
    try {
      result = await fn()
      ok = true
    } catch (ex) {
      setErr(extractError(ex))
    } finally {
      running.current = false
      setBusy(false)
    }
    // Outside the action's try: a notice that can't be built must never show
    // an error for a change that was saved.
    if (ok && notice) {
      let built
      try { built = notice(result) } catch { built = { kind: 'success', text: 'Saved.' } }
      notify(built)
    }
  }

  return { run, busy, err, setErr }
}

// The first field validation error, else the API's message, with the
// request's reference; <Alert> renders both (utils/apiError.js).
function extractError(ex) {
  return describeError(ex, 'Save failed. Check the fields and try again.')
}
