<script setup lang="ts">
/**
 * Brand home page: shows which brand this is (from the address), the demo
 * login in local development, and - once logged in - the player chat.
 * Staff are pointed to the staff page. A player can always log in here, even
 * while staff are logged in (cross test 2026-12-07, case 8).
 */
import type { Lang } from '../utils/i18n'
import type { LoginNotice } from '../utils/session'

type Brand = { id: string; name: string; currency: string; primary_color: string; persona_name: string | null }
type DemoUser = { id: number; role: 'player' | 'staff'; name: string; preferred_language: Lang }
type Me = { id: number; tenant_id: string; role: 'player' | 'staff'; name: string; preferred_language: Lang }

const brandId = brandFromHost(useRequestURL().host)
const api = brandId ? useApi(brandId) : null

const brand = ref<Brand | null>(null)
const users = ref<DemoUser[]>([])
const me = ref<Me | null>(null)
const staffMe = ref<Me | null>(null)
// Why the login list is shown again (login ended, or changed in another tab).
const loginNotice = ref<LoginNotice | null>(null)
const loading = ref(true)
const error = ref<string | null>(null)
const demoAvailable = ref(true)
const busyUserId = ref<number | null>(null)
const lang = ref<Lang>('en')

const players = computed(() => users.value.filter((u) => u.role === 'player'))
const staff = computed(() => users.value.filter((u) => u.role === 'staff'))
const languageLabel: Record<string, string> = { en: 'English', ms: 'Bahasa Melayu', zh: '中文' }

function statusOf(e: unknown): number | undefined {
  return (e as { statusCode?: number })?.statusCode ?? (e as { response?: { status?: number } })?.response?.status
}

function rememberLang(value: Lang) {
  lang.value = value
  try { localStorage.setItem(`chat.lang.${brandId}`, value) } catch { /* storage blocked: fine */ }
}

function initialLang(fallback: Lang): Lang {
  try {
    const saved = localStorage.getItem(`chat.lang.${brandId}`)
    if (isLang(saved)) return saved
  } catch { /* storage blocked */ }
  return fallback
}

const staffApi = brandId ? useApi(brandId, 'staff') : null

/** Who is logged in on this brand: the player (chat) and, separately, staff (a small line). */
async function loadMe() {
  if (!api || !staffApi || !brandId) return
  me.value = null
  staffMe.value = null
  if (getToken(brandId, 'player')) {
    try {
      me.value = await api<Me>('/api/me')
      lang.value = initialLang(isLang(me.value.preferred_language) ? me.value.preferred_language : 'en')
    } catch { /* an ended login (401) starts the page again */ }
  }
  if (getToken(brandId, 'staff')) {
    try {
      staffMe.value = await staffApi<Me>('/api/me')
    } catch { /* same */ }
  }
  // What this page now uses, to notice changes made in other tabs.
  playerAtLoad = getToken(brandId, 'player')
  staffAtLoad = getToken(brandId, 'staff')
}

let playerAtLoad: string | null = null
let staffAtLoad: string | null = null

/** Another tab logged out or in as someone else: start again, never act as them. */
function onStorage(e: StorageEvent) {
  if (!brandId) return
  if (loginChangedElsewhere(e, brandId, 'player', playerAtLoad)) {
    setLoginNotice(brandId, 'player', 'changed')
    window.location.reload()
  } else if (loginChangedElsewhere(e, brandId, 'staff', staffAtLoad)) {
    window.location.reload()
  }
}

const view = computed(() => homeView({ player: !!(me.value && brand.value), staff: !!staffMe.value, demo: demoAvailable.value }))

async function login(userId: number) {
  if (!api || !brandId) return
  busyUserId.value = userId
  error.value = null
  try {
    const res = await api<{ token: string; user: { role: 'player' | 'staff' } }>('/api/demo/login', { method: 'POST', body: { user_id: userId } })
    setToken(brandId, res.user.role, res.token)
    if (res.user.role === 'staff') {
      await navigateTo('/staff')
      return
    }
    await loadMe()
  } catch {
    error.value = 'Login failed. Please try again.'
  } finally {
    busyUserId.value = null
  }
}

function logout() {
  if (!brandId) return
  clearToken(brandId, 'player')
  me.value = null
  loadMe()
}

