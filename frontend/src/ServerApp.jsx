import { useCallback, useEffect, useRef, useState } from 'react'
import { Alert, Avatar, Box, Button, Chip, Container, Dialog, DialogContent, DialogTitle, Fab, Paper, Stack, SvgIcon, Tab, Tabs, TextField, Typography } from '@mui/material'
import { initializeCsrf, request } from './api.js'
import { CashierPanel, DiscountReviewPanel, StationPanel } from './OperationPanels.jsx'
import { OrderItemForm } from './OrderItemForm.jsx'
import CashierOrderPanel from './CashierOrderPanel.jsx'
import OrderProgress from './OrderProgress.jsx'
import OrderAccordion from './OrderAccordion.jsx'
import AttendanceControls from './AttendanceControls.jsx'

const pendingKey = 'server-pending-order-addition'

function EditLine({ item, order, save, cancel, busy }) {
  const [quantity, setQuantity] = useState(item.quantity)
  const [notes, setNotes] = useState(item.notes ?? '')
  return <Stack component="form" spacing={1} onSubmit={(event) => {
    event.preventDefault()
    save(`/api/v1/staff/orders/${order.id}/items/${item.id}`, {
      quantity: Number(quantity), notes: notes || null, version: order.version,
    })
  }}>
    <TextField label="Quantity" type="number" value={quantity} required
      slotProps={{ htmlInput: { min: 1, max: 50, step: 1 } }} onChange={(e) => setQuantity(e.target.value)} />
    <TextField label="Item notes" value={notes} multiline slotProps={{ htmlInput: { maxLength: 1000 } }} onChange={(e) => setNotes(e.target.value)} />
    <Typography variant="body2">Station is assigned automatically from the item.</Typography>
    <Stack direction="row"><Button type="submit" disabled={busy}>Save</Button><Button disabled={busy} onClick={cancel}>Cancel</Button></Stack>
  </Stack>
}

