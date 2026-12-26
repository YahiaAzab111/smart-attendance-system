import fs from 'node:fs'
import path from 'node:path'
import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import react, { reactCompilerPreset } from '@vitejs/plugin-react'
import babel from '@rolldown/plugin-babel'
import { defineConfig } from 'vite'

const __dirname = path.dirname(fileURLToPath(import.meta.url))

function devDeviceTokenPlugin() {
  return {
    name: 'dev-device-token',
    configureServer(server) {
      server.middlewares.use('/__dev_token', (_req, res) => {
        try {
          const backendDir = path.resolve(__dirname, '../attendance-system')
          const tokenPath = path.join(backendDir, 'storage', 'app', 'device_token')
          if (!fs.existsSync(tokenPath) && fs.existsSync(path.join(backendDir, 'artisan'))) {
            const phpBin = fs.existsSync('E:\\php84\\php.exe') ? 'E:\\php84\\php.exe' : 'php'
            execFileSync(phpBin, ['artisan', 'app:device-token'], { cwd: backendDir, windowsHide: true })
          }
          const token = fs.existsSync(tokenPath) ? fs.readFileSync(tokenPath, 'utf8').trim() : ''
          res.setHeader('Content-Type', 'application/json')
          res.end(JSON.stringify({ token, apiBaseUrl: 'http://127.0.0.1:8000/api' }))
        } catch (err) {
          res.statusCode = 500
          res.end(JSON.stringify({ error: err.message }))
        }
      })
    },
  }
}

export default defineConfig({
  base: './',
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
  },
  plugins: [
    react(),
    babel({ presets: [reactCompilerPreset()] }),
    devDeviceTokenPlugin(),
  ],
})
