import { useCallback, useEffect, useRef, useState } from 'react'
import {
  Alert, Box, Button, Chip, Dialog, DialogActions, DialogContent, DialogTitle, MenuItem, Paper, Stack, Tab, Tabs,
  TextField, Typography,
} from '@mui/material'
import { request } from './api.js'
import { cents, money } from './money.js'
import OrderProgress from './OrderProgress.jsx'

function useQueue(path) {
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const sequence = useRef(0)
  const refresh = useCallback(async () => {
    const current = ++sequence.current
    try {
      const result = await request(path)
      if (current === sequence.current) { setData(result.data); setError('') }
    } catch (err) {
      if (current === sequence.current) setError(err.message)
    }
  }, [path])
  useEffect(() => {
    const activeSequence = sequence
    Promise.resolve().then(refresh)
    const timer = window.setInterval(refresh, 10000)
    return () => { activeSequence.current++; window.clearInterval(timer) }
  }, [refresh])
  return { data, error, refresh }
}

export function StationPanel({ station }) {
  const { data: tickets, error, refresh } = useQueue(`/api/v1/stations/${station}/tickets`)
  const [view, setView] = useState('preparing')
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  async function transition(ticket, line, next) {
    setBusy(true); setFailure(''); setMessage('')
    try {
      const result = await request(`/api/v1/stations/${station}/tickets/${ticket.id}/items/${line.id}/${next}`, { method: 'POST' })
      setMessage(result.message)
    } catch (err) { setFailure(`${err.message} Refresh the queue before retrying.`) }
    finally { await refresh(); setBusy(false) }
  }
  const states = ['new', 'preparing', 'ready', 'cancelled']
  const counts = Object.fromEntries(states.map((state) => [state,
    tickets?.reduce((count, ticket) => count + ticket.items.filter((line) => line.state === state).length, 0) ?? 0]))
  const visibleTickets = tickets?.filter((ticket) => ticket.items.some((line) => line.state === view))
  return <Stack spacing={2}>
    <Stack direction="row" sx={{ alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 1 }}>
      <Box>
        <Typography variant="overline" color="text.secondary">PREPARATION STATION</Typography>
        <Typography variant="h6" sx={{ fontWeight: 700 }}>{station === 'grilling' ? 'Grilling Area' : station === 'bar' ? 'Bar' : 'Kitchen'} queue</Typography>
      </Box>
      <Button variant="outlined" disabled={busy} onClick={refresh}>Refresh queue</Button>
    </Stack>
    <Alert severity="warning">Local Windows COM-port printing is a prototype. Use this screen for preparation and check the printer status before relying on physical output.</Alert>
    {error && <Alert severity="error">{error}</Alert>}
    {failure && <Alert severity="error">{failure}</Alert>}
    {message && <Alert severity="success">{message}</Alert>}
    <Tabs value={view} onChange={(_, value) => setView(value)} aria-label={`${station} queue status`} variant="scrollable" scrollButtons="auto">
      {states.map((state) => <Tab key={state} value={state} label={tickets ? `${state} (${counts[state]})` : state} sx={{ textTransform: 'capitalize' }} />)}
    </Tabs>
    {!tickets && !error && <Typography>Loading queue...</Typography>}
    {visibleTickets && !visibleTickets.length && <Paper variant="outlined" sx={{ p: 3, borderRadius: 3, textAlign: 'center' }}>
      <Typography>No {view} items for this station.</Typography>
    </Paper>}
    <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: 'repeat(2, minmax(0, 1fr))' }, gap: 2 }}>
    {visibleTickets?.map((ticket) => <Paper key={ticket.id} variant="outlined" sx={{ p: 2, borderRadius: 3 }}>
      <Stack spacing={1.5}>
        <Stack direction="row" sx={{ justifyContent: 'space-between', alignItems: 'start', flexWrap: 'wrap', gap: 1 }}>
          <Box>
            <Typography variant="overline" color="text.secondary">TABLE</Typography>
            <Typography variant="h6" sx={{ fontWeight: 700 }}>{ticket.table_name}</Typography>
            <Typography variant="body2" color="text.secondary">{ticket.order_number} · {ticket.ticket_number}</Typography>
          </Box>
          <Chip label={`Ticket: ${ticket.state.replaceAll('_', ' ')}`} size="small" sx={{ textTransform: 'capitalize' }} />
        </Stack>
        <Typography variant="body2" color="text.secondary">Print dispatch: {ticket.print_status ?? 'not available'}</Typography>
        {ticket.batch_notes && <Typography>Order notes: {ticket.batch_notes}</Typography>}
        {ticket.items.filter((line) => line.state === view).map((line) => <Box key={line.id} sx={{ p: 1.5, bgcolor: '#FBF5E9', borderRadius: 2 }}>
          <Stack direction="row" sx={{ justifyContent: 'space-between', alignItems: 'start', gap: 1, flexWrap: 'wrap' }}>
            <Typography sx={{ fontWeight: 700 }}>{line.quantity} × {line.item_snapshot.name}</Typography>
            <Chip size="small" color={line.state === 'ready' ? 'success' : line.state === 'preparing' ? 'warning' : 'default'} label={line.state.replaceAll('_', ' ')} sx={{ textTransform: 'capitalize' }} />
          </Stack>
          {line.modifier_snapshots.map((modifier, index) => <Typography variant="body2" key={index}>{modifier.group_name}: {modifier.option_name}</Typography>)}
          {line.notes_snapshot && <Typography variant="body2">Notes: {line.notes_snapshot}</Typography>}
          {line.state === 'new' && <Button disabled={busy} variant="outlined" sx={{ minHeight: 44, mt: 1 }}
            aria-label={`Start preparing ${line.item_snapshot.name}`} onClick={() => transition(ticket, line, 'start')}>Start preparing</Button>}
          {line.state === 'preparing' && <Button disabled={busy} variant="contained" sx={{ minHeight: 44, mt: 1 }}
            aria-label={`Mark ${line.item_snapshot.name} ready`} onClick={() => transition(ticket, line, 'ready')}>Mark ready</Button>}
        </Box>)}
      </Stack>
    </Paper>)}
    </Box>
  </Stack>
}

