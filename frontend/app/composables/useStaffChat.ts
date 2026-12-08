import type { ThreadItem } from '../utils/thread'

/** A message as staff see it: the full truth (decision P2-02). */
export interface StaffMessage extends ThreadItem {
  sender_type: 'user' | 'staff' | 'ai'
  sender_user_id: number | null
  sender_name: string | null
  kind: string
  body: string
  /** Phase 6: a receipt photo and what the LOCAL reader found (staff only). */
  image?: ReceiptForStaff | null
}

export interface ReceiptField { state: 'ok' | 'unclear' | 'missing'; minor?: number | null; currency?: string | null; value?: string | null }

export interface ReceiptForStaff {
  id: number
  reading_status: 'pending' | 'read' | 'not_receipt' | 'unavailable'
  summary: string | null
  fields: { status: string; amount: ReceiptField; date: ReceiptField; reference: ReceiptField } | null
  match: { result: 'match' | 'possible_match' | 'no_match' | 'cannot_check'; text: string } | null
}

export interface StaffConversation {
  id: number
  status: string
  priority: number
  player: { id: number; name: string; preferred_language: string | null }
  assigned_staff: { id: number; name: string } | null
  handoff_reason: string | null
  handoff_reason_label?: string | null
  handoff_summary: string | null
  flags?: string[]
  waiting_since: string | null
  last_message_at: string | null
  last_message: { id: number; sender_type: string; preview: string } | null
  unread_count: number
  staff_last_read_message_id: number | null
  user_last_read_message_id: number | null
  closed_at: string | null
}

export interface StaffDetail {
  conversation: StaffConversation
  messages: StaffMessage[]
  timeline: { id: number; type: string; actor_type: string; actor_name: string | null; created_at: string }[]
  earlier_conversations: { id: number; status: string; created_at: string; closed_at: string | null }[]
  persona: { name: string | null; tone: string | null }
  ai_enabled?: boolean
  turns?: StaffTurn[]
}

/** How the assistant handled one turn (R2-09) - staff only. */
export interface StaffTurn {
  id: number
  first_message_id: number
  last_message_id: number
  language: string
  route: string
  reason: string | null
  reason_label: string | null
  tools: string[]
  guard_blocked: boolean
  guard_problems: string[]
  handed_off: boolean
  model: string | null
  tokens_in: number
  tokens_out: number
  cost_usd: number
  duration_ms: number
  created_at: string
}

/** The brand's automatic-answers switch (P3-08). */
export interface AiSetting {
  enabled: boolean
  persona_name: string
  spent_usd: number
  cap_usd: number | null
  changes: { id: number; enabled: boolean; actor_type: string; actor_name: string | null; reason: string | null; created_at: string }[]
}

function newClientId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  const b = crypto.getRandomValues(new Uint8Array(16))
  b[6] = (b[6]! & 0x0f) | 0x40
  b[8] = (b[8]! & 0x3f) | 0x80
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}