function OrderCard({ order, busy, action, edit, setEdit, add }) {
  const canAdd = ['new', 'in_progress', 'ready_to_serve', 'served'].includes(order.status)
  const readyCount = order.items.filter((item) => item.status === 'ready').length
  return <OrderAccordion id={order.id} summary={
      <Stack direction="row" sx={{ alignItems: 'start', justifyContent: 'space-between', flexWrap: 'wrap', gap: 1 }}>
        <Box>
          <Typography variant="overline" color="text.secondary">TABLE</Typography>
          <Typography variant="h6" component="span" sx={{ display: 'block', fontWeight: 700 }}>{order.table_name}</Typography>
          <Typography variant="body2" component="span" color="text.secondary" sx={{ display: 'block' }}>{order.order_number} · {order.currency} {order.subtotal}</Typography>
        </Box>
        <Stack direction="row" sx={{ flexWrap: 'wrap', gap: 1 }}>
          {readyCount > 0 && <Chip label={`${readyCount} ready ${readyCount === 1 ? 'line' : 'lines'}`} color="success" size="small" />}
          <Chip label={order.status.replaceAll('_', ' ')} color={order.status === 'ready_to_serve' ? 'success' : 'default'} size="small" sx={{ textTransform: 'capitalize' }} />
        </Stack>
      </Stack>
    }>
    <Stack spacing={1}>
      {order.batches.map((batch) => <Box key={batch.id} sx={{ borderTop: 1, borderColor: 'divider', pt: 1 }}>
        <Stack direction="row" sx={{ justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: 1, my: 1 }}>
          <Typography sx={{ fontWeight: 700 }}>Batch #{batch.id}</Typography>
          <Chip label={batch.status.replaceAll('_', ' ')} size="small" variant="outlined" sx={{ textTransform: 'capitalize' }} />
        </Stack>
        {batch.notes && <Typography>Order notes: {batch.notes}</Typography>}
        {order.items.filter((item) => item.batch_id === batch.id).map((item) => <Box key={item.id} sx={{ p: 1.5, my: 1, bgcolor: '#FBF5E9', borderRadius: 2 }}>
          <Typography sx={{ fontWeight: 700 }}>{item.quantity} × {item.name}</Typography>
          <Typography variant="body2" color="text.secondary">{item.status.replaceAll('_', ' ')} · Station: {item.destination} · {order.currency} {item.line_total}</Typography>
          {item.modifiers.map((modifier, index) => <Typography key={index} variant="body2">{modifier.group_name}: {modifier.option_name}</Typography>)}
          {item.notes && <Typography variant="body2">Notes: {item.notes}</Typography>}
          {edit?.id === item.id ? <EditLine item={item} order={edit.order} busy={busy} cancel={() => setEdit(null)}
            save={(path, body) => action(path, 'PATCH', body, () => setEdit(null))} /> : <>
            {item.status === 'awaiting_verification' && batch.status === 'awaiting_verification' &&
              <Button disabled={busy} onClick={() => setEdit({ id: item.id, order })}>Edit quantity / notes</Button>}
            {item.status === 'ready' && <Button disabled={busy} variant="contained" color="inherit" sx={{ mt: 1, minHeight: 44, bgcolor: 'grey.600', color: 'common.white', '&:hover': { bgcolor: 'grey.700' } }}
              aria-label={`Mark ${item.name} served for ${order.table_name}`}
              onClick={() => action(`/api/v1/staff/orders/${order.id}/serve`, 'POST', { item_ids: [item.id] })}>
              {Number(item.quantity) > 1 ? `Serve all ${item.quantity}` : 'Serve'}
            </Button>}
          </>}
        </Box>)}
        {batch.status === 'awaiting_verification' && <Button disabled={busy || Boolean(edit)} variant="outlined"
          onClick={() => {
            if (window.confirm('Verify this batch and send its items to their assigned stations?')) action(`/api/v1/staff/batches/${batch.id}/verify`, 'POST', { version: order.version })
          }}>Verify and route batch</Button>}
      </Box>)}
      {canAdd && <Button disabled={busy || Boolean(edit)} onClick={() => add(order)}>Add item</Button>}
      {order.status === 'served' && <Button disabled={busy || Boolean(edit)} variant="contained" onClick={() => {
        if (window.confirm('Send this bill to the cashier? No further items can be added.')) action(`/api/v1/staff/orders/${order.id}/bill-out`, 'POST')
      }}>Send bill to cashier</Button>}
      {order.status === 'bill_out' && <Typography>Bill sent to cashier. Waiting for payment.</Typography>}
    </Stack>
  </OrderAccordion>
}

