import { useCallback, useEffect, useState } from 'react'

/**
 * Reads a record again when a money dialog opens and, through `recheck()`, after
 * a failed save (the save may have gone through with its answer lost).
 * `state`: 'checking' | 'done' | 'failed'.
 */
export function useRecheck(load) {
  const [state, setState] = useState('checking')
  const [first] = useState(() => load) // once per opened dialog

  const settle = useCallback((request) => request.then(
    () => setState('done'),
    () => setState('failed'),
  ), [])

  useEffect(() => { settle(first()) }, [first, settle])

  const recheck = () => {
    setState('checking')
    return settle(load())
  }

  return { state, recheck }
}
