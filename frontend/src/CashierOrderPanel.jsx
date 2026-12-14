import { useCallback, useEffect, useRef, useState } from 'react'
import { Alert, Box, Button, MenuItem, Paper, Stack, TextField, Typography } from '@mui/material'
import { request } from './api.js'
import { cents, money } from './money.js'
import { OrderItemForm } from './OrderItemForm.jsx'

export default function CashierOrderPanel({ user, waiter = false, onSubmitted }) {
  const pendingKey = waiter ? 'waiter-pending-first-order' : 'cashier-pending-order'
  const orderPrefix = waiter ? 'staff' : 'cashier'
  const [tables, setTables] = useState(null)
  const [menu, setMenu] = useState(null)
  const [tableId, setTableId] = useState('')
  const [cart, setCart] = useState([])
  const [category, setCategory] = useState('')
  const [formKey, setFormKey] = useState(0)
  const [pending, setPending] = useState(() => {
    try {
      const saved = sessionStorage.getItem(pendingKey)
      return saved ? JSON.parse(saved) : null
    } catch { return { invalid: true } }
  })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const sending = useRef(false)
  const load = useCallback(async () => {
    const [tableResult, menuResult] = await Promise.all([
      request('/api/v1/staff-ordering/tables'), request(waiter ? '/api/v1/staff/menu' : '/api/v1/cashier/order-menu'),
    ])
    setTables(tableResult.data); setMenu(menuResult.data)
  }, [waiter])
  useEffect(() => {
    let active = true
    Promise.resolve().then(load).catch((err) => { if (active) setError(err.message) })
    return () => { active = false }
  }, [load])

  const table = tables?.find((row) => String(row.table_id) === String(tableId))
  const total = cart.reduce((sum, line) => sum + line.unit * BigInt(line.input.quantity), 0n)

  function addItem(_, body) {
    const input = body.items[0]
    const item = menu.items.find((row) => row.id === input.menu_item_id)
    const options = item.modifier_groups.flatMap((group) => group.options
      .filter((option) => input.modifier_option_ids.includes(option.id))
      .map((option) => ({ ...option, group_name: group.name })))
    const unit = cents(item.price) + options.reduce((sum, option) => sum + cents(option.price_adjustment), 0n)
    if (unit < 0n) { setError('These options result in an invalid price.'); return }
    setCart((lines) => [...lines, { input, name: item.name, options, unit }])
    setFormKey((key) => key + 1); setError('')
  }

  async function sendPending(entry, fresh = false) {
    if (sending.current) return
    sending.current = true; setBusy(true); setError(''); setMessage('')
    try {
      const result = await request(`/api/v1/${orderPrefix}/dining-sessions/${entry.sessionId}/orders`, {
        method: 'POST', body: entry.body, idempotencyKey: entry.key,
      })
      sessionStorage.removeItem(pendingKey); setPending(null); setCart([])
      setMessage(waiter
        ? `Batch #${result.data.batch_id} for ${entry.table} awaits verification. Order ${result.data.order_number}.`
        : `Batch #${result.data.batch_id} for ${entry.table} was verified and routed. Order ${result.data.order_number}.`)
      try { await load() } catch (err) { setError(`Order submitted, but refresh failed: ${err.message}`) }
      if (onSubmitted) {
        try { await onSubmitted(result.data) } catch (err) { setError(`Order submitted, but order list refresh failed: ${err.message}`) }
      }
    } catch (err) {
      if (fresh && err.status >= 400 && err.status < 500 && err.status !== 408) {
        sessionStorage.removeItem(pendingKey); setPending(null); setError(err.message)
      } else {
        setError(`${err.message} The result is uncertain. Retry the same order or ask staff to check it.`)
      }
    } finally { sending.current = false; setBusy(false) }
  }

  function submit() {
    if (sending.current || !table?.session_id || !cart.length || pending) return
    const next = waiter ? 'The batch will await waiter verification.' : 'Items will be verified and sent to their stations.'
    if (!window.confirm(`Submit ${cart.length} item line(s) for ${table.table_name}, ${menu.currency} ${money(total)}? ${next}`)) return
    if (!window.crypto?.getRandomValues) { setError('A secure browser is required to place orders.'); return }
    const key = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('')
    const entry = { key, body: { items: cart.map((line) => line.input) }, sessionId: table.session_id,
      table: table.table_name, userId: user.id, lines: cart.map((line) => `${line.input.quantity} × ${line.name}`) }
    try { sessionStorage.setItem(pendingKey, JSON.stringify(entry)) }
    catch { setError('Cannot safely save this order for retry. Check browser storage settings.'); return }
    setPending(entry)
    sendPending(entry, true)
  }

  return <Stack spacing={2}>
    <Typography variant="h6">Order for a customer</Typography>
    <Typography variant="body2">Choose an available or open, unpaid table. {waiter
      ? 'Submit the order, then verify the batch to send it to its assigned stations.'
      : 'Submitting verifies your batch and routes it to the assigned stations. A waiter or cashier can serve ready items; a waiter sends the bill to the cashier.'}</Typography>
    <Typography variant="body2">Station print submissions use the local Windows COM4 prototype; physical output is not confirmed by the backend.</Typography>
    {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
    {message && <Alert severity="success" onClose={() => setMessage('')}>{message}</Alert>}
    {pending && <Alert severity="warning">
      {pending.invalid ? 'The saved order retry cannot be read. Check the order with staff before clearing it.'
        : `The order for ${pending.table} has an uncertain result.`}
      {pending.lines && <Typography variant="body2">{pending.lines.join(', ')}</Typography>}
      {!pending.invalid && pending.userId === user.id && <Button disabled={busy} onClick={() => sendPending(pending)}>Retry same order</Button>}
      {!pending.invalid && pending.userId !== user.id && ' Sign in as the original staff member to retry it.'}
      {(pending.invalid || pending.userId === user.id) && <Button disabled={busy} onClick={() => {
        if (window.confirm('Only clear this after checking whether the order was submitted. Clearing an unresolved request can cause a duplicate. Clear it?')) {
          sessionStorage.removeItem(pendingKey); setPending(null); setCart([])
        }
      }}>Clear after checking</Button>}
    </Alert>}
    <Button disabled={busy || Boolean(pending)} onClick={async () => {
      if (cart.length && !window.confirm('Refreshing the menu clears the current cart. Continue?')) return
      setBusy(true); setError('')
      try { await load(); setCart([]); setFormKey((key) => key + 1) } catch (err) { setError(err.message) } finally { setBusy(false) }
    }}>Refresh tables and menu</Button>
    {!tables && !error && <Typography>Loading tables and menu...</Typography>}
    {tables && !tables.length && <Alert severity="info">No eligible tables are available. Available tables need an active QR code; sessions with cancelled orders or abandoned sessions require a reset.</Alert>}
    {tables && <TextField select label="Table" value={tableId} disabled={busy || Boolean(pending)} onChange={(event) => {
      if (cart.length && !window.confirm('Changing tables clears the current cart. Continue?')) return
      setTableId(event.target.value); setCart([]); setFormKey((key) => key + 1)
    }}>
      {tables.map((row) => <MenuItem key={row.table_id} value={row.table_id}>
        {row.table_name} — {row.zone}{row.session_id ? (row.order_number ? ` · ${row.order_number}` : ' · No order yet') : ' · Available'}
      </MenuItem>)}
    </TextField>}
    {tableId && !table && <Alert severity="warning">This table is no longer available. Select another table.</Alert>}
    {table && !table.session_id && <Button variant="outlined" disabled={busy || Boolean(pending)} onClick={async () => {
      if (!window.confirm(`Open ${table.table_name} for this party?`)) return
      setBusy(true); setError(''); setMessage('')
      try {
        await request(`/api/v1/staff-ordering/tables/${table.table_id}/open`, { method: 'POST' })
        setMessage(`${table.table_name} is open for ordering.`)
        try { await load() } catch (err) { setError(`Table opened, but refresh failed: ${err.message}`) }
      } catch (err) { setError(`${err.message} Refresh tables and check the session before retrying.`) }
      finally { setBusy(false) }
    }}>Open table for this party</Button>}
    {table?.session_id && menu && !pending && cart.length < 100 && <OrderItemForm key={formKey} order={table} menu={menu}
      submit={addItem} cancel={() => setFormKey((key) => key + 1)} busy={busy}
      selectedCategory={category} onCategoryChange={setCategory} showSearch={false} />}
    {cart.length > 0 && <Paper variant="outlined" sx={{ p: 2 }}>
      <Typography variant="h6">Review order</Typography>
      {cart.map((line, index) => <Box key={index} sx={{ py: 1 }}>
        <Typography>{line.input.quantity} × {line.name} — {menu.currency} {money(line.unit * BigInt(line.input.quantity))}</Typography>
        {line.options.map((option) => <Typography key={option.id} variant="body2">{option.group_name}: {option.name}</Typography>)}
        {line.input.notes && <Typography variant="body2">Notes: {line.input.notes}</Typography>}
        <Stack direction="row" sx={{ alignItems: 'center' }}>
          <Button aria-label={`Decrease ${line.name} quantity`} disabled={busy || Boolean(pending) || line.input.quantity <= 1}
            onClick={() => setCart((lines) => lines.map((row, i) => i === index
              ? { ...row, input: { ...row.input, quantity: row.input.quantity - 1 } } : row))}>−</Button>
          <Typography>{line.input.quantity}</Typography>
          <Button aria-label={`Increase ${line.name} quantity`} disabled={busy || Boolean(pending) || line.input.quantity >= 50}
            onClick={() => setCart((lines) => lines.map((row, i) => i === index
              ? { ...row, input: { ...row.input, quantity: row.input.quantity + 1 } } : row))}>+</Button>
        </Stack>
        <Button disabled={busy || Boolean(pending)} onClick={() => setCart((lines) => lines.filter((_, i) => i !== index))}>Remove</Button>
      </Box>)}
      <Typography>New items total: {menu.currency} {money(total)}</Typography>
      <Button variant="contained" disabled={busy || Boolean(pending) || !table?.session_id} onClick={submit}>{waiter ? 'Submit for verification' : 'Submit and route'}</Button>
    </Paper>}
  </Stack>
}
