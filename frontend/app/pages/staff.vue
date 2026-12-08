<script setup lang="ts">
/**
 * Staff inbox (/staff on each brand address). English only (P2-11).
 * Shows the full truth: who wrote each message (player, AI, which staff),
 * status and timeline. Replies are shown to the player as the persona.
 * Alerts (P2-13): sound + browser notification + tab counter when a chat
 * comes to staff or a waiting player writes; queue cards turn amber at 2 min
 * and red at 5 min of waiting (internal only - the player never sees these).
 * Phase 3: two lists (waiting for staff / handled by the persona), the
 * two-line summary and flags, the reply hint after "asked for a person",
 * the turn record, and the automatic-answers on/off switch (logged).
 */
import type { StaffConversation, StaffMessage } from '../composables/useStaffChat'
import type { StaffTab } from '../utils/staff'
import type { LoginNotice } from '../utils/session'

type Me = { id: number; tenant_id: string; role: 'player' | 'staff'; name: string }
type Brand = { id: string; name: string; primary_color: string }

const brandId = brandFromHost(useRequestURL().host)
const api = brandId ? useApi(brandId, 'staff') : null
// Phase 6: receipt photos are fetched with the staff login (never a public link).
const staffImages = brandId ? useImages(brandId, 'staff') : null
// Nuxt helpers need the app context; code that runs after an `await` must
// re-enter it explicitly (nuxtApp.runWithContext).
const nuxtApp = useNuxtApp()
const me = ref<Me | null>(null)
const brand = ref<Brand | null>(null)
const state = ref<'loading' | 'ready' | 'not-staff' | 'error'>('loading')
// Why the login screen is shown again (login ended, or changed in another tab).
const loginNotice = ref<LoginNotice | null>(null)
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

const tab = ref<StaffTab>('waiting')
const lists = computed(() => splitQueue(chatRef.value?.queue.value ?? []))
const shownQueue = computed(() => lists.value[tab.value])
const personaName = computed(() => chatRef.value?.aiSetting.value?.persona_name ?? 'the assistant')
const aiOn = computed(() => chatRef.value?.aiSetting.value?.enabled ?? true)

const waitingCount = computed(() => waitingForStaff(chatRef.value?.queue.value ?? []).length)
watch(waitingCount, (n) => {
  document.title = `${n > 0 ? `(${n}) ` : ''}Staff inbox · ${brand.value?.name ?? ''}`
})

async function toggleAi() {
  if (!chatRef.value) return
  const next = !aiOn.value
  const reason = window.prompt(
    next ? 'Switch automatic answers ON. Reason (saved in the log):' : `Switch automatic answers OFF - every new chat will come straight to staff. Reason (saved in the log):`,
    '',
  )
  if (reason === null) return
  await chatRef.value.setAi(next, reason.trim() || null)
}

function moneyUsd(v: number | null | undefined): string {
  return v === null || v === undefined ? '-' : `US$${v.toFixed(4)}`
}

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

function alert(c: StaffConversation, reason: 'new' | 'message' | 'handoff') {
  if (!alertsOn.value) return
  beep()
  if (reason === 'handoff') notify(`For staff: ${c.player.name}`, c.handoff_reason_label ?? c.last_message?.preview ?? '')
  else notify(reason === 'new' ? `New chat: ${c.player.name}` : `${c.player.name} wrote again`, c.last_message?.preview ?? '')
}

/** Waiting colours only for players waiting for staff (not the assistant's chats). */
function levelOf(c: StaffConversation) {
  return c.status === 'handed_off' ? waitingLevel(waitingMinutes(c.waiting_since, now.value)) : 'none'
}

