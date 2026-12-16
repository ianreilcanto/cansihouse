import { useCallback, useEffect, useState } from 'react'
import {
  Alert, Box, Button, Card, CardContent, Checkbox, CircularProgress, FormControlLabel, MenuItem, Paper, Stack,
  Tab, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tabs, TextField, Typography,
} from '@mui/material'
import { request } from './api.js'
import { cents, money } from './money.js'

const reports = {
  sales: { label: 'Sales reports', path: '/api/v1/admin/reports/sales' },
  orders: { label: 'Order reports', path: '/api/v1/admin/reports/orders' },
  attendance: { label: 'Employee attendance', path: '/api/v1/admin/attendance/sessions' },
  audit: { label: 'Audit logs', path: '/api/v1/admin/audit-logs' },
}
const stations = ['kitchen', 'bar', 'grilling', 'cashier']
const connectionTypes = ['network', 'usb', 'bluetooth', 'other']

function localTime(value, timezone) {
  return value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: timezone }).format(new Date(value)) : '—'
}

function amount(value) {
  return money(cents(value))
}

function duration(seconds) {
  const minutes = Math.floor(seconds / 60)
  return `${Math.floor(minutes / 60)}h ${minutes % 60}m`
}

function ReportPanel({ section }) {
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [status, setStatus] = useState('')
  const [employee, setEmployee] = useState('')
  const [action, setAction] = useState('')
  const [target, setTarget] = useState('')
  const [result, setResult] = useState(null)
  const [applied, setApplied] = useState({})
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const load = useCallback(async (page, filters) => {
    const params = new URLSearchParams({ ...filters, page: String(page) })
    return request(`${reports[section].path}?${params}`)
  }, [section])

  useEffect(() => {
    let active = true
    Promise.resolve().then(() => load(1, {})).then((response) => {
      if (active) {
        setResult(response); setFrom(response.range.from); setTo(response.range.to)
        setApplied({ from: response.range.from, to: response.range.to })
      }
    }).catch((err) => { if (active) setError(err.message) })
    return () => { active = false }
  }, [load])

  async function fetchPage(page, filters) {
    setBusy(true); setError('')
    try {
      const response = await load(page, filters)
      setResult(response); setApplied({ ...filters, from: response.range.from, to: response.range.to })
      if (!from) setFrom(response.range.from)
      if (!to) setTo(response.range.to)
    }
    catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  function apply(event) {
    event.preventDefault()
    const filters = { from, to }
    if (status) filters.status = status
    if (employee.trim()) filters.employee = employee.trim()
    if (action.trim()) filters.action = action.trim()
    if (target.trim()) filters.target_type = target.trim()
    fetchPage(1, filters)
  }
  const timezone = result?.range.timezone
  const columns = section === 'sales' ? ['Paid at', 'Bill', 'Cashier', 'Method', 'Amount']
    : section === 'orders' ? ['Created', 'Order', 'Table', 'Status', 'Order total']
      : section === 'attendance' ? ['Work date', 'Employee', 'Status', 'Time in', 'Time out', 'Duration']
        : ['Time', 'Actor', 'Action', 'Target']
  return <Stack spacing={2}>
    <Typography variant="h6">{reports[section].label}</Typography>
    <Typography variant="body2">
      {section === 'sales' && 'Completed payments by payment date; totals are grouped by currency.'}
      {section === 'orders' && 'All order statuses by order creation date; order totals are not sales.'}
      {section === 'attendance' && 'Sessions are filtered by their recorded work date. Corrections and invalid punches require attention; this is not payroll.'}
      {section === 'audit' && 'Recorded audit events only. Change details are limited to safe fields for supported actions.'}
      {timezone && ` Dates and times use ${timezone}.`}
    </Typography>
    {error && <Alert severity="error">{error}</Alert>}
    <Paper component="form" variant="outlined" sx={{ p: 2 }} onSubmit={apply}>
      <Stack direction={{ xs: 'column', md: 'row' }} spacing={2} sx={{ flexWrap: 'wrap' }}>
        <TextField label="From" type="date" value={from} required slotProps={{ inputLabel: { shrink: true } }} onChange={(e) => setFrom(e.target.value)} />
        <TextField label="To" type="date" value={to} required slotProps={{ inputLabel: { shrink: true }, htmlInput: { min: from } }} onChange={(e) => setTo(e.target.value)} />
        {section === 'attendance' && <TextField label="Employee name or username" value={employee} onChange={(e) => setEmployee(e.target.value)} />}
        {['attendance', 'orders'].includes(section) && <TextField select label="Status" value={status} onChange={(e) => setStatus(e.target.value)} sx={{ minWidth: 160 }}>
          <MenuItem value="">All</MenuItem>
          {(section === 'attendance' ? ['active', 'completed'] : ['new', 'in_progress', 'ready_to_serve', 'served', 'bill_out', 'completed', 'cancelled'])
            .map((value) => <MenuItem key={value} value={value}>{value.replaceAll('_', ' ')}</MenuItem>)}
        </TextField>}
        {section === 'audit' && <>
          <TextField label="Exact action" value={action} onChange={(e) => setAction(e.target.value)} />
          <TextField label="Exact target type" value={target} onChange={(e) => setTarget(e.target.value)} />
        </>}
        <Button type="submit" variant="contained" disabled={busy || !from || !to}>Apply filters</Button>
      </Stack>
    </Paper>
    {result && <>
      <Typography variant="body2">Showing {result.range.from} through {result.range.to} ({result.range.timezone}).</Typography>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ flexWrap: 'wrap' }}>
        <Card variant="outlined"><CardContent><Typography color="text.secondary">Matching records</Typography><Typography variant="h5">{result.meta.total}</Typography></CardContent></Card>
        {section === 'sales' && result.totals.map((entry) => <Card key={entry.currency} variant="outlined"><CardContent>
          <Typography color="text.secondary">Completed sales · {entry.transactions} payments</Typography>
          <Typography variant="h5">{entry.currency} {entry.total}</Typography>
        </CardContent></Card>)}
        {section === 'orders' && result.counts.map((entry) => <Card key={entry.status} variant="outlined"><CardContent>
          <Typography color="text.secondary">{entry.status.replaceAll('_', ' ')}</Typography><Typography variant="h5">{entry.count}</Typography>
        </CardContent></Card>)}
      </Stack>
      <TableContainer component={Paper} variant="outlined"><Table size="small">
        <TableHead><TableRow>{columns.map((column) => <TableCell key={column}>{column}</TableCell>)}</TableRow></TableHead>
        <TableBody>
          {result.data.length === 0 && <TableRow><TableCell colSpan={columns.length}>No records in this range.</TableCell></TableRow>}
          {result.data.map((row) => <TableRow key={row.id}>
            {section === 'sales' && <><TableCell>{localTime(row.paid_at, timezone)}</TableCell><TableCell>{row.bill_number}</TableCell><TableCell>{row.cashier}</TableCell><TableCell>{row.method}</TableCell><TableCell>{row.currency} {amount(row.amount)}</TableCell></>}
            {section === 'orders' && <><TableCell>{localTime(row.created_at, timezone)}</TableCell><TableCell>{row.order_number}</TableCell><TableCell>{row.table_name}</TableCell><TableCell>{row.status.replaceAll('_', ' ')}</TableCell><TableCell>{row.currency} {amount(row.total)}</TableCell></>}
            {section === 'attendance' && <><TableCell>{row.work_date}</TableCell><TableCell>{row.employee}{row.username ? ` (${row.username})` : ''}</TableCell><TableCell>{row.needs_attention ? 'Needs attention' : row.state}</TableCell><TableCell>{localTime(row.time_in, timezone)}</TableCell><TableCell>{localTime(row.time_out, timezone)}</TableCell><TableCell>{row.duration_seconds === null ? '—' : duration(row.duration_seconds)}</TableCell></>}
            {section === 'audit' && <><TableCell>{localTime(row.created_at, timezone)}</TableCell><TableCell>{row.actor ?? 'System'}</TableCell><TableCell>{row.action}</TableCell><TableCell>{row.target_type} #{row.target_id}
              {(row.before !== null || row.after !== null) && <details><summary>Change details</summary>
                <Typography component="pre" variant="body2" sx={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{JSON.stringify({ before: row.before, after: row.after }, null, 2)}</Typography>
              </details>}
            </TableCell></>}
          </TableRow>)}
        </TableBody>
      </Table></TableContainer>
      <Stack direction="row" spacing={1} sx={{ alignItems: 'center', flexWrap: 'wrap' }}>
        <Button disabled={busy || result.meta.current_page <= 1} onClick={() => fetchPage(result.meta.current_page - 1, applied)}>Previous</Button>
        <Typography>Page {result.meta.current_page} of {result.meta.last_page}</Typography>
        <Button disabled={busy || result.meta.current_page >= result.meta.last_page} onClick={() => fetchPage(result.meta.current_page + 1, applied)}>Next</Button>
      </Stack>
    </>}
    {!result && !error && <Typography>Loading report…</Typography>}
    {!result && error && <Button onClick={() => fetchPage(1, {})}>Retry</Button>}
  </Stack>
}

