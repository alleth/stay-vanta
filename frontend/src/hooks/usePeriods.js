import { useEffect, useState } from 'react'
import { payPeriods } from '../api/settings'
import { describeError } from '../utils/apiError'
import { hotelDay } from '../utils/hotelTime'

// The pay periods of the last ~90 days (newest last), from GET /pay-periods.
// `ready` is false until the hotel's time zone is known.
export function usePeriods(propertyId, tz) {
  const [state, setState] = useState({ periods: null, configured: true, error: null })
  useEffect(() => {
    if (!tz) return undefined
    let active = true
    payPeriods(propertyId, { from: hotelDay(tz, -90), to: hotelDay(tz, 0) })
      .then((r) => { if (active) setState({ periods: r.periods.slice(-12), configured: r.configured, error: null }) })
      .catch((ex) => { if (active) setState({ periods: null, configured: true, error: describeError(ex, 'Could not load the pay periods.') }) })
    return () => { active = false }
  }, [propertyId, tz])
  return state
}

