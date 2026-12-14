import { useCallback, useEffect, useRef, useState } from 'react'
import {
  Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, Stack, TextField, Typography,
} from '@mui/material'
import { request } from './api.js'
import OrderAccordion from './OrderAccordion.jsx'

const stations = ['kitchen', 'bar', 'grilling']
const labels = { kitchen: 'Kitchen', bar: 'Bar', grilling: 'Grilling Area' }
const status = (value) => value === 'awaiting_verification' ? 'awaiting verification' : value
const orderStatus = (value) => value === 'in_progress' ? 'active' : value === 'new' ? 'awaiting verification' : status(value)
const color = (value) => ({ preparing: 'warning', ready: 'success', cancelled: 'error' })[value] ?? 'default'

export default function OrderProgress({ user, revision = 0 }) {
  const [orders, setOrders] = useState(null)
  const [timezone, setTimezone] = useState(null)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [selection, setSelection] = useState(null)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const sequence = useRef(0)
  const load = useCallback(async () => {
    const current = ++sequence.current
    try {
      const result = await request('/api/v1/order-progress')
      if (current === sequence.current) { setOrders(result.data); setTimezone(result.timezone); setError('') }
    } catch (err) {
      if (current === sequence.current) setError(err.message)
    }
  }, [])
  useEffect(() => {
    const activeSequence = sequence
    Promise.resolve().then(load)
    const timer = window.setInterval(load, 10000)
    return () => { activeSequence.current++; window.clearInterval(timer) }
  }, [load, revision])
  async function act(path, body) {
    setBusy(true); setError(''); setMessage('')
    try {
      const result = await request(path, { method: 'POST', body })
      setSelection(null); setReason(''); setMessage(result.message)
      await load()
    } catch (err) {
      await load()
      setError(`${err.message} Refresh progress before retrying.`)
    } finally { setBusy(false) }
  }
  const cashier = user.roles.includes('cashier')
  const canCancel = cashier && user.permissions.includes('payments.process')
  const canTransition = user.permissions.includes('orders.manage') ||
    (cashier && (user.permissions.includes('cashier.orders.manage') || user.permissions.includes('payments.process')))
  const displayTime = (value) => new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium', timeStyle: 'short', timeZone: timezone,
  }).format(new Date(value))
  const counts = { preparing: 0, ready: 0, served: 0, cancelled: 0 }
  orders?.forEach((order) => order.items.forEach((item) => {
    if (Object.hasOwn(counts, item.status)) counts[item.status] += Number(item.quantity)
  }))
  return <Stack spacing={2}>
    <Stack direction="row" sx={{ justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: 1 }}>
      <Box><Typography variant="h6">Order progress</Typography>
        <Typography variant="body2" color="text.secondary">Updates every 10 seconds. Counts use item quantities.</Typography></Box>
      <Button disabled={busy} onClick={load}>Refresh</Button>
    </Stack>
    {error && <Alert severity="error">{error}</Alert>}
    {message && <Alert severity="success" onClose={() => setMessage('')}>{message}</Alert>}
    {!orders && !error && <Typography>Loading progress...</Typography>}
    {orders && <>
      <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1 }}>
        <Chip label={`${orders.length} orders`} />
        {Object.entries(counts).map(([name, count]) => <Chip key={name} color={color(name)} label={`${name}: ${count}`} />)}
      </Stack>
      {!orders.length && <Typography>No active orders.</Typography>}
      {orders.map((order) => {
        const active = order.items.filter((item) => item.status !== 'cancelled')
        const total = active.reduce((sum, item) => sum + Number(item.quantity), 0)
        const ready = active.filter((item) => item.status === 'ready').reduce((sum, item) => sum + Number(item.quantity), 0)
        return <OrderAccordion key={order.id} id={order.id} prefix="progress" summary={
          <Stack spacing={0.5} sx={{ width: '100%', pr: 1 }}>
            <Stack direction="row" sx={{ justifyContent: 'space-between', flexWrap: 'wrap', gap: 1 }}>
              <Box>
                <Typography variant="overline" color="text.secondary">TABLE</Typography>
                <Typography variant="h6" component="span" sx={{ display: 'block', fontWeight: 700 }}>{order.table_name}</Typography>
                <Typography variant="body2" component="span" color="text.secondary" sx={{ display: 'block' }}>{order.order_number} · {order.currency} {order.total}</Typography>
              </Box>
              <Chip label={orderStatus(order.status).replaceAll('_', ' ')} size="small" sx={{ textTransform: 'capitalize' }} />
            </Stack>
            <Typography variant="body2">Waiter: {order.assigned_waiter ?? 'Not assigned'} · Ready: {ready} / {total} items</Typography>
            {order.created_at && <Typography variant="body2">Submitted {displayTime(order.created_at)} ({timezone})</Typography>}
            <Typography variant="body2">{stations.map((station) => {
              const lines = active.filter((item) => item.destination === station)
              const all = lines.reduce((sum, item) => sum + Number(item.quantity), 0)
              const prepared = lines.filter((item) => ['ready', 'served'].includes(item.status))
                .reduce((sum, item) => sum + Number(item.quantity), 0)
              return `${labels[station]}: ${prepared}/${all}`
            }).join(' · ')} ready or served</Typography>
          </Stack>
        }>
          <Stack spacing={1.5}>
            {stations.map((station) => {
              const items = order.items.filter((item) => item.destination === station)
              if (!items.length) return null
              return <Box key={station} sx={{ borderTop: 1, borderColor: 'divider', pt: 1 }}>
                <Typography sx={{ fontWeight: 700 }}>{labels[station]}</Typography>
                {items.map((item) => <Stack key={item.id} direction={{ xs: 'column', sm: 'row' }}
                  sx={{ alignItems: { sm: 'center' }, justifyContent: 'space-between', gap: 1, py: 1 }}>
                  <Box>
                    <Typography>{item.quantity} × {item.name}</Typography>
                    {item.modifiers.map((modifier, index) => <Typography key={index} variant="body2">{modifier.group_name}: {modifier.option_name}</Typography>)}
                    {item.notes && <Typography variant="body2">Notes: {item.notes}</Typography>}
                    {item.batch_notes && <Typography variant="body2">Order notes: {item.batch_notes}</Typography>}
                    <Typography variant="body2" color="text.secondary">Price: {order.currency} {item.line_total}</Typography>
                  </Box>
                  <Stack direction="row" sx={{ alignItems: 'center', gap: 1, flexWrap: 'wrap' }}>
                    <Chip size="small" color={color(item.status)} label={status(item.status)} />
                    {canTransition && ['new', 'preparing'].includes(item.status) && <Button variant="contained" color="success" disabled={busy} sx={{ minHeight: 44 }}
                      aria-label={`Mark ${item.name} ready`}
                      onClick={() => act(`/api/v1/order-progress/orders/${order.id}/items/${item.id}/ready`)}>Ready</Button>}
                    {canTransition && item.status === 'ready' && <Button variant="contained" color="inherit" disabled={busy} sx={{ minHeight: 44, bgcolor: 'grey.600', color: 'common.white', '&:hover': { bgcolor: 'grey.700' } }}
                      aria-label={`Mark ${item.name} served`}
                      onClick={() => act(`/api/v1/order-progress/orders/${order.id}/items/${item.id}/served`)}>Serve</Button>}
                    {canCancel && ['new', 'preparing'].includes(item.status) && <Button variant="contained" color="error" disabled={busy} sx={{ minHeight: 44 }}
                      onClick={() => { setReason(''); setSelection({ order, item }) }}>Cancel item</Button>}
                  </Stack>
                </Stack>)}
              </Box>
            })}
          </Stack>
        </OrderAccordion>
      })}
    </>}
    <Dialog open={Boolean(selection)} onClose={busy ? undefined : () => setSelection(null)} fullWidth maxWidth="sm">
      <Box component="form" onSubmit={(event) => {
        event.preventDefault()
        if (selection && reason.trim()) act(`/api/v1/cashier/orders/${selection.order.id}/items/${selection.item.id}/cancel`,
          { version: selection.order.version, reason: reason.trim() })
      }}>
        <DialogTitle>Cancel item</DialogTitle>
        <DialogContent>
          <Typography>Cancel the entire {selection?.item.quantity} × {selection?.item.name} line? Its amount will be removed from the order total.</Typography>
          <TextField autoFocus fullWidth required multiline label="Reason" value={reason} sx={{ mt: 2 }}
            slotProps={{ htmlInput: { maxLength: 1000 } }} onChange={(event) => setReason(event.target.value)} />
        </DialogContent>
        <DialogActions><Button disabled={busy} onClick={() => setSelection(null)}>Back</Button>
          <Button type="submit" color="error" variant="contained" disabled={busy || !reason.trim()}>Confirm cancellation</Button></DialogActions>
      </Box>
    </Dialog>
  </Stack>
}
