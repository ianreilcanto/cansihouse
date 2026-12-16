import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import {
  ActivityIndicator, Alert, AppState, KeyboardAvoidingView, Platform, Pressable,
  RefreshControl, ScrollView, StatusBar, StyleSheet, Text, TextInput, View,
} from 'react-native'
import {
  apiRequest, clearPending, clearSession, displayTime, hasPendingRequest, idempotentRequest,
  money, readSession, retryPendingRequest, saveSession,
} from './src/api'
import PrinterScreen from './src/PrinterScreen'

const colors = { ink: '#18232a', muted: '#64747c', paper: '#f4f7f5', card: '#ffffff', green: '#197354', mint: '#e4f2eb', line: '#e1e9e4', red: '#b64137', amber: '#8c621a' }

function Button({ label, onPress, disabled = false, secondary = false, danger = false, compact = false }) {
  return <Pressable accessibilityRole="button" onPress={onPress} disabled={disabled} style={[styles.button, secondary && styles.buttonSecondary, danger && styles.buttonDanger, compact && styles.buttonCompact, disabled && styles.disabled]}>
    <Text style={[styles.buttonText, secondary && styles.buttonSecondaryText]}>{label}</Text>
  </Pressable>
}

function Field({ label, value, onChangeText, secureTextEntry = false, keyboardType = 'default', placeholder }) {
  return <View style={styles.fieldWrap}><Text style={styles.fieldLabel}>{label}</Text><TextInput
    accessibilityLabel={label} value={value} onChangeText={onChangeText} secureTextEntry={secureTextEntry}
    keyboardType={keyboardType} placeholder={placeholder} placeholderTextColor="#8b989e"
    autoCapitalize="none" style={styles.input} /></View>
}

function Card({ children, style }) { return <View style={[styles.card, style]}>{children}</View> }

function Message({ message, kind = 'error' }) {
  if (!message) return null
  return <View style={[styles.message, kind === 'success' ? styles.messageSuccess : null]}><Text style={styles.messageText}>{message}</Text></View>
}

export default function App() {
  const [session, setSession] = useState(null)
  const [booting, setBooting] = useState(true)
  const [page, setPage] = useState('orders')
  const [attendance, setAttendance] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [refreshing, setRefreshing] = useState(false)
  const pollLock = useRef(false)

  const permissions = session?.user?.permissions || []
  const roles = session?.user?.roles || []
  const isAdmin = roles.includes('admin')
  const canWaiter = permissions.includes('orders.manage')
  const canCashierOrders = permissions.includes('cashier.orders.manage')
  const canCashierPayments = permissions.includes('payments.process')
  const canCashier = canCashierOrders || canCashierPayments
  const onDuty = isAdmin || Boolean(attendance?.status === 'active')

  const loadAttendance = useCallback(async (activeSession) => {
    const result = await apiRequest(activeSession, 'attendance/me')
    const rows = result.data || []
    setAttendance(rows.find((row) => row.status === 'active') || rows[0] || null)
  }, [])

  const logout = useCallback(async () => {
    try { if (session?.token) await apiRequest(session, 'auth/mobile-logout', { method: 'POST', body: {} }) } catch { /* local logout still clears the credential */ }
    await clearSession()
    setSession(null); setAttendance(null); setPage('orders'); setError('')
  }, [session])

  useEffect(() => {
    let alive = true
    ;(async () => {
      try {
        const saved = await readSession()
        if (saved?.token && alive) {
          await apiRequest(saved, 'auth/mobile-me')
          if (alive) { setSession(saved); await loadAttendance(saved) }
        }
      } catch (loadError) {
        if (loadError.status === 401) await clearSession()
        else if (alive) setError(loadError.message)
      } finally { if (alive) setBooting(false) }
    })()
    return () => { alive = false }
  }, [loadAttendance])

  const refresh = useCallback(async () => {
    if (!session || pollLock.current) return
    pollLock.current = true; setRefreshing(true)
    try { await loadAttendance(session); setError('') }
    catch (refreshError) { setError(refreshError.message) }
    finally { pollLock.current = false; setRefreshing(false) }
  }, [loadAttendance, session])

  useEffect(() => {
    if (!session) return undefined
    const timer = setInterval(() => {
      if (AppState.currentState === 'active') refresh()
    }, 10000)
    return () => clearInterval(timer)
  }, [refresh, session])

  const authSuccess = async (nextSession) => {
    await saveSession(nextSession)
    setSession(nextSession); setError(''); setPage('orders')
    await loadAttendance(nextSession)
  }

  const run = async (callback) => {
    setBusy(true); setError('')
    try { await callback() }
    catch (actionError) {
      if (actionError.status === 401) { await clearSession(); setSession(null) }
      setError(actionError.code === 'attendance_required' ? 'Time in before making this change.' : actionError.message)
    } finally { setBusy(false) }
  }

  if (booting) return <View style={styles.center}><ActivityIndicator size="large" color={colors.green} /><Text style={styles.muted}>Opening ROS POS…</Text></View>
  if (!session) return <LoginScreen onSuccess={authSuccess} initialError={error} />

  const tabs = [
    ...(canWaiter ? [{ id: 'orders', label: 'Waiter' }] : []),
    ...(canCashierPayments ? [{ id: 'bills', label: 'Cashier' }] : []),
    ...(canWaiter || canCashierOrders ? [{ id: 'take-order', label: 'Take order' }] : []),
    ...(canCashierPayments ? [{ id: 'transactions', label: 'Receipts' }] : []),
    ...(canCashierPayments ? [{ id: 'printer', label: 'Printer' }] : []),
  ]
  const selectedPage = tabs.some((tab) => tab.id === page) ? page : (tabs[0]?.id || 'orders')

  return <View style={styles.screen}>
    <StatusBar barStyle="dark-content" backgroundColor={colors.card} />
    <View style={styles.topbar}>
      <View><Text style={styles.brand}>ROS <Text style={styles.brandAccent}>POS</Text></Text><Text style={styles.topbarSub}>{session.user.name} · {roles.map(titleRole).join(' / ')}</Text></View>
      <Button label="Sign out" onPress={() => run(logout)} secondary compact />
    </View>
    {!isAdmin && <View style={[styles.attendanceStrip, onDuty ? styles.attendanceOn : styles.attendanceOff]}>
      <View style={{ flex: 1 }}><Text style={styles.attendanceTitle}>{onDuty ? 'On duty' : 'Off duty'}</Text><Text style={styles.attendanceHint}>{onDuty ? 'Changes are enabled for your permissions.' : 'You can review orders. Time in to make changes.'}</Text></View>
      <Button compact secondary={!onDuty} label={onDuty ? 'Time out' : 'Time in'} onPress={() => run(async () => {
        const next = await apiRequest(session, `attendance/${onDuty ? 'time-out' : 'time-in'}`, { method: 'POST', body: {} })
        setAttendance(next.data); await loadAttendance(session)
      })} disabled={busy} />
    </View>}
    <ScrollView contentContainerStyle={styles.pageBody} refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={colors.green} />}>
      <Message message={error} />
      {selectedPage === 'orders' && canWaiter && <WaiterOrders session={session} canWrite={onDuty} busy={busy} run={run} />}
      {selectedPage === 'bills' && canCashierPayments && <CashierBills session={session} canWrite={onDuty} busy={busy} run={run} />}
      {selectedPage === 'take-order' && <TakeOrder session={session} canWaiter={canWaiter} canCashier={canCashierOrders} canWrite={onDuty} busy={busy} run={run} />}
      {selectedPage === 'transactions' && canCashierPayments && <Transactions session={session} />}
      {selectedPage === 'printer' && canCashierPayments && <PrinterScreen session={session} />}
    </ScrollView>
    <View style={styles.tabbar}>{tabs.map((tab) => <Pressable key={tab.id} onPress={() => { setPage(tab.id); setError('') }} style={[styles.tab, selectedPage === tab.id && styles.tabActive]}><Text style={[styles.tabText, selectedPage === tab.id && styles.tabTextActive]}>{tab.label}</Text></Pressable>)}</View>
    {busy && <View pointerEvents="none" style={styles.busy}><ActivityIndicator color="#fff" /><Text style={styles.busyText}>Saving…</Text></View>}
  </View>
}

