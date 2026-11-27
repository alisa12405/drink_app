import { env as processEnv } from 'node:process'
import { fileURLToPath, URL } from 'node:url'

import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, '.', '')
  const surface =
    (processEnv.VITE_APP_SURFACE || env.VITE_APP_SURFACE) === 'admin' ? 'admin' : 'public'

  return {
    plugins: [vue(), tailwindcss()],
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
        '@app-router': fileURLToPath(new URL(`./src/router/${surface}.js`, import.meta.url)),
      },
    },
  }
})
