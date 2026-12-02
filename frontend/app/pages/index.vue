<script setup lang="ts">
/**
 * Brand home page (phase 1, decision P1-08).
 * Shows which brand this is (from the address) and, in local development,
 * a one-click demo login. The chat itself arrives in phase 2.
 */
type Brand = { id: string; name: string; currency: string; primary_color: string }
type DemoUser = { id: number; role: 'player' | 'staff'; name: string; preferred_language: 'en' | 'ms' | 'zh' }
type Me = { id: number; tenant_id: string; role: 'player' | 'staff'; name: string; preferred_language: string }

const brandId = brandFromHost(useRequestURL().host)
const api = brandId ? useApi(brandId) : null

const brand = ref<Brand | null>(null)
const users = ref<DemoUser[]>([])
const me = ref<Me | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const demoAvailable = ref(true)
const busyUserId = ref<number | null>(null)

const players = computed(() => users.value.filter((u) => u.role === 'player'))
const staff = computed(() => users.value.filter((u) => u.role === 'staff'))
const languageLabel: Record<string, string> = { en: 'English', ms: 'Bahasa Melayu', zh: '中文' }

function statusOf(e: unknown): number | undefined {
  return (e as { statusCode?: number; response?: { status?: number } })?.statusCode
    ?? (e as { response?: { status?: number } })?.response?.status
}

async function loadMe() {
  if (!api || !brandId || !getToken(brandId)) return
  try {
    me.value = await api<Me>('/api/me')
  } catch (e) {
    if (statusOf(e) === 401) clearToken(brandId)
    me.value = null
  }
}

async function login(userId: number) {
  if (!api || !brandId) return
  busyUserId.value = userId
  error.value = null
  try {
    const res = await api<{ token: string }>('/api/demo/login', { method: 'POST', body: { user_id: userId } })
    setToken(brandId, res.token)
    await loadMe()
  } catch {
    error.value = 'Login failed. Please try again.'
  } finally {
    busyUserId.value = null
  }
}

function logout() {
  if (!brandId) return
  clearToken(brandId)
  me.value = null
}

onMounted(async () => {
  if (!api) {
    loading.value = false
    return
  }
  try {
    brand.value = await api<Brand>('/api/brand')
    if (brand.value?.primary_color) {
      document.documentElement.style.setProperty('--brand', brand.value.primary_color)
    }
    document.title = `${brand.value.name} · Live Chat`

    try {
      users.value = (await api<{ data: DemoUser[] }>('/api/demo/users')).data
    } catch (e) {
      if (statusOf(e) === 404) demoAvailable.value = false
      else throw e
    }
    await loadMe()
  } catch (e) {
    error.value = statusOf(e) === 404 ? 'This brand does not exist.' : 'Cannot reach the server. Is the backend running?'
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <main class="page">
    <!-- No brand in the address -->
    <section v-if="!brandId" class="card">
      <h1>Choose a brand</h1>
      <p class="muted">This app serves two brands. Open one of these addresses:</p>
      <ul class="links">
        <li><a href="http://acme.localhost:3000">acme.localhost:3000</a></li>
        <li><a href="http://orbit.localhost:3000">orbit.localhost:3000</a></li>
      </ul>
    </section>

    <template v-else>
      <!-- Only show a brand header once the backend confirmed the brand exists,
           so an address like evil.localhost can never look like a real brand. -->
      <header v-if="brand" class="brand-bar">
        <span class="logo" aria-hidden="true">{{ brand.name.charAt(0).toUpperCase() }}</span>
        <div>
          <h1>{{ brand.name }}</h1>
          <p class="sub">Live chat · {{ brand.currency }}</p>
        </div>
      </header>

      <p v-if="loading" class="muted center">Loading…</p>
      <p v-else-if="error" class="card error" role="alert">{{ error }}</p>

      <template v-else>
        <section v-if="me" class="card">
          <p class="eyebrow">Logged in</p>
          <h2>{{ me.name }}</h2>
          <p class="muted">{{ me.role === 'staff' ? 'Staff' : 'Player' }} · {{ languageLabel[me.preferred_language] ?? me.preferred_language }}</p>
          <p class="muted small">The chat arrives in the next phase.</p>
          <button class="btn secondary" type="button" @click="logout">Log out</button>
        </section>

        <section v-else-if="demoAvailable" class="card">
          <p class="eyebrow">Demo login · local development only</p>
          <h2>Who are you?</h2>

          <h3>Players</h3>
          <ul class="people">
            <li v-for="u in players" :key="u.id">
              <button class="person" type="button" :disabled="busyUserId !== null" @click="login(u.id)">
                <span class="name">{{ u.name }}</span>
                <span class="tag">{{ languageLabel[u.preferred_language] }}</span>
              </button>
            </li>
          </ul>

          <h3>Staff</h3>
          <ul class="people">
            <li v-for="u in staff" :key="u.id">
              <button class="person" type="button" :disabled="busyUserId !== null" @click="login(u.id)">
                <span class="name">{{ u.name }}</span>
                <span class="tag">Staff</span>
              </button>
            </li>
          </ul>
        </section>

        <section v-else class="card">
          <h2>Sign in</h2>
          <p class="muted">Demo login is only available in local development.</p>
        </section>
      </template>
    </template>
  </main>
</template>

<style scoped>
.page { max-width: 560px; margin: 0 auto; padding: 24px 16px 48px; }
.brand-bar { display: flex; align-items: center; gap: 14px; margin-bottom: 20px; }
.logo {
  width: 48px; height: 48px; border-radius: 12px; display: grid; place-items: center;
  background: var(--brand); color: #fff; font-weight: 700; font-size: 22px;
}
h1 { margin: 0; font-size: 26px; }
.sub { margin: 2px 0 0; color: var(--muted); font-size: 14px; }
.card {
  background: var(--card); border: 1px solid var(--border); border-radius: 14px;
  padding: 20px; margin-bottom: 16px;
}
.card h2 { margin: 4px 0 12px; font-size: 20px; }
h3 { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); margin: 18px 0 8px; }
.eyebrow { margin: 0; font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: var(--brand); font-weight: 600; }
.muted { color: var(--muted); }
.small { font-size: 13px; }
.center { text-align: center; }
.error { border-color: #f3c2c2; background: #fff5f5; color: #a12626; }
.people { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.person {
  width: 100%; display: flex; justify-content: space-between; align-items: center; gap: 12px;
  padding: 12px 14px; border: 1px solid var(--border); border-radius: 10px; background: #fff;
  font: inherit; color: inherit; cursor: pointer; text-align: left;
}
.person:hover:not(:disabled) { border-color: var(--brand); }
.person:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
.person:disabled { opacity: .6; cursor: wait; }
.name { font-weight: 600; }
.tag { font-size: 12px; color: var(--muted); white-space: nowrap; }
.btn { font: inherit; padding: 10px 16px; border-radius: 10px; border: 1px solid var(--border); cursor: pointer; }
.btn.secondary { background: #fff; }
.btn:hover { border-color: var(--brand); }
.links { padding-left: 18px; }
.links a { color: #2b59c3; }
</style>