function LoginScreen({ onSuccess, initialError }) {
  const defaultBaseUrl = process.env.EXPO_PUBLIC_API_BASE_URL || ''
  const [baseUrl, setBaseUrl] = useState(defaultBaseUrl)
  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(initialError || '')
  const submit = async () => {
    setBusy(true); setError('')
    try {
      const cleanBase = baseUrl.trim().replace(/\/+$/, '')
      if (!cleanBase.endsWith('/api/v1')) throw new Error('API URL must end in /api/v1.')
      if (!/^https:\/\/[^/]+(?:\/|$)/i.test(cleanBase)) throw new Error('Use HTTPS for the API connection.')
      const response = await apiRequest({ baseUrl: cleanBase }, 'auth/mobile-login', {
        method: 'POST', body: { username: username.trim(), password },
      })
      await onSuccess({ baseUrl: cleanBase, token: response.token, expiresAt: response.expires_at, user: response.data })
      setPassword('')
    } catch (loginError) { setError(loginError.message) }
    finally { setBusy(false) }
  }
  return <KeyboardAvoidingView style={styles.loginRoot} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
    <ScrollView contentContainerStyle={styles.loginScroll} keyboardShouldPersistTaps="handled">
      <View style={styles.loginHero}><Text style={styles.loginEyebrow}>CANSI HOUSE 3</Text><Text style={styles.loginTitle}>Service, in sync.</Text><Text style={styles.loginSub}>Waiter and cashier operations for your restaurant.</Text></View>
      <Card style={styles.loginCard}>
        <Text style={styles.sectionTitle}>Staff sign in</Text><Text style={styles.muted}>Use your POS username and password.</Text>
        <Field label="API URL" value={baseUrl} onChangeText={setBaseUrl} placeholder="https://pos.example.com/api/v1" keyboardType="url" />
        <Field label="Username" value={username} onChangeText={setUsername} placeholder="Your username" />
        <Field label="Password" value={password} onChangeText={setPassword} placeholder="Your password" secureTextEntry />
        <Message message={error} />
        <Button label={busy ? 'Signing in…' : 'Sign in'} onPress={submit} disabled={busy || !username || !password || !baseUrl} />
        <Text style={styles.loginFoot}>Your access token is kept in Android secure storage.</Text>
      </Card>
    </ScrollView>
  </KeyboardAvoidingView>
}