function staffLogout() {
  if (!brandId) return
  clearToken(brandId, 'staff')
  staffMe.value = null
  loadMe()
}

onMounted(async () => {
  if (brandId) {
    loginNotice.value = takeLoginNotice(brandId, 'player')
    window.addEventListener('storage', onStorage)
  }
  if (!api) {
    loading.value = false
    return
  }
  try {
    brand.value = await api<Brand>('/api/brand')
    document.documentElement.style.setProperty('--brand', brand.value.primary_color)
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

onBeforeUnmount(() => {
  window.removeEventListener('storage', onStorage)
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
        <div class="titles">
          <h1>{{ brand.name }}</h1>
          <p class="sub">Live chat · {{ brand.currency }}</p>
        </div>
        <div v-if="me && me.role === 'player'" class="langs" role="group" aria-label="Language">
          <button
            v-for="l in LANGS"
            :key="l.code"
            type="button"
            :class="{ active: lang === l.code }"
            :aria-pressed="lang === l.code"
            @click="rememberLang(l.code)"
          >{{ l.label }}</button>
        </div>
      </header>

      <p v-if="loading" class="muted center">Loading…</p>
      <p v-else-if="error" class="card error" role="alert">{{ error }}</p>

      <template v-else>
        <!-- Player: the chat -->
        <section v-if="view === 'chat' && me && brand" class="card">
          <div class="who-row">
            <span class="muted small">{{ me.name }}</span>
            <button class="link" type="button" @click="logout">{{ t(lang, 'logout') }}</button>
          </div>
          <PlayerChat :brand-id="brandId" :me="{ id: me.id, name: me.name }" :persona-name="brand.persona_name ?? ''" :lang="lang" />
        </section>

        <!-- Staff: go to the staff page -->
        <section v-else-if="view === 'staff-card' && staffMe" class="card">
          <p class="eyebrow">Logged in as staff</p>
          <h2>{{ staffMe.name }}</h2>
          <p><NuxtLink class="btn primary" to="/staff">Open the staff inbox</NuxtLink></p>
          <button class="btn secondary" type="button" @click="staffLogout">Log out</button>
        </section>

        <section v-else-if="view === 'login-list'" class="card">
          <p v-if="loginNotice" class="notice" role="status">{{ loginNoticeText(loginNotice) }}</p>
          <p v-if="staffMe" class="muted small staff-line">
            Logged in as staff: <strong>{{ staffMe.name }}</strong> ·
            <NuxtLink to="/staff">Open the staff inbox</NuxtLink> ·
            <button class="link" type="button" @click="staffLogout">Log out</button>
          </p>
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
.page { max-width: 640px; margin: 0 auto; padding: 24px 16px 48px; }
.brand-bar { display: flex; align-items: center; gap: 14px; margin-bottom: 20px; flex-wrap: wrap; }
.titles { flex: 1; min-width: 0; }
.logo {
  width: 48px; height: 48px; border-radius: 12px; display: grid; place-items: center;
  background: var(--brand); color: #fff; font-weight: 700; font-size: 22px;
}
h1 { margin: 0; font-size: 26px; }
.sub { margin: 2px 0 0; color: var(--muted); font-size: 14px; }
.langs { display: flex; gap: 4px; }
.notice { background: #fff7e6; border: 1px solid #f0c36d; border-radius: 8px; padding: 8px 12px; font-size: 14px; margin: 0 0 12px; }
.staff-line { margin: 0 0 12px; }
.langs button { font: inherit; font-size: 13px; padding: 6px 10px; border-radius: 8px; border: 1px solid var(--border); background: #fff; cursor: pointer; }
.langs button.active { background: var(--brand); border-color: var(--brand); color: #fff; }
.card { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 20px; margin-bottom: 16px; }
.card h2 { margin: 4px 0 12px; font-size: 20px; }
.who-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
.link { font: inherit; font-size: 13px; background: none; border: 0; color: var(--muted); text-decoration: underline; cursor: pointer; }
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
.btn { display: inline-block; font: inherit; padding: 10px 16px; border-radius: 10px; border: 1px solid var(--border); cursor: pointer; text-decoration: none; }
.btn.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
.btn.secondary { background: #fff; color: inherit; }
.links { padding-left: 18px; }
.links a { color: #2b59c3; }
</style>
