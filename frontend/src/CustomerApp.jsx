import { useCallback, useEffect, useRef, useState } from 'react'
import {
  Alert, Box, Button, Checkbox, Chip, Container, Dialog, DialogActions, DialogContent, DialogTitle,
  Divider, FormControlLabel, MenuItem, Paper, Stack, TextField, Typography,
} from '@mui/material'
import { initializeCsrf, request } from './api.js'
import { cents, money } from './money.js'
import { isItemInCategory } from './menuCategories.js'
import defaultProductImage from './assets/default-product.svg'

const fragment = new URLSearchParams(window.location.hash.slice(1))
const scannedToken = fragment.get('qr')
if (scannedToken) window.history.replaceState(null, '', window.location.pathname + window.location.search)
const pendingKey = 'customer-pending-order'

function CustomerApp() {
  const [token, setToken] = useState(scannedToken)
  const [session, setSession] = useState(null)
  const [menu, setMenu] = useState(null)
  const [cart, setCart] = useState([])
  const [cartOpen, setCartOpen] = useState(false)
  const [notes, setNotes] = useState('')
  const [choice, setChoice] = useState(null)
  const [category, setCategory] = useState('')
  const [search, setSearch] = useState('')
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [order, setOrder] = useState(null)
  const [pending, setPending] = useState(() => {
    try {
      const saved = sessionStorage.getItem(pendingKey)
      return saved ? JSON.parse(saved) : null
    } catch { return { invalid: true } }
  })
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const nextCartId = useRef(0)
  const startup = useRef(null)
  const sessionReference = session?.reference
  const orderingEnabled = session?.ordering_enabled

  const refreshSession = useCallback(async () => {
    try {
      const response = await request('/api/v1/customer/table-session')
      setSession(response.data)
    } catch (err) {
      if (err.status === 401) {
        setSession(null); setMenu(null); setCart([]); setOrder(null); setCartOpen(false)
        setError('Table access has ended. Scan the current table QR code again.')
      } else setError(err.message)
    }
  }, [])

  useEffect(() => {
    let active = true
    if (!startup.current) startup.current = initializeCsrf().then(() =>
      scannedToken
        ? request('/api/v1/customer/table-sessions', { method: 'POST', body: { token: scannedToken } })
        : request('/api/v1/customer/table-session'))
    startup.current.then((response) => {
      if (active) { setSession(response.data); setToken(null) }
    })
      .catch((err) => { if (active && err.status !== 401) setError(err.message) })
      .finally(() => { if (active) setLoading(false) })
    return () => { active = false }
  }, [])

  useEffect(() => {
    if (!sessionReference) return undefined
    const timer = window.setInterval(refreshSession, 10000)
    return () => window.clearInterval(timer)
  }, [sessionReference, refreshSession])

  useEffect(() => {
    if (!sessionReference) return undefined
    let active = true
    request('/api/v1/customer/menu').then((response) => {
      if (active) setMenu(response.data)
    }).catch((err) => { if (active) setError(err.message) })
    return () => { active = false }
  }, [sessionReference])

  const refreshOrder = useCallback(async () => {
    const response = await request('/api/v1/customer/order')
    setOrder(response.data)
  }, [])
  useEffect(() => {
    if (!sessionReference || !orderingEnabled) return undefined
    let active = true
    const refresh = () => refreshOrder().catch((err) => { if (active && err.status !== 401) setError(err.message) })
    refresh()
    const timer = window.setInterval(refresh, 10000)
    return () => { active = false; window.clearInterval(timer) }
  }, [sessionReference, orderingEnabled, refreshOrder])

  async function act(action) {
    setError(''); setBusy(true)
    try { await action() } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  async function exchange() {
    await act(async () => {
      await initializeCsrf()
      const response = await request('/api/v1/customer/table-sessions', { method: 'POST', body: { token } })
      setSession(response.data); setToken(null); setCart([]); setMenu(null); setOrder(null)
    })
  }
  async function sendPending(entry, fresh = false) {
    setBusy(true); setError(''); setMessage('')
    try {
      await request('/api/v1/customer/orders', { method: 'POST', body: entry.body, idempotencyKey: entry.key })
      sessionStorage.removeItem(pendingKey); setPending(null); setCart([]); setNotes('')
      setCartOpen(false)
      setMessage('Order submitted. Staff will verify it before preparation.')
      try { await refreshOrder() } catch (err) { setError(`Order submitted, but status refresh failed: ${err.message}`) }
    } catch (err) {
      if (fresh && err.status >= 400 && err.status < 500) {
        sessionStorage.removeItem(pendingKey); setPending(null); setError(err.message)
      } else {
        setError(`${err.message} The result is uncertain. Retry the same order or ask staff to check it.`)
      }
    } finally { setBusy(false) }
  }
  function submitOrder() {
    if (!window.crypto?.getRandomValues) { setError('A secure browser is required to place an order.'); return }
    const key = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('')
    const body = { items: cart.map((line) => ({ menu_item_id: line.item.id, quantity: line.quantity,
      revision: line.item.revision, modifier_option_ids: line.options.map((option) => option.id) })), notes: notes || null }
    const entry = { key, body, reference: session.reference }
    try { sessionStorage.setItem(pendingKey, JSON.stringify(entry)) }
    catch { setError('Cannot safely save this order for retry. Check browser storage settings.'); return }
    setPending(entry)
    sendPending(entry, true)
  }
  async function refreshMenu() {
    await act(async () => {
      const result = await request('/api/v1/customer/menu')
      setMenu(result.data); setCart([]); setChoice(null)
      setMessage('Menu refreshed. Please rebuild and review your cart.')
    })
  }
  function addToCart() {
    const selections = choice.item.modifier_groups.map((group) => ({
      group, selected: group.options.filter((option) => (choice.selected[group.id] ?? []).includes(option.id)),
    }))
    const invalid = selections.find(({ group, selected }) => selected.length < Number(group.min_selections) || selected.length > Number(group.max_selections))
    if (invalid) {
      setError(`Choose between ${invalid.group.min_selections} and ${invalid.group.max_selections} options for ${invalid.group.name}.`)
      return
    }
    const options = selections.flatMap(({ group, selected }) => selected.map((option) => ({ ...option, group_name: group.name })))
    const unit = cents(choice.item.price) + options.reduce((total, option) => total + cents(option.price_adjustment), 0n)
    if (unit < 0n) { setError('These options result in an invalid price. Please ask staff for help.'); return }
    setCart([...cart, { key: nextCartId.current++, item: choice.item, options, quantity: 1, unit }])
    setChoice(null); setError('')
  }
  const total = cart.reduce((sum, line) => sum + line.unit * BigInt(line.quantity), 0n)
  const visibleItems = menu?.items.filter((item) => isItemInCategory(item, category, menu.categories) && item.name.toLowerCase().includes(search.trim().toLowerCase())) ?? []
  return <Container maxWidth="md" component="main" sx={{ pt: { xs: 2, sm: 3 }, pb: menu && session ? 10 : 3, overflowWrap: 'anywhere' }}>
    <Stack spacing={2}>
      <Paper elevation={0} sx={{ p: { xs: 2.5, sm: 3 }, borderRadius: 3, bgcolor: '#401D1B', color: '#FFF9EC' }}>
        <Typography variant="overline" sx={{ color: '#F0C46C', letterSpacing: 1.5, fontWeight: 700 }}>A taste of Negros</Typography>
        <Typography variant="h4" component="h1" sx={{ fontWeight: 800 }}>Cansi House 3</Typography>
        <Typography sx={{ color: '#F1DCC7', mt: 0.5 }}>Browse the menu and order from your table.</Typography>
      </Paper>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {message && <Alert severity="success" onClose={() => setMessage('')}>{message}</Alert>}
      {loading ? <Typography>Loading...</Typography> : token ? <Paper variant="outlined" sx={{ p: 2 }}>
        <Typography>Could not assign this table. Please retry or ask staff for help.</Typography>
        <Button disabled={busy} onClick={exchange} variant="contained">Retry table assignment</Button>
      </Paper> : !session ? <Alert severity="info">Scan the QR code at your table to start.</Alert> : <>
        <Paper variant="outlined" sx={{ p: 2, borderRadius: 3 }}>
          <Stack direction="row" sx={{ alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 1 }}>
            <Box>
              <Typography variant="overline" color="text.secondary">YOUR TABLE</Typography>
              <Typography variant="h6" sx={{ fontWeight: 700 }}>{session.table.name} — {session.table.zone}</Typography>
              <Typography variant="body2" color="text.secondary">{session.table.capacity} seats · Dining session open</Typography>
            </Box>
          </Stack>
          <Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>Your order will be verified by staff before preparation.</Typography>
        </Paper>
        <>
          {!session.ordering_enabled && <Alert severity="warning">Ordering is not available yet. You can browse and prepare a cart, but it will not be sent to staff.</Alert>}
          {pending && <Alert severity="warning">
            {pending.invalid ? 'A saved order retry cannot be read. Ask staff to check your table before clearing it.'
              : 'An order may already have been submitted. Retry the same order or ask staff to check it.'}
            {!pending.invalid && pending.reference === session.reference && <Button disabled={busy} onClick={() => sendPending(pending)}>Retry same order</Button>}
            <Button disabled={busy} onClick={() => {
              if (window.confirm('Only clear this after staff have checked whether the order was submitted. Clearing it too early can cause a duplicate. Clear it?')) {
                sessionStorage.removeItem(pendingKey); setPending(null); setCart([])
              }
            }}>Clear after staff check</Button>
          </Alert>}
          {order && <Paper variant="outlined" sx={{ p: 2, borderRadius: 3 }}>
            <Typography variant="h6">Shared order — {order.status.replaceAll('_', ' ')}</Typography>
            <Typography>{order.order_number} · {order.currency} {order.subtotal}</Typography>
            {order.items.map((item) => <Box key={item.id} sx={{ mt: 1 }}>
              <Typography>{item.quantity} × {item.name} — {item.status.replaceAll('_', ' ')}</Typography>
              {item.modifiers.map((modifier, index) => <Typography key={index} variant="body2">{modifier.group_name}: {modifier.option_name}</Typography>)}
              {item.notes && <Typography variant="body2">Notes: {item.notes}</Typography>}
            </Box>)}
            <Button onClick={() => refreshOrder().catch((err) => setError(err.message))}>Refresh order</Button>
          </Paper>}
          {!menu ? <Typography>Loading menu...</Typography> : <>
            <Box>
              <Typography variant="h5" component="h2" sx={{ fontWeight: 700 }}>Explore the menu</Typography>
              <Typography variant="body2" color="text.secondary">Find your favorites and customize your meal.</Typography>
            </Box>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
              <TextField label="Search menu" value={search} onChange={(e) => setSearch(e.target.value)} fullWidth />
              <TextField select label="Category" value={category} onChange={(e) => setCategory(e.target.value)} fullWidth>
                <MenuItem value="">All</MenuItem>
                {menu.categories.map((row) => <MenuItem key={row.id} value={row.id}>{row.name}</MenuItem>)}
              </TextField>
            </Stack>
            <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: 'repeat(2, minmax(0, 1fr))' }, gap: 2 }}>
            {visibleItems.map((item) => <Paper key={item.id} variant="outlined" sx={{ p: 1.5, borderRadius: 3, display: 'flex' }}>
              <Stack spacing={1} sx={{ width: '100%', minWidth: 0 }}>
                <Box component="img" src={item.image_path || defaultProductImage} alt="" loading="lazy"
                  onError={(event) => {
                    if (event.currentTarget.getAttribute('src') !== defaultProductImage) event.currentTarget.src = defaultProductImage
                  }}
                  sx={{ width: '100%', height: 150, objectFit: 'contain', borderRadius: 1, bgcolor: '#F8EBD2' }} />
                <Typography variant="h6" sx={{ fontWeight: 700, lineHeight: 1.3 }}>{item.name}</Typography>
                {item.description && <Typography variant="body2" color="text.secondary">{item.description}</Typography>}
                <Box sx={{ flexGrow: 1 }} />
                <Stack direction="row" sx={{ alignItems: 'center', justifyContent: 'space-between', gap: 1, flexWrap: 'wrap' }}>
                  <Typography sx={{ fontWeight: 700 }}>{menu.currency} {item.price}</Typography>
                  {item.availability !== 'available' && <Chip size="small" label="Unavailable" />}
                </Stack>
                <Button variant="outlined" disabled={Boolean(pending) || item.availability !== 'available' || order?.status === 'bill_out'} onClick={() => { setChoice({ item, selected: {} }); setError('') }}>Choose options</Button>
              </Stack>
            </Paper>)}
            </Box>
            {!visibleItems.length && <Typography>No menu items match your selection.</Typography>}
            <Dialog open={Boolean(choice)} onClose={() => { setChoice(null); setError('') }} fullWidth maxWidth="xs" aria-labelledby="item-options-title">
              {choice && <>
                <DialogTitle id="item-options-title">{choice.item.name} options</DialogTitle>
                <DialogContent dividers>
                <Stack spacing={1}>
                {error && <Alert severity="error">{error}</Alert>}
                <Typography color="text.secondary">{menu.currency} {choice.item.price}</Typography>
                {choice.item.modifier_groups.map((group) => <Box key={group.id}>
                  <Typography>{group.name} — select {group.min_selections} to {group.max_selections}</Typography>
                  {group.options.map((option) => <FormControlLabel key={option.id} label={`${option.name} (${menu.currency} ${option.price_adjustment})`} control={<Checkbox
                    checked={(choice.selected[group.id] ?? []).includes(option.id)}
                    onChange={(event) => {
                      const old = choice.selected[group.id] ?? []
                      const selected = event.target.checked ? [...old, option.id] : old.filter((id) => id !== option.id)
                      setChoice({ ...choice, selected: { ...choice.selected, [group.id]: selected } })
                    }}
                  />} />)}
                </Box>)}
              </Stack>
              </DialogContent>
              <DialogActions><Button onClick={() => { setChoice(null); setError('') }}>Cancel</Button><Button variant="contained" disabled={Boolean(pending)} onClick={addToCart}>Add to cart</Button></DialogActions>
              </>}
            </Dialog>
            <Dialog open={cartOpen} onClose={() => setCartOpen(false)} fullWidth maxWidth="sm" aria-labelledby="customer-cart-title">
              <DialogTitle id="customer-cart-title">Your cart</DialogTitle>
              <DialogContent dividers>
              <Stack spacing={1}>
                {error && <Alert severity="error">{error}</Alert>}
                {pending && <Alert severity="warning">Close the cart to review the pending order retry options.</Alert>}
                {!cart.length && <Typography>Your cart is empty.</Typography>}
                {cart.map((line) => <Box key={line.key}>
                  <Typography>{line.item.name} — {menu.currency} {money(line.unit)} × {line.quantity}</Typography>
                  {line.options.map((option) => <Typography variant="body2" key={option.id}>{option.group_name}: {option.name} ({menu.currency} {option.price_adjustment})</Typography>)}
                  <Stack direction="row">
                    <Button disabled={Boolean(pending) || line.quantity <= 1} onClick={() => setCart(cart.map((item) => item.key === line.key ? { ...item, quantity: item.quantity - 1 } : item))}>−</Button>
                    <Button disabled={Boolean(pending) || line.quantity >= 50} onClick={() => setCart(cart.map((item) => item.key === line.key ? { ...item, quantity: item.quantity + 1 } : item))}>+</Button>
                    <Button disabled={Boolean(pending)} color="error" onClick={() => setCart(cart.filter((item) => item.key !== line.key))}>Remove</Button>
                  </Stack>
                </Box>)}
                <TextField label="Order notes" multiline disabled={Boolean(pending)} value={notes} slotProps={{ htmlInput: { maxLength: 1000 } }} onChange={(e) => setNotes(e.target.value)} />
                <Divider sx={{ my: 1 }} />
                <Typography sx={{ fontWeight: 700 }}>Estimated subtotal: {menu.currency} {money(total)}</Typography>
                <Typography variant="body2">Prices include tax and can change. No service charge is added.</Typography>
                <Button disabled={busy || Boolean(pending)} onClick={refreshMenu}>Refresh menu and clear cart</Button>
              </Stack>
              </DialogContent>
              <DialogActions>
                <Button onClick={() => setCartOpen(false)}>Continue shopping</Button>
                <Button variant="contained" disabled={!session.ordering_enabled || busy || Boolean(pending) || !cart.length || order?.status === 'bill_out'} onClick={submitOrder}>
                  {session.ordering_enabled ? 'Place order' : 'Place order — unavailable'}
                </Button>
              </DialogActions>
            </Dialog>
          </>}
        </>
      </>}
    </Stack>
    {session && menu && <Box sx={{ position: 'fixed', bottom: 16, left: 16, right: 16, zIndex: (theme) => theme.zIndex.appBar, display: 'flex', justifyContent: 'center', pointerEvents: 'none' }}>
      <Button onClick={() => setCartOpen(true)} variant="contained" sx={{ pointerEvents: 'auto', boxShadow: 4 }}>
        View cart ({cart.reduce((sum, line) => sum + line.quantity, 0)}) · {menu.currency} {money(total)}
      </Button>
    </Box>}
  </Container>
}

export default CustomerApp
