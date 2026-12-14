import { useCallback, useEffect, useRef, useState } from 'react'
import {
  Alert, Box, Button, Checkbox, Container, FormControlLabel, MenuItem, Pagination, Paper,
  Stack, TextField, Typography,
} from '@mui/material'
import { initializeCsrf, request } from './api.js'
import CustomerApp from './CustomerApp.jsx'
import ServerApp from './ServerApp.jsx'
import { CustomerAccessPanel, TableQr } from './CustomerAccessPanel.jsx'
import AdminDashboard from './AdminDashboard.jsx'
import AdminLayout from './AdminLayout.jsx'
import StaffManagement from './StaffManagement.jsx'

const blank = {
  zones: { name: '', percentage_charge: '0', sort_order: 0, is_active: true },
  tables: { name: '', zone_id: '', capacity: 2, is_active: true },
  categories: { name: '', slug: '', parent_id: '', description: '', sort_order: 0, is_active: true, is_visible: true },
  items: { name: '', code: '', category_id: '', description: '', price: '', destination: 'kitchen', sort_order: 0, is_featured: false, is_active: true, is_available: true },
  groups: { name: '', min_selections: 0, max_selections: 1, sort_order: 0, is_active: true, options: [] },
}

const paths = {
  zones: '/api/v1/admin/table-zones',
  tables: '/api/v1/admin/tables',
  categories: '/api/v1/admin/menu/categories',
  items: '/api/v1/admin/menu/items',
  groups: '/api/v1/admin/menu/modifier-groups',
}
const labels = { zones: 'zone', tables: 'table', categories: 'category', items: 'item', groups: 'modifier group' }
const pluralLabels = { zones: 'zones', tables: 'tables', categories: 'categories', items: 'items', groups: 'modifier groups' }
const rowsPerPage = 10
const firstPages = () => Object.fromEntries(Object.keys(paths).map((key) => [key, 1]))
const pageCount = (length) => Math.max(1, Math.ceil(length / rowsPerPage))
const filterItems = (items, filter) => items.filter((row) =>
  row.name.toLowerCase().includes(filter.search.toLowerCase()) &&
  (!filter.category || String(row.category_id) === String(filter.category)) &&
  (filter.active === '' || String(Number(row.is_active)) === filter.active) &&
  (filter.available === '' || String(Number(row.is_available)) === filter.available),
)
const filteredSections = ['items', 'categories', 'groups']
const filterRows = (section, rows, filters) => {
  if (section === 'items') return filterItems(rows, filters.items)
  if (!['categories', 'groups'].includes(section)) return rows
  const filter = filters[section]
  return rows.filter((row) =>
    row.name.toLowerCase().includes(filter.search.toLowerCase()) &&
    (filter.active === '' || String(Number(row.is_active)) === filter.active) &&
    (section !== 'categories' || filter.visible === '' || String(Number(row.is_visible)) === filter.visible),
  )
}
const initialTab = (user) => user.permissions.some((permission) => ['reports.view', 'attendance.view', 'printers.manage', 'audit.view'].includes(permission))
  ? 'dashboard' : 'tables'

const fields = {
  zones: [['name', 'Zone name'], ['percentage_charge', 'Zone charge (%)', 'percentage'], ['sort_order', 'Sort order', 'number'], ['is_active', 'Active', 'check']],
  tables: [['name', 'Table name'], ['zone_id', 'Zone', 'zone'], ['capacity', 'Capacity', 'number'], ['is_active', 'Active', 'check']],
  categories: [['name', 'Category name'], ['slug', 'Slug'], ['parent_id', 'Parent category', 'parent'], ['description', 'Description'], ['sort_order', 'Sort order', 'number'], ['is_active', 'Active', 'check'], ['is_visible', 'Visible', 'check']],
  items: [['name', 'Item name'], ['code', 'Code'], ['category_id', 'Category', 'category'], ['description', 'Description'], ['price', 'Price (PHP)', 'money'], ['destination', 'Preparation station', 'station'], ['sort_order', 'Sort order', 'number'], ['is_featured', 'Featured', 'check'], ['is_active', 'Active', 'check'], ['is_available', 'Available', 'check']],
  groups: [['name', 'Group name'], ['min_selections', 'Minimum selections', 'number'], ['max_selections', 'Maximum selections', 'number'], ['sort_order', 'Sort order', 'number'], ['is_active', 'Active', 'check']],
}

