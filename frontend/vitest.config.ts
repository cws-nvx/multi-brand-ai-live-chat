import { defineConfig } from 'vitest/config'

// Phase 0: plain Vitest with a simulated browser (happy-dom) for unit and
// component tests. A full Nuxt test environment is added when pages exist.
export default defineConfig({
  test: {
    environment: 'happy-dom',
    include: ['tests/**/*.test.ts'],
  },
})
