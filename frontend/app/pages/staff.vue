<script setup lang="ts">
/**
 * Staff inbox (/staff on each brand address). English only (P2-11).
 * Shows the full truth: who wrote each message (player, AI, which staff),
 * status and timeline. Replies are shown to the player as the persona.
 * Alerts (P2-13): sound + browser notification + tab counter when a player
 * writes; queue cards turn amber at 2 min and red at 5 min of waiting
 * (internal only - the player never sees these timings).
 */
import type { StaffConversation, StaffMessage } from '../composables/useStaffChat'

type Me = { id: number; tenant_id: string; role: 'player' | 'staff'; name: string }
type Brand = { id: string; name: string; primary_color: string }

const brandId = brandFromHost(useRequestURL().host)
const api = brandId ? useApi(brandId, 'staff') : null
// Nuxt helpers need the app context; code that runs after an `await` must
// re-enter it explicitly (nuxtApp.runWithContext).
const nuxtApp = useNuxtApp()
const me = ref<Me | null>(null)
const brand = ref<Brand | null>(null)
const state = ref<'loading' | 'ready' | 'not-staff' | 'error'>('loading')
const draft = ref('')
const now = ref(Date.now())
const alertsOn = ref(false)
const showHistory = ref(false)

let chat: ReturnType<typeof useStaffChat> | null = null
let realtime: ReturnType<typeof useRealtime> | null = null
let clock: ReturnType<typeof setInterval> | undefined
let poll: ReturnType<typeof setInterval> | undefined
let audio: AudioContext | null = null
const redAlerted = new Set<number>()

const chatRef = shallowRef<ReturnType<typeof useStaffChat> | null>(null)
const realtimeState = computed(() => realtime?.state.value ?? 'off')

const waitingCount = computed(() => (chatRef.value?.queue.value ?? []).filter((c) => c.waiting_since).length)
watch(waitingCount, (n) => {
  document.title = `${n > 0 ? `(${n}) ` : ''}Staff inbox · ${brand.value?.name ?? ''}`
})

function beep() {
  if (!audio) return
  const osc = audio.createOscillator()
  const gain = audio.createGain()
  osc.frequency.value = 880
  gain.gain.value = 0.08
  osc.connect(gain).connect(audio.destination)
  osc.start()
  osc.stop(audio.currentTime + 0.15)
}

function notify(title: string, body: string) {
  if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return
  if (document.visibilityState === 'visible') return
  try { new Notification(title, { body }) } catch { /* some browsers block it */ }
}

async function enableAlerts() {
  try { audio = audio ?? new AudioContext(); await audio.resume() } catch { audio = null }
  if (typeof Notification !== 'undefined' && Notification.permission === 'default') {
    try { await Notification.requestPermission() } catch { /* ignored */ }
  }
  alertsOn.value = true
  beep()
}

function alert(c: StaffConversation, reason: 'new' | 'message') {
  if (!alertsOn.value) return
  beep()
  notify(reason === 'new' ? `New chat: ${c.player.name}` : `${c.player.name} wrote again`, c.last_message?.preview ?? '')
}

function levelOf(c: StaffConversation) {
  return waitingLevel(waitingMinutes(c.waiting_since, now.value))
}

function tickRedAlerts() {
  for (const c of chatRef.value?.queue.value ?? []) {
    if (levelOf(c) === 'red' && !redAlerted.has(c.id)) {
      redAlerted.add(c.id)
      if (alertsOn.value) {
        beep()
        notify(`${c.player.name} is still waiting`, c.last_message?.preview ?? '')
      }
    }
    if (!c.waiting_since) redAlerted.delete(c.id)
  }
}

// Staff demo login right here, so a player tab and a staff tab can be open in
// the same browser (local development only - the API answers 404 elsewhere).
const demoStaff = ref<{ id: number; name: string }[]>([])

async function loadDemoStaff() {
  if (!api) return
  try {
    const users = (await api<{ data: { id: number; role: string; name: string }[] }>('/api/demo/users')).data
    demoStaff.value = users.filter((u) => u.role === 'staff')
  } catch {
    demoStaff.value = []
  }
}

async function staffLogin(userId: number) {
  if (!api || !brandId) return
  const res = await api<{ token: string; user: { role: string } }>('/api/demo/login', { method: 'POST', body: { user_id: userId } })
  if (res.user.role !== 'staff') return
  setToken(brandId, 'staff', res.token)
  window.location.reload()
}

function staffLogout() {
  if (!brandId) return
  clearToken(brandId, 'staff')
  window.location.reload()
}