function WaiterOrders({ session, canWrite, busy, run }) {
  const [orders, setOrders] = useState([])
  const [progress, setProgress] = useState([])
  const [loaded, setLoaded] = useState(false)
  const [loadError, setLoadError] = useState('')
  const reload = async () => {
    const [orderResult, progressResult] = await Promise.all([
      apiRequest(session, 'staff/orders'), apiRequest(session, 'order-progress'),
    ])
    setOrders(orderResult.data || []); setProgress(progressResult.data || []); setLoaded(true); setLoadError('')
  }
  useEffect(() => { reload().catch((loadFailure) => { setLoaded(true); setLoadError(loadFailure.message) }) }, [])
  useEffect(() => {
    const timer = setInterval(() => { if (AppState.currentState === 'active') reload().catch((loadFailure) => setLoadError(loadFailure.message)) }, 10000)
    return () => clearInterval(timer)
  }, [session])
  const progressById = useMemo(() => Object.fromEntries(progress.map((order) => [order.id, order])), [progress])
  return <View>
    <SectionHeader title="Waiter workspace" subtitle="Incoming batches, ready lines, and table progress." action="Refresh" onAction={() => run(reload)} />
    {!loaded && <ActivityIndicator color={colors.green} />}
    <Message message={loadError} />
    {loaded && orders.length === 0 && <Empty title="No active orders" detail="New customer orders will appear here." />}
    {orders.map((order) => {
      const live = progressById[order.id] || order
      const items = live.items || order.items || []
      const batches = order.batches || []
      const readyItems = items.filter((item) => item.status === 'ready')
      const awaiting = batches.filter((batch) => ['pending', 'awaiting_verification', 'new'].includes(batch.status || batch.state))
      return <Card key={order.id}>
        <View style={styles.rowBetween}><View><Text style={styles.cardTitle}>{order.order_number || `Order ${order.id}`}</Text><Text style={styles.muted}>Table {order.table_name || '—'} · {titleStatus(order.status)}</Text></View><Text style={styles.amount}>{money(order.total, order.currency)}</Text></View>
        {order.assigned_waiter && <Text style={styles.tag}>Waiter: {order.assigned_waiter}</Text>}
        {items.map((item) => <OrderLine key={item.id} item={item} />)}
        {awaiting.map((batch) => <View key={batch.id} style={styles.actionRow}><Text style={styles.muted}>Batch awaiting review</Text><Button compact label="Verify batch" disabled={!canWrite || busy} onPress={() => run(async () => { await apiRequest(session, `staff/batches/${batch.id}/verify`, { method: 'POST', body: { version: order.version } }); await reload() })} /></View>)}
        {readyItems.length > 0 && <Button label={`Mark ${readyItems.length} ready line${readyItems.length === 1 ? '' : 's'} served`} disabled={!canWrite || busy} onPress={() => run(async () => { await apiRequest(session, `staff/orders/${order.id}/serve`, { method: 'POST', body: { item_ids: readyItems.map((item) => item.id) } }); await reload() })} />}
        {order.status === 'served' && <Button label="Send bill to cashier" disabled={!canWrite || busy} onPress={() => run(async () => { await apiRequest(session, `staff/orders/${order.id}/bill-out`, { method: 'POST', body: {} }); await reload() })} />}
      </Card>
    })}
  </View>
}

function OrderLine({ item }) {
  const modifierList = (item.modifiers || []).map((modifier) => modifier.option_name || modifier.name).filter(Boolean).join(', ')
  return <View style={styles.orderLine}><View style={styles.quantityPill}><Text style={styles.quantityText}>{item.quantity}×</Text></View><View style={{ flex: 1 }}><Text style={styles.lineName}>{item.name}</Text>{modifierList ? <Text style={styles.lineNote}>{modifierList}</Text> : null}{item.notes ? <Text style={styles.lineNote}>Note: {item.notes}</Text> : null}</View><Text style={styles.lineStatus}>{titleStatus(item.status)}</Text></View>
}

function CashierBills({ session, canWrite, busy, run }) {
  const [bills, setBills] = useState([])
  const [tendered, setTendered] = useState({})
  const [pendingPayments, setPendingPayments] = useState({})
  const [loaded, setLoaded] = useState(false)
  const [loadError, setLoadError] = useState('')
  const reload = async () => { const result = await apiRequest(session, 'cashier/bills'); setBills(result.data || []); setLoaded(true); setLoadError('') }
  useEffect(() => { reload().catch((loadFailure) => { setLoaded(true); setLoadError(loadFailure.message) }) }, [])
  useEffect(() => {
    const timer = setInterval(() => { if (AppState.currentState === 'active') reload().catch((loadFailure) => setLoadError(loadFailure.message)) }, 10000)
    return () => clearInterval(timer)
  }, [session])
  useEffect(() => {
    let active = true
    Promise.all(bills.map(async (bill) => [bill.id, await hasPendingRequest(session, `cash-payment-${session.user.id}-${bill.id}`)]))
      .then((entries) => { if (active) setPendingPayments(Object.fromEntries(entries)) })
      .catch(() => { if (active) setPendingPayments({}) })
    return () => { active = false }
  }, [bills, session])
  return <View>
    <SectionHeader title="Cashier" subtitle="Bills sent by waiters. Cash payment only." action="Refresh" onAction={() => run(reload)} />
    {!loaded && <ActivityIndicator color={colors.green} />}
    <Message message={loadError} />
    {loaded && bills.length === 0 && <Empty title="No bills waiting" detail="Bills appear after a waiter sends a served order." />}
    {bills.map((bill) => <Card key={bill.id}>
      <View style={styles.rowBetween}><View><Text style={styles.cardTitle}>{bill.bill_number}</Text><Text style={styles.muted}>Version {bill.version} · {bill.zone_name || 'Table charge'}</Text></View><Text style={styles.amount}>{money(bill.total, bill.currency)}</Text></View>
      {(bill.orders || []).map((order) => <View key={order.id} style={styles.billOrder}><Text style={styles.groupTitle}>Table {order.table_name} · {order.order_number}</Text>{(order.items || []).map((item) => <OrderLine key={item.id} item={item} />)}</View>)}
      {(bill.discount_requests || []).map((request) => <Text key={request.id} style={styles.lineNote}>Discount: {titleStatus(request.status)} · {request.reason}</Text>)}
      <Field label="Cash tendered" value={tendered[bill.id] || ''} onChangeText={(value) => setTendered((prev) => ({ ...prev, [bill.id]: value }))} keyboardType="decimal-pad" placeholder="0.00" />
      <Button label="Record cash payment" disabled={!canWrite || busy || !tendered[bill.id]} onPress={() => run(async () => {
        const scope = `cash-payment-${session.user.id}-${bill.id}`
        try {
          const result = await idempotentRequest(session, scope, `cashier/bills/${bill.id}/cash`, { amount_tendered: tendered[bill.id], version: bill.version })
          Alert.alert('Payment recorded', `Receipt ${result.data?.receipt_number || ''}\nChange ${money(result.data?.payment?.change || result.data?.change || 0, bill.currency)}`)
        } catch (paymentError) {
          if (!paymentError.status) throw new Error(`${paymentError.message} Check payment status before retrying.`)
          throw paymentError
        }
        await reload()
      })} />
      {pendingPayments[bill.id] && <Button compact secondary label="Retry saved payment request" disabled={!canWrite || busy} onPress={() => run(async () => {
        const scope = `cash-payment-${session.user.id}-${bill.id}`
        await retryPendingRequest(session, scope)
        await reload()
      })} />}
      <Button compact secondary label="Check payment status" onPress={() => run(async () => {
        const status = await apiRequest(session, `cashier/bills/${bill.id}/payment-status`)
        if (status.data?.bill?.status === 'completed') {
          await clearPending(`cash-payment-${session.user.id}-${bill.id}`)
          Alert.alert('Payment completed', `Receipt ${status.data.receipt_number || ''}`); await reload()
        }
        else Alert.alert('Payment status', titleStatus(status.data?.bill?.status || 'pending'))
      })} />
    </Card>)}
  </View>
}

