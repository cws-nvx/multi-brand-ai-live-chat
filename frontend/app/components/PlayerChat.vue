<script setup lang="ts">
/**
 * The player's chat (phase 2). Messages are shown as from "you" or from the
 * brand persona - the page never knows or shows whether AI or staff wrote
 * them (decision P2-02).
 */
import type { Lang } from '../utils/i18n'
import type { PlayerMessage } from '../composables/usePlayerChat'

const props = defineProps<{
  brandId: string
  me: { id: number; name: string }
  personaName: string
  lang: Lang
}>()

const chat = usePlayerChat(props.brandId, props.me)
const images = useImages(props.brandId, 'player')
const photoInput = ref<HTMLInputElement | null>(null)
const draft = ref('')

// Phase 6: fetch each photo (with the login token) once it is in the list.
watch(() => chat.messages.value.map((m) => m.image?.id).filter((id): id is number => !!id), (ids) => {
  ids.forEach((id) => images.load(id))
}, { immediate: true })

async function onPhotoPicked(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = '' // the same photo can be picked again
  if (!file) return
  await chat.sendPhoto(file)
  await scrollToBottom()
}
const listEl = ref<HTMLElement | null>(null)
const maxLength = 2000

const rows = computed(() => withDividers(chat.messages.value))
const L = (key: Parameters<typeof t>[1], vars: Record<string, string> = {}) => t(props.lang, key, vars)

const realtime = useRealtime({
  brandId: props.brandId,
  role: 'player',
  channel: `tenant-${props.brandId}-user-${props.me.id}`,
  on: chat.realtimeHandlers,
  onSync: () => chat.sync(),
})

// Realtime not configured: refresh on a timer instead (and say so).
let poll: ReturnType<typeof setInterval> | undefined
watch(realtime.state, (s) => {
  clearInterval(poll)
  if (s === 'off') poll = setInterval(() => chat.sync(), 4000)
}, { immediate: true })

function nearBottom(): boolean {
  const el = listEl.value
  return !el || el.scrollHeight - el.scrollTop - el.clientHeight < 120
}

async function scrollToBottom() {
  await nextTick()
  if (listEl.value) listEl.value.scrollTop = listEl.value.scrollHeight
}

watch(() => chat.messages.value.length, async (now, before) => {
  const stick = before === 0 || nearBottom()
  if (stick) await scrollToBottom()
  chat.markRead()
})

function onVisibility() {
  if (document.visibilityState === 'visible') chat.markRead()
}

onMounted(async () => {
  await chat.load()
  await scrollToBottom()
  chat.markRead()
  document.addEventListener('visibilitychange', onVisibility)
})

onBeforeUnmount(() => {
  clearInterval(poll)
  realtime.stop()
  document.removeEventListener('visibilitychange', onVisibility)
})

async function submit() {
  const body = draft.value.trim()
  if (!body || body.length > maxLength) return
  draft.value = ''
  await chat.send(body)
  await scrollToBottom()
}

function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
    e.preventDefault()
    submit()
  }
}

function onInput() {
  if (draft.value.trim()) chat.typing()
}

// Times and dates follow the chosen language (EN / BM / 中文).
const locale = computed(() => ({ en: 'en-GB', ms: 'ms-MY', zh: 'zh-CN' })[props.lang])

function timeOf(iso: string | null | undefined): string {
  if (!iso) return ''
  return new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit' }).format(new Date(iso))
}

function dateOf(iso: string | null | undefined): string {
  if (!iso) return ''
  return new Intl.DateTimeFormat(locale.value, { day: 'numeric', month: 'short' }).format(new Date(iso))
}

function statusLabel(m: PlayerMessage): string {
  if (m.failed) return L(m.errorKey ?? 'failed')
  if (m.pending) return L('sending')
  if (chat.isReadByBrand(m)) return L('read')
  return L('sent')
}
</script>

