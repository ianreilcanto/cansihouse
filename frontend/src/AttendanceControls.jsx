import { useCallback, useEffect, useRef, useState } from 'react'
import { Alert, Button, Chip, Stack } from '@mui/material'
import { request } from './api.js'

export default function AttendanceControls() {
  const [status, setStatus] = useState(null)
  const [checking, setChecking] = useState(true)
  const [statusError, setStatusError] = useState('')
  const [actionError, setActionError] = useState('')
  const [busy, setBusy] = useState(false)
  const sequence = useRef(0)
  const mounted = useRef(false)

  const refresh = useCallback(async () => {
    const current = ++sequence.current
    try {
      const result = await request('/api/v1/attendance/me')
      if (!Array.isArray(result.data) || (result.data.length && !['active', 'completed'].includes(result.data[0]?.status))) {
        throw new Error('The server returned an invalid attendance status.')
      }
      if (mounted.current && current === sequence.current) {
        setStatus(result.data[0]?.status === 'active' ? 'active' : 'completed')
        setStatusError('')
      }
    } catch (err) {
      if (mounted.current && current === sequence.current) {
        setStatus(null); setStatusError(err.message)
      }
    } finally {
      if (mounted.current && current === sequence.current) setChecking(false)
    }
  }, [])

  useEffect(() => {
    mounted.current = true
    const activeSequence = sequence
    Promise.resolve().then(refresh)
    const timer = window.setInterval(refresh, 10000)
    return () => { mounted.current = false; activeSequence.current++; window.clearInterval(timer) }
  }, [refresh])

  async function punch(kind) {
    if (busy) return
    setBusy(true); setActionError('')
    try {
      const result = await request(`/api/v1/attendance/time-${kind}`, { method: 'POST' })
      if (result.data?.status !== (kind === 'in' ? 'active' : 'completed')) {
        throw new Error('The server returned an invalid attendance status.')
      }
      if (mounted.current) {
        sequence.current++
        setStatus(result.data.status); setChecking(false); setStatusError('')
      }
    } catch (err) {
      if (mounted.current) {
        setActionError(err.message)
        await refresh()
      }
    } finally {
      if (mounted.current) setBusy(false)
    }
  }

  return <Stack spacing={1}>
    <Stack direction="row" spacing={1} sx={{ alignItems: 'center', flexWrap: 'wrap', rowGap: 1 }}>
      <Chip size="small" role="status" color={status === 'active' ? 'success' : 'default'}
        label={checking ? 'Checking attendance...' : status === 'active' ? 'Timed in' : status === 'completed' ? 'Not timed in' : 'Attendance unavailable'} />
      <Button variant="contained" color="success" disabled={busy} onClick={() => punch('in')}>Time in</Button>
      <Button disabled={busy} onClick={() => punch('out')}>Time out</Button>
    </Stack>
    {statusError && <Alert severity="error">Could not check attendance: {statusError} <Button onClick={refresh}>Retry</Button></Alert>}
    {actionError && <Alert severity="error">{actionError}</Alert>}
  </Stack>
}