function DiscountForm({ bill, busy, submit, cancel }) {
  const [type, setType] = useState('fixed')
  const [value, setValue] = useState('')
  const [reason, setReason] = useState('')
  return <Stack component="form" spacing={1} onSubmit={(event) => {
    event.preventDefault()
    submit(bill, { type, value, reason })
  }}>
    <TextField select label="Discount type" value={type} onChange={(e) => setType(e.target.value)}>
      <MenuItem value="fixed">Fixed amount</MenuItem><MenuItem value="percentage">Percentage</MenuItem>
    </TextField>
    <TextField label={type === 'fixed' ? 'Amount' : 'Percentage'} value={value} required onChange={(e) => setValue(e.target.value)} />
    <TextField label="Reason" value={reason} required multiline slotProps={{ htmlInput: { maxLength: 1000 } }} onChange={(e) => setReason(e.target.value)} />
    <Typography variant="body2">A different, timed-in manager must approve. Payment can proceed while the request is pending.</Typography>
    <Stack direction="row"><Button type="submit" disabled={busy}>Request discount</Button><Button disabled={busy} onClick={cancel}>Cancel</Button></Stack>
  </Stack>
}

const paymentKey = 'cashier-pending-payment'

function parseCashAmount(value) {
  const amount = value.trim()
  if (!/^\d{1,10}(?:\.\d{1,2})?$/.test(amount)) return null
  return cents(amount)
}

function cashSuggestions(due) {
  const suggestions = [
    { label: 'Exact due', amount: due },
    { label: 'Next 100', amount: ((due + 9999n) / 10000n) * 10000n },
    { label: 'Next 500', amount: ((due + 49999n) / 50000n) * 50000n },
  ]
  const unique = new Map()
  suggestions.forEach((suggestion) => {
    if (!unique.has(suggestion.amount.toString())) unique.set(suggestion.amount.toString(), suggestion)
  })
  return [...unique.values()]
}