function PrinterForm({ station, printer, onSaved }) {
  const [name, setName] = useState(printer?.name ?? '')
  const [type, setType] = useState(printer?.connection_type ?? 'bluetooth')
  const [bluetoothMode, setBluetoothMode] = useState(printer?.bluetooth_mode ?? 'classic_spp')
  const [enabled, setEnabled] = useState(printer?.is_enabled ?? false)
  const [mac, setMac] = useState(printer?.bluetooth_mac ?? '')
  const [port, setPort] = useState(printer?.com_port ?? '')
  const [protocol] = useState(printer?.protocol ?? 'esc_pos')
  const [paperWidth] = useState(printer?.paper_width ?? 58)
  const [deviceId, setDeviceId] = useState(printer?.bluetooth_device_id ?? '')
  const [deviceName, setDeviceName] = useState(printer?.bluetooth_device_name ?? '')
  const [serviceUuid, setServiceUuid] = useState(printer?.gatt_service_uuid ?? '')
  const [characteristicUuid, setCharacteristicUuid] = useState(printer?.gatt_characteristic_uuid ?? '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  async function save(event) {
    event.preventDefault(); setBusy(true); setError(''); setMessage('')
    try {
      const response = await request(`/api/v1/admin/printers/${station}`, {
        method: 'PUT', body: {
          name, connection_type: type, is_enabled: enabled,
          ...(type === 'bluetooth' && bluetoothMode === 'classic_spp' ? {
            bluetooth_mode: bluetoothMode,
            bluetooth_mac: mac, com_port: port, protocol, paper_width: paperWidth,
          } : {}),
          ...(type === 'bluetooth' && bluetoothMode === 'ble_gatt' ? {
            bluetooth_mode: bluetoothMode, bluetooth_device_id: deviceId,
            bluetooth_device_name: deviceName, gatt_service_uuid: serviceUuid,
            gatt_characteristic_uuid: characteristicUuid, protocol, paper_width: paperWidth,
          } : {}),
        },
      })
      onSaved(response.data); setMessage('Printer record saved.')
    } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  async function testPrinter() {
    setBusy(true); setError(''); setMessage('')
    try {
      if (type === 'bluetooth' && bluetoothMode === 'ble_gatt') {
        setMessage('Use the Android POS app Printer screen to test this printer.')
        return
      }
      const response = await request(`/api/v1/admin/printers/${station}/test`, { method: 'POST' })
      setMessage(response.message)
      onSaved({ ...printer, diagnostic_status: response.data.diagnostic_status })
    } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  return <Card variant="outlined"><CardContent>
    <Stack component="form" spacing={2} onSubmit={save}>
      <Typography variant="h6" sx={{ textTransform: 'capitalize' }}>{station === 'grilling' ? 'Grilling Area' : station}</Typography>
      {error && <Alert severity="error">{error}</Alert>}
      {message && <Alert severity="success">{message}</Alert>}
      <TextField label="Printer name" required value={name} slotProps={{ htmlInput: { maxLength: 100 } }} onChange={(e) => setName(e.target.value)} />
      <TextField select label="Connection type" value={type} onChange={(e) => setType(e.target.value)}>
        {!connectionTypes.includes(type) && <MenuItem value={type}>{type} (choose a supported type)</MenuItem>}
        {connectionTypes.map((option) => <MenuItem key={option} value={option}>{option}</MenuItem>)}
      </TextField>
      {type === 'bluetooth' && <>
        <TextField select label="Bluetooth mode" value={bluetoothMode} onChange={(e) => setBluetoothMode(e.target.value)}>
          <MenuItem value="classic_spp">Classic Bluetooth SPP / COM port</MenuItem>
          <MenuItem value="ble_gatt">BLE GATT / Android app</MenuItem>
        </TextField>
        {bluetoothMode === 'classic_spp' && <>
          <TextField label="Bluetooth MAC" required value={mac} placeholder="DC:0D:30:20:40:6A"
            slotProps={{ htmlInput: { maxLength: 17 } }} onChange={(e) => setMac(e.target.value.toUpperCase())} />
          <TextField label="Outgoing Bluetooth SPP COM port" required value={port} placeholder="COM4"
            slotProps={{ htmlInput: { maxLength: 5 } }} onChange={(e) => setPort(e.target.value.toUpperCase())} />
        </>}
        {bluetoothMode === 'ble_gatt' && <>
          <Alert severity="info">Find the printer in the Android POS app's Printer screen, then enter the device ID and writable GATT UUIDs below. Browser printing is disabled.</Alert>
          <TextField label="BLE device name" required value={deviceName} onChange={(e) => setDeviceName(e.target.value)} />
          <TextField label="Android BLE device ID" required value={deviceId} onChange={(e) => setDeviceId(e.target.value)} />
          <TextField label="Writable GATT service UUID" required value={serviceUuid} onChange={(e) => setServiceUuid(e.target.value)} />
          <TextField label="Writable GATT characteristic UUID" required value={characteristicUuid} onChange={(e) => setCharacteristicUuid(e.target.value)} />
        </>}
        <TextField label="Printing protocol" value={protocol} slotProps={{ input: { readOnly: true } }} />
        <TextField label="Paper width" value={`${paperWidth} mm`} slotProps={{ input: { readOnly: true } }} />
      </>}
      <FormControlLabel control={<Checkbox checked={enabled} onChange={(e) => setEnabled(e.target.checked)} />} label="Enabled for print queue" />
      <Button type="submit" variant="contained" disabled={busy || !connectionTypes.includes(type)}>Save printer</Button>
      {!(type === 'bluetooth' && bluetoothMode === 'ble_gatt') && <Button type="button" variant="outlined" disabled={busy || !printer?.id || type !== 'bluetooth'} onClick={testPrinter}>Test print</Button>}
      {printer?.diagnostic_status && <Alert severity={printer.diagnostic_status === 'failed' ? 'error' : 'info'}>
        Diagnostic status: {printer.diagnostic_status}
      </Alert>}
    </Stack>
  </CardContent></Card>
}

function PrinterPanel() {
  const [printers, setPrinters] = useState(null)
  const [error, setError] = useState('')
  const load = useCallback(() => request('/api/v1/admin/printers'), [])
  useEffect(() => {
    let active = true
    Promise.resolve().then(load).then((response) => { if (active) setPrinters(response.data) })
      .catch((err) => { if (active) setError(err.message) })
    return () => { active = false }
  }, [load])
  return <Stack spacing={2}>
    <Typography variant="h6">Printer configuration</Typography>
    <Alert severity="warning">BLE GATT printers are driven by the ROS POS Android app; browser-based Bluetooth printing is disabled. Configure the device ID and writable GATT UUIDs from Android Printer setup. Classic Bluetooth remains available through the local Windows COM-port adapter.</Alert>
    {error && <Alert severity="error">{error}</Alert>}
    {!printers && !error && <Typography>Loading printers…</Typography>}
    {!printers && error && <Button onClick={async () => {
      setError('')
      try { setPrinters((await load()).data) } catch (err) { setError(err.message) }
    }}>Retry</Button>}
    {printers && <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: 'repeat(2, 1fr)' }, gap: 2 }}>
      {stations.map((station) => <PrinterForm key={station} station={station} printer={printers.find((row) => row.station === station)}
        onSaved={(saved) => setPrinters((current) => [...current.filter((row) => row.station !== station), saved])} />)}
    </Box>}
  </Stack>
}

