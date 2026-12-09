import { useCallback, useState } from 'react'
import { notify } from '../utils/notify'
import { describeError } from '../utils/apiError'
import { STALE } from '../utils/housekeeping'

/**
 * Runs one step on a task or work order (`stale` is the 409 wording), one at a time. Success shows its notice and reloads;
 * a failure shows the server's words (a stale version says so) and reloads too, so the card
 * shows what is true now. `busyId` is the task being changed.
 */
export function useTaskAction(reload, stale = STALE) {
  const [busyId, setBusyId] = useState(null)
  const act = useCallback(async (task, fn, notice) => {
    if (busyId) return false
    setBusyId(task.id)
    try {
      const result = await fn()
      notify(notice({ ...task, ...result }))
      await reload()
      return true
    } catch (ex) {
      const e = describeError(ex, 'That did not work.')
      notify({ kind: 'error', text: ex?.response?.status === 409 ? stale : e.message, requestId: e.requestId })
      await reload()
      return false
    } finally {
      setBusyId(null)
    }
  }, [busyId, reload, stale])
  return { busyId, act }
}