function Editor({ kind, value, setValue, data, onSave, onCancel }) {
  function change(key, next) { setValue({ ...value, [key]: next }) }
  function optionChange(index, key, next) {
    change('options', value.options.map((option, i) => i === index ? { ...option, [key]: next } : option))
  }
  return <Paper variant="outlined" sx={{ p: 2 }}>
    <Typography variant="h6">{value.id ? 'Edit' : 'Add'} {labels[kind]}</Typography>
    <Stack component="form" spacing={2} onSubmit={(event) => { event.preventDefault(); onSave() }} sx={{ mt: 2 }}>
      {fields[kind].map(([key, label, type]) => {
        if (type === 'check') return <FormControlLabel key={key} control={<Checkbox checked={Boolean(Number(value[key]))} onChange={(e) => change(key, e.target.checked)} />} label={label} />
        const options = type === 'zone' ? data.zones : ['category', 'parent'].includes(type) ? data.categories.filter((c) => c.id !== value.id || kind !== 'categories') : type === 'station' ? ['kitchen', 'bar', 'grilling'].map((id) => ({ id, name: id })) : null
        if (options) return <TextField key={key} select label={label} value={value[key] ?? ''} onChange={(e) => change(key, e.target.value)} required={type !== 'parent'} fullWidth>
          {type === 'parent' && <MenuItem value="">None</MenuItem>}
          {options.map((option) => <MenuItem key={option.id} value={option.id}>{option.name}</MenuItem>)}
        </TextField>
        if (type === 'percentage') return <TextField key={key} label={label} type="number" value={value[key] ?? ''}
          onChange={(e) => change(key, e.target.value)} required fullWidth
          helperText="Enter 0 to disable the charge. Use up to 2 decimal places (0–100%)."
          slotProps={{ htmlInput: { min: 0, max: 100, step: 0.01 } }} />
        return <TextField key={key} label={label} type={type === 'number' ? 'number' : 'text'} value={value[key] ?? ''} onChange={(e) => change(key, e.target.value)} required={['name', 'slug', 'price', 'capacity', 'min_selections', 'max_selections'].includes(key)} fullWidth />
      })}
      {kind === 'groups' && <>
        <Typography variant="subtitle1">Options</Typography>
        {value.options.map((option, index) => <Stack key={option.id ?? `new-${index}`} direction={{ xs: 'column', sm: 'row' }} spacing={1}>
          <TextField label="Option name" value={option.name} required onChange={(e) => optionChange(index, 'name', e.target.value)} />
          <TextField label="Price adjustment" value={option.price_adjustment} required onChange={(e) => optionChange(index, 'price_adjustment', e.target.value)} />
          <FormControlLabel control={<Checkbox checked={Boolean(Number(option.is_active))} onChange={(e) => optionChange(index, 'is_active', e.target.checked)} />} label="Active" />
          <Button type="button" onClick={() => change('options', value.options.filter((_, i) => i !== index))}>Remove</Button>
        </Stack>)}
        <Button type="button" onClick={() => change('options', [...value.options, { name: '', price_adjustment: '0.00', is_active: true }])}>Add option</Button>
      </>}
      <Stack direction="row" spacing={1}><Button type="submit" variant="contained">Save</Button><Button onClick={onCancel}>Cancel</Button></Stack>
    </Stack>
  </Paper>
}