/** Staff inbox state: queue, open chat, replies, close, alerts (P2-03, P2-13). */
export function useStaffChat(brandId: string, me: { id: number; name: string }) {
  const api = useApi(brandId, 'staff')
  const queue = ref<StaffConversation[]>([])
  const selectedId = ref<number | null>(null)
  const detail = ref<StaffDetail | null>(null)
  const playerTyping = ref<Record<number, string>>({})
  const sendError = ref<string | null>(null)
  const typingTimers: Record<number, ReturnType<typeof setTimeout>> = {}
  let lastTypingSent = 0
  const onAlert = ref<((c: StaffConversation, reason: 'new' | 'message' | 'handoff') => void) | null>(null)
  const aiSetting = ref<AiSetting | null>(null)
  const aiError = ref<string | null>(null)

  async function loadAiSetting() {
    aiSetting.value = await api<AiSetting>('/api/staff/ai-setting')
  }

  /** Switch automatic answers on/off; the server logs who and why. */
  async function setAi(enabled: boolean, reason: string | null) {
    aiError.value = null
    try {
      aiSetting.value = await api<AiSetting>('/api/staff/ai-setting', { method: 'POST', body: { enabled, reason } })
    } catch (e) {
      const data = (e as { data?: { message?: string } & Partial<AiSetting> })?.data
      aiError.value = data?.message ?? 'Could not change the setting. Please try again.'
      if (data && typeof data.enabled === 'boolean') aiSetting.value = data as AiSetting
    }
  }

  function upsertQueue(c: StaffConversation) {
    const list = queue.value.filter((x) => x.id !== c.id)
    if (c.status !== 'closed') list.push(c)
    // Same order as the server: priority, longest waiting, latest activity.
    list.sort((a, b) =>
      b.priority - a.priority
      || (a.waiting_since ? 0 : 1) - (b.waiting_since ? 0 : 1)
      || (a.waiting_since && b.waiting_since ? Date.parse(a.waiting_since) - Date.parse(b.waiting_since) : 0)
      || Date.parse(b.last_message_at ?? '0') - Date.parse(a.last_message_at ?? '0'))
    queue.value = list
  }

  async function loadQueue() {
    queue.value = (await api<{ data: StaffConversation[] }>('/api/staff/conversations')).data
  }

  async function open(id: number) {
    selectedId.value = id
    sendError.value = null
    try {
      detail.value = await api<StaffDetail>(`/api/staff/conversations/${id}`)
    } catch (e) {
      // An ended login (401) already starts the page again; anything else is shown.
      if (!isUnauthorized(e)) sendError.value = 'Could not open this chat. Please try again.'
      return
    }
    await markRead()
  }

  async function markRead() {
    const d = detail.value
    if (!d || d.conversation.status === 'closed') return
    const latestUser = [...d.messages].reverse().find((m) => m.sender_type === 'user' && m.id !== null)?.id
    if (!latestUser || (d.conversation.staff_last_read_message_id ?? 0) >= latestUser) return
    if (typeof document !== 'undefined' && document.visibilityState !== 'visible') return
    d.conversation.staff_last_read_message_id = latestUser
    await api(`/api/staff/conversations/${d.conversation.id}/read`, { method: 'POST', body: { message_id: latestUser } }).catch(() => {})
  }

  async function send(body: string) {
    const d = detail.value
    const text = body.trim()
    if (!d || !text) return
    sendError.value = null
    const local: StaffMessage = {
      id: null, conversation_id: d.conversation.id, sender_type: 'staff', sender_user_id: me.id, sender_name: me.name,
      kind: 'text', body: text, created_at: new Date().toISOString(), client_message_id: newClientId(), pending: true,
    }
    d.messages = mergeMessages(d.messages, [local])
    try {
      const res = await api<{ message: StaffMessage }>(`/api/staff/conversations/${d.conversation.id}/messages`, {
        method: 'POST', body: { body: text, client_message_id: local.client_message_id },
      })
      d.messages = mergeMessages(d.messages, [res.message])
    } catch (e) {
      const status = (e as { statusCode?: number })?.statusCode
      sendError.value = status === 409 ? 'This conversation is closed.' : 'Reply not sent. Please try again.'
      d.messages = d.messages.filter((m) => m !== local && m.client_message_id !== local.client_message_id)
    }
  }

  async function close() {
    const d = detail.value
    if (!d) return
    const res = await api<{ conversation: StaffConversation }>(`/api/staff/conversations/${d.conversation.id}/close`, { method: 'POST' })
    upsertQueue(res.conversation)
    await open(d.conversation.id)
  }

  /** Real typing signal to the player (shown as the persona). Max one per 2.5 s. */
  function typing() {
    const d = detail.value
    if (!d || d.conversation.status === 'closed') return
    const now = Date.now()
    if (now - lastTypingSent < 2500) return
    lastTypingSent = now
    api(`/api/staff/conversations/${d.conversation.id}/typing`, { method: 'POST' }).catch(() => {})
  }

  async function sync() {
    await loadQueue().catch(() => {})
    if (selectedId.value !== null) {
      const id = selectedId.value
      const fresh = await api<StaffDetail>(`/api/staff/conversations/${id}`).catch(() => null)
      if (fresh && selectedId.value === id) {
        fresh.messages = mergeMessages(detail.value?.conversation.id === id ? detail.value.messages : [], fresh.messages)
        detail.value = fresh
        await markRead()
      }
    }
  }

  const realtimeHandlers = {
    'message.created': (m: StaffMessage) => {
      const d = detail.value
      if (d && d.conversation.id === m.conversation_id) {
        d.messages = mergeMessages(d.messages, [m])
        if (m.sender_type === 'user') {
          delete playerTyping.value[m.conversation_id as number]
          markRead()
        }
      }
    },
    // A photo's reading is ready (a few seconds after the photo): update it in place.
    'message.updated': (m: StaffMessage) => {
      const d = detail.value
      if (d && d.conversation.id === m.conversation_id) d.messages = replaceShown(d.messages, m)
    },
    'conversation.updated': (c: StaffConversation) => {
      const before = queue.value.find((x) => x.id === c.id)
      upsertQueue(c)
      if (detail.value && detail.value.conversation.id === c.id) detail.value.conversation = { ...detail.value.conversation, ...c }
      const playerWroteSomethingNew = c.last_message?.sender_type === 'user' && c.last_message.id !== before?.last_message?.id
      // Alert only when a player who is ALREADY with staff writes again. A
      // chat that just came to staff alerts through 'ai.handoff.triggered';
      // the assistant's own chats never beep.
      if (c.status === 'handed_off' && before?.status === 'handed_off' && playerWroteSomethingNew) onAlert.value?.(c, 'message')
    },
    'ai.handoff.triggered': async (h: { conversation_id: number }) => {
      let c = queue.value.find((x) => x.id === h.conversation_id)
      if (!c) {
        await loadQueue().catch(() => {})
        c = queue.value.find((x) => x.id === h.conversation_id)
      }
      if (c) onAlert.value?.(c, 'handoff')
      if (detail.value?.conversation.id === h.conversation_id) sync()
    },
    'message.read': (d: { conversation_id: number; reader: string; last_read_message_id: number }) => {
      if (d.reader !== 'user') return
      const q = queue.value.find((x) => x.id === d.conversation_id)
      if (q) q.user_last_read_message_id = d.last_read_message_id
      if (detail.value?.conversation.id === d.conversation_id) detail.value.conversation.user_last_read_message_id = d.last_read_message_id
    },
    'chat.typing': (d: { conversation_id: number; who: string; name: string }) => {
      if (d.who !== 'user') return
      playerTyping.value = { ...playerTyping.value, [d.conversation_id]: d.name }
      clearTimeout(typingTimers[d.conversation_id])
      typingTimers[d.conversation_id] = setTimeout(() => {
        const next = { ...playerTyping.value }
        delete next[d.conversation_id]
        playerTyping.value = next
      }, 4000)
    },
  }

  return { queue, selectedId, detail, playerTyping, sendError, onAlert, aiSetting, aiError, loadAiSetting, setAi, loadQueue, open, send, close, typing, sync, markRead, realtimeHandlers }
}