function NumberingPanel() {
  const [form, setForm] = useState(null)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    let active = true
    request('/api/v1/admin/document-numbering').then((response) => { if (active) setForm(response.data) })
      .catch((err) => { if (active) setError(err.message) })
    return () => { active = false }
  }, [])
  async function save(event) {
    event.preventDefault(); setBusy(true); setError(''); setMessage('')
    try {
      const response = await request('/api/v1/admin/document-numbering', { method: 'PUT', body: { ...form, number_digits: Number(form.number_digits) } })
      setForm(response.data); setMessage('Numbering saved. It applies to new bills and receipts only.')
    } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  const set = (key) => (e) => setForm((current) => ({ ...current, [key]: e.target.value }))
  return <Stack spacing={2}>
    <Typography variant="h6">Bill and receipt numbering</Typography>
    {error && <Alert severity="error">{error}</Alert>}
    {message && <Alert severity="success">{message}</Alert>}
    {!form && !error && <Typography>Loading…</Typography>}
    {form && <Card variant="outlined"><CardContent>
      <Stack component="form" spacing={2} onSubmit={save} sx={{ maxWidth: 420 }}>
        <TextField label="Bill prefix" required value={form.bill_prefix} onChange={set('bill_prefix')} slotProps={{ htmlInput: { maxLength: 12 } }} />
        <TextField label="Receipt prefix" required value={form.receipt_prefix} onChange={set('receipt_prefix')} slotProps={{ htmlInput: { maxLength: 12 } }} />
        <TextField label="Number length (digits)" type="number" required value={form.number_digits} onChange={set('number_digits')} slotProps={{ htmlInput: { min: 3, max: 10 } }} />
        <Typography variant="body2" color="text.secondary">
          Preview: {String(form.bill_prefix).toUpperCase()}-{'12'.padStart(Number(form.number_digits) || 0, '0')} · {String(form.receipt_prefix).toUpperCase()}-{'12'.padStart(Number(form.number_digits) || 0, '0')}. Existing bills and receipts keep their current numbers.
        </Typography>
        <Button type="submit" variant="contained" disabled={busy}>Save numbering</Button>
      </Stack>
    </CardContent></Card>}
  </Stack>
}