onMounted(async () => {
  if (!api || !brandId || !getToken(brandId, 'staff')) {
    state.value = 'not-staff'
    await loadDemoStaff()
    return
  }
  try {
    brand.value = await api<Brand>('/api/brand')
    document.documentElement.style.setProperty('--brand', brand.value.primary_color)
    me.value = await api<Me>('/api/me')
    if (me.value.role !== 'staff') {
      state.value = 'not-staff'
      return
    }
    const staffMe = { id: me.value.id, name: me.value.name }
    chat = nuxtApp.runWithContext(() => useStaffChat(brandId, staffMe))
    chatRef.value = chat
    chat.onAlert.value = alert
    await chat.loadQueue()
    const handlers = chat.realtimeHandlers
    realtime = nuxtApp.runWithContext(() => useRealtime({ brandId, role: 'staff', channel: `tenant-${brandId}-staff`, on: handlers, onSync: () => chat?.sync() }))
    watch(realtime.state, (s) => {
      clearInterval(poll)
      if (s === 'off') poll = setInterval(() => chat?.sync(), 4000)
    }, { immediate: true })
    clock = setInterval(() => { now.value = Date.now(); tickRedAlerts() }, 15000)
    document.title = `Staff inbox · ${brand.value.name}`
    state.value = 'ready'
  } catch {
    state.value = 'error'
  }
})

onBeforeUnmount(() => {
  clearInterval(clock)
  clearInterval(poll)
  realtime?.stop()
})

async function submit() {
  const body = draft.value.trim()
  if (!body || !chatRef.value) return
  draft.value = ''
  await chatRef.value.send(body)
}

function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
    e.preventDefault()
    submit()
  }
}

async function closeChat() {
  if (!chatRef.value?.detail.value) return
  if (!window.confirm(`Close the chat with ${chatRef.value.detail.value.conversation.player.name}?`)) return
  await chatRef.value.close()
}

function authorLabel(m: StaffMessage): string {
  if (m.sender_type === 'user') return m.sender_name ?? 'Player'
  if (m.sender_type === 'ai') return m.sender_name ?? 'AI'
  return `${m.sender_name ?? 'Staff'} (staff)`
}

function timeOf(iso: string | null | undefined): string {
  if (!iso) return ''
  return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' }).format(new Date(iso))
}

function dateTimeOf(iso: string | null | undefined): string {
  if (!iso) return ''
  return new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(iso))
}

function waitLabel(c: StaffConversation): string {
  const m = waitingMinutes(c.waiting_since, now.value)
  if (m === null) return ''
  return m < 1 ? 'waiting <1 min' : `waiting ${m} min`
}

const timelineLabel: Record<string, string> = {
  created: 'Chat started',
  taken_over: 'Taken over',
  closed: 'Closed',
  auto_closed: 'Auto-closed (player silent)',
}
</script>