function Assignments({ kind, selected, groups, onSave, run }) {
  const [ids, setIds] = useState([])
  const [loaded, setLoaded] = useState(false)
  const path = `/api/v1/admin/menu/${kind}/${selected.id}/modifier-groups`
  useEffect(() => {
    let active = true
    run(async () => { const result = await request(path); if (active) { setIds(result.data.map(Number)); setLoaded(true) } })
    return () => { active = false }
  }, [path, run])
  return <Paper variant="outlined" sx={{ p: 2 }}>
    <Typography variant="h6">Modifier groups for {selected.name}</Typography>
    {groups.map((group) => <FormControlLabel key={group.id} label={group.name} control={<Checkbox disabled={!loaded} checked={ids.includes(group.id)} onChange={(e) => setIds(e.target.checked ? [...ids, group.id] : ids.filter((id) => id !== group.id))} />} />)}
    <Box><Button disabled={!loaded} variant="outlined" onClick={() => onSave(path, { group_ids: ids })}>Save assignments</Button></Box>
  </Paper>
}

function ScheduleEditor({ title, description, path, rules, setRules, loaded, onSave }) {
  function change(index, key, value) { setRules(rules.map((rule, i) => i === index ? { ...rule, [key]: value } : rule)) }
  return <Paper variant="outlined" sx={{ p: 2 }}>
    <Typography variant="h6">{title}</Typography>
    <Typography variant="body2">{description ?? 'No rules means unrestricted. Times use the restaurant timezone; end time is exclusive.'}</Typography>
    <Stack spacing={2} sx={{ mt: 2 }}>
      {rules.map((rule, index) => <Stack key={index} direction={{ xs: 'column', md: 'row' }} spacing={1}>
        <TextField select label="Day" value={rule.weekday} onChange={(e) => change(index, 'weekday', e.target.value)} sx={{ minWidth: 120 }}>
          {['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'].map((day, i) => <MenuItem key={day} value={i}>{day}</MenuItem>)}
        </TextField>
        <TextField label="Start" type="time" value={rule.start_time} onChange={(e) => change(index, 'start_time', e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
        <TextField label="End" type="time" value={rule.end_time} onChange={(e) => change(index, 'end_time', e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
        <TextField label="From date" type="date" value={rule.start_date} onChange={(e) => change(index, 'start_date', e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
        <TextField label="To date" type="date" value={rule.end_date} onChange={(e) => change(index, 'end_date', e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
        <TextField select label="Outside window" value={rule.outside_window_display} onChange={(e) => change(index, 'outside_window_display', e.target.value)} sx={{ minWidth: 145 }}>
          <MenuItem value="hidden">Hidden</MenuItem><MenuItem value="unavailable">Unavailable</MenuItem>
        </TextField>
        <Button onClick={() => setRules(rules.filter((_, i) => i !== index))}>Remove</Button>
      </Stack>)}
      <Stack direction="row" spacing={1}>
        <Button disabled={!loaded} onClick={() => setRules([...rules, { weekday: 1, start_time: '09:00', end_time: '17:00', start_date: '', end_date: '', outside_window_display: 'unavailable' }])}>Add window</Button>
        <Button disabled={!loaded} variant="outlined" onClick={() => onSave(path, { rules: rules.map((r) => ({ ...r, start_date: r.start_date || null, end_date: r.end_date || null })) })}>Save schedule</Button>
      </Stack>
    </Stack>
  </Paper>
}

function Schedule({ kind, selected, categoryName, onSave, run }) {
  const [rules, setRules] = useState([])
  const [categoryRules, setCategoryRules] = useState([])
  const [loaded, setLoaded] = useState(false)
  const [categoryLoaded, setCategoryLoaded] = useState(false)
  const path = `/api/v1/admin/menu/${kind}/${selected.id}/schedule`
  const categoryPath = kind === 'items' && selected.category_id
    ? `/api/v1/admin/menu/categories/${selected.category_id}/schedule`
    : null
  function normalize(result) {
    return result.data.map((rule) => ({
      weekday: Number(rule.weekday), start_time: rule.start_time.slice(0, 5), end_time: rule.end_time.slice(0, 5),
      start_date: rule.start_date ?? '', end_date: rule.end_date ?? '', outside_window_display: rule.outside_window_display,
    }))
  }
  useEffect(() => {
    let active = true
    run(async () => {
      const result = await request(path)
      if (active) { setRules(normalize(result)); setLoaded(true) }
      if (categoryPath) {
        const categoryResult = await request(categoryPath)
        if (active) { setCategoryRules(normalize(categoryResult)); setCategoryLoaded(true) }
      }
    })
    return () => { active = false }
  }, [path, categoryPath, run])
  return <Stack spacing={2}>
    {categoryPath && <ScheduleEditor
      title={`Inherited category schedule: ${categoryName ?? 'Category'}`}
      description="Changes here apply to every item in this category."
      path={categoryPath} rules={categoryRules} setRules={setCategoryRules}
      loaded={categoryLoaded} onSave={onSave}
    />}
    <ScheduleEditor
      title={`Item schedule: ${selected.name}`}
      description="Item rules are additional restrictions on top of the category schedule."
      path={path} rules={rules} setRules={setRules} loaded={loaded} onSave={onSave}
    />
  </Stack>
}

function AdminApp() {
  const [user, setUser] = useState(null)
  const [checking, setChecking] = useState(true)
  const [credentials, setCredentials] = useState({ username: '', password: '' })
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [tab, setTab] = useState('tables')
  const [data, setData] = useState({ zones: [], tables: [], categories: [], items: [], groups: [] })
  const [editing, setEditing] = useState(null)
  const [selected, setSelected] = useState(null)
  const [preview, setPreview] = useState(null)
  const [history, setHistory] = useState(null)
  const [filters, setFilters] = useState({
    items: { search: '', category: '', active: '', available: '' },
    categories: { search: '', active: '', visible: '' },
    groups: { search: '', active: '' },
  })
  const [pages, setPages] = useState(firstPages)
  const [selectedItems, setSelectedItems] = useState([])
  const startup = useRef(null)
  const run = useCallback(async (action) => {
    setError('')
    setMessage('')
    try { await action() } catch (err) { setError(err.message) }
  }, [])

  useEffect(() => {
    let active = true
    if (!startup.current) startup.current = initializeCsrf().then(() => request('/api/v1/auth/me'))
    startup.current.then((result) => { if (active) { setUser(result.data); setTab(initialTab(result.data)) } })
      .catch((err) => { if (active && err.status !== 401) setError(err.message) })
      .finally(() => { if (active) setChecking(false) })
    return () => { active = false }
  }, [])

  const load = useCallback(async (filtersToClamp) => {
    if (!user) return
    const permissions = user.permissions
    const permitted = {
      zones: permissions.includes('tables.manage'), tables: permissions.includes('tables.manage'),
      categories: permissions.includes('menu.categories.manage'),
      items: permissions.includes('menu.items.manage'), groups: permissions.includes('menu.items.manage'),
    }
    const entries = await Promise.all(Object.keys(paths).map(async (key) => {
      if (!permitted[key]) return [key, []]
      let url = `${paths[key]}?per_page=100`
      const rows = []
      while (url) {
        const result = await request(url)
        rows.push(...result.data)
        url = result.links?.next ? new URL(result.links.next, window.location.origin).pathname + new URL(result.links.next, window.location.origin).search : null
      }
      return [key, rows]
    }))
    const updated = Object.fromEntries(entries)
    setData(updated)
    setPages((current) => Object.fromEntries(Object.keys(paths).map((key) => [
      key, filteredSections.includes(key) && !filtersToClamp ? current[key] : Math.min(current[key],
        pageCount(filterRows(key, updated[key], filtersToClamp).length)),
    ])))
  }, [user])
  useEffect(() => { if (user) Promise.resolve().then(() => run(load)) }, [user, load, run])

  async function save() {
    await run(async () => {
      const payload = Object.fromEntries(Object.keys(blank[tab]).map((key) => [key, editing[key]]))
      if (tab === 'categories') payload.parent_id = payload.parent_id || null
      if (tab === 'items') { payload.code = payload.code || null; payload.price = String(payload.price) }
      if (tab === 'groups') payload.options = payload.options.map((option) => ({
        ...(option.id ? { id: option.id } : {}), name: option.name, price_adjustment: String(option.price_adjustment),
        is_active: Boolean(Number(option.is_active)), sort_order: option.sort_order ?? 0,
      }))
      await request(paths[tab] + (editing.id ? `/${editing.id}` : ''), { method: editing.id ? 'PATCH' : 'POST', body: payload })
      setEditing(null); setSelected(null); await load(filters); setMessage('Saved successfully.')
    })
  }
  async function saveNested(path, body) {
    await run(async () => { await request(path, { method: 'PUT', body }); setMessage('Saved successfully.') })
  }
  async function archive(row) {
    if (!window.confirm(`Archive ${row.name}?`)) return
    await run(async () => {
      await request(`${paths[tab]}/${row.id}/archive`, { method: 'POST' })
      if (tab === 'items') setSelectedItems((ids) => ids.filter((id) => id !== row.id))
      setSelected(null); setEditing(null); await load(filters); setMessage('Archived successfully.')
    })
  }
  async function bulk(field, value) {
    if (!selectedItems.length || !window.confirm(`Update ${selectedItems.length} selected item(s)?`)) return
    await run(async () => {
      await request('/api/v1/admin/menu/items/bulk-update', { method: 'POST', body: { item_ids: selectedItems, [field]: value } })
      setSelectedItems([]); await load(filters); setMessage('Items updated successfully.')
    })
  }
  const filter = filters.items
  const matchingRows = filterRows(tab, data[tab] ?? [], filters)
  const totalPages = pageCount(matchingRows.length)
  const currentPage = Math.min(pages[tab] ?? 1, totalPages)
  const rowStart = (currentPage - 1) * rowsPerPage
  const visibleRows = matchingRows.slice(rowStart, rowStart + rowsPerPage)
  function changeFilter(section, key, value) {
    setFilters((current) => ({ ...current, [section]: { ...current[section], [key]: value } }))
    setPages((current) => ({ ...current, [section]: 1 }))
  }
  if (checking) return <Container sx={{ py: 4 }}>Loading session...</Container>
  if (!user) return <Container maxWidth="sm" sx={{ minHeight: '100vh', display: 'grid', alignItems: 'center', py: 4 }}>
    <Stack spacing={2}>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {message && <Alert severity="success" onClose={() => setMessage('')}>{message}</Alert>}
      <Paper component="form" variant="outlined" sx={{ p: { xs: 3, sm: 4 }, borderRadius: 3 }} onSubmit={(event) => {
        event.preventDefault()
        run(async () => { await initializeCsrf(); const result = await request('/api/v1/auth/login', { method: 'POST', body: credentials }); setCredentials({ username: '', password: '' }); setUser(result.data); setTab(initialTab(result.data)) })
      }}>
        <Stack spacing={2}><Typography variant="overline" color="primary" sx={{ fontWeight: 800, letterSpacing: 1 }}>Cansi House 3</Typography>
          <Typography variant="h4" sx={{ fontWeight: 700 }}>Staff sign in</Typography>
          <Typography color="text.secondary">Sign in to manage your restaurant.</Typography>
          <TextField label="Username" autoComplete="username" required value={credentials.username} onChange={(e) => setCredentials({ ...credentials, username: e.target.value })} />
          <TextField label="Password" type="password" autoComplete="current-password" required value={credentials.password} onChange={(e) => setCredentials({ ...credentials, password: e.target.value })} />
          <Button type="submit" variant="contained">Sign in</Button>
          <Typography variant="body2" color="text.secondary">Forgot your password? Contact an administrator.</Typography>
        </Stack>
      </Paper>
    </Stack>
  </Container>
  return <AdminLayout user={user} tab={tab} onNavigate={(next) => {
    setTab(next); setEditing(null); setSelected(null); setPreview(null); setHistory(null); setMessage('')
  }} onSignOut={() => run(async () => {
    await request('/api/v1/auth/logout', { method: 'POST' }); setUser(null); setTab('tables'); setEditing(null); setSelected(null); setSelectedItems([]); setPages(firstPages()); setPreview(null); setHistory(null); setData({ zones: [], tables: [], categories: [], items: [], groups: [] })
  })}>
    <Stack spacing={2}>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {message && <Alert severity="success" onClose={() => setMessage('')}>{message}</Alert>}
        {tab === 'dashboard' ? <AdminDashboard user={user} /> : tab === 'staff' ? (user.permissions.includes('users.manage') || user.roles.includes('admin')
          ? <StaffManagement user={user} onSelfReset={() => {
            setUser(null); setTab('tables'); setEditing(null); setSelected(null); setSelectedItems([]); setPages(firstPages())
            setPreview(null); setHistory(null); setData({ zones: [], tables: [], categories: [], items: [], groups: [] })
            setError(''); setMessage('Password reset. Sign in with your new password.')
          }} /> : <Alert severity="warning">You do not have permission to manage staff.</Alert>) : tab === 'customer-access' ? (user.permissions.includes('customer.sessions.approve')
          ? <CustomerAccessPanel user={user} />
          : <Alert severity="warning">You do not have permission to manage customer sessions.</Alert>) :
        !(tab === 'tables' || tab === 'zones' ? user.permissions.includes('tables.manage') : tab === 'categories' ? user.permissions.includes('menu.categories.manage') : user.permissions.includes('menu.items.manage')) ?
          <Alert severity="warning">You do not have permission to manage this section.</Alert> : <>
          <Stack direction="row" spacing={1}>
            <Button variant="contained" onClick={() => { setEditing({ ...blank[tab] }); setSelected(null); setHistory(null) }}>Add {labels[tab]}</Button>
            {tab === 'items' && <Button onClick={() => run(async () => { const result = await request('/api/v1/admin/menu/preview'); setPreview(result.data) })}>Preview menu</Button>}
          </Stack>
          {editing && <Editor kind={tab} value={editing} setValue={setEditing} data={data} onSave={save} onCancel={() => setEditing(null)} />}
          {tab === 'tables' && <Typography variant="body2">Table operational status is read-only. Use Active to enable or disable a table.</Typography>}
          {['categories', 'groups'].includes(tab) && <Paper variant="outlined" sx={{ p: 2 }}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
              <TextField label="Search" value={filters[tab].search} onChange={(e) => changeFilter(tab, 'search', e.target.value)} />
              {['active', ...(tab === 'categories' ? ['visible'] : [])].map((key) => <TextField key={key} select label={key} value={filters[tab][key]}
                onChange={(e) => changeFilter(tab, key, e.target.value)} sx={{ minWidth: 130 }}>
                <MenuItem value="">All</MenuItem><MenuItem value="1">Yes</MenuItem><MenuItem value="0">No</MenuItem>
              </TextField>)}
            </Stack>
          </Paper>}
          {tab === 'items' && <Paper variant="outlined" sx={{ p: 2 }}><Stack spacing={1}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
              <TextField label="Search" value={filter.search} onChange={(e) => changeFilter('items', 'search', e.target.value)} />
              <TextField select label="Category" value={filter.category} onChange={(e) => changeFilter('items', 'category', e.target.value)} sx={{ minWidth: 140 }}><MenuItem value="">All</MenuItem>{data.categories.map((row) => <MenuItem key={row.id} value={row.id}>{row.name}</MenuItem>)}</TextField>
              {['active', 'available'].map((key) => <TextField key={key} select label={key} value={filter[key]} onChange={(e) => changeFilter('items', key, e.target.value)} sx={{ minWidth: 130 }}><MenuItem value="">All</MenuItem><MenuItem value="1">Yes</MenuItem><MenuItem value="0">No</MenuItem></TextField>)}
            </Stack>
            <Stack direction="row" sx={{ alignItems: 'center', flexWrap: 'wrap' }}>
              <Typography variant="body2">{selectedItems.length} selected across all pages and filters</Typography>
              {selectedItems.length > 0 && <Button onClick={() => setSelectedItems([])}>Clear selection</Button>}
            </Stack>
            <Stack direction="row" sx={{ flexWrap: 'wrap' }}><Button disabled={!selectedItems.length} onClick={() => bulk('is_active', true)}>Activate</Button><Button disabled={!selectedItems.length} onClick={() => bulk('is_active', false)}>Deactivate</Button><Button disabled={!selectedItems.length} onClick={() => bulk('is_available', true)}>Make available</Button><Button disabled={!selectedItems.length} onClick={() => bulk('is_available', false)}>Make unavailable</Button></Stack>
          </Stack></Paper>}
          <Paper variant="outlined" sx={{ p: 2 }}><Stack spacing={1}>
            {visibleRows.length === 0 && <Typography>No matching records.</Typography>}
            {visibleRows.map((row) => <Stack key={row.id} direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ alignItems: { sm: 'center' } }}>
              {tab === 'items' && <Checkbox slotProps={{ input: { 'aria-label': `Select ${row.name}` } }} checked={selectedItems.includes(row.id)} onChange={(e) => setSelectedItems(e.target.checked ? [...selectedItems, row.id] : selectedItems.filter((id) => id !== row.id))} />}
              <Typography sx={{ flex: 1 }}>{row.name}{tab === 'zones' ? ` — ${row.percentage_charge}% zone charge` : ''}{tab === 'items' ? ` — PHP ${row.price} — ${row.destination}` : ''}{tab === 'tables' ? ` — ${row.capacity} seats — ${row.availability_status}` : ''}{!Number(row.is_active) ? ' (inactive)' : ''}</Typography>
              {tab === 'tables' && <TableQr table={row} />}
              <Button onClick={() => { setEditing({ ...blank[tab], ...row, ...(tab === 'groups' ? { options: row.options.map((option) => ({ ...option, price_adjustment: String(option.price_adjustment) })) } : {}) }); setSelected(null); setHistory(null) }}>Edit</Button>
              {['categories', 'items'].includes(tab) && user.permissions.includes('menu.items.manage') && <Button onClick={() => { setSelected(row); setEditing(null); setHistory(null) }}>Rules</Button>}
              {tab === 'items' && <Button onClick={() => run(async () => { setHistory({ name: row.name, rows: (await request(`${paths.items}/${row.id}/price-history`)).data }) })}>Price history</Button>}
              {['categories', 'items', 'groups'].includes(tab) && <Button color="error" onClick={() => archive(row)}>Archive</Button>}
            </Stack>)}
            {matchingRows.length > 0 && <Stack spacing={1} sx={{ alignItems: 'center', pt: 2 }}>
              <Typography variant="body2" color="text.secondary">Showing {rowStart + 1}–{Math.min(rowStart + rowsPerPage, matchingRows.length)} of {matchingRows.length} {pluralLabels[tab]}</Typography>
              <Pagination count={totalPages} page={currentPage} onChange={(_, page) => setPages((current) => ({ ...current, [tab]: page }))} siblingCount={0} boundaryCount={1} color="primary" aria-label={`${tab === 'items' ? 'Menu item' : labels[tab][0].toUpperCase() + labels[tab].slice(1)} pages`} />
            </Stack>}
          </Stack></Paper>
          {selected && ['categories', 'items'].includes(tab) && <>
            <Assignments key={`assign-${tab}-${selected.id}`} kind={tab} selected={selected} groups={data.groups} onSave={saveNested} run={run} />
            <Schedule key={`schedule-${tab}-${selected.id}`} kind={tab} selected={selected}
              categoryName={tab === 'items' ? data.categories.find((row) => row.id === selected.category_id)?.name : null}
              onSave={saveNested} run={run} />
          </>}
          {history && <Paper variant="outlined" sx={{ p: 2 }}><Typography variant="h6">Price history: {history.name}</Typography>{history.rows.length ? history.rows.map((row) => <Typography key={row.id}>{row.effective_at}: {row.old_price} → {row.new_price}</Typography>) : <Typography>No changes recorded.</Typography>}</Paper>}
          {preview && <Paper variant="outlined" sx={{ p: 2 }}><Typography variant="h6">Current menu preview</Typography>{preview.length ? preview.map((row) => <Typography key={row.id}>{row.name} — PHP {row.price} — {row.availability}</Typography>) : <Typography>No visible items.</Typography>}</Paper>}
        </>}
    </Stack>
  </AdminLayout>
}

function App() {
  if (window.location.pathname === '/order') return <CustomerApp />
  if (window.location.pathname === '/server') return <ServerApp />
  return <AdminApp />
}

export default App