function OverviewPanel({ user, navigate }) {
  const [results, setResults] = useState(null)
  useEffect(() => {
    let active = true
    const sources = [
      ...(user.permissions.includes('reports.view') ? ['sales', 'orders'] : []),
      ...(user.permissions.includes('attendance.view') ? ['attendance'] : []),
    ]
    Promise.allSettled(sources.map((source) => request(reports[source].path))).then((responses) => {
      if (active) setResults(Object.fromEntries(sources.map((source, index) => [source, responses[index]])))
    })
    return () => { active = false }
  }, [user])
  const sources = [
    ...(user.permissions.includes('reports.view') ? ['sales', 'orders'] : []),
    ...(user.permissions.includes('attendance.view') ? ['attendance'] : []),
  ]
  const labels = { sales: 'Completed sales', orders: 'Orders created', attendance: 'Attendance sessions' }
  return <Stack spacing={3}>
    <Box>
      <Typography variant="h5" sx={{ fontWeight: 700 }}>At a glance</Typography>
      <Typography color="text.secondary">Today's activity in the restaurant timezone.</Typography>
    </Box>
    <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', sm: 'repeat(2, minmax(0, 1fr))', lg: 'repeat(3, minmax(0, 1fr))' }, gap: 2 }}>
      {sources.map((source) => <Card key={source} variant="outlined" sx={{ borderRadius: 3 }}>
        <CardContent>
          <Typography variant="overline" color="text.secondary" sx={{ fontWeight: 700, letterSpacing: 0.8 }}>{labels[source]}</Typography>
          {!results && <Box sx={{ py: 2 }}><CircularProgress size={22} aria-label={`Loading ${labels[source]}`} /></Box>}
          {results?.[source]?.status === 'rejected' && <Alert severity="error" sx={{ my: 1 }}>{results[source].reason.message}</Alert>}
          {results?.[source]?.status === 'fulfilled' && <>
            {source === 'sales'
              ? (results[source].value.totals.length
                ? results[source].value.totals.map((entry) => <Typography key={entry.currency} variant="h5" sx={{ fontWeight: 700, mt: 1 }}>{entry.currency} {entry.total}</Typography>)
                : <Typography variant="h6" sx={{ mt: 1 }}>No completed payments</Typography>)
              : <Typography variant="h4" sx={{ fontWeight: 700, mt: 1 }}>{results[source].value.meta.total}</Typography>}
            <Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>
              {results[source].value.range.from} · {results[source].value.range.timezone}
            </Typography>
            {source === 'attendance' && <Typography variant="body2" color="text.secondary">Sessions by recorded work date, not currently active employees.</Typography>}
          </>}
          <Button size="small" sx={{ mt: 1 }} onClick={() => navigate(source)}>View {reports[source].label.toLowerCase()}</Button>
        </CardContent>
      </Card>)}
    </Box>
    <Paper variant="outlined" sx={{ p: { xs: 2, sm: 3 }, borderRadius: 3 }}>
      <Typography variant="h6" sx={{ fontWeight: 700 }}>Quick access</Typography>
      <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>Review reports and manage your restaurant setup.</Typography>
      <Stack direction="row" useFlexGap spacing={1} sx={{ flexWrap: 'wrap', mt: 2 }}>
        {Object.keys(reports).filter((entry) => sources.includes(entry) || (entry === 'audit' && user.permissions.includes('audit.view')))
          .map((entry) => <Button key={entry} variant="outlined" onClick={() => navigate(entry)}>{reports[entry].label}</Button>)}
        {user.permissions.includes('printers.manage') && <Button variant="outlined" onClick={() => navigate('printers')}>Printers</Button>}
      </Stack>
    </Paper>
  </Stack>
}

