import { useEffect, useState } from 'react'
import {
  Alert, Box, Button, Checkbox, Chip, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel,
  FormGroup, MenuItem, Pagination, Paper, Stack, TextField, Typography,
} from '@mui/material'
import { request } from './api.js'

const emptyStaff = { name: '', username: '', email: '', employee_identifier: '', is_active: true, roles: [], password: '', password_confirmation: '' }
const emptyFilters = { search: '', role: '', is_active: '' }
const roleLabel = (role) => role === 'server' ? 'Waiter / Server' : role

function StaffForm({ record, roles, onClose, onSaved }) {
  const [values, setValues] = useState(record ? { ...record, employee_identifier: record.employee_identifier ?? '' } : { ...emptyStaff })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  function change(key, value) { setValues((current) => ({ ...current, [key]: value })) }
  async function save(event) {
    event.preventDefault(); setBusy(true); setError('')
    const body = {
      name: values.name, username: values.username, email: values.email,
      employee_identifier: values.employee_identifier || null, is_active: values.is_active, roles: values.roles,
      ...(!record ? { password: values.password, password_confirmation: values.password_confirmation } : {}),
    }
    try {
      await request(record ? `/api/v1/admin/staff/${record.id}` : '/api/v1/admin/staff', { method: record ? 'PUT' : 'POST', body })
      onSaved()
    } catch (err) { setError(err.message) } finally { setBusy(false) }
  }
  return <Dialog open onClose={busy ? undefined : onClose} fullWidth maxWidth="sm" aria-labelledby="staff-form-title">
    <Box component="form" onSubmit={save}>
      <DialogTitle id="staff-form-title">{record ? 'Edit staff' : 'Create staff'}</DialogTitle>
      <DialogContent dividers>
        <Stack spacing={2} sx={{ pt: 1 }}>
          {error && <Alert severity="error">{error}</Alert>}
          <TextField label="Name" required value={values.name} onChange={(e) => change('name', e.target.value)} />
          <TextField label="Username" required value={values.username} onChange={(e) => change('username', e.target.value)} />
          <TextField label="Email" type="email" required value={values.email} onChange={(e) => change('email', e.target.value)} />
          <TextField label="Employee identifier" value={values.employee_identifier} onChange={(e) => change('employee_identifier', e.target.value)} />
          {!record && <>
            <TextField label="Initial password" type="password" autoComplete="new-password" required value={values.password}
              helperText="At least 12 characters; at most 72 bytes." onChange={(e) => change('password', e.target.value)} />
            <TextField label="Confirm password" type="password" autoComplete="new-password" required value={values.password_confirmation}
              onChange={(e) => change('password_confirmation', e.target.value)} />
          </>}
          <Box>
            <Typography>Roles (select at least one)</Typography>
            <FormGroup row>
              {roles.map((role) => <FormControlLabel key={role} label={roleLabel(role)} control={<Checkbox checked={values.roles.includes(role)} onChange={(e) =>
                change('roles', e.target.checked ? [...values.roles, role] : values.roles.filter((entry) => entry !== role))} />} />)}
            </FormGroup>
          </Box>
          <FormControlLabel label="Active" control={<Checkbox checked={values.is_active} onChange={(e) => change('is_active', e.target.checked)} />} />
          {record && <Typography variant="body2" color="text.secondary">Staff must time out before deactivation. Deactivation signs out their existing sessions.</Typography>}
        </Stack>
      </DialogContent>
      <DialogActions><Button disabled={busy} onClick={onClose}>Cancel</Button><Button disabled={busy || !values.roles.length} type="submit" variant="contained">Save</Button></DialogActions>
    </Box>
  </Dialog>
}

