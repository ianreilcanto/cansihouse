import { test } from 'node:test'
import assert from 'node:assert/strict'
import { customerOrigin } from './qrOrigin.js'

test('QRs use the configured origin or the current phone-accessible origin', () => {
  assert.equal(customerOrigin('http://192.168.254.101:5173', 'http://localhost:5173'), 'http://192.168.254.101:5173')
  assert.equal(customerOrigin('', 'https://restaurant.example'), 'https://restaurant.example')
})

test('invalid or unreachable origins are rejected before issuing a QR', () => {
  for (const origin of ['http://localhost:5173', 'http://127.0.0.1:5173', 'http://0.0.0.0:5173', 'https://example.test/path', 'https://user:pass@example.test', 'not an address']) {
    assert.throws(() => customerOrigin(origin, 'https://restaurant.example'))
  }
})