function TakeOrder({ session, canWaiter, canCashier, canWrite, busy, run }) {
  const [tables, setTables] = useState([])
  const [catalog, setCatalog] = useState(null)
  const [selectedTable, setSelectedTable] = useState(null)
  const [cart, setCart] = useState({})
  const [cartOpen, setCartOpen] = useState(false)
  const [selectedCategoryId, setSelectedCategoryId] = useState(null)
  const [categoryDropdownOpen, setCategoryDropdownOpen] = useState(false)
  const [menuPage, setMenuPage] = useState(0)
  const [loaded, setLoaded] = useState(false)
  const [tableError, setTableError] = useState('')
  const [hasPendingOrder, setHasPendingOrder] = useState(false)
  const [role, setRole] = useState(canCashier ? 'cashier' : 'waiter')
  const tablePath = 'staff-ordering/tables'
  const menuPath = role === 'cashier' ? 'cashier/order-menu' : 'staff/menu'
  const reloadTables = async () => {
    try {
      const result = await apiRequest(session, tablePath)
      setTables(result.data || [])
      setTableError('')
      setLoaded(true)
    } catch (error) {
      const message = error.status === 503
        ? 'Ordering is disabled or its database setup is incomplete. Ask an administrator to check ORDERING_ENABLED and run the backend migrations.'
        : error.status === 403
          ? 'Your account does not have permission to take orders. Ask a manager to check the waiter role permissions.'
          : error.message || 'Could not load tables. Check your connection and refresh.'
      setTableError(message)
      setLoaded(true)
      throw error
    }
  }
  useEffect(() => { setCatalog(null); setSelectedTable(null); setCart({}); reloadTables().catch(() => {}) }, [role])
  useEffect(() => {
    let active = true
    if (!selectedTable?.session_id) { setHasPendingOrder(false); return undefined }
    const scope = `order-submit-${session.user.id}-${role}-${selectedTable.session_id}`
    hasPendingRequest(session, scope).then((exists) => { if (active) setHasPendingOrder(exists) }).catch(() => setHasPendingOrder(false))
    return () => { active = false }
  }, [role, selectedTable?.session_id, session])
  const openTable = async (table) => {
    if (table.session_id) { setSelectedTable(table); return }
    const result = await apiRequest(session, `staff-ordering/tables/${table.table_id}/open`, { method: 'POST', body: {} })
    const sessionId = result.data?.id
    setSelectedTable({ ...table, session_id: sessionId })
    await reloadTables()
  }
  const addMenuItem = (item) => setCart((previous) => {
    const current = previous[item.id] || { item, quantity: 0, modifierIds: [], notes: '' }
    return { ...previous, [item.id]: { ...current, quantity: Math.min(50, current.quantity + 1) } }
  })
  const toggleModifier = (item, option) => {
    const current = cart[item.id] || { item, quantity: 0, modifierIds: [], notes: '' }
    const has = current.modifierIds.includes(option.id)
    const group = (item.modifier_groups || []).find((candidate) => candidate.options.some((choice) => choice.id === option.id))
    const selectedCount = current.modifierIds.filter((id) => group?.options.some((choice) => choice.id === id)).length
    if (!has && group && selectedCount >= Number(group.max_selections)) {
      Alert.alert('Selection limit', `Choose up to ${group.max_selections} option(s) for ${group.name}.`)
      return
    }
    setCart((previous) => {
      const latest = previous[item.id] || { item, quantity: 0, modifierIds: [], notes: '' }
      const selected = latest.modifierIds.includes(option.id)
      const latestCount = latest.modifierIds.filter((id) => group?.options.some((choice) => choice.id === id)).length
      if (!selected && group && latestCount >= Number(group.max_selections)) return previous
      return { ...previous, [item.id]: { ...latest, modifierIds: selected ? latest.modifierIds.filter((id) => id !== option.id) : [...latest.modifierIds, option.id] } }
    })
  }
  const setQuantity = (id, quantity) => setCart((previous) => ({ ...previous, [id]: { ...previous[id], quantity: Math.max(0, Math.min(50, quantity)) } }))
  const cartLines = Object.values(cart).filter((line) => line.quantity > 0)
  const availableMenuItems = (catalog?.items || []).filter((item) => item.availability === 'available')
  const categories = catalog?.categories || []
  const selectedCategory = categories.find((category) => String(category.id) === String(selectedCategoryId))
  const filteredMenuItems = availableMenuItems.filter((item) => selectedCategoryId === null || String(item.category_id) === String(selectedCategoryId))
  const menuPageCount = Math.max(1, Math.ceil(filteredMenuItems.length / 15))
  const visibleMenuItems = filteredMenuItems.slice(menuPage * 15, (menuPage + 1) * 15)
  const submit = async () => {
    if (!selectedTable?.session_id) throw new Error('Select an open table session first.')
    const items = cartLines.map(({ item, quantity, modifierIds, notes }) => ({
      menu_item_id: item.id, quantity, revision: item.revision,
      modifier_option_ids: modifierIds, notes: notes || null,
    }))
    const path = role === 'cashier'
      ? `cashier/dining-sessions/${selectedTable.session_id}/orders`
      : `staff/dining-sessions/${selectedTable.session_id}/orders`
    await idempotentRequest(session, `order-submit-${session.user.id}-${role}-${selectedTable.session_id}`, path, { items, notes: null })
    setCart({}); Alert.alert('Order sent', role === 'cashier' ? 'Items were sent to preparation.' : 'Order is waiting for waiter verification.')
    await reloadTables()
  }
  return <View>
    <SectionHeader title="Take an order" subtitle={`${role === 'cashier' ? 'Cashier batches route immediately.' : 'Waiter batches need verification.'} Prices are confirmed by the server.`} action="Refresh" onAction={() => run(reloadTables)} />
    {canCashier && canWaiter && <View style={styles.modeRow}><Button compact secondary={role !== 'waiter'} label="Waiter order" onPress={() => { setRole('waiter'); setCart({}); setSelectedTable(null); setCatalog(null) }} /><Button compact secondary={role !== 'cashier'} label="Cashier order" onPress={() => { setRole('cashier'); setCart({}); setSelectedTable(null); setCatalog(null) }} /></View>}
    {!selectedTable ? <>
      {!loaded && <ActivityIndicator color={colors.green} />}
      {tables.map((table) => <Pressable key={table.session_id || table.table_id} onPress={() => run(() => openTable(table))}><Card style={styles.tableCard}><View style={styles.rowBetween}><View><Text style={styles.cardTitle}>Table {table.table_name}</Text><Text style={styles.muted}>{table.zone} · {table.order_number || (table.session_id ? 'Open session' : 'Available')}</Text></View><Text style={styles.openArrow}>›</Text></View></Card></Pressable>)}
      {!!tableError && <Message message={tableError} />}
      {loaded && !tableError && tables.length === 0 && <Empty title="No tables available" detail="Ask a manager to confirm a table is active, available, and has an active QR code." />}
    </> : <>
      <Card><View style={styles.rowBetween}><View><Text style={styles.cardTitle}>Table {selectedTable.table_name}</Text><Text style={styles.muted}>Dining session {selectedTable.session_id}</Text></View><Button compact secondary label="Change table" onPress={() => { setSelectedTable(null); setCart({}) }} /></View></Card>
      {hasPendingOrder && <Card style={styles.pendingCard}><Text style={styles.cardTitle}>Order result needs checking</Text><Text style={styles.muted}>A saved request has an uncertain result. Retry the exact request with its original idempotency key.</Text><Button label="Retry saved order request" disabled={!canWrite || busy} onPress={() => run(async () => {
        const scope = `order-submit-${session.user.id}-${role}-${selectedTable.session_id}`
        await retryPendingRequest(session, scope)
        setHasPendingOrder(false); Alert.alert('Order request recovered', 'The server has confirmed the original request result.'); await reloadTables()
      })} /></Card>}
      {!catalog ? <Button label="Load menu" onPress={() => run(async () => { const result = await apiRequest(session, menuPath); setCatalog(result.data); setCartOpen(false); setMenuPage(0) })} /> : !cartOpen ? <>
        <SectionHeader title="Menu" subtitle={`${filteredMenuItems.length} available item${filteredMenuItems.length === 1 ? '' : 's'}`} action={`Cart (${cartLines.length})`} onAction={() => setCartOpen(true)} />
        <Text style={styles.fieldLabel}>Category</Text>
        <Pressable accessibilityRole="button" accessibilityLabel="Choose menu category" onPress={() => setCategoryDropdownOpen((open) => !open)} style={styles.categoryDropdown}>
          <Text style={styles.categoryDropdownText}>{selectedCategory?.name || 'All categories'}</Text>
          <Text style={styles.categoryDropdownArrow}>{categoryDropdownOpen ? '▲' : '▼'}</Text>
        </Pressable>
        {categoryDropdownOpen && <View style={styles.categoryOptions}>
          <Pressable onPress={() => { setSelectedCategoryId(null); setMenuPage(0); setCategoryDropdownOpen(false) }} style={[styles.categoryOption, selectedCategoryId === null && styles.categoryOptionActive]}><Text style={styles.categoryOptionText}>All categories</Text></Pressable>
          {categories.map((category) => <Pressable key={category.id} onPress={() => { setSelectedCategoryId(category.id); setMenuPage(0); setCategoryDropdownOpen(false) }} style={[styles.categoryOption, String(selectedCategoryId) === String(category.id) && styles.categoryOptionActive]}><Text style={styles.categoryOptionText}>{category.name}</Text></Pressable>)}
        </View>}
        {visibleMenuItems.map((item) => <Card key={item.id} style={styles.menuItem}>
          <View style={styles.rowBetween}><View style={{ flex: 1 }}><Text style={styles.cardTitle}>{item.name}</Text><Text style={styles.muted}>{money(item.price, catalog.currency)}</Text></View><Button compact label={cart[item.id]?.quantity ? `Added ${cart[item.id].quantity}` : 'Add'} onPress={() => addMenuItem(item)} /></View>
          {(item.modifier_groups || []).map((group) => <View key={group.id} style={styles.modifierGroup}><Text style={styles.groupTitle}>{group.name} · choose {group.min_selections}{group.max_selections > group.min_selections ? `–${group.max_selections}` : ''}</Text><View style={styles.chipRow}>{group.options.map((option) => {
            const checked = (cart[item.id]?.modifierIds || []).includes(option.id)
            return <Pressable key={option.id} onPress={() => toggleModifier(item, option)} style={[styles.choiceChip, checked && styles.choiceChipActive]}><Text style={[styles.choiceText, checked && styles.choiceTextActive]}>{option.name}{Number(option.price_adjustment) ? ` +${money(option.price_adjustment, catalog.currency)}` : ''}</Text></Pressable>
          })}</View></View>)}
        </Card>)}
        {filteredMenuItems.length === 0 && <Empty title="No matching items" detail="Try another item name or category." />}
        {filteredMenuItems.length > 0 && <View style={styles.paginationRow}>
          <Button compact secondary label="Previous" disabled={menuPage === 0} onPress={() => setMenuPage((page) => Math.max(0, page - 1))} />
          <Text style={styles.muted}>Page {menuPage + 1} of {menuPageCount} · {filteredMenuItems.length} items</Text>
          <Button compact secondary label="Next" disabled={menuPage + 1 >= menuPageCount} onPress={() => setMenuPage((page) => Math.min(menuPageCount - 1, page + 1))} />
        </View>}
      </> : <>
        <SectionHeader title="Cart" subtitle={`${cartLines.length} item line${cartLines.length === 1 ? '' : 's'}`} action="Back to menu" onAction={() => setCartOpen(false)} />
        {cartLines.map((line) => <CartLine key={`cart-${line.item.id}`} line={line} currency={catalog.currency}
          onQuantity={(quantity) => setQuantity(line.item.id, quantity)} onAdd={() => addMenuItem(line.item)}
          onNotes={(notes) => setCart((previous) => ({ ...previous, [line.item.id]: { ...previous[line.item.id], notes } }))} />)}
        {cartLines.length === 0 && <Empty title="Your cart is empty" detail="Go back to the menu and add items to this order." />}
        {cartLines.length > 0 && <Card style={styles.reviewCard}><Text style={styles.groupTitle}>Order estimate</Text><Text style={styles.amount}>{money(cartLines.reduce((sum, line) => sum + estimateLine(line), 0), catalog.currency)}</Text><Text style={styles.muted}>Menu estimate only. The server checks options and confirms the final amount.</Text></Card>}
        <Button label={`Send ${cartLines.length ? `${cartLines.length} item line${cartLines.length === 1 ? '' : 's'}` : 'order'}`} disabled={!canWrite || busy || cartLines.length === 0 || cartLines.some((line) => (line.item.modifier_groups || []).some((group) => line.modifierIds.filter((id) => group.options.some((option) => id === option.id)).length < group.min_selections))} onPress={() => run(submit)} />
      </>}
    </>}
  </View>
}

