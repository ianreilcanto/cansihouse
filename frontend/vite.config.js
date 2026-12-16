import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'
import { readFileSync } from 'node:fs'

// https://vite.dev/config/
function localCertificateAuthority() {
  return {
    name: 'local-certificate-authority',
    configureServer(server) {
      server.middlewares.use('/rootCA.pem', (_request, response) => {
        response.setHeader('Content-Type', 'application/x-x509-ca-cert')
        response.setHeader('Content-Disposition', 'attachment; filename="rootCA.pem"')
        response.end(readFileSync(new URL('./certs/rootCA.pem', import.meta.url)))
      })
    },
  }
}

export default defineConfig({
  plugins: [react(), localCertificateAuthority()],
  server: {
    host: '0.0.0.0',
    https: {
      key: readFileSync(new URL('./certs/localhost-key.pem', import.meta.url)),
      cert: readFileSync(new URL('./certs/localhost.pem', import.meta.url)),
    },
    proxy: {
      '/api': 'http://127.0.0.1:8000',
      '/sanctum': 'http://127.0.0.1:8000',
    },
  },
})