export default function ServerApp() {
  const [user, setUser] = useState(null)
  const [checking, setChecking] = useState(true)
  const [credentials, setCredentials] = useState({ username: '', password: '' })
  const [tab, setTab] = useState('orders')
  const [cashierTakeOrderOpened, setCashierTakeOrderOpened] = useState(false)
  const [orderView, setOrderView] = useState('all')
  const [takingOrder, setTakingOrder] = useState(false)
  const [progressRevision, setProgressRevision] = useState(0)
  const [orders, setOrders] = useState(null)
  const [menu, setMenu] = useState(null)
  const [adding, setAdding] = useState(null)
  const [editing, setEditing] = useState(null)
  const [pending, setPending] = useState(() => {
    const saved = sessionStorage.getItem(pendingKey)
    return saved ? JSON.parse(saved) : null
  })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const startup = useRef(null)
  const loadSequence = useRef(0)
  const load = useCallback(async () => {
    const sequence = ++loadSequence.current
    try {
      const result = await request('/api/v1/staff/orders')
      if (sequence === loadSequence.current) setOrders(result.data)
    } catch (err) {
      if (sequence === loadSequence.current) throw err
    }
  }, [])
  useEffect(() => {
    let active = true
    if (!startup.current) startup.current = initializeCsrf().then(() => request('/api/v1/auth/me'))
    startup.current.then((result) => { if (active) setUser(result.data) })
      .catch((err) => { if (active && err.status !== 401) setError(err.message) })
      .finally(() => { if (active) setChecking(false) })
    return () => { active = false }
  }, [])
  useEffect(() => {
    if (!user?.permissions.includes('orders.manage')) return undefined
    let active = true
    const activeSequence = loadSequence
    const refresh = () => load().catch((err) => { if (active) setError(err.message) })
    refresh()
    const timer = window.setInterval(refresh, 10000)
    return () => { active = false; activeSequence.current++; window.clearInterval(timer) }
  }, [user, load])
  async function action(path, method = 'POST', body, success) {
    setBusy(true); setError(''); setMessage('')
    try {
      const result = await request(path, { method, ...(body ? { body } : {}) })
      if (success) success()
      setMessage(result.message ?? 'Updated.')
      await load()
    } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  async function openAdd(order) {
    setBusy(true); setError('')
    try { setMenu((await request('/api/v1/staff/menu')).data); setAdding(order) } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  async function sendPending(entry, fresh = false) {
    setBusy(true); setError(''); setMessage('')
    try {
      await request(`/api/v1/staff/orders/${entry.orderId}/batches`, { method: 'POST', body: entry.body, idempotencyKey: entry.key })
      sessionStorage.removeItem(pendingKey); setPending(null); setAdding(null)
      setMessage('Item added as a new batch. Verify it to route it to the station.')
      try { await load() } catch (err) { setError(`Item added, but refresh failed: ${err.message}`) }
    } catch (err) {
      if (fresh && err.status >= 400 && err.status < 500) {
        sessionStorage.removeItem(pendingKey); setPending(null); setError(err.message)
      } else {
        setPending(entry)
        setError(`${err.message} The earlier result is uncertain; check the order and retry the same addition.`)
      }
    } finally { setBusy(false) }
  }
  function submitAddition(order, body, name) {
    if (!window.crypto?.getRandomValues) { setError('A secure browser is required to add items.'); return }
    const bytes = window.crypto.getRandomValues(new Uint8Array(16))
    const key = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
    const entry = { orderId: order.id, table: order.table_name, name, body, userId: user.id, key }
    try { sessionStorage.setItem(pendingKey, JSON.stringify(entry)) }
    catch { setError('Cannot safely save this request for retry. Check your browser storage settings.'); return }
    setPending(entry)
    sendPending(entry, true)
  }
  const sections = user ? [
    ...(user.permissions.includes('orders.manage') ? ['orders'] : []),
    ...['kitchen', 'bar', 'grilling'].filter((station) => user.permissions.includes(`station.${station}.update`)),
    ...(user.permissions.includes('cashier.orders.manage') ? ['cashier-orders', 'cashier-take-order'] : []),
    ...(user.permissions.includes('payments.process') ? ['cashier'] : []),
    ...(user.permissions.includes('discounts.approve') ? ['discounts'] : []),
  ] : []
  const activeTab = sections.includes(tab) ? tab : sections[0]
  if (checking) return <Container maxWidth="sm" sx={{ py: 3 }}>Loading session...</Container>
  return <Container component="main" maxWidth={['kitchen', 'bar', 'grilling', 'cashier', 'cashier-orders', 'cashier-take-order'].includes(activeTab) ? 'md' : 'sm'} sx={{ pt: 3, pb: activeTab === 'orders' ? 'calc(96px + env(safe-area-inset-bottom))' : 3, overflowWrap: 'anywhere' }}>
    <Stack spacing={2}>
      <Paper elevation={0} sx={{ p: { xs: 2.5, sm: 3 }, borderRadius: 3, bgcolor: '#401D1B', color: '#FFF9EC' }}>
        <Typography variant="overline" sx={{ color: '#F0C46C', letterSpacing: 1.4, fontWeight: 700 }}>Cansi House 3</Typography>
        <Typography variant="h4" component="h1" sx={{ fontWeight: 800 }}>Staff operations</Typography>
        <Typography sx={{ color: '#F1DCC7', mt: 0.5 }}>Orders and preparation, in one place.</Typography>
      </Paper>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {message && <Alert severity="success" onClose={() => setMessage('')}>{message}</Alert>}
      {!user ? <Paper component="form" variant="outlined" sx={{ p: { xs: 2, sm: 3 }, borderRadius: 3 }} onSubmit={async (event) => {
        event.preventDefault(); setBusy(true); setError('')
        try {
          await initializeCsrf()
          const result = await request('/api/v1/auth/login', { method: 'POST', body: credentials })
          setCredentials({ username: '', password: '' }); setMessage(''); setUser(result.data)
        } catch (err) { setError(err.message) } finally { setBusy(false) }
      }}><Stack spacing={2}>
        <Typography variant="h6">Staff sign in</Typography>
        <TextField label="Username" autoComplete="username" required value={credentials.username} onChange={(e) => setCredentials({ ...credentials, username: e.target.value })} />
        <TextField label="Password" type="password" autoComplete="current-password" required value={credentials.password} onChange={(e) => setCredentials({ ...credentials, password: e.target.value })} />
        <Button type="submit" variant="contained" disabled={busy}>Sign in</Button>
        <Typography variant="body2" color="text.secondary">Forgot your password? Contact an administrator.</Typography>
      </Stack></Paper> : <>
        <Paper variant="outlined" sx={{ p: 1.5, borderRadius: 3 }}>
        <Stack direction="row" spacing={1.5} sx={{ alignItems: 'center', justifyContent: 'space-between' }}>
          <Stack direction="row" spacing={1.5} sx={{ alignItems: 'center', minWidth: 0 }}>
            <Avatar aria-hidden="true" sx={{ bgcolor: 'primary.main', width: 40, height: 40 }}>{user.name?.slice(0, 1).toUpperCase()}</Avatar>
            <Box sx={{ minWidth: 0 }}><Typography sx={{ fontWeight: 700 }}>{user.name}</Typography><Typography variant="body2" color="text.secondary">Signed in</Typography></Box>
          </Stack>
          <Button disabled={busy} onClick={async () => {
            setBusy(true); setError('')
            try { await request('/api/v1/auth/logout', { method: 'POST' }); setUser(null); setMessage(''); setOrders(null); setAdding(null); setEditing(null); setCashierTakeOrderOpened(false); setTab((current) => current === 'cashier-take-order' ? 'cashier-orders' : current) }
            catch (err) { setError(err.message) } finally { setBusy(false) }
          }}>Sign out</Button>
        </Stack></Paper>
        {!sections.length ? <Alert severity="warning">You do not have permission to use operational screens.</Alert> : <>
          {!user.roles.includes('admin') && <Paper variant="outlined" sx={{ p: 1.5, borderRadius: 3 }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ alignItems: { sm: 'center' }, justifyContent: 'space-between' }}>
            <Typography variant="body2" color="text.secondary">Managers, servers and cashiers must time in before operational changes.</Typography>
            <AttendanceControls />
          </Stack></Paper>}
          <Paper variant="outlined" sx={{ borderRadius: 2, overflow: 'hidden' }}>
          <Tabs value={activeTab} variant="scrollable" scrollButtons="auto" onChange={(_, value) => {
            setTab(value)
            if (value === 'cashier-take-order') setCashierTakeOrderOpened(true)
          }} aria-label="Staff workspaces">
            {sections.map((section) => <Tab key={section} value={section} label={section === 'orders' ? 'Waiter / Server' : section === 'cashier-orders' ? 'Customer orders' : section === 'cashier-take-order' ? 'Take order' : section === 'discounts' ? 'Discount review' : section} />)}
          </Tabs></Paper>
          {activeTab === 'orders' && <>
          <Stack direction="row" sx={{ justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: 1 }}>
            <Box><Typography variant="h6" sx={{ fontWeight: 700 }}>Active orders</Typography>
              <Typography variant="body2" color="text.secondary">Station tickets and receipts use the local Windows COM4 printing prototype; physical output is not confirmed by the backend.</Typography></Box>
            <Button variant="outlined" disabled={busy} onClick={() => action('/api/v1/staff/orders', 'GET')}>Refresh orders</Button>
          </Stack>
          {pending && <Alert severity="warning">
            Addition of {pending.name} to {pending.table} has an uncertain result.
            {pending.userId === user.id ? <Button disabled={busy} onClick={() => sendPending(pending, false)}>Retry same addition</Button>
              : ' Sign in as the original server to retry it.'}
            {pending.userId === user.id && <Button disabled={busy} onClick={() => {
              if (window.confirm('Only clear this after checking the order and confirming whether the item was added. Clearing an unresolved request can cause a duplicate. Clear it?')) {
                sessionStorage.removeItem(pendingKey); setPending(null)
              }
            }}>Clear after checking</Button>}
          </Alert>}
          {adding && menu && !pending && <OrderItemForm key={adding.id} order={adding} menu={menu} submit={submitAddition} cancel={() => setAdding(null)} busy={busy} />}
          <Tabs value={orderView} onChange={(_, value) => setOrderView(value)} aria-label="Order views" variant="scrollable" scrollButtons="auto">
            <Tab value="all" label="All orders" disabled={Boolean(editing)} />
            <Tab value="progress" label="Order progress" disabled={Boolean(editing)} />
          </Tabs>
          {orderView === 'progress' ? <OrderProgress user={user} revision={progressRevision} /> : <>
          {!orders && !error && <Typography>Loading orders...</Typography>}
          {orders && !orders.some((order) => order.status !== 'bill_out') && <Paper variant="outlined" sx={{ p: 3, borderRadius: 3, textAlign: 'center' }}>
            <Typography>No active orders.</Typography>
          </Paper>}
          {orders?.filter((order) => order.status !== 'bill_out').map((order) => <OrderCard key={order.id} order={order} busy={busy || Boolean(pending)} action={action} edit={editing}
            setEdit={setEditing} add={openAdd} />)}
          </>}
          <Fab color="primary" variant="extended" aria-label="Take order" disabled={Boolean(editing)}
            onClick={() => setTakingOrder(true)}
            sx={{ position: 'fixed', right: 'max(16px, env(safe-area-inset-right))', bottom: 'calc(16px + env(safe-area-inset-bottom))' }}>
            <SvgIcon sx={{ mr: 1 }}><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6z" /></SvgIcon>Take order
          </Fab>
          <Dialog open={takingOrder} onClose={() => setTakingOrder(false)} keepMounted fullWidth maxWidth="md">
            <DialogTitle>Take order <Button onClick={() => setTakingOrder(false)}>Close</Button></DialogTitle>
            <DialogContent><CashierOrderPanel user={user} waiter onSubmitted={async (result) => {
              setMessage(`Batch #${result.batch_id} for ${result.order_number} awaits verification.`)
              try { await load() } catch (err) { setError(`Order submitted, but order list refresh failed: ${err.message}`) }
              finally { setProgressRevision((value) => value + 1); setTakingOrder(false) }
            }} /></DialogContent>
          </Dialog>
          </>}
          {['kitchen', 'bar', 'grilling'].includes(activeTab) && <StationPanel key={activeTab} station={activeTab} />}
          {activeTab === 'cashier' && <CashierPanel user={user} />}
          {activeTab === 'cashier-orders' && <OrderProgress user={user} />}
          {cashierTakeOrderOpened && sections.includes('cashier-take-order') &&
            <Box hidden={activeTab !== 'cashier-take-order'}><CashierOrderPanel user={user} /></Box>}
          {activeTab === 'discounts' && <DiscountReviewPanel user={user} />}
        </>}
      </>}
    </Stack>
  </Container>
}
