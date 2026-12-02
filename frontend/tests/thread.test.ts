// Merging chat messages from several sources without duplicates or gaps.
import { describe, expect, it } from 'vitest'
import { lastServerId, mergeMessages, waitingLevel, waitingMinutes, withDividers } from '../app/utils/thread'

type M = { id: number | null; conversation_id: number | null; client_message_id?: string | null; body: string; created_at?: string; pending?: boolean; failed?: boolean }
const msg = (id: number | null, body: string, extra: Partial<M> = {}): M => ({ id, conversation_id: 1, body, ...extra })

describe('mergeMessages', () => {
  it('orders by server id and removes duplicates (realtime + replay of the same message)', () => {
    const merged = mergeMessages([msg(2, 'b'), msg(1, 'a')], [msg(2, 'b'), msg(3, 'c')])
    expect(merged.map((m) => m.id)).toEqual([1, 2, 3])
  })

  it('replaces our pending message with the server copy (same client id)', () => {
    const pending = msg(null, 'hi', { client_message_id: 'abc', pending: true })
    const merged = mergeMessages([msg(1, 'a'), pending], [msg(5, 'hi', { client_message_id: 'abc' })])
    expect(merged).toHaveLength(2)
    expect(merged[1]).toMatchObject({ id: 5, body: 'hi' })
    expect(merged.some((m) => m.pending)).toBe(false)
  })

  it('handles the realtime copy arriving BEFORE the send response', () => {
    const pending = msg(null, 'hi', { client_message_id: 'abc', pending: true })
    const afterRealtime = mergeMessages([pending], [msg(7, 'hi', { client_message_id: 'abc' })])
    const afterResponse = mergeMessages(afterRealtime, [msg(7, 'hi', { client_message_id: 'abc' })])
    expect(afterResponse.map((m) => m.id)).toEqual([7])
  })

  it('keeps unsent messages at the end, and a retry replaces the failed copy', () => {
    const failed = msg(null, 'x', { client_message_id: 'k1', failed: true })
    const retrying = msg(null, 'x', { client_message_id: 'k1', pending: true })
    const merged = mergeMessages([msg(1, 'a'), failed], [retrying])
    expect(merged).toHaveLength(2)
    expect(merged[1]).toMatchObject({ pending: true })
  })

  it('finds the last server id for reconnect replay', () => {
    expect(lastServerId([msg(3, 'a'), msg(9, 'b'), msg(null, 'c')])).toBe(9)
    expect(lastServerId([])).toBeNull()
  })
})

describe('withDividers', () => {
  it('adds a divider where a new conversation starts', () => {
    const rows = withDividers([
      msg(1, 'a', { conversation_id: 10 }),
      msg(2, 'b', { conversation_id: 10 }),
      msg(3, 'c', { conversation_id: 11, created_at: '2026-12-02T10:00:00Z' }),
    ])
    expect(rows.map((r) => r.kind)).toEqual(['message', 'message', 'divider', 'message'])
  })

  it('does not add a divider for our own message before the server assigned a conversation', () => {
    const rows = withDividers([msg(1, 'a', { conversation_id: 10 }), msg(null, 'b', { conversation_id: null, client_message_id: 'x' })])
    expect(rows.map((r) => r.kind)).toEqual(['message', 'message'])
  })
})

describe('waiting colours for staff (internal only)', () => {
  const now = Date.parse('2026-12-02T10:10:00Z')
  it.each([
    [null, 'none'],
    ['2026-12-02T10:09:30Z', 'normal'],
    ['2026-12-02T10:08:00Z', 'amber'],
    ['2026-12-02T10:05:00Z', 'red'],
  ])('waiting since %s -> %s', (since, level) => {
    expect(waitingLevel(waitingMinutes(since as string | null, now))).toBe(level)
  })
})
