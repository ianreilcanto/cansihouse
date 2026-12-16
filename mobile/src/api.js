import * as SecureStore from 'expo-secure-store'

const SESSION_KEY = 'rospos.mobile.session.v1'
const PENDING_KEY_PREFIX = 'rospos.mobile.pending.v1.'

function pendingStorageKey(session, scope) {
  return `${PENDING_KEY_PREFIX}${encodeURIComponent(session?.baseUrl || '')}.${scope}`
}

export async function readSession() {
  const raw = await SecureStore.getItemAsync(SESSION_KEY)
  return raw ? JSON.parse(raw) : null
}

export async function saveSession(session) {
  await SecureStore.setItemAsync(SESSION_KEY, JSON.stringify(session))
}

export async function clearSession() {
  await SecureStore.deleteItemAsync(SESSION_KEY)
}

function makeKey() {
  return `${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`
}

export async function apiRequest(session, path, options = {}) {
  const baseUrl = (session?.baseUrl || '').replace(/\/+$/, '')
  if (!/^https:\/\/[^/]+(?:\/|$)/i.test(baseUrl)) {
    throw new Error('Enter an HTTPS API URL ending in /api/v1.')
  }
  const controller = new AbortController()
  const timeout = setTimeout(() => controller.abort(), 18000)
  try {
    const response = await fetch(`${baseUrl}/${path.replace(/^\//, '')}`, {
      method: options.method || 'GET',
      headers: {
        Accept: 'application/json',
        ...(options.body === undefined ? {} : { 'Content-Type': 'application/json' }),
        ...(session?.token ? { Authorization: `Bearer ${session.token}` } : {}),
        ...(options.idempotencyKey ? { 'Idempotency-Key': options.idempotencyKey } : {}),
      },
      body: options.body === undefined ? undefined : JSON.stringify(options.body),
      signal: controller.signal,
    })
    const payload = await response.json().catch(() => ({}))
    if (!response.ok) {
      const fieldMessage = Object.values(payload.errors || {}).flat()[0]
      const error = new Error(payload.message || fieldMessage || `Request failed (${response.status}).`)
      error.status = response.status
      error.code = payload.code
      throw error
    }
    return payload
  } catch (error) {
    if (error.name === 'AbortError') throw new Error('Request timed out. Refresh the order or payment status before retrying.')
    throw error
  } finally {
    clearTimeout(timeout)
  }
}

export async function idempotentRequest(session, scope, path, body) {
  const storageKey = pendingStorageKey(session, scope)
  let pending = await SecureStore.getItemAsync(storageKey)
  if (!pending) {
    pending = JSON.stringify({ key: makeKey(), path, body })
    await SecureStore.setItemAsync(storageKey, pending)
  }
  const saved = JSON.parse(pending)
  if (saved.path !== path || JSON.stringify(saved.body) !== JSON.stringify(body)) {
    throw new Error('An earlier request has an uncertain result. Retry that exact request or refresh its status first.')
  }
  return sendPending(session, storageKey, saved)
}

export async function hasPendingRequest(session, scope) {
  return (await SecureStore.getItemAsync(pendingStorageKey(session, scope))) !== null
}

export async function retryPendingRequest(session, scope) {
  const storageKey = pendingStorageKey(session, scope)
  const pending = await SecureStore.getItemAsync(storageKey)
  if (!pending) throw new Error('There is no saved request to retry.')
  return sendPending(session, storageKey, JSON.parse(pending))
}

async function sendPending(session, storageKey, saved) {
  try {
    const result = await apiRequest(session, saved.path, {
      method: 'POST', body: saved.body, idempotencyKey: saved.key,
    })
    await SecureStore.deleteItemAsync(storageKey)
    return result
  } catch (error) {
    if (error.status >= 400 && error.status < 500) await SecureStore.deleteItemAsync(storageKey)
    throw error
  }
}

export async function clearPending(scope) {
  const session = await readSession()
  await SecureStore.deleteItemAsync(pendingStorageKey(session, scope))
}

export function money(amount, currency = 'PHP') {
  const number = Number(amount || 0)
  try {
    return new Intl.NumberFormat('en-PH', { style: 'currency', currency }).format(number)
  } catch {
    return `${currency} ${number.toFixed(2)}`
  }
}

export function displayTime(value) {
  if (!value) return '—'
  return new Intl.DateTimeFormat('en-PH', {
    dateStyle: 'short', timeStyle: 'short', timeZone: 'Asia/Manila',
  }).format(new Date(value))
}
