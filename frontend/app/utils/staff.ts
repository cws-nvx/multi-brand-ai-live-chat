/**
 * Pure helpers for the staff page (phase 3: R2-07, R2-08, R2-09, P3-02).
 * Staff page only - nothing here is ever shown to a player.
 */

export type StaffTab = 'waiting' | 'assistant'

interface QueueLike {
  status: string
  waiting_since?: string | null
}

/**
 * R2-08: two lists. "Waiting for staff" = chats handed to staff (including
 * ones staff are already handling); "Handled by <persona>" = chats the
 * assistant is answering.
 */
export function tabOf(c: QueueLike): StaffTab {
  return c.status === 'handed_off' ? 'waiting' : 'assistant'
}

export function splitQueue<T extends QueueLike>(queue: T[]): Record<StaffTab, T[]> {
  return {
    waiting: queue.filter((c) => tabOf(c) === 'waiting'),
    assistant: queue.filter((c) => tabOf(c) === 'assistant'),
  }
}

/** Players waiting for a staff reply (tab title counter and alerts): handed-off chats only. */
export function waitingForStaff<T extends QueueLike>(queue: T[]): T[] {
  return queue.filter((c) => c.status === 'handed_off' && !!c.waiting_since)
}

/** Staff-facing names of the chat flags (R2-07, R2-06). */
export const FLAG_LABELS: Record<string, string> = {
  asked_for_person: 'Asked for a person',
  suspicious: 'Suspicious messages',
  shared_sensitive: 'Shared sensitive details',
  possible_underage: 'Possible under-age',
}

export function flagLabel(flag: string): string {
  return FLAG_LABELS[flag] ?? flag
}

/** P3-02: hint in the reply box when the player asked for a person. */
export function replyHint(flags: string[] | undefined, brandName: string): string | null {
  return flags?.includes('asked_for_person')
    ? `This player asked for a person — you may introduce yourself as the ${brandName} team.`
    : null
}

/** How a turn was handled, in plain words (R2-09 turn record). */
export const ROUTE_LABELS: Record<string, string> = {
  shortcut: 'Instant answer',
  fixed_reply: 'Fixed reply',
  model: 'Assistant answer',
  handoff: 'Sent to staff',
  no_reply: 'No reply needed',
  reassurance: 'Reassurance while waiting',
  dropped: 'Dropped (staff replied first)',
}

export function routeLabel(route: string): string {
  return ROUTE_LABELS[route] ?? route
}

/** Timeline entries, including the phase 3 ones. */
export const TIMELINE_LABELS: Record<string, string> = {
  created: 'Chat started',
  taken_over: 'Taken over',
  closed: 'Closed',
  auto_closed: 'Auto-closed (player silent)',
  handoff: 'Sent to staff',
  priority_raised: 'Priority raised',
  secret_hidden: 'Sensitive details hidden',
  ai_reply_dropped: 'Automatic answer dropped (staff replied first)',
}

/** The two summary lines (line 1 reason · language · brand, line 2 message · fact). */
export function summaryLines(summary: string | null | undefined): string[] {
  return (summary ?? '').split('\n').map((l) => l.trim()).filter(Boolean).slice(0, 2)
}

/** Phase 6: one field of a receipt reading, as staff see it ("unclear" is never guessed). */
export function receiptFieldText(
  field: { state: string; minor?: number | null; currency?: string | null; value?: string | null } | null | undefined,
  kind: 'amount' | 'text' = 'text',
): string {
  if (!field || field.state === 'missing') return 'not found'
  if (field.state !== 'ok') return 'unclear'
  if (kind === 'amount' && typeof field.minor === 'number') {
    const symbol = field.currency === 'SGD' ? 'S$' : field.currency === 'MYR' ? 'RM' : ''
    const value = (field.minor / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    return symbol ? `${symbol}${value}` : `${value} (currency not shown)`
  }
  return field.value ?? 'unclear'
}
