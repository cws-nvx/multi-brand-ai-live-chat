/**
 * Pure helpers for chat message lists (player and staff pages).
 *
 * Messages can arrive from several places at once: the initial load, the
 * realtime connection, a reconnect replay, and our own send. These helpers
 * merge them into ONE ordered list without duplicates (decisions P2-06, P2-07).
 */

export interface ThreadItem {
  id: number | null // null while our own message is still being sent
  conversation_id: number | null
  client_message_id?: string | null
  created_at?: string | null
  pending?: boolean
  failed?: boolean
}

/**
 * Merge incoming messages into the current list.
 * - same server id -> keep one (the newest copy wins);
 * - a pending local message is replaced by the server copy with the same
 *   client_message_id;
 * - result is ordered by server id; unsent local messages stay at the end.
 */
export function mergeMessages<T extends ThreadItem>(existing: T[], incoming: T[]): T[] {
  const byId = new Map<number, T>()
  const pending: T[] = []

  const add = (m: T) => {
    if (m.id === null) {
      pending.push(m)
      return
    }
    byId.set(m.id, m)
  }

  existing.forEach(add)
  incoming.forEach(add)

  const confirmedClientIds = new Set(
    [...byId.values()].map((m) => m.client_message_id).filter((v): v is string => !!v),
  )

  const stillPending = pending.filter((m) => !m.client_message_id || !confirmedClientIds.has(m.client_message_id))
  // Keep only the latest local copy per client id (a retry replaces the failed one).
  const uniquePending = [...new Map(stillPending.map((m) => [m.client_message_id ?? Symbol(), m])).values()]

  return [...[...byId.values()].sort((a, b) => (a.id as number) - (b.id as number)), ...uniquePending]
}

/** Highest server id in the list (for reconnect replay), or null. */
export function lastServerId(list: ThreadItem[]): number | null {
  let max: number | null = null
  for (const m of list) {
    if (m.id !== null && (max === null || m.id > max)) max = m.id
  }
  return max
}

export type ThreadRow<T> =
  | { kind: 'divider'; key: string; conversationId: number | null; date: string | null }
  | { kind: 'message'; key: string; message: T }

/**
 * Insert a divider wherever a new conversation starts (P2-03: one continuous
 * thread for the player, with "New conversation" markers).
 */
export function withDividers<T extends ThreadItem>(list: T[]): ThreadRow<T>[] {
  const rows: ThreadRow<T>[] = []
  let previous: number | null | undefined

  list.forEach((m, index) => {
    const conversationId = m.conversation_id
    if (index > 0 && conversationId !== null && previous !== null && previous !== undefined && conversationId !== previous) {
      rows.push({ kind: 'divider', key: `d-${conversationId}`, conversationId, date: m.created_at ?? null })
    }
    if (conversationId !== null) previous = conversationId
    rows.push({ kind: 'message', key: m.id !== null ? `m-${m.id}` : `p-${m.client_message_id}`, message: m })
  })

  return rows
}

/** Minutes a player has been waiting (for staff colours), or null. */
export function waitingMinutes(waitingSince: string | null | undefined, now: number): number | null {
  if (!waitingSince) return null
  const since = Date.parse(waitingSince)
  if (Number.isNaN(since)) return null
  return Math.max(0, Math.floor((now - since) / 60000))
}

/** Staff colour for a waiting player: internal only, never shown to the player (P2-13). */
export function waitingLevel(minutes: number | null): 'none' | 'normal' | 'amber' | 'red' {
  if (minutes === null) return 'none'
  if (minutes >= 5) return 'red'
  if (minutes >= 2) return 'amber'
  return 'normal'
}

/**
 * A message already shown, sent again with new details (staff: a photo's
 * reading arrives a few seconds after the photo). Swaps in the newer copy in
 * the same place; adds nothing if that message is not on screen.
 */
export function replaceShown<T extends ThreadItem>(existing: T[], updated: T): T[] {
  const i = existing.findIndex((m) => m.id !== null && m.id === updated.id && m.conversation_id === updated.conversation_id)
  if (i === -1) return existing
  const out = existing.slice()
  out[i] = updated
  return out
}
