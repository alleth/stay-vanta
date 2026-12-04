import { useCallback, useEffect, useState } from 'react'
import { Alert } from './ui'
import ReasonModal from './ReasonModal'
import { Skeleton } from './Skeleton'
import { markNoShow, noShowPreview } from '../api/frontdesk'
import { describeError } from '../utils/apiError'
import { formatMoney } from '../utils/format'
import { notify } from '../utils/notify'
import { DESK_NOTICES } from '../utils/deskNotices'

// The server's refusal of a second mark: it is already done.
const ALREADY = /a reservation that is no_show/i

// Mark no-show: says what is kept before it happens. There is no undo.
export default function NoShowModal({ reservation, onHide, onDone }) {
  const [preview, setPreview] = useState(null)
  const [error, setError] = useState(null)

  const load = useCallback(() => noShowPreview(reservation.id)
    .then(setPreview)
    .catch((ex) => setError(describeError(ex, 'Could not check this booking.'))), [reservation.id])

  useEffect(() => { load() }, [load])

  const kept = Number(preview?.deposit_kept ?? 0)
  const downpayment = Number(preview?.downpayment_kept ?? 0)

  return (
    <ReasonModal show
      title="Mark no-show"
      description={`${reservation.guest?.full_name ?? 'This booking'} · Room ${reservation.room?.room_number ?? '—'}. `
        + 'Use this when the guest never arrived. It can’t be undone, and the booking can’t be edited afterwards.'}
      confirmLabel="Mark no-show"
      ready={Boolean(preview?.allowed)}
      optional={!preview?.reason_required}
      onHide={onHide}
      onConfirm={async (reason) => {
        let saved = null
        try {
          saved = await markNoShow(reservation.id, reason)
        } catch (ex) {
          if (!ALREADY.test(ex?.response?.data?.message ?? '')) throw ex
        }
        notify(DESK_NOTICES.transition('no-show', saved, reservation))
        await onDone()
      }}>
      {error && <Alert variant="danger">{error}</Alert>}
      {!preview && !error && <Skeleton className="mb-3 h-5 w-3/4" />}
      {preview && !preview.allowed && <Alert variant="warning">{preview.refusal}</Alert>}
      {preview?.allowed && (
        <Alert variant={kept + downpayment > 0 ? 'warning' : 'secondary'}>
          {kept > 0 && <div>The whole deposit of <strong>{formatMoney(kept)}</strong> is kept.</div>}
          {downpayment > 0 && <div>The downpayment of <strong>{formatMoney(downpayment)}</strong> is kept.</div>}
          {kept + downpayment > 0
            ? <div>A Manager can refund it later.</div>
            : <div>No money is held for this booking.</div>}
          {preview.reason_required && <div>The charges already posted are reversed, so a reason is needed.</div>}
        </Alert>
      )}
    </ReasonModal>
  )
}
