import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
  plugins: [vue()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
      '@app-router': fileURLToPath(new URL('./src/router/public.js', import.meta.url)),
    },
  },
  test: {
    environment: 'happy-dom',
    include: ['src/__tests__/**/*.spec.js'],
    coverage: {
      provider: 'v8',
      reporter: ['text', 'html'],
      exclude: ['dist/**', '**/*.config.js', 'src/__tests__/**'],
    },
  },
})