<template>
  <main class="staff">
    <p v-if="state === 'loading'" class="center muted">Loading…</p>
    <section v-else-if="state === 'not-staff'" class="card narrow">
      <h1>Staff inbox</h1>
      <template v-if="demoStaff.length">
        <p class="muted small">Demo login · local development only</p>
        <div class="staff-list">
          <button v-for="s in demoStaff" :key="s.id" class="btn" type="button" @click="staffLogin(s.id)">Log in as {{ s.name }}</button>
        </div>
      </template>
      <p v-else class="muted">Please log in as a staff member.</p>
      <p><NuxtLink to="/">Go to the brand page</NuxtLink></p>
    </section>
    <p v-else-if="state === 'error'" class="card narrow error" role="alert">Cannot reach the server.</p>

    <template v-else-if="chatRef">
      <header class="top">
        <div>
          <h1>{{ brand?.name }} · Staff inbox</h1>
          <p class="muted small">
            {{ me?.name }} ·
            <span :class="['rt', realtimeState]">{{ realtimeState === 'connected' ? 'Live' : realtimeState === 'off' ? 'Live updates off - refreshing regularly' : 'Reconnecting…' }}</span>
          </p>
        </div>
        <div class="top-actions">
          <button v-if="!alertsOn" class="btn" type="button" @click="enableAlerts">Enable sound and notifications</button>
          <span v-else class="muted small">Alerts on</span>
          <button class="btn" type="button" @click="staffLogout">Log out</button>
        </div>
      </header>

      <div class="layout" :class="{ open: chatRef.detail.value }">
        <!-- Queue -->
        <aside class="queue" aria-label="Open chats">
          <p v-if="chatRef.queue.value.length === 0" class="muted small pad">No open chats.</p>
          <button
            v-for="c in chatRef.queue.value"
            :key="c.id"
            type="button"
            class="item"
            :class="[levelOf(c), { selected: chatRef.selectedId.value === c.id }]"
            @click="chatRef.open(c.id)"
          >
            <span class="row1">
              <strong>{{ c.player.name }}</strong>
              <span v-if="c.unread_count > 0" class="badge">{{ c.unread_count }}</span>
            </span>
            <span class="preview">{{ c.last_message?.preview }}</span>
            <span class="row3">
              <span>{{ c.status === 'handed_off' ? `Staff: ${c.assigned_staff?.name ?? '-'}` : c.status }}</span>
              <span v-if="c.waiting_since" class="wait">{{ waitLabel(c) }}</span>
              <span v-if="chatRef.playerTyping.value[c.id]" class="typing">typing…</span>
            </span>
          </button>
        </aside>

        <!-- Conversation -->
        <section v-if="chatRef.detail.value" class="convo">
          <div class="convo-head">
            <button class="back" type="button" @click="chatRef.detail.value = null; chatRef.selectedId.value = null">← Queue</button>
            <div class="grow">
              <h2>{{ chatRef.detail.value.conversation.player.name }}</h2>
              <p class="muted small">
                Status: {{ chatRef.detail.value.conversation.status }}
                <template v-if="chatRef.detail.value.conversation.assigned_staff"> · handled by {{ chatRef.detail.value.conversation.assigned_staff.name }}</template>
                · language: {{ chatRef.detail.value.conversation.player.preferred_language }}
              </p>
            </div>
            <button class="btn" type="button" @click="showHistory = !showHistory">{{ showHistory ? 'Hide' : 'Timeline & history' }}</button>
            <button v-if="chatRef.detail.value.conversation.status !== 'closed'" class="btn danger" type="button" @click="closeChat">Close chat</button>
          </div>

          <div v-if="showHistory" class="history">
            <h3>Timeline</h3>
            <ul>
              <li v-for="e in chatRef.detail.value.timeline" :key="e.id">
                {{ dateTimeOf(e.created_at) }} · {{ timelineLabel[e.type] ?? e.type }}<template v-if="e.actor_name"> · {{ e.actor_name }}</template>
              </li>
            </ul>
            <h3>Earlier chats with this player</h3>
            <p v-if="chatRef.detail.value.earlier_conversations.length === 0" class="muted small">None.</p>
            <ul>
              <li v-for="c in chatRef.detail.value.earlier_conversations" :key="c.id">
                <button class="link" type="button" @click="chatRef.open(c.id)">#{{ c.id }} · {{ dateTimeOf(c.created_at) }} · {{ c.status }}</button>
              </li>
            </ul>
          </div>

          <div class="messages">
            <div v-for="m in chatRef.detail.value.messages" :key="m.id ?? m.client_message_id ?? ''" class="msg" :class="m.sender_type">
              <p class="who">{{ authorLabel(m) }}<span v-if="m.kind !== 'text'" class="kind">{{ m.kind }}</span></p>
              <p class="body">{{ m.body }}</p>
              <p class="meta">
                {{ timeOf(m.created_at) }}
                <template v-if="m.sender_type !== 'user' && m.id !== null && (chatRef.detail.value.conversation.user_last_read_message_id ?? 0) >= m.id"> · Seen</template>
                <template v-if="m.pending"> · sending…</template>
              </p>
            </div>
            <p v-if="chatRef.playerTyping.value[chatRef.detail.value.conversation.id]" class="typing-line">
              {{ chatRef.playerTyping.value[chatRef.detail.value.conversation.id] }} is typing…
            </p>
          </div>

          <form v-if="chatRef.detail.value.conversation.status !== 'closed'" class="reply" @submit.prevent="submit">
            <p class="hint">
              Writing as <strong>{{ chatRef.detail.value.persona.name }}</strong> - the player sees this name.
              Tone: {{ chatRef.detail.value.persona.tone }}
            </p>
            <p v-if="chatRef.sendError.value" class="error small" role="alert">{{ chatRef.sendError.value }}</p>
            <div class="reply-row">
              <textarea v-model="draft" rows="2" maxlength="2000" placeholder="Reply…" aria-label="Reply" @keydown="onKeydown" @input="chatRef.typing()" />
              <button class="btn primary" type="submit" :disabled="!draft.trim()">Send</button>
            </div>
          </form>
          <p v-else class="muted small closed-note">This chat is closed. The player's next message starts a new chat.</p>
        </section>
        <section v-else class="convo empty muted">Select a chat from the queue.</section>
      </div>
    </template>
  </main>