function tickRedAlerts() {
  for (const c of waitingForStaff(chatRef.value?.queue.value ?? [])) {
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

/** Another tab logged staff out or in as someone else: start again, never act as them. */
function onStorage(e: StorageEvent) {
  if (brandId && loginChangedElsewhere(e, brandId, 'staff', tokenAtLoad)) {
    setLoginNotice(brandId, 'staff', 'changed')
    window.location.reload()
  }
}
let tokenAtLoad: string | null = null

onMounted(async () => {
  if (brandId) {
    loginNotice.value = takeLoginNotice(brandId, 'staff')
    tokenAtLoad = getToken(brandId, 'staff')
    window.addEventListener('storage', onStorage)
  }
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
    await chat.loadAiSetting().catch(() => {})
    const handlers = chat.realtimeHandlers
    realtime = nuxtApp.runWithContext(() => useRealtime({ brandId, role: 'staff', channel: `tenant-${brandId}-staff`, on: handlers, onSync: () => chat?.sync() }))
    watch(realtime.state, (s) => {
      clearInterval(poll)
      if (s === 'off') poll = setInterval(() => chat?.sync(), 4000)
    }, { immediate: true })
    clock = setInterval(() => { now.value = Date.now(); tickRedAlerts() }, 15000)
    document.title = `Staff inbox · ${brand.value.name}`
    state.value = 'ready'
  } catch (e) {
    // An ended login (401) already starts the page again on the login screen.
    if (!isUnauthorized(e)) state.value = 'error'
  }
})

onBeforeUnmount(() => {
  window.removeEventListener('storage', onStorage)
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

const fieldText = receiptFieldText

// Phase 6: load each receipt photo of the open chat (with the staff login).
watch(() => (chatRef.value?.detail.value?.messages ?? []).map((m) => m.image?.id).filter((id): id is number => !!id), (ids) => {
  ids.forEach((id) => staffImages?.load(id))
}, { immediate: true })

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

const timelineLabel = TIMELINE_LABELS
</script>

<template>
  <main class="staff">
    <p v-if="state === 'loading'" class="center muted">Loading…</p>
    <section v-else-if="state === 'not-staff'" class="card narrow">
      <h1>Staff inbox</h1>
      <p v-if="loginNotice" class="notice" role="status">{{ loginNoticeText(loginNotice) }}</p>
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
          <span class="ai-switch" :class="aiOn ? 'on' : 'off'">
            Automatic answers: <strong>{{ aiOn ? 'ON' : 'OFF' }}</strong>
            <button class="btn small-btn" type="button" @click="toggleAi">{{ aiOn ? 'Switch off' : 'Switch on' }}</button>
          </span>
          <button v-if="!alertsOn" class="btn" type="button" @click="enableAlerts">Enable sound and notifications</button>
          <span v-else class="muted small">Alerts on</span>
          <button class="btn" type="button" @click="staffLogout">Log out</button>
        </div>
      </header>
      <p v-if="chatRef.aiError.value" class="error small banner" role="alert">{{ chatRef.aiError.value }}</p>
      <p v-if="!aiOn" class="banner off-banner small">Automatic answers are switched off: every new chat comes straight to staff, with no automatic message.</p>

      <div class="layout" :class="{ open: chatRef.detail.value }">
        <!-- Queue -->
        <aside class="queue" aria-label="Open chats">
          <div class="tabs" role="tablist">
            <button type="button" role="tab" :aria-selected="tab === 'waiting'" :class="{ active: tab === 'waiting' }" @click="tab = 'waiting'">
              Waiting for staff ({{ lists.waiting.length }})
            </button>
            <button type="button" role="tab" :aria-selected="tab === 'assistant'" :class="{ active: tab === 'assistant' }" @click="tab = 'assistant'">
              Handled by {{ personaName }} ({{ lists.assistant.length }})
            </button>
          </div>
          <p v-if="shownQueue.length === 0" class="muted small pad">
            {{ tab === 'waiting' ? 'Nobody is waiting for staff.' : `${personaName} is not handling any chats right now.` }}
          </p>
          <button
            v-for="c in shownQueue"
            :key="c.id"
            type="button"
            class="item"
            :class="[levelOf(c), { selected: chatRef.selectedId.value === c.id }]"
            @click="chatRef.open(c.id)"
          >
            <span class="row1">
              <strong>{{ c.player.name }}</strong>
              <span v-if="c.priority >= 2" class="prio urgent">urgent</span>
              <span v-else-if="c.priority === 1" class="prio high">high</span>
              <span v-if="c.unread_count > 0" class="badge">{{ c.unread_count }}</span>
            </span>
            <span v-if="c.status === 'handed_off' && c.handoff_reason_label" class="reason">{{ c.handoff_reason_label }}</span>
            <span class="preview">{{ c.last_message?.preview }}</span>
            <span v-if="c.flags?.length" class="flags">
              <span v-for="f in c.flags" :key="f" class="flag">{{ flagLabel(f) }}</span>
            </span>
            <span class="row3">
              <span>{{ c.status === 'handed_off' ? `Staff: ${c.assigned_staff?.name ?? 'not yet'}` : `${personaName} answering` }}</span>
              <span v-if="c.status === 'handed_off' && c.waiting_since" class="wait">{{ waitLabel(c) }}</span>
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

          <div v-if="summaryLines(chatRef.detail.value.conversation.handoff_summary).length || chatRef.detail.value.conversation.flags?.length" class="summary">
            <p v-for="(line, i) in summaryLines(chatRef.detail.value.conversation.handoff_summary)" :key="i" :class="{ strong: i === 0 }">{{ line }}</p>
            <p v-if="chatRef.detail.value.conversation.flags?.length" class="flags">
              <span v-for="f in chatRef.detail.value.conversation.flags" :key="f" class="flag">{{ flagLabel(f) }}</span>
            </p>
          </div>

          <div v-if="showHistory" class="history">
            <h3>How {{ chatRef.detail.value.persona.name }} handled each turn</h3>
            <p v-if="!chatRef.detail.value.turns?.length" class="muted small">No automatic turns in this chat.</p>
            <table v-else class="turns">
              <thead><tr><th>Time</th><th>Handled as</th><th>Why</th><th>Tools</th><th>Reply check</th><th>Time taken</th><th>Cost</th></tr></thead>
              <tbody>
                <tr v-for="t in chatRef.detail.value.turns" :key="t.id">
                  <td>{{ timeOf(t.created_at) }}</td>
                  <td>{{ routeLabel(t.route) }}</td>
                  <td>{{ t.reason_label ?? t.reason ?? '' }}</td>
                  <td>{{ t.tools.join(', ') || '-' }}</td>
                  <td :class="{ error: t.guard_blocked }">{{ t.guard_blocked ? `blocked: ${t.guard_problems.join('; ')}` : 'ok' }}</td>
                  <td>{{ t.duration_ms }} ms</td>
                  <td>{{ moneyUsd(t.cost_usd) }}</td>
                </tr>
              </tbody>
            </table>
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
              <!-- Phase 6: receipt photo + what the LOCAL reader found. A hint only:
                   always check the photo itself; nothing is credited automatically. -->
              <div v-if="m.image" class="receipt">
                <a v-if="staffImages?.urls.value[m.image.id]" :href="staffImages.urls.value[m.image.id]" target="_blank" rel="noopener">
                  <img class="photo" :src="staffImages.urls.value[m.image.id]" alt="Receipt photo from the player">
                </a>
                <p v-else class="body">📷 Photo (loading…)</p>
                <div class="reading">
                  <template v-if="m.image.reading_status === 'read' && m.image.fields">
                    <p><b>Read from the photo</b> (a hint - check the image):</p>
                    <ul>
                      <li>Amount: {{ fieldText(m.image.fields.amount, 'amount') }}</li>
                      <li>Date: {{ fieldText(m.image.fields.date) }}</li>
                      <li>Reference: {{ fieldText(m.image.fields.reference) }}</li>
                    </ul>
                    <p v-if="m.image.match" class="match" :class="m.image.match.result">{{ m.image.match.text }}</p>
                  </template>
                  <p v-else-if="m.image.reading_status === 'not_receipt'">Not recognised as a receipt - please look at the photo.</p>
                  <p v-else-if="m.image.reading_status === 'unavailable'">Reading not available - please look at the photo.</p>
                  <p v-else>Reading…</p>
                </div>
              </div>
              <p v-else class="body">{{ m.body }}</p>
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
            <p v-if="replyHint(chatRef.detail.value.conversation.flags, brand?.name ?? '')" class="hint person-hint">
              {{ replyHint(chatRef.detail.value.conversation.flags, brand?.name ?? '') }}
            </p>
            <p v-if="chatRef.detail.value.conversation.status !== 'handed_off'" class="hint">
              {{ chatRef.detail.value.persona.name }} is answering this chat. Replying takes it over: you keep it until you close it.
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
.notice { background: #fff7e6; border: 1px solid #f0c36d; border-radius: 8px; padding: 8px 12px; font-size: 14px; }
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
.receipt { display: flex; flex-direction: column; gap: 6px; }
.receipt .photo { display: block; max-width: 260px; max-height: 320px; border-radius: 8px; border: 1px solid var(--border); }
.reading { font-size: 13px; background: #fafafa; border: 1px dashed var(--border); border-radius: 8px; padding: 6px 10px; }
.reading p, .reading ul { margin: 2px 0; }
.reading ul { padding-left: 18px; }
.match { font-weight: 600; }
.match.match { color: #1d7a4b; }
.match.possible_match, .match.cannot_check { color: #9a6a00; }
.match.no_match { color: #a12626; }
.meta { margin: 4px 0 0; font-size: 11px; color: var(--muted); text-align: right; }
.typing-line { font-size: 12px; color: var(--muted); font-style: italic; margin: 0; }
.reply { display: flex; flex-direction: column; gap: 6px; }
.hint { margin: 0; font-size: 12px; color: var(--muted); background: #fffbea; border: 1px solid #f1e3a6; border-radius: 8px; padding: 6px 10px; }
.reply-row { display: flex; gap: 8px; align-items: flex-end; }
textarea { flex: 1; font: inherit; resize: none; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border); }
.closed-note { text-align: center; }
.ai-switch { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; padding: 4px 8px; border-radius: 10px; border: 1px solid var(--border); }
.ai-switch.on strong { color: #2fa36b; }
.ai-switch.off { background: #fff6f6; border-color: #e3b4b4; }
.ai-switch.off strong { color: #a12626; }
.small-btn { padding: 4px 8px; font-size: 12px; }
.banner { margin: 0 0 10px; padding: 8px 12px; border-radius: 10px; }
.off-banner { background: #fff6f6; border: 1px solid #e3b4b4; color: #a12626; }
.tabs { display: flex; border-bottom: 1px solid var(--border); position: sticky; top: 0; background: var(--card); z-index: 1; }
.tabs button { flex: 1; font: inherit; font-size: 13px; padding: 10px 8px; border: 0; border-bottom: 3px solid transparent; background: none; cursor: pointer; color: var(--muted); }
.tabs button.active { color: inherit; font-weight: 600; border-bottom-color: var(--brand); }
.reason { font-size: 12px; font-weight: 600; }
.prio { font-size: 11px; border-radius: 6px; padding: 0 6px; margin-left: auto; }
.prio.urgent { background: #d64545; color: #fff; }
.prio.high { background: #e0a100; color: #fff; }
.flags { display: flex; gap: 4px; flex-wrap: wrap; margin: 0; }
.flag { font-size: 11px; background: #eef1f6; border: 1px solid #d5dbe6; border-radius: 6px; padding: 0 6px; }
.summary { background: #f8f9fb; border: 1px solid var(--border); border-radius: 10px; padding: 8px 12px; font-size: 13px; }
.summary p { margin: 0 0 2px; }
.summary .strong { font-weight: 600; }
.person-hint { background: #eef7ff; border-color: #bcd9f5; }
.turns { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 6px; }
.turns th, .turns td { text-align: left; border-bottom: 1px solid var(--border); padding: 3px 6px; vertical-align: top; }
@media (max-width: 860px) {
  .layout { grid-template-columns: 1fr; }
  .layout.open .queue { display: none; }
  .layout:not(.open) .convo { display: none; }
  .back { display: inline; }
}
</style>
