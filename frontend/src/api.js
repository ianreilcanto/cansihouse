const configuredApiBaseUrl = import.meta.env.VITE_API_BASE_URL?.trim() ?? ''
const apiBaseUrl = configuredApiBaseUrl.replace(/\/+$/, '')
const credentialsMode = apiBaseUrl ? 'include' : 'same-origin'

function apiUrl(path) {
  if (import.meta.env.PROD && !apiBaseUrl) {
    throw new Error('VITE_API_BASE_URL must be set for the production frontend.')
  }

  return `${apiBaseUrl}${path}`
}

export async function request(path, { method = 'GET', body, idempotencyKey } = {}) {
  const headers = { Accept: 'application/json' }
  if (idempotencyKey) headers['Idempotency-Key'] = idempotencyKey
  if (method !== 'GET') {
    const cookie = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='))
    if (!cookie) throw new Error('CSRF cookie is missing. Refresh the page and try again.')
    headers['X-XSRF-TOKEN'] = decodeURIComponent(cookie.slice('XSRF-TOKEN='.length))
  }
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  const response = await fetch(apiUrl(path), {
    method, headers, credentials: credentialsMode,
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const result = await response.json().catch(() => null)
  if (!response.ok) {
    const details = result?.errors ? Object.values(result.errors).flat().join(' ') : ''
    const error = new Error(details || result?.message || `Request failed (${response.status}).`)
    error.status = response.status
    throw error
  }
  if (!result) throw new Error('The server returned an invalid response.')
  return result
}

export async function initializeCsrf() {
  const response = await fetch(apiUrl('/sanctum/csrf-cookie'), { credentials: credentialsMode })
  if (!response.ok) throw new Error(`Could not initialize the session (${response.status}).`)
}
