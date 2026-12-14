export function customerOrigin(configured, current) {
  let url
  try {
    url = new URL(configured || current)
  } catch {
    throw new Error('The customer QR address is invalid. Configure a phone-accessible origin.')
  }
  if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password ||
      url.pathname !== '/' || url.search || url.hash) {
    throw new Error('The customer QR address must be an HTTP(S) origin without a path, credentials or query.')
  }
  if (['localhost', '::1', '[::1]', '0.0.0.0'].includes(url.hostname) || /^127\./.test(url.hostname)) {
    throw new Error('The customer QR address cannot use localhost. Configure a phone-accessible origin.')
  }
  return url.origin
}