</template>

<style scoped>
.staff { max-width: 1200px; margin: 0 auto; padding: 20px 16px 40px; }
.top { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
h1 { margin: 0; font-size: 22px; }
h2 { margin: 0; font-size: 18px; }
h3 { font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); margin: 10px 0 4px; }
.muted { color: var(--muted); }
.small { font-size: 13px; }
.center { text-align: center; }
.pad { padding: 12px; }
.card { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 20px; }
.narrow { max-width: 520px; margin: 40px auto; }
.staff-list { display: flex; gap: 8px; flex-wrap: wrap; margin: 8px 0; }
.top-actions { display: flex; gap: 8px; align-items: center; }
.error { color: #a12626; }
.rt.connected { color: #2fa36b; }
.rt.reconnecting, .rt.connecting { color: #b88400; }
.btn { font: inherit; font-size: 14px; padding: 8px 12px; border-radius: 10px; border: 1px solid var(--border); background: #fff; cursor: pointer; }
.btn.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
.btn.danger { border-color: #e3b4b4; color: #a12626; }
.btn:disabled { opacity: .5; cursor: default; }
.link { font: inherit; background: none; border: 0; padding: 0; color: #2b59c3; text-decoration: underline; cursor: pointer; }
.layout { display: grid; grid-template-columns: 320px 1fr; gap: 14px; }
.queue { background: var(--card); border: 1px solid var(--border); border-radius: 14px; overflow-y: auto; max-height: 75vh; }
.item {
  width: 100%; text-align: left; display: flex; flex-direction: column; gap: 3px; padding: 12px 14px;
  border: 0; border-bottom: 1px solid var(--border); border-left: 4px solid transparent; background: #fff; font: inherit; color: inherit; cursor: pointer;
}
.item.selected { background: #f3f5f8; }
.item.amber { border-left-color: #e0a100; }
.item.red { border-left-color: #d64545; background: #fff6f6; }
.row1 { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
.badge { background: var(--brand); color: #fff; border-radius: 10px; font-size: 12px; padding: 1px 8px; }
.preview { font-size: 13px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.row3 { display: flex; gap: 8px; font-size: 12px; color: var(--muted); flex-wrap: wrap; }
.item.amber .wait { color: #8a6400; font-weight: 600; }
.item.red .wait { color: #a12626; font-weight: 600; }
.typing { font-style: italic; }
.convo { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 14px; display: flex; flex-direction: column; gap: 10px; min-height: 60vh; }
.convo.empty { display: grid; place-items: center; }
.convo-head { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.grow { flex: 1; min-width: 0; }
.back { display: none; font: inherit; background: none; border: 0; cursor: pointer; color: #2b59c3; }
.history { background: #f8f9fb; border: 1px solid var(--border); border-radius: 10px; padding: 8px 12px; font-size: 13px; }
.history ul { margin: 0; padding-left: 18px; }
.messages { flex: 1; overflow-y: auto; max-height: 55vh; display: flex; flex-direction: column; gap: 8px; padding: 4px; }
.msg { max-width: 80%; padding: 8px 12px; border-radius: 12px; border: 1px solid var(--border); background: #fff; }
.msg.user { align-self: flex-start; }
.msg.staff, .msg.ai { align-self: flex-end; background: #f1f6ff; border-color: #d3e1f7; }
.msg.ai { background: #f5f2ff; border-color: #ddd3f7; }
.who { margin: 0 0 2px; font-size: 12px; font-weight: 600; color: var(--muted); }
.kind { margin-left: 6px; font-weight: 400; background: #eee; border-radius: 6px; padding: 0 6px; }
.body { margin: 0; white-space: pre-wrap; word-break: break-word; }
.meta { margin: 4px 0 0; font-size: 11px; color: var(--muted); text-align: right; }
.typing-line { font-size: 12px; color: var(--muted); font-style: italic; margin: 0; }
.reply { display: flex; flex-direction: column; gap: 6px; }
.hint { margin: 0; font-size: 12px; color: var(--muted); background: #fffbea; border: 1px solid #f1e3a6; border-radius: 8px; padding: 6px 10px; }
.reply-row { display: flex; gap: 8px; align-items: flex-end; }
textarea { flex: 1; font: inherit; resize: none; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border); }
.closed-note { text-align: center; }
@media (max-width: 860px) {
  .layout { grid-template-columns: 1fr; }
  .layout.open .queue { display: none; }
  .layout:not(.open) .convo { display: none; }
  .back { display: inline; }
}
</style>