function PasswordResetDialog({ record, isSelf, onClose, onSaved }) {
  const [values, setValues] = useState({ current_password: '', password: '', password_confirmation: '' })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  async function submit(event) {
    event.preventDefault()
    if (busy) return
    setBusy(true); setError('')
    try {
      const result = await request(`/api/v1/admin/staff/${record.id}/password`, { method: 'POST', body: values })
      onSaved(result.signed_out)
    } catch (err) {
      setError(`${err.message} If the result is uncertain, check before retrying${isSelf ? ' or sign in with the new password' : ''}.`)
    } finally { setBusy(false) }
  }
  return <Dialog open onClose={busy ? undefined : onClose} fullWidth maxWidth="sm" aria-labelledby="password-reset-title">
    <Box component="form" onSubmit={submit}>
      <DialogTitle id="password-reset-title">Reset password: {record.name}</DialogTitle>
      <DialogContent dividers>
        <Stack spacing={2} sx={{ pt: 1 }}>
          {error && <Alert severity="error">{error}</Alert>}
          <Typography>All existing sessions for this account will be signed out.{isSelf && ' You will need to sign in again.'}</Typography>
          <TextField label="Your administrator password" type="password" autoComplete="current-password" required disabled={busy}
            value={values.current_password} onChange={(e) => setValues({ ...values, current_password: e.target.value })} />
          <TextField label="New password" type="password" autoComplete="new-password" required disabled={busy}
            helperText="At least 12 characters; at most 72 bytes." value={values.password}
            onChange={(e) => setValues({ ...values, password: e.target.value })} />
          <TextField label="Confirm new password" type="password" autoComplete="new-password" required disabled={busy}
            value={values.password_confirmation} onChange={(e) => setValues({ ...values, password_confirmation: e.target.value })} />
        </Stack>
      </DialogContent>
      <DialogActions><Button disabled={busy} onClick={onClose}>Cancel</Button>
        <Button type="submit" variant="contained" disabled={busy}>{busy ? 'Resetting...' : 'Reset password'}</Button></DialogActions>
    </Box>
  </Dialog>
}

