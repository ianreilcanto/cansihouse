import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'
import React from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { createServer } from 'vite'

let server
let CustomerAccessPanel

before(async () => {
  server = await createServer({ server: { middlewareMode: true }, appType: 'custom' })
  ;({ CustomerAccessPanel } = await server.ssrLoadModule('/src/CustomerAccessPanel.jsx'))
})

after(async () => {
  if (server) await server.close()
})

test('customer access hides attendance controls for admins with another role', () => {
  const html = renderToStaticMarkup(React.createElement(CustomerAccessPanel, { user: { roles: ['admin', 'server'] } }))
  assert.doesNotMatch(html, />Time in</)
  assert.doesNotMatch(html, />Time out</)
  assert.doesNotMatch(html, /Checking attendance/)
  assert.match(html, /Refresh tables/)
})

test('customer access retains attendance controls for managers', () => {
  const html = renderToStaticMarkup(React.createElement(CustomerAccessPanel, { user: { roles: ['manager'] } }))
  assert.match(html, />Time in</)
  assert.match(html, />Time out</)
  assert.match(html, /Checking attendance/)
})