export default function AdminDashboard({ user }) {
  const sections = [
    'overview',
    ...(user.permissions.includes('reports.view') ? ['sales', 'orders'] : []),
    ...(user.permissions.includes('attendance.view') ? ['attendance'] : []),
    ...(user.permissions.includes('printers.manage') ? ['printers', 'numbering'] : []),
    ...(user.permissions.includes('audit.view') ? ['audit'] : []),
  ]
  const [selected, setSelected] = useState(sections[0])
  const section = sections.includes(selected) ? selected : sections[0]
  return <Stack spacing={2}>
    <Paper variant="outlined" sx={{ borderRadius: 2, overflow: 'hidden' }}>
      <Tabs value={section} variant="scrollable" scrollButtons="auto" onChange={(_, value) => setSelected(value)} aria-label="Dashboard sections">
        {sections.map((entry) => <Tab key={entry} value={entry} label={entry === 'overview' ? 'Overview' : entry === 'numbering' ? 'Numbering' : reports[entry]?.label ?? 'Printers'} />)}
      </Tabs>
    </Paper>
    {section === 'overview' ? <OverviewPanel user={user} navigate={setSelected} />
      : section === 'printers' ? <PrinterPanel /> : section === 'numbering' ? <NumberingPanel /> : <ReportPanel key={section} section={section} />}
  </Stack>
}
