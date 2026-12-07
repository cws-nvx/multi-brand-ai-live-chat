import type { LabelKey } from '../utils/i18n'
import type { ThreadItem } from '../utils/thread'

/** A message as the player's browser knows it (player view: user | brand only). */
export interface PlayerMessage extends ThreadItem {
  sender: 'user' | 'brand'
  sender_name: string
  body: string
  errorKey?: LabelKey
  /** Phase 6: the player's own receipt photo (fetched by id, never a public link). */
  image?: { id: number } | null
  /** Local preview while the photo is still uploading. */
  localPreview?: string
}

/** Phase 6 (P6-04): checked here for a quick message; the server checks the real bytes again. */
export const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp']
export const PHOTO_MAX_BYTES = 5 * 1024 * 1024

interface ThreadResponse {
  conversation: { id: number; closed: boolean; brand_last_read_message_id: number | null } | null
  /** conversation id -> last message the brand read in THAT conversation */
  brand_read: Record<string, number | null>
  messages: PlayerMessage[]
  has_more_before: boolean
}

function newClientId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  // Fallback (older browsers): RFC 4122 version 4 from getRandomValues.
  const b = crypto.getRandomValues(new Uint8Array(16))
  b[6] = (b[6]! & 0x0f) | 0x40
  b[8] = (b[8]! & 0x3f) | 0x80
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}

function statusOf(e: unknown): number | undefined {
  return (e as { statusCode?: number })?.statusCode ?? (e as { response?: { status?: number } })?.response?.status
}

/**
 * Player chat state: load, send (with safe retry), read receipts, typing,
 * realtime updates and catch-up after reconnects (P2-05 .. P2-07).
 */