function CompletedTransactions() {
  const [cursors, setCursors] = useState([null])
  const [revision, setRevision] = useState(0)
  const [filters, setFilters] = useState({ from: '', to: '', search: '', cashier: '' })
  const [applied, setApplied] = useState({ from: '', to: '', search: '', cashier: '' })
  const [result, setResult] = useState(null)
  const [detail, setDetail] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const cursor = cursors[cursors.length - 1]
  useEffect(() => {
    let active = true
    const params = new URLSearchParams()
    Object.entries(applied).forEach(([key, value]) => { if (value) params.set(key, value) })
    if (cursor) params.set('before_id', cursor)
    const query = params.toString()
    const path = `/api/v1/cashier/transactions${query ? `?${query}` : ''}`
    request(path).then((response) => { if (active) { setResult(response); setError('') } })
      .catch((err) => { if (active) setError(err.message) })
    return () => { active = false }
  }, [applied, cursor, revision])
  async function showDetail(id) {
    setBusy(true); setError(''); setDetail(null)
    try { setDetail((await request(`/api/v1/cashier/transactions/${id}`)).data) }
    catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  function move(next) {
    setResult(null); setDetail(null); setError(''); setCursors(next)
  }
  function refresh() {
    setResult(null); setDetail(null); setError(''); setCursors([null]); setRevision((value) => value + 1)
  }
  function applyFilters(event) {
    event.preventDefault()
    if ((filters.from && !filters.to) || (!filters.from && filters.to) || (filters.from && filters.to < filters.from)) {
      setError('Enter a valid start and end date.')
      return
    }
    setResult(null); setDetail(null); setError(''); setCursors([null])
    setApplied({ ...filters, search: filters.search.trim(), cashier: filters.cashier.trim() })
  }
  function clearFilters() {
    const empty = { from: '', to: '', search: '', cashier: '' }
    setFilters(empty); setApplied(empty); setResult(null); setDetail(null); setError(''); setCursors([null])
  }
  function date(value) {
    if (!value) return 'Time not recorded'
    const parsed = new Date(value)
    return Number.isNaN(parsed.getTime()) ? value : `${parsed.toLocaleString(undefined, { timeZone: 'UTC' })} UTC`
  }
  return <Stack spacing={2}>
    <Stack direction="row" sx={{ justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap' }}>
      <Typography variant="h6">Completed transactions</Typography>
      <Button disabled={busy} onClick={refresh}>Refresh transactions</Button>
    </Stack>
    <Paper component="form" variant="outlined" onSubmit={applyFilters} sx={{ p: 2 }}>
      <Stack spacing={2}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
          <TextField label="From date" type="date" value={filters.from} disabled={busy}
            slotProps={{ inputLabel: { shrink: true } }} onChange={(event) => setFilters({ ...filters, from: event.target.value })} />
          <TextField label="To date" type="date" value={filters.to} disabled={busy}
            slotProps={{ inputLabel: { shrink: true } }} onChange={(event) => setFilters({ ...filters, to: event.target.value })} />
          <TextField label="Bill or receipt number" value={filters.search} disabled={busy}
            slotProps={{ htmlInput: { maxLength: 100 } }} onChange={(event) => setFilters({ ...filters, search: event.target.value })} />
          <TextField label="Cashier name" value={filters.cashier} disabled={busy}
            slotProps={{ htmlInput: { maxLength: 100 } }} onChange={(event) => setFilters({ ...filters, cashier: event.target.value })} />
        </Stack>
        <Typography variant="body2" color="text.secondary">Date filters use the restaurant timezone; transaction times are shown in UTC.</Typography>
        <Stack direction="row" spacing={1}>
          <Button type="submit" variant="outlined" disabled={busy}>Apply filters</Button>
          <Button type="button" disabled={busy} onClick={clearFilters}>Clear filters</Button>
        </Stack>
      </Stack>
    </Paper>
    {error && <Alert severity="error">{error}</Alert>}
    {!result && !error && <Typography>Loading transactions...</Typography>}
    {result && !result.data.length && <Typography>No completed transactions match the filters.</Typography>}
    {detail && <Paper variant="outlined" sx={{ p: 2 }}>
      <Stack spacing={1}>
        <Stack direction="row" sx={{ justifyContent: 'space-between', alignItems: 'center' }}>
          <Typography variant="h6">Transaction details</Typography>
          <Button onClick={() => setDetail(null)}>Close</Button>
        </Stack>
        <Typography>{detail.bill_number} · {date(detail.paid_at)}</Typography>
        <Typography>{detail.method} · Cashier: {detail.cashier}</Typography>
        <Typography>Paid: {detail.currency} {detail.amount} · Tendered: {detail.amount_tendered ?? 'not recorded'} · Change: {detail.change ?? 'not recorded'}</Typography>
        {detail.receipt ? <>
          <Typography>Receipt: {detail.receipt_number} · Print dispatch: {detail.print_state ?? 'not available'}</Typography>
          <Typography>{detail.receipt.restaurant?.name} · {detail.receipt.table} · {detail.receipt.order_number}</Typography>
          {Array.isArray(detail.receipt.items) ? detail.receipt.items.map((item, index) => <Box key={index}>
            <Typography>{item.quantity} × {item.name} — {detail.currency} {item.line_total}</Typography>
            {item.modifiers?.map((modifier, modifierIndex) => <Typography variant="body2" key={modifierIndex}>{modifier.group_name}: {modifier.option_name}</Typography>)}
            {item.notes && <Typography variant="body2">Notes: {item.notes}</Typography>}
          </Box>) : <Alert severity="warning">Receipt item details are unavailable in this snapshot.</Alert>}
          <Typography>Subtotal: {detail.currency} {detail.receipt.subtotal} · Discount: {detail.receipt.discount} · Total: {detail.receipt.total}</Typography>
        </> : <Alert severity="warning">No receipt is recorded for this transaction.</Alert>}
      </Stack>
    </Paper>}
    <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: 'repeat(2, minmax(0, 1fr))' }, gap: 2 }}>
      {result?.data.map((transaction) => <Paper key={transaction.id} variant="outlined" sx={{ p: 2 }}>
        <Stack spacing={1}>
          <Typography variant="h6">{transaction.bill_number}</Typography>
          <Typography>{transaction.currency} {transaction.amount} · {transaction.method}</Typography>
          <Typography variant="body2">{date(transaction.paid_at)} · {transaction.cashier}</Typography>
          <Typography variant="body2">Receipt: {transaction.receipt_number ?? 'not recorded'}</Typography>
          <Button disabled={busy} sx={{ minHeight: 44 }} onClick={() => showDetail(transaction.id)}>View details</Button>
        </Stack>
      </Paper>)}
    </Box>
    {result && <Stack direction="row" spacing={1}>
      <Button disabled={busy || cursors.length === 1} onClick={() => move(cursors.slice(0, -1))}>Previous</Button>
      <Button disabled={busy || !result.next_before_id} onClick={() => move([...cursors, result.next_before_id])}>Next</Button>
    </Stack>}
  </Stack>
}

