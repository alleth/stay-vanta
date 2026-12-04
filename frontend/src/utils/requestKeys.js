// Request keys (UI-016 stage C): one per action the person means, sent with the
// request and reused when retrying it, so a retry after a lost response can't
// record it twice. The server answers a repeat with 409 and records nothing
// (backend/API.md). A dialog makes its key when it opens, so the next action
// gets a new one.
export { newRefundKey as newRequestKey } from './refunds'

/**
 * Sends a keyed request. A repeat (409) means the first copy got through:
 * that is `{repeat: true}`, not a failure.
 */
export async function sendOnce(send) {
  try {
    return await send()
  } catch (ex) {
    if (ex?.response?.status === 409) return { repeat: true }
    throw ex
  }
}
