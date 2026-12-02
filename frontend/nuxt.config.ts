// https://nuxt.com/docs/api/configuration/nuxt-config
export default defineNuxtConfig({
  compatibilityDate: '2025-07-15',
  devtools: { enabled: true },

  // The chat pages run fully in the browser (single-page app).
  // Why: login tokens live in the browser, and the API address the browser
  // uses (localhost:8000) is not reachable from inside the frontend
  // container, so server-side rendering would only add a second, broken path.
  ssr: false,

  runtimeConfig: {
    public: {
      // Overridden by NUXT_PUBLIC_API_BASE (docker-compose.yml). Public only:
      // never put secrets in runtimeConfig.public - it is sent to the browser.
      apiBase: 'http://localhost:8000',
      // Pusher's PUBLIC key and cluster (safe for the browser by design).
      // Empty = realtime off; the pages then refresh on a timer.
      pusherKey: '',
      pusherCluster: '',
    },
  },

  // Docker on Windows: file changes made in the Windows folder do not send
  // "file changed" events into the Linux container, so the dev server would
  // keep showing old code. Polling checks for changes regularly instead.
  vite: {
    server: {
      watch: { usePolling: true, interval: 500 },
    },
  },

  app: {
    head: {
      title: 'Live Chat',
      meta: [{ name: 'viewport', content: 'width=device-width, initial-scale=1' }],
    },
  },
})