export function usePlayerChat(brandId: string, me: { id: number; name: string }) {
  const api = useApi(brandId, 'player')
  const messages = ref<PlayerMessage[]>([])
  /** Read receipts per conversation: a message shows "Read" only if the
   *  brand read it in its own conversation (never guessed). */
  const brandRead = ref<Record<number, number>>({})
  const hasMoreBefore = ref(false)
  const typingName = ref<string | null>(null)
  const loadError = ref(false)

  let typingTimer: ReturnType<typeof setTimeout> | undefined
  let lastReadSent = 0
  let lastTypingSent = 0

  function markBrandRead(conversationId: number, lastReadId: number | null | undefined) {
    if (lastReadId === null || lastReadId === undefined) return
    if ((brandRead.value[conversationId] ?? 0) >= lastReadId) return
    brandRead.value = { ...brandRead.value, [conversationId]: lastReadId }
  }

  function apply(res: ThreadResponse) {
    messages.value = mergeMessages(messages.value, res.messages)
    for (const [conversationId, lastReadId] of Object.entries(res.brand_read ?? {})) {
      markBrandRead(Number(conversationId), lastReadId)
    }
  }

  function isReadByBrand(m: PlayerMessage): boolean {
    return m.id !== null && m.conversation_id !== null && (brandRead.value[m.conversation_id] ?? 0) >= m.id
  }

  async function load() {
    try {
      const res = await api<ThreadResponse>('/api/chat/conversation')
      apply(res)
      hasMoreBefore.value = res.has_more_before
      loadError.value = false
    } catch {
      loadError.value = true
    }
  }

  /**
   * Fetch anything we may have missed (after a reconnect, or on the timer
   * when realtime is off). Asks a little further back than the last id we
   * have, so a message saved a moment "out of order" is not skipped;
   * duplicates are merged away.
   */
  async function sync() {
    const last = lastServerId(messages.value)
    if (last === null) return load()
    try {
      apply(await api<ThreadResponse>(`/api/chat/conversation?after_id=${Math.max(0, last - 50)}`))
    } catch {
      // next sync will try again
    }
  }

  async function loadOlder() {
    const first = messages.value.find((m) => m.id !== null)?.id
    if (!first) return
    const res = await api<ThreadResponse>(`/api/chat/conversation?before_id=${first}`)
    messages.value = mergeMessages(res.messages, messages.value)
    hasMoreBefore.value = res.has_more_before
  }

  async function post(local: PlayerMessage) {
    try {
      const res = await api<{ message: PlayerMessage }>('/api/chat/messages', {
        method: 'POST',
        body: { body: local.body, client_message_id: local.client_message_id },
      })
      messages.value = mergeMessages(messages.value, [res.message])
    } catch (e) {
      const status = statusOf(e)
      const errorKey: LabelKey = status === 429 ? 'rateLimited' : status === 422 ? 'tooLong' : 'failed'
      messages.value = mergeMessages(messages.value, [{ ...local, pending: false, failed: true, errorKey }])
    }
  }

  async function send(body: string) {
    const text = body.trim()
    if (!text) return
    const local: PlayerMessage = {
      id: null,
      conversation_id: null,
      sender: 'user',
      sender_name: me.name,
      body: text,
      created_at: new Date().toISOString(),
      client_message_id: newClientId(),
      pending: true,
    }
    messages.value = mergeMessages(messages.value, [local])
    await post(local)
  }

  /** Photos waiting to be (re)sent, by client id (kept only in this page). */
  const photoFiles = new Map<string, File>()

  async function postPhoto(local: PlayerMessage, file: File) {
    const form = new FormData()
    form.append('image', file)
    form.append('client_message_id', local.client_message_id as string)
    try {
      const res = await api<{ message: PlayerMessage }>('/api/chat/attachments', { method: 'POST', body: form })
      photoFiles.delete(local.client_message_id as string)
      if (local.localPreview) URL.revokeObjectURL(local.localPreview)
      messages.value = mergeMessages(messages.value, [res.message])
    } catch (e) {
      const status = statusOf(e)
      const errorKey: LabelKey = status === 429 ? 'rateLimited' : status === 422 ? 'photoRejected' : 'failed'
      messages.value = mergeMessages(messages.value, [{ ...local, pending: false, failed: true, errorKey }])
    }
  }

  /** Phase 6: send a receipt photo (same safe-resend rule as text). */
  async function sendPhoto(file: File) {
    const local: PlayerMessage = {
      id: null,
      conversation_id: null,
      sender: 'user',
      sender_name: me.name,
      body: '📷',
      created_at: new Date().toISOString(),
      client_message_id: newClientId(),
      pending: true,
      localPreview: URL.createObjectURL(file),
    }
    if (!PHOTO_TYPES.includes(file.type) || file.size > PHOTO_MAX_BYTES) {
      messages.value = mergeMessages(messages.value, [{ ...local, pending: false, failed: true, errorKey: 'photoRejected' }])
      return
    }
    photoFiles.set(local.client_message_id as string, file)
    messages.value = mergeMessages(messages.value, [local])
    await postPhoto(local, file)
  }

  /** Resend a failed message with the SAME client id - never a duplicate. */
  async function retry(m: PlayerMessage) {
    const again = { ...m, pending: true, failed: false, errorKey: undefined }
    const file = m.client_message_id ? photoFiles.get(m.client_message_id) : undefined
    if (m.localPreview && !file) return // a photo that was refused: pick it again instead
    messages.value = mergeMessages(messages.value, [again])
    await (file ? postPhoto(again, file) : post(again))
  }

  /** Tell the brand we have seen their latest message (read receipt). */
  async function markRead() {
    const latestBrand = [...messages.value].reverse().find((m) => m.sender === 'brand' && m.id !== null)?.id
    if (!latestBrand || latestBrand <= lastReadSent) return
    if (typeof document !== 'undefined' && document.visibilityState !== 'visible') return
    lastReadSent = latestBrand
    try {
      await api('/api/chat/read', { method: 'POST', body: { message_id: latestBrand } })
    } catch {
      lastReadSent = 0
    }
  }

  /** Called while the player types; sends at most one signal per 2.5 s. */
  function typing() {
    const now = Date.now()
    if (now - lastTypingSent < 2500) return
    lastTypingSent = now
    api('/api/chat/typing', { method: 'POST' }).catch(() => {})
  }

  /** Realtime handlers (payload `data` of each event). */
  const realtimeHandlers = {
    'message.created': (m: PlayerMessage) => {
      messages.value = mergeMessages(messages.value, [m])
      if (m.sender === 'brand') typingName.value = null
    },
    'message.read': (d: { conversation_id: number; reader: string; last_read_message_id: number }) => {
      if (d.reader === 'brand') markBrandRead(d.conversation_id, d.last_read_message_id)
    },
    'chat.typing': (d: { who: string; name: string }) => {
      if (d.who !== 'brand') return
      // Shown only because someone really is typing; disappears 4 s after
      // the last real signal (never a fake indicator).
      typingName.value = d.name
      clearTimeout(typingTimer)
      typingTimer = setTimeout(() => (typingName.value = null), 4000)
    },
  }

  return { messages, isReadByBrand, hasMoreBefore, typingName, loadError, load, sync, loadOlder, send, sendPhoto, retry, markRead, typing, realtimeHandlers }
}