function estimateLine(line) {
  const adjustment = (line.item.modifier_groups || []).flatMap((group) => group.options)
    .filter((option) => line.modifierIds.includes(option.id))
    .reduce((sum, option) => sum + Number(option.price_adjustment || 0), 0)
  return (Number(line.item.price || 0) + adjustment) * line.quantity
}

function CartLine({ line, currency, onQuantity, onAdd, onNotes }) {
  const choices = (line.item.modifier_groups || []).flatMap((group) => group.options
    .filter((option) => line.modifierIds.includes(option.id))
    .map((option) => `${group.name}: ${option.name}${Number(option.price_adjustment) ? ` (+${money(option.price_adjustment, currency)})` : ''}`))
  return <Card>
    <View style={styles.rowBetween}><View style={{ flex: 1 }}><Text style={styles.cardTitle}>{line.item.name}</Text><Text style={styles.muted}>{line.quantity} × {money(line.item.price, currency)} · Est. {money(estimateLine(line), currency)}</Text></View><View style={styles.qtyControl}><Button compact secondary label="−" onPress={() => onQuantity(line.quantity - 1)} /><Text style={styles.qtyText}>{line.quantity}</Text><Button compact secondary label="+" onPress={onAdd} /></View></View>
    {choices.map((choice) => <Text key={choice} style={styles.lineNote}>{choice}</Text>)}
    <Field label="Item note" value={line.notes} onChangeText={onNotes} placeholder="Optional request" />
  </Card>
}

