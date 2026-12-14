import { useState } from 'react'
import {
  AppBar, Avatar, Box, Button, Container, Divider, Drawer, IconButton, List, ListItemButton,
  ListItemText, Stack, SvgIcon, Toolbar, Typography,
} from '@mui/material'

const drawerWidth = 256
const navigation = [
  { id: 'dashboard', label: 'Dashboard', mark: 'D', group: 'OVERVIEW' },
  { id: 'tables', label: 'Tables', mark: 'T', group: 'RESTAURANT' },
  { id: 'zones', label: 'Zones', mark: 'Z' },
  { id: 'categories', label: 'Categories', mark: 'C', group: 'MENU' },
  { id: 'items', label: 'Menu items', mark: 'M' },
  { id: 'groups', label: 'Modifier groups', mark: 'G' },
  { id: 'staff', label: 'Staff', mark: 'S', group: 'PEOPLE' },
  { id: 'customer-access', label: 'Customer access', mark: 'A', group: 'SERVICE' },
]

function MenuIcon() {
  return <SvgIcon aria-hidden="true"><path d="M4 6h16v2H4zm0 5h16v2H4zm0 5h16v2H4z" /></SvgIcon>
}

export default function AdminLayout({ user, tab, onNavigate, onSignOut, children }) {
  const [open, setOpen] = useState(false)
  const hasDashboard = user.permissions.some((permission) => ['reports.view', 'attendance.view', 'printers.manage', 'audit.view'].includes(permission))
  const hasOperations = user.permissions.some((permission) => ['orders.manage', 'cashier.orders.manage', 'payments.process',
    'discounts.approve', 'station.kitchen.update', 'station.bar.update', 'station.grilling.update'].includes(permission))
  const items = navigation.filter((entry) => (entry.id !== 'dashboard' || hasDashboard)
    && (entry.id !== 'staff' || user.permissions.includes('users.manage') || user.roles.includes('admin')))
  const current = items.find((entry) => entry.id === tab)
  const menu = <Box sx={{ display: 'flex', flexDirection: 'column', height: '100%', bgcolor: '#401D1B', color: '#FFF9EC' }}>
    <Stack direction="row" spacing={1.5} sx={{ alignItems: 'center', px: 2.5, py: 3 }}>
      <Avatar variant="rounded" sx={{ bgcolor: 'secondary.main', color: '#321A12', fontWeight: 800, width: 42, height: 42 }}>CH</Avatar>
      <Box sx={{ minWidth: 0 }}>
        <Typography sx={{ fontWeight: 800, lineHeight: 1.2 }}>Cansi House 3</Typography>
        <Typography variant="caption" sx={{ color: '#E8CCB4' }}>Restaurant management</Typography>
      </Box>
    </Stack>
    <Divider sx={{ borderColor: 'rgba(255,255,255,0.12)' }} />
    <Box component="nav" aria-label="Management navigation" sx={{ flex: 1, overflowY: 'auto', px: 1.5, py: 1 }}>
      <List disablePadding>
        {items.map((entry) => <Box key={entry.id}>
          {entry.group && <Typography variant="overline" sx={{ display: 'block', px: 1.5, pt: 2, pb: 0.5, color: '#D9B6A2', fontWeight: 700, letterSpacing: 1.1 }}>{entry.group}</Typography>}
          <ListItemButton selected={tab === entry.id} aria-current={tab === entry.id ? 'page' : undefined}
            onClick={() => { onNavigate(entry.id); setOpen(false) }}
            sx={{ borderRadius: 2, mb: 0.4, py: 0.8, '&.Mui-selected': { bgcolor: 'rgba(255,255,255,0.16)' },
              '&.Mui-selected:hover': { bgcolor: 'rgba(255,255,255,0.22)' }, '&:hover': { bgcolor: 'rgba(255,255,255,0.08)' } }}>
            <Avatar variant="rounded" aria-hidden="true" sx={{ width: 30, height: 30, mr: 1.5, fontSize: 13, fontWeight: 700,
              bgcolor: tab === entry.id ? 'secondary.main' : 'rgba(255,255,255,0.1)', color: tab === entry.id ? '#321A12' : '#FFF9EC' }}>{entry.mark}</Avatar>
            <ListItemText primary={entry.label} slotProps={{ primary: { fontWeight: tab === entry.id ? 700 : 500, fontSize: 14 } }} />
          </ListItemButton>
        </Box>)}
      </List>
    </Box>
    <Divider sx={{ borderColor: 'rgba(255,255,255,0.12)' }} />
    <Stack spacing={1} sx={{ p: 2 }}>
      <Stack direction="row" spacing={1.2} sx={{ alignItems: 'center', minWidth: 0 }}>
        <Avatar sx={{ bgcolor: '#75403A', width: 36, height: 36 }}>{user.name?.slice(0, 1).toUpperCase()}</Avatar>
        <Box sx={{ minWidth: 0 }}>
          <Typography variant="body2" sx={{ fontWeight: 700, overflowWrap: 'anywhere' }}>{user.name}</Typography>
          <Typography variant="caption" sx={{ color: '#E8CCB4' }}>Signed in</Typography>
        </Box>
      </Stack>
      {hasOperations && <Button component="a" href="/server" fullWidth variant="outlined" sx={{ color: 'inherit', borderColor: 'rgba(255,255,255,0.4)' }}>Staff operations</Button>}
      <Button fullWidth onClick={onSignOut} sx={{ color: '#FFF9EC' }}>Sign out</Button>
    </Stack>
  </Box>
  return <Box sx={{ display: 'flex', minHeight: '100vh', bgcolor: '#F8F3E9' }}>
    <Drawer variant="permanent" open sx={{ display: { xs: 'none', md: 'block' }, width: drawerWidth, flexShrink: 0,
      '& .MuiDrawer-paper': { width: drawerWidth, boxSizing: 'border-box', border: 0 } }}>{menu}</Drawer>
    <Drawer variant="temporary" open={open} onClose={() => setOpen(false)}
      sx={{ display: { xs: 'block', md: 'none' }, '& .MuiDrawer-paper': { width: drawerWidth, border: 0 } }}>{menu}</Drawer>
    <Box sx={{ flex: 1, minWidth: 0 }}>
      <AppBar position="sticky" color="inherit" elevation={0} sx={{ bgcolor: 'background.paper', borderBottom: 1, borderColor: 'divider' }}>
        <Toolbar sx={{ gap: 1.5 }}>
          <IconButton aria-label="Open navigation" onClick={() => setOpen(true)} sx={{ display: { md: 'none' } }}><MenuIcon /></IconButton>
          <Box sx={{ flex: 1, minWidth: 0 }}>
            <Typography variant="overline" color="text.secondary" sx={{ display: 'block', lineHeight: 1.1, letterSpacing: 1 }}>MANAGEMENT</Typography>
            <Typography variant="h6" component="h1" sx={{ fontWeight: 700 }}>{current?.label ?? 'Restaurant management'}</Typography>
          </Box>
          <Typography variant="body2" color="text.secondary" sx={{ display: { xs: 'none', sm: 'block' }, overflowWrap: 'anywhere' }}>{user.name}</Typography>
          <Avatar sx={{ width: 36, height: 36, bgcolor: 'primary.main', fontSize: 15 }}>{user.name?.slice(0, 1).toUpperCase()}</Avatar>
        </Toolbar>
      </AppBar>
      <Container component="main" maxWidth="xl" sx={{ py: { xs: 2.5, md: 4 } }}>{children}</Container>
    </Box>
  </Box>
}