<template>
  <section class="chat">
    <div class="status" :class="realtime.state.value" role="status">
      <span class="dot" aria-hidden="true" />
      <span v-if="realtime.state.value === 'connected'">{{ L('connected') }}</span>
      <span v-else-if="realtime.state.value === 'reconnecting' || realtime.state.value === 'connecting'">{{ L('reconnecting') }}</span>
      <span v-else>{{ L('liveOff') }}</span>
    </div>

    <div ref="listEl" class="list" aria-live="polite">
      <p v-if="chat.loadError.value" class="notice error">{{ L('loadFailed') }}</p>

      <button v-if="chat.hasMoreBefore.value" class="older" type="button" @click="chat.loadOlder()">{{ L('earlier') }}</button>

      <p v-if="!chat.loadError.value && chat.messages.value.length === 0" class="notice">{{ L('empty', { name: personaName }) }}</p>

      <template v-for="row in rows" :key="row.key">
        <div v-if="row.kind === 'divider'" class="divider">
          <span>{{ L('newConversation') }} · {{ dateOf(row.date) }}</span>
        </div>
        <div v-else class="msg" :class="row.message.sender">
          <p v-if="row.message.sender === 'brand'" class="who">{{ row.message.sender_name }}</p>
          <!-- Phase 6: a photo (local preview while sending, then the stored copy). -->
          <template v-if="row.message.image || row.message.localPreview">
            <img
              v-if="row.message.localPreview || images.urls.value[row.message.image!.id]"
              class="photo"
              :src="row.message.localPreview ?? images.urls.value[row.message.image!.id]"
              :alt="L('photo')"
            >
            <p v-else class="body">📷 {{ L('photo') }}</p>
          </template>
          <!-- Text is rendered as text, never as HTML (P2-12). -->
          <p v-else class="body">{{ row.message.body }}</p>
          <p class="meta">
            <span>{{ timeOf(row.message.created_at) }}</span>
            <template v-if="row.message.sender === 'user'">
              <button v-if="row.message.failed" class="retry" type="button" @click="chat.retry(row.message)">{{ statusLabel(row.message) }}</button>
              <span v-else>· {{ statusLabel(row.message) }}</span>
            </template>
          </p>
        </div>
      </template>

      <p v-if="chat.typingName.value" class="typing">{{ L('typing', { name: chat.typingName.value }) }}</p>
    </div>

    <form class="composer" @submit.prevent="submit">
      <input
        ref="photoInput"
        class="hidden"
        type="file"
        accept="image/jpeg,image/png,image/webp"
        @change="onPhotoPicked"
      >
      <button class="attach" type="button" :title="L('sendPhoto')" :aria-label="L('sendPhoto')" @click="photoInput?.click()">📷</button>
      <textarea
        v-model="draft"
        rows="2"
        :maxlength="maxLength"
        :placeholder="L('placeholder')"
        :aria-label="L('placeholder')"
        @keydown="onKeydown"
        @input="onInput"
      />
      <button class="send" type="submit" :disabled="!draft.trim()">{{ L('send') }}</button>
    </form>
  </section>
</template>

<style scoped>
.chat { display: flex; flex-direction: column; gap: 10px; }
.status { display: flex; align-items: center; gap: 8px; font-size: 12px; color: var(--muted); }
.dot { width: 8px; height: 8px; border-radius: 50%; background: #b8bec9; flex: none; }
.status.connected .dot { background: #2fa36b; }
.status.reconnecting .dot, .status.connecting .dot { background: #e0a100; }
.list {
  height: min(60vh, 520px); overflow-y: auto; padding: 12px; background: #fbfbfc;
  border: 1px solid var(--border); border-radius: 12px; display: flex; flex-direction: column; gap: 8px;
}
.msg { max-width: 82%; padding: 8px 12px; border-radius: 14px; background: #fff; border: 1px solid var(--border); }
.msg.user { align-self: flex-end; background: var(--brand); border-color: var(--brand); color: #fff; }
.msg.brand { align-self: flex-start; }
.who { margin: 0 0 2px; font-size: 12px; font-weight: 600; color: var(--brand); }
.body { margin: 0; white-space: pre-wrap; word-break: break-word; line-height: 1.4; }
.meta { margin: 4px 0 0; font-size: 11px; opacity: .8; display: flex; gap: 4px; justify-content: flex-end; }
.retry { font: inherit; color: inherit; background: none; border: 0; text-decoration: underline; cursor: pointer; padding: 0; }
.divider { text-align: center; font-size: 12px; color: var(--muted); margin: 6px 0; }
.divider span { background: #eef0f3; padding: 3px 10px; border-radius: 10px; }
.typing { font-size: 12px; color: var(--muted); font-style: italic; margin: 0; }
.notice { text-align: center; color: var(--muted); font-size: 14px; margin: 24px 0; }
.notice.error { color: #a12626; }
.older { align-self: center; font: inherit; font-size: 13px; background: none; border: 1px solid var(--border); border-radius: 8px; padding: 4px 10px; cursor: pointer; }
.composer { display: flex; gap: 8px; align-items: flex-end; }
textarea {
  flex: 1; font: inherit; resize: none; padding: 10px 12px; border-radius: 12px;
  border: 1px solid var(--border); min-height: 44px; max-height: 140px;
}
textarea:focus { outline: 2px solid var(--brand); outline-offset: 1px; }
.send { font: inherit; font-weight: 600; padding: 10px 16px; border-radius: 12px; border: 0; background: var(--brand); color: #fff; cursor: pointer; }
.send:disabled { opacity: .5; cursor: default; }
.hidden { display: none; }
.attach { font-size: 20px; line-height: 1; padding: 10px 12px; border-radius: 12px; border: 1px solid var(--border); background: #fff; cursor: pointer; }
.photo { display: block; max-width: 220px; max-height: 260px; border-radius: 10px; object-fit: cover; }
</style>