export function CashierPanel({ user }) {
  const { data: bills, error, refresh } = useQueue('/api/v1/cashier/bills')
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  const [discount, setDiscount] = useState(null)
  const [paying, setPaying] = useState(null)
  const [tendered, setTendered] = useState('')
  const [paymentResult, setPaymentResult] = useState(null)
  const [view, setView] = useState('bills')
  const [pending, setPending] = useState(() => {
    try { const value = sessionStorage.getItem(paymentKey); return value ? JSON.parse(value) : null }
    catch { return { invalid: true } }
  })
  async function askDiscount(bill, body) {
    setBusy(true); setFailure(''); setMessage('')
    try {
      await request(`/api/v1/cashier/bills/${bill.id}/discount-requests`, { method: 'POST', body })
      setDiscount(null); setMessage('Discount request sent for manager review.')
    } catch (err) { setFailure(`${err.message} Check the bill before retrying.`) }
    finally { await refresh(); setBusy(false) }
  }
  async function sendPayment(entry, fresh = false) {
    setBusy(true); setFailure(''); setMessage('')
    try {
      const result = await request(`/api/v1/cashier/bills/${entry.billId}/cash`, { method: 'POST', body: entry.body, idempotencyKey: entry.key })
      sessionStorage.removeItem(paymentKey); setPending(null); setPaying(null); setTendered('')
      setPaymentResult(result.data)
      setMessage('Cash payment completed and the dining session ended. The receipt print submission was attempted on COM4; physical output is not confirmed by the backend.')
      await refresh()
    } catch (err) {
      if (fresh && err.status >= 400 && err.status < 500) {
        sessionStorage.removeItem(paymentKey); setPending(null)
        setFailure(`${err.message} Refresh and review the bill.`)
        setPaying(null)
        await refresh()
      } else {
        setFailure(`${err.message} The payment result is uncertain. Check its status or retry the same payment.`)
        setPaying(null)
      }
    } finally { setBusy(false) }
  }
  function startPayment(event) {
    event.preventDefault()
    const tenderedCents = parseCashAmount(tendered)
    if (busy || pending || !paying || tenderedCents === null || tenderedCents < cents(paying.total)) return
    if (!window.crypto?.getRandomValues) { setFailure('A secure browser is required to record payments.'); return }
    const key = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('')
    const entry = { userId: user.id, billId: paying.id, billNumber: paying.bill_number, key,
      body: { amount_tendered: money(tenderedCents), version: paying.version } }
    try { sessionStorage.setItem(paymentKey, JSON.stringify(entry)) }
    catch { setFailure('Cannot safely save this payment for retry. Check browser storage settings.'); return }
    setPending(entry)
    sendPayment(entry, true)
  }
  async function checkPayment() {
    setBusy(true); setFailure('')
    try {
      const result = await request(`/api/v1/cashier/bills/${pending.billId}/payment-status`)
      const { bill, payment, receipt_number } = result.data
      setMessage(payment ? `${bill.bill_number} is paid. Receipt ${receipt_number}, change ${bill.currency} ${payment.change}.`
        : `${bill.bill_number} has no completed payment; current bill status: ${bill.status}.`)
    } catch (err) { setFailure(err.message) } finally { setBusy(false) }
  }
  const tenderedCents = parseCashAmount(tendered)
  const dueCents = paying ? cents(paying.total) : null
  const changeCents = tenderedCents !== null && dueCents !== null ? tenderedCents - dueCents : null
  return <Stack spacing={2}>
    <Typography variant="h6">Cashier</Typography>
    <Alert severity="warning">Cash only. GCash is disabled. Receipt printing uses the local Windows COM4 prototype; physical output is not confirmed by the backend.</Alert>
    {error && <Alert severity="error">{error}</Alert>}
    {failure && !paying && <Alert severity="error">{failure}</Alert>}
    {message && <Alert severity="success">{message}</Alert>}
    {paymentResult && <Paper variant="outlined" sx={{ p: 2 }}>
      <Typography>Receipt: {paymentResult.receipt_number}</Typography>
      <Typography>Paid: {paymentResult.amount} · Tendered: {paymentResult.amount_tendered} · Change: {paymentResult.change}</Typography>
    </Paper>}
    {pending && <Alert severity="warning">
      {pending.invalid ? 'The saved payment retry cannot be read. Check the bill with a manager before clearing it.'
        : `Payment for ${pending.billNumber} may already have completed.`}
      {!pending.invalid && pending.userId === user.id && <>
        <Button disabled={busy} onClick={checkPayment}>Check payment status</Button>
        <Button disabled={busy} onClick={() => sendPayment(pending)}>Retry same payment</Button>
      </>}
      {!pending.invalid && pending.userId !== user.id && ' Sign in as the original cashier to retry.'}
      {(pending.invalid || pending.userId === user.id) && <Button disabled={busy} onClick={() => {
        if (window.confirm('Only clear this after checking payment status. Clearing an unresolved payment may lead to a duplicate cash collection. Clear it?')) {
          sessionStorage.removeItem(paymentKey); setPending(null); setPaying(null)
        }
      }}>Clear after checking</Button>}
    </Alert>}
    <Tabs value={view} onChange={(_, value) => setView(value)} variant="scrollable" scrollButtons="auto">
      <Tab value="bills" label="Bills to pay" /><Tab value="completed" label="Completed transactions" />
      <Tab value="progress" label="Order progress" />
    </Tabs>
    {view === 'progress' ? <OrderProgress user={user} /> : view === 'completed' ? <CompletedTransactions /> : <>
    <Button disabled={busy} onClick={refresh}>Refresh bills</Button>
    {bills && !bills.length && <Typography>No bills waiting for payment.</Typography>}
    <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: 'repeat(2, minmax(0, 1fr))' }, gap: 2 }}>
    {bills?.map((bill) => <Paper key={bill.id} variant="outlined" sx={{ p: 2 }}>
      <Stack spacing={1}>
        <Typography variant="h6">{bill.bill_number}</Typography>
        {bill.orders.map((order) => <Box key={order.id}>
          <Typography>{order.table_name} · {order.order_number}</Typography>
          {order.items.map((item) => <Box key={item.id}>
            <Typography>{item.quantity} × {item.name} — {bill.currency} {item.line_total}</Typography>
            {item.modifiers.map((modifier, index) => <Typography variant="body2" key={index}>{modifier.group_name}: {modifier.option_name}</Typography>)}
            {item.notes && <Typography variant="body2">Notes: {item.notes}</Typography>}
          </Box>)}
        </Box>)}
        <Typography>Subtotal: {bill.currency} {bill.subtotal} · Discount: {bill.discount}</Typography>
        <Typography variant="h6">Due: {bill.currency} {bill.total}</Typography>
        {bill.discount_requests.map((entry) => <Typography key={entry.id} variant="body2">Discount {entry.type} {entry.value} — {entry.status.replaceAll('_', ' ')}: {entry.reason}</Typography>)}
        {discount === bill.id ? <DiscountForm bill={bill} busy={busy} submit={askDiscount} cancel={() => setDiscount(null)} />
          : <Button disabled={busy || Boolean(pending) || bill.discount_requests.some((entry) => ['pending', 'approved'].includes(entry.status))}
            onClick={() => { setDiscount(bill.id); setPaying(null) }}>Request discount</Button>}
        <Button disabled={busy || Boolean(pending)} variant="contained" onClick={() => {
          setPaying(bill); setTendered(''); setDiscount(null); setFailure(''); setMessage(''); setPaymentResult(null)
        }}>Take cash payment</Button>
      </Stack>
    </Paper>)}
    </Box>
    </>}
    <Dialog open={Boolean(paying)} onClose={busy ? undefined : () => setPaying(null)} fullWidth maxWidth="sm"
      aria-labelledby="cash-payment-title">
      {paying && <>
        <Box component="form" onSubmit={startPayment}>
          <DialogTitle id="cash-payment-title">Take cash payment</DialogTitle>
          <DialogContent dividers>
            <Stack spacing={2} sx={{ pt: 1 }}>
              {failure && <Alert severity="error">{failure}</Alert>}
              <Typography variant="body2" color="text.secondary">
                {paying.bill_number} · {paying.orders.map((order) => `${order.table_name} · ${order.order_number}`).join(', ')}
              </Typography>
              <Paper component="section" variant="outlined" aria-labelledby="cash-payment-items-title" sx={{ p: 2 }}>
                <Typography id="cash-payment-items-title" variant="subtitle1" sx={{ fontWeight: 700, mb: 1 }}>Order items</Typography>
                <Stack spacing={1.5}>
                  {paying.orders.map((order) => <Box key={order.id}>
                    {paying.orders.length > 1 && <Typography variant="body2" color="text.secondary">
                      {order.table_name} · {order.order_number}
                    </Typography>}
                    <Stack component="ul" spacing={1} sx={{ listStyle: 'none', p: 0, m: 0 }}>
                      {order.items.map((item) => <Box component="li" key={item.id}>
                        <Stack direction="row" sx={{ justifyContent: 'space-between', gap: 2, alignItems: 'baseline' }}>
                          <Typography sx={{ overflowWrap: 'anywhere' }}>{item.quantity} × {item.name}</Typography>
                          <Typography sx={{ whiteSpace: 'nowrap', fontWeight: 600 }}>{paying.currency} {item.line_total}</Typography>
                        </Stack>
                        {item.modifiers.map((modifier, index) => <Typography variant="body2" color="text.secondary" key={index}>
                          {modifier.group_name}: {modifier.option_name}
                        </Typography>)}
                        {item.notes && <Typography variant="body2" color="text.secondary">Notes: {item.notes}</Typography>}
                      </Box>)}
                    </Stack>
                  </Box>)}
                  <Box sx={{ borderTop: 1, borderColor: 'divider', pt: 1 }}>
                    <Stack direction="row" sx={{ justifyContent: 'space-between', gap: 2 }}>
                      <Typography variant="body2">Subtotal</Typography>
                      <Typography variant="body2">{paying.currency} {paying.subtotal}</Typography>
                    </Stack>
                    <Stack direction="row" sx={{ justifyContent: 'space-between', gap: 2 }}>
                      <Typography variant="body2">
                        {paying.zone_name || (paying.orders.length === 1 && paying.orders[0].current_zone_name
                          ? `${paying.orders[0].current_zone_name}` : 'Zone charge')} ({Number(paying.zone_percentage_rate)}%)
                      </Typography>
                      <Typography variant="body2">{paying.currency} {paying.zone_charge}</Typography>
                    </Stack>
                    <Stack direction="row" sx={{ justifyContent: 'space-between', gap: 2 }}>
                      <Typography variant="body2">Discount</Typography>
                      <Typography variant="body2">{paying.currency} {paying.discount}</Typography>
                    </Stack>
                  </Box>
                </Stack>
              </Paper>
              <Paper variant="outlined" sx={{ p: 2, bgcolor: 'background.default', borderColor: 'divider' }}>
                <Typography variant="body2" color="text.secondary">Amount due</Typography>
                <Typography variant="h4" sx={{ fontWeight: 700 }}>{paying.currency} {paying.total}</Typography>
              </Paper>
              <TextField autoFocus fullWidth label="Cash received" value={tendered} required disabled={busy}
                onChange={(event) => setTendered(event.target.value)}
                slotProps={{ htmlInput: { inputMode: 'decimal', pattern: '\\d{1,10}(\\.\\d{1,2})?' } }}
                helperText="Enter the amount the customer handed over." />
              <Stack direction="row" spacing={1} role="group" aria-label="Suggested cash amounts" sx={{ flexWrap: 'wrap', rowGap: 1 }}>
                {cashSuggestions(cents(paying.total)).map((suggestion) => <Button key={suggestion.amount.toString()} type="button" size="small"
                  variant="outlined" disabled={busy} onClick={() => setTendered(money(suggestion.amount))}>
                  {suggestion.label}: {paying.currency} {money(suggestion.amount)}
                </Button>)}
              </Stack>
              <Paper aria-live="polite" variant="outlined" sx={{ p: 2, borderColor: 'divider' }}>
                <Typography variant="body2" color="text.secondary">Change</Typography>
                {changeCents === null
                  ? <Typography color="text.secondary">{tendered ? 'Enter a valid amount (up to 2 decimal places).' : 'Enter the cash received to preview change.'}</Typography>
                  : changeCents < 0n
                    ? <Typography color="error.main">Short by {paying.currency} {money(-changeCents)}</Typography>
                    : <Typography variant="h5" sx={{ fontWeight: 700, color: 'success.main' }}>{paying.currency} {money(changeCents)}</Typography>}
              </Paper>
              <Alert severity="info">
                Review the amount before confirming. The payment will be recorded immediately; if the bill changes, refresh and review it first.
              </Alert>
              {busy && <Typography role="status" variant="body2">Processing cash payment. Please wait.</Typography>}
            </Stack>
          </DialogContent>
          <DialogActions sx={{ p: 2 }}>
            <Button type="button" disabled={busy} onClick={() => setPaying(null)} sx={{ minHeight: 48 }}>Cancel</Button>
            <Button type="submit" variant="contained" loading={busy} loadingPosition="start" disabled={busy || Boolean(pending)
              || tenderedCents === null || dueCents === null || tenderedCents < dueCents}
              sx={{ minHeight: 48 }}>{busy ? 'Processing payment...' : 'Confirm cash payment'}</Button>
          </DialogActions>
        </Box>
      </>}
    </Dialog>
  </Stack>
}

