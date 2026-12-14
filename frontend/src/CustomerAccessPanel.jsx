import { useCallback, useEffect, useState } from 'react'
import QRCode from 'qrcode'
import { Alert, Box, Button, Paper, Stack, Typography } from '@mui/material'
import { request } from './api.js'
import { customerOrigin } from './qrOrigin.js'
import AttendanceControls from './AttendanceControls.jsx'

export function TableQr({ table }) {
  const [image, setImage] = useState('')
  const [error, setError] = useState('')
  let origin
  let originError
  try { origin = customerOrigin(import.meta.env.VITE_CUSTOMER_ORIGIN, window.location.origin) }
  catch (err) { originError = err.message }
  async function issue() {
    if (originError) { setError(originError); return }
    const warning = origin.startsWith('http:') ? '\nHTTP is for trusted local testing only; use HTTPS for real customer ordering.' : ''
    if (!window.confirm(`Issue a new QR for ${table.name} using ${origin}? Existing QR codes and customer access using them will stop working.${warning}`)) return
    setError('')
    setImage('')
    try {
      const response = await request(`/api/v1/admin/tables/${table.id}/qr-codes`, { method: 'POST' })
      const url = `${origin}/order#qr=${response.data.token}`
      setImage(await QRCode.toDataURL(url, { width: 400, margin: 2 }))
    } catch (err) { setError(err.message) }
  }
  return <Box>
    <Button onClick={issue}>Issue QR</Button>
    {error && <Alert severity="error">{error}</Alert>}
    {image && <Paper sx={{ p: 2 }}>
      <Typography>This code is shown only once. Download and print it now. Keep it at the table.</Typography>
      <Typography variant="body2">Customer QR address: {origin}</Typography>
      {origin.startsWith('http:') && <Alert severity="warning">HTTP is for trusted local testing only. Use HTTPS for real customer ordering.</Alert>}
      <Box component="img" src={image} alt={`QR code for ${table.name}`} sx={{ width: 220, maxWidth: '100%', display: 'block' }} />
      <Button component="a" href={image} download={`table-${table.id}-qr.png`}>Download QR</Button>
      <Button onClick={() => setImage('')}>Close</Button>
    </Paper>}
  </Box>
}

export function CustomerAccessPanel({ user }) {
  const [tables, setTables] = useState([])
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [loading, setLoading] = useState(true)
  const load = useCallback(async () => {
    try {
      const result = await request('/api/v1/staff/customer-access/tables')
      setTables(result.data)
      setError('')
    } catch (err) { setError(err.message) } finally { setLoading(false) }
  }, [])
  useEffect(() => { Promise.resolve().then(load) }, [load])

  async function action(path, body) {
    setError(''); setMessage('')
    try {
      await request(path, { method: 'POST', ...(body ? { body } : {}) })
      await load()
      setMessage('Updated.')
    } catch (err) { setError(err.message) }
  }
  return <Stack spacing={2}>
    <Typography variant="h6">Customer access</Typography>
    <Typography>Scanning a table QR opens an available table automatically. Anyone with the QR can view and add to its shared order; waiters verify each submitted batch before preparation.</Typography>
    {!user.roles.includes('admin') && <>
      <Typography variant="body2">Managers and servers must time in before opening or ending a session.</Typography>
      <AttendanceControls />
    </>}
    <Typography variant="body2">Successful cash payment automatically ends the session so the next party can scan.</Typography>
    <Box><Button onClick={load}>Refresh tables</Button></Box>
    {error && <Alert severity="error">{error}</Alert>}
    {message && <Alert severity="success">{message}</Alert>}
    {loading && <Typography>Loading tables...</Typography>}
    {!loading && !tables.length && <Typography>No active tables are configured.</Typography>}
    {tables.map((table) => <Paper key={table.id} variant="outlined" sx={{ p: 2 }}>
      <Stack spacing={1}>
        <Typography variant="h6">{table.name} — {table.zone} ({table.capacity} seats){!Number(table.is_active) && ' — inactive'}</Typography>
        {!table.session ? <Button sx={{ alignSelf: 'start' }} onClick={() => action(`/api/v1/staff/customer-access/tables/${table.id}/open`)}>Open for a party</Button> : <>
          <Typography>Session open{table.session.paid_at ? ' — paid; reset required' : ''}.</Typography>
          <Button color="error" sx={{ alignSelf: 'start' }} onClick={() => {
            if (window.confirm(`End the session for ${table.name}? All customer access will be revoked.`)) action(`/api/v1/staff/customer-access/tables/${table.id}/end`)
          }}>End session / reset table</Button>
        </>}
      </Stack>
    </Paper>)}
  </Stack>
}