function Transactions({ session }) {
  const [rows, setRows] = useState([])
  const [next, setNext] = useState(null)
  const [loaded, setLoaded] = useState(false)
  const [error, setError] = useState('')
  const [receipt, setReceipt] = useState(null)
  const [loadingReceipt, setLoadingReceipt] = useState(false)
  const load = async (beforeId) => {
    setError('')
    try {
      const result = await apiRequest(session, `cashier/transactions${beforeId ? `?before_id=${beforeId}` : ''}`)
      setRows((previous) => beforeId ? [...previous, ...(result.data || [])] : (result.data || [])); setNext(result.next_before_id || null); setLoaded(true)
    } catch (loadError) { setError(loadError.message); setLoaded(true) }
  }
  useEffect(() => { load() }, [])
  return <View><SectionHeader title="Completed receipts" subtitle="Recorded payments and saved receipt snapshots." action="Refresh" onAction={() => load()} /><Message message={error} />
    {rows.map((row) => <Card key={row.id}><View style={styles.rowBetween}><View><Text style={styles.cardTitle}>{row.receipt_number || row.bill_number}</Text><Text style={styles.muted}>{row.bill_number} · {row.cashier} · {displayTime(row.paid_at)}</Text></View><Text style={styles.amount}>{money(row.amount, row.currency)}</Text></View><Text style={styles.lineNote}>Method: {row.method} · Print: {titleStatus(row.print_state || 'queued')}</Text><Button compact secondary label="View receipt snapshot" onPress={async () => {
      setLoadingReceipt(true); setError('')
      try { const result = await apiRequest(session, `cashier/transactions/${row.id}`); setReceipt(result.data) }
      catch (loadError) { setError(loadError.message) }
      finally { setLoadingReceipt(false) }
    }} disabled={loadingReceipt} /></Card>)}
    {receipt?.receipt && <Card style={styles.receiptCard}>
      <View style={styles.rowBetween}><View><Text style={styles.cardTitle}>{receipt.receipt.restaurant?.name || 'Receipt'}</Text><Text style={styles.muted}>{receipt.receipt.receipt_number} · {receipt.receipt.bill_number}</Text></View><Button compact secondary label="Close" onPress={() => setReceipt(null)} /></View>
      <Text style={styles.muted}>Order {receipt.receipt.order_number} · Table {receipt.receipt.table} · {displayTime(receipt.receipt.paid_at)}</Text>
      {(receipt.receipt.items || []).map((item, index) => <View key={`${item.id || item.name}-${index}`} style={styles.orderLine}><View style={styles.quantityPill}><Text style={styles.quantityText}>{item.quantity}×</Text></View><View style={{ flex: 1 }}><Text style={styles.lineName}>{item.name}</Text>{(item.modifiers || []).map((modifier, modifierIndex) => <Text key={`${modifier.option_name}-${modifierIndex}`} style={styles.lineNote}>{modifier.group_name}: {modifier.option_name}</Text>)}{item.notes ? <Text style={styles.lineNote}>Note: {item.notes}</Text> : null}</View><Text style={styles.lineStatus}>{money(item.line_total, receipt.receipt.currency)}</Text></View>)}
      <ReceiptAmount label="Subtotal" value={receipt.receipt.subtotal} currency={receipt.receipt.currency} />
      {Number(receipt.receipt.discount) > 0 && <ReceiptAmount label="Discount" value={`-${receipt.receipt.discount}`} currency={receipt.receipt.currency} />}
      {Number(receipt.receipt.zone_charge) > 0 && <ReceiptAmount label="Zone charge" value={receipt.receipt.zone_charge} currency={receipt.receipt.currency} />}
      <ReceiptAmount label="Paid · cash" value={receipt.receipt.total} currency={receipt.receipt.currency} strong />
      <Text style={styles.lineNote}>Cashier: {receipt.receipt.cashier} · Tendered {money(receipt.receipt.amount_tendered, receipt.receipt.currency)} · Change {money(receipt.receipt.change, receipt.receipt.currency)}</Text>
    </Card>}
    {loaded && rows.length === 0 && <Empty title="No completed receipts" detail="Completed cash payments will appear here." />}{next && <Button label="Load older receipts" secondary onPress={() => load(next)} />}
  </View>
}