export function DiscountReviewPanel({ user }) {
  const { data: requests, error, refresh } = useQueue('/api/v1/manager/discount-requests')
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  async function decide(entry, decision) {
    if (!window.confirm(`${decision === 'approve' ? 'Approve' : 'Reject'} this discount for ${entry.bill_number}?`)) return
    setBusy(true); setFailure(''); setMessage('')
    try {
      const result = await request(`/api/v1/manager/discount-requests/${entry.id}/decision`, { method: 'POST', body: { decision } })
      setMessage(result.message)
    } catch (err) { setFailure(`${err.message} Refresh before retrying.`) }
    finally { await refresh(); setBusy(false) }
  }
  return <Stack spacing={2}>
    <Typography variant="h6">Manager discount review</Typography>
    <Typography variant="body2">{user.roles.includes('admin')
      ? 'You must be a different person from the requesting cashier.'
      : 'You must be timed in and be a different person from the requesting cashier.'}</Typography>
    {error && <Alert severity="error">{error}</Alert>}
    {failure && <Alert severity="error">{failure}</Alert>}
    {message && <Alert severity="success">{message}</Alert>}
    <Button disabled={busy} onClick={refresh}>Refresh requests</Button>
    {requests && !requests.length && <Typography>No pending requests.</Typography>}
    {requests?.map((entry) => <Paper key={entry.id} variant="outlined" sx={{ p: 2 }}>
      <Typography>{entry.bill_number} · subtotal {entry.subtotal}</Typography>
      <Typography>{entry.type} {entry.value} — {entry.reason}</Typography>
      <Typography variant="body2">Requested by {entry.requester}</Typography>
      <Button disabled={busy} onClick={() => decide(entry, 'approve')}>Approve</Button>
      <Button disabled={busy} color="error" onClick={() => decide(entry, 'reject')}>Reject</Button>
    </Paper>)}
  </Stack>
}