export default function StaffManagement({ user, onSelfReset }) {
  const canManageStaff = user.permissions.includes('users.manage')
  const canResetPassword = user.roles.includes('admin')
  const [roles, setRoles] = useState(null)
  const [roleError, setRoleError] = useState('')
  const [roleRevision, setRoleRevision] = useState(0)
  const [draft, setDraft] = useState(emptyFilters)
  const [filters, setFilters] = useState(emptyFilters)
  const [page, setPage] = useState(1)
  const [revision, setRevision] = useState(0)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [form, setForm] = useState(null)
  const [details, setDetails] = useState(null)
  const [detailBusy, setDetailBusy] = useState(false)
  const [resetting, setResetting] = useState(null)

  useEffect(() => {
    let active = true
    request('/api/v1/admin/staff/roles').then((response) => { if (active) { setRoles(response.data); setRoleError('') } })
      .catch((err) => { if (active) setRoleError(err.message) })
    return () => { active = false }
  }, [roleRevision])
  useEffect(() => {
    let active = true
    const params = new URLSearchParams({ page: String(page), per_page: '10' })
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value) })
    request(`/api/v1/admin/staff?${params}`).then((response) => {
      if (!active) return
      if (page > response.meta.last_page) { setPage(Math.max(1, response.meta.last_page)); return }
      setResult(response); setError('')
    }).catch((err) => { if (active) setError(err.message) })
    return () => { active = false }
  }, [filters, page, revision])
  function refresh() { setResult(null); setError(''); setRevision((value) => value + 1) }
  async function show(id) {
    setDetailBusy(true); setError('')
    try { setDetails((await request(`/api/v1/admin/staff/${id}`)).data) }
    catch (err) { setError(err.message) } finally { setDetailBusy(false) }
  }
  return <Stack spacing={2}>
    <Stack direction="row" sx={{ alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 1 }}>
      <Box><Typography variant="h5" sx={{ fontWeight: 700 }}>Staff management</Typography>
        <Typography color="text.secondary">Manage operational staff accounts and roles.</Typography></Box>
      {canManageStaff && <Button variant="contained" disabled={!roles} onClick={() => { setMessage(''); setForm({}) }}>Create staff</Button>}
    </Stack>
    {roleError && <Alert severity="error">{roleError} <Button onClick={() => { setRoleError(''); setRoleRevision((value) => value + 1) }}>Retry roles</Button></Alert>}
    {error && <Alert severity="error">{error} <Button onClick={refresh}>Retry</Button></Alert>}
    {message && <Alert severity="success" onClose={() => setMessage('')}>{message}</Alert>}
    <Paper component="form" variant="outlined" sx={{ p: 2 }} onSubmit={(event) => {
      event.preventDefault(); setResult(null); setError(''); setPage(1); setFilters({ ...draft })
    }}>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
        <TextField label="Search staff" value={draft.search} onChange={(e) => setDraft({ ...draft, search: e.target.value })} />
        <TextField select label="Role" value={draft.role} onChange={(e) => setDraft({ ...draft, role: e.target.value })} sx={{ minWidth: 140 }}>
          <MenuItem value="">All roles</MenuItem>{roles?.map((role) => <MenuItem key={role} value={role}>{roleLabel(role)}</MenuItem>)}
        </TextField>
        <TextField select label="Status" value={draft.is_active} onChange={(e) => setDraft({ ...draft, is_active: e.target.value })} sx={{ minWidth: 140 }}>
          <MenuItem value="">All</MenuItem><MenuItem value="1">Active</MenuItem><MenuItem value="0">Inactive</MenuItem>
        </TextField>
        <Button type="submit" variant="outlined">Apply filters</Button>
      </Stack>
    </Paper>
    {!result && !error && <Typography>Loading staff...</Typography>}
    {result && <Paper variant="outlined" sx={{ p: 2 }}>
      <Stack spacing={1.5}>
        {!result.data.length && <Typography>No matching staff.</Typography>}
        {result.data.map((record) => <Stack key={record.id} direction={{ xs: 'column', sm: 'row' }} spacing={1} sx={{ alignItems: { sm: 'center' }, borderBottom: 1, borderColor: 'divider', pb: 1.5 }}>
          <Box sx={{ flex: 1, minWidth: 0, overflowWrap: 'anywhere' }}>
            <Typography sx={{ fontWeight: 700 }}>{record.name}</Typography>
            <Typography variant="body2" color="text.secondary">{record.username} · {record.roles.map(roleLabel).join(', ') || 'No roles'}</Typography>
          </Box>
          <Chip size="small" label={record.is_active ? 'Active' : 'Inactive'} color={record.is_active ? 'success' : 'default'} />
          <Button disabled={detailBusy} onClick={() => show(record.id)}>View</Button>
          {canManageStaff && <Button disabled={!record.editable || !roles} onClick={() => { setMessage(''); setForm({ record }) }}>Edit</Button>}
          {canResetPassword && <Button onClick={() => { setMessage(''); setResetting(record) }}>Reset password</Button>}
        </Stack>)}
        {result.meta.total > 0 && <Stack spacing={1} sx={{ alignItems: 'center', pt: 1 }}>
          <Typography variant="body2" color="text.secondary">Showing {(page - 1) * 10 + 1}–{Math.min(page * 10, result.meta.total)} of {result.meta.total} staff</Typography>
          <Pagination aria-label="Staff pages" color="primary" page={page} count={Math.max(1, result.meta.last_page)}
            siblingCount={0} boundaryCount={1} onChange={(_, value) => { setResult(null); setPage(value) }} />
        </Stack>}
      </Stack>
    </Paper>}
    {details && <Dialog open onClose={() => setDetails(null)} fullWidth maxWidth="xs" aria-labelledby="staff-details-title">
      <DialogTitle id="staff-details-title">Staff details</DialogTitle>
      <DialogContent dividers><Stack spacing={1} sx={{ overflowWrap: 'anywhere' }}>
        <Typography><strong>Name:</strong> {details.name}</Typography><Typography><strong>Username:</strong> {details.username}</Typography>
        <Typography><strong>Email:</strong> {details.email}</Typography><Typography><strong>Employee identifier:</strong> {details.employee_identifier || 'Not set'}</Typography>
        <Typography><strong>Roles:</strong> {details.roles.map(roleLabel).join(', ') || 'No roles'}</Typography>
        <Typography><strong>Status:</strong> {details.is_active ? 'Active' : 'Inactive'}</Typography>
        {!details.editable && <Typography variant="body2" color="text.secondary">This account cannot be edited here.</Typography>}
      </Stack></DialogContent>
      <DialogActions><Button onClick={() => setDetails(null)}>Close</Button>
        {canManageStaff && <Button disabled={!details.editable || !roles} onClick={() => { setForm({ record: details }); setDetails(null) }}>Edit</Button>}
        {canResetPassword && <Button onClick={() => { setResetting(details); setDetails(null); setMessage('') }}>Reset password</Button>}</DialogActions>
    </Dialog>}
    {form && roles && <StaffForm record={form.record} roles={roles} onClose={() => setForm(null)} onSaved={() => {
      setForm(null); setMessage('Staff account saved.'); refresh()
    }} />}
    {resetting && <PasswordResetDialog record={resetting} isSelf={resetting.id === user.id} onClose={() => setResetting(null)} onSaved={(signedOut) => {
      setResetting(null)
      if (signedOut) onSelfReset()
      else setMessage('Password reset. Existing sessions for this account are signed out.')
    }} />}
  </Stack>
}