function ReceiptAmount({ label, value, currency, strong = false }) {
  return <View style={styles.receiptAmount}><Text style={[styles.muted, strong && styles.receiptTotalLabel]}>{label}</Text><Text style={[strong ? styles.amount : styles.lineName]}>{money(value, currency)}</Text></View>
}

function SectionHeader({ title, subtitle, action, onAction }) {
  return <View style={styles.sectionHeader}><View style={{ flex: 1 }}><Text style={styles.sectionTitle}>{title}</Text><Text style={styles.muted}>{subtitle}</Text></View>{action && <Button compact secondary label={action} onPress={onAction} />}</View>
}
function Empty({ title, detail }) { return <Card style={styles.empty}><View style={styles.emptyMark}><Text style={styles.emptyIcon}>✓</Text></View><Text style={styles.emptyTitle}>{title}</Text><Text style={styles.muted}>{detail}</Text></Card> }
function titleRole(role) { return ({ server: 'Waiter', cashier: 'Cashier', manager: 'Manager', admin: 'Admin' })[role] || role }
function titleStatus(status) { return String(status || 'unknown').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase()) }

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.paper, paddingTop: Platform.OS === 'android' ? StatusBar.currentHeight : 0 },
  topbar: { paddingHorizontal: 20, paddingVertical: 15, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', backgroundColor: colors.card, borderBottomColor: colors.line, borderBottomWidth: 1 },
  brand: { color: colors.ink, fontWeight: '900', fontSize: 21, letterSpacing: 1 }, brandAccent: { color: colors.green }, topbarSub: { color: colors.muted, fontSize: 12, marginTop: 3 },
  attendanceStrip: { paddingHorizontal: 18, paddingVertical: 12, flexDirection: 'row', alignItems: 'center', gap: 12 }, attendanceOn: { backgroundColor: colors.mint }, attendanceOff: { backgroundColor: '#fff1df' }, attendanceTitle: { fontSize: 14, fontWeight: '800', color: colors.ink }, attendanceHint: { fontSize: 12, color: colors.muted, marginTop: 2 },
  pageBody: { padding: 16, paddingBottom: 24, gap: 12 }, card: { backgroundColor: colors.card, padding: 16, borderRadius: 18, marginBottom: 12, borderColor: colors.line, borderWidth: 1, shadowColor: '#21352c', shadowOffset: { width: 0, height: 4 }, shadowOpacity: 0.035, shadowRadius: 12, elevation: 1 },
  rowBetween: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10 }, sectionHeader: { flexDirection: 'row', alignItems: 'center', gap: 12, marginTop: 4, marginBottom: 8 }, sectionTitle: { fontSize: 21, color: colors.ink, fontWeight: '800', letterSpacing: -0.3 }, muted: { color: colors.muted, fontSize: 13, lineHeight: 18, marginTop: 3 }, cardTitle: { color: colors.ink, fontWeight: '800', fontSize: 16 }, amount: { color: colors.green, fontWeight: '800', fontSize: 16 },
  button: { minHeight: 48, justifyContent: 'center', alignItems: 'center', paddingHorizontal: 16, borderRadius: 14, backgroundColor: colors.green, marginTop: 10 }, buttonText: { color: '#fff', fontWeight: '800', fontSize: 14 }, buttonSecondary: { backgroundColor: colors.mint }, buttonSecondaryText: { color: colors.green }, buttonDanger: { backgroundColor: colors.red }, buttonCompact: { minHeight: 38, paddingHorizontal: 13, marginTop: 0 }, disabled: { opacity: 0.45 },
  fieldWrap: { marginTop: 14 }, fieldLabel: { color: colors.ink, fontSize: 12, fontWeight: '800', marginBottom: 6 }, input: { minHeight: 48, borderRadius: 12, paddingHorizontal: 13, borderWidth: 1, borderColor: colors.line, backgroundColor: '#fbfdfb', fontSize: 15, color: colors.ink }, message: { backgroundColor: '#ffebe9', padding: 12, borderRadius: 12, marginVertical: 9 }, messageSuccess: { backgroundColor: colors.mint }, messageText: { color: colors.red, fontSize: 13, lineHeight: 18 },
  orderLine: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 10, borderBottomColor: colors.line, borderBottomWidth: 1 }, quantityPill: { minWidth: 33, alignItems: 'center', paddingVertical: 5, borderRadius: 8, backgroundColor: colors.mint }, quantityText: { color: colors.green, fontWeight: '800', fontSize: 12 }, lineName: { color: colors.ink, fontSize: 14, fontWeight: '700' }, lineNote: { color: colors.muted, fontSize: 12, marginTop: 3 }, lineStatus: { color: colors.muted, fontWeight: '700', fontSize: 11 }, actionRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 8, gap: 8 }, tag: { alignSelf: 'flex-start', backgroundColor: colors.mint, color: colors.green, fontSize: 11, fontWeight: '800', overflow: 'hidden', paddingHorizontal: 9, paddingVertical: 5, borderRadius: 8, marginTop: 8 }, billOrder: { borderTopColor: colors.line, borderTopWidth: 1, marginTop: 12, paddingTop: 10 }, groupTitle: { color: colors.ink, fontWeight: '800', fontSize: 13, marginVertical: 6 },
  tabbar: { minHeight: 64, flexDirection: 'row', backgroundColor: colors.card, borderTopColor: colors.line, borderTopWidth: 1, paddingHorizontal: 8, paddingTop: 7, paddingBottom: Platform.OS === 'ios' ? 18 : 8 }, tab: { flex: 1, minHeight: 45, alignItems: 'center', justifyContent: 'center', borderRadius: 12 }, tabActive: { backgroundColor: colors.mint }, tabText: { color: colors.muted, fontSize: 11, fontWeight: '700' }, tabTextActive: { color: colors.green },
  modeRow: { flexDirection: 'row', gap: 10, marginBottom: 8 },
  paginationRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 8, marginVertical: 8 },
  categoryDropdown: { minHeight: 48, paddingHorizontal: 13, borderRadius: 12, borderWidth: 1, borderColor: colors.line, backgroundColor: '#fbfdfb', flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }, categoryDropdownText: { color: colors.ink, fontSize: 15 }, categoryDropdownArrow: { color: colors.green, fontSize: 12 }, categoryOptions: { backgroundColor: colors.card, borderColor: colors.line, borderWidth: 1, borderRadius: 12, overflow: 'hidden' }, categoryOption: { minHeight: 44, paddingHorizontal: 13, justifyContent: 'center', borderBottomWidth: 1, borderBottomColor: colors.line }, categoryOptionActive: { backgroundColor: colors.mint }, categoryOptionText: { color: colors.ink, fontSize: 14 },
  reviewCard: { borderColor: '#badbc9', backgroundColor: '#f7fcf8' },
  pendingCard: { borderColor: '#e5c68f', backgroundColor: '#fffaf0' },
  receiptCard: { borderColor: '#badbc9', backgroundColor: '#f8fcf9' },
  receiptAmount: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', paddingVertical: 6, borderTopColor: colors.line, borderTopWidth: 1 },
  receiptTotalLabel: { color: colors.ink, fontWeight: '800' },
  busy: { position: 'absolute', bottom: 74, alignSelf: 'center', borderRadius: 30, paddingHorizontal: 18, paddingVertical: 10, backgroundColor: colors.ink, flexDirection: 'row', gap: 8, alignItems: 'center' }, busyText: { color: '#fff', fontWeight: '700' }, center: { flex: 1, justifyContent: 'center', alignItems: 'center', backgroundColor: colors.paper, gap: 10 }, empty: { alignItems: 'center', paddingVertical: 28 }, emptyMark: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.mint, justifyContent: 'center', alignItems: 'center' }, emptyIcon: { color: colors.green, fontSize: 20, fontWeight: '900' }, emptyTitle: { color: colors.ink, fontWeight: '800', fontSize: 15, marginTop: 12 },
  loginRoot: { flex: 1, backgroundColor: '#e9f1eb', paddingTop: Platform.OS === 'android' ? StatusBar.currentHeight : 0 }, loginScroll: { flexGrow: 1, justifyContent: 'center', padding: 22 }, loginHero: { marginBottom: 22 }, loginEyebrow: { color: colors.green, letterSpacing: 2, fontSize: 11, fontWeight: '900' }, loginTitle: { color: colors.ink, fontSize: 38, lineHeight: 44, fontWeight: '900', letterSpacing: -1.2, marginTop: 8 }, loginSub: { color: colors.muted, fontSize: 15, marginTop: 7 }, loginCard: { padding: 20 }, loginFoot: { color: colors.muted, textAlign: 'center', fontSize: 11, marginTop: 14 }, tableCard: { marginBottom: 9 }, openArrow: { color: colors.green, fontSize: 32, fontWeight: '300' },
  menuItem: { padding: 14 }, modifierGroup: { borderTopWidth: 1, borderTopColor: colors.line, marginTop: 12, paddingTop: 8 }, chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 7, marginTop: 4 }, choiceChip: { paddingHorizontal: 10, paddingVertical: 8, borderRadius: 18, backgroundColor: '#f1f5f2', borderWidth: 1, borderColor: colors.line }, choiceChipActive: { backgroundColor: colors.mint, borderColor: colors.green }, choiceText: { color: colors.ink, fontSize: 12 }, choiceTextActive: { color: colors.green, fontWeight: '800' }, qtyControl: { flexDirection: 'row', alignItems: 'center', gap: 8 }, qtyText: { color: colors.ink, fontWeight: '800', minWidth: 18, textAlign: 'center' },
})
