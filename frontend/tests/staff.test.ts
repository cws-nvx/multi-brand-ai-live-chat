import { describe, expect, it } from 'vitest'
import { flagLabel, receiptFieldText, replyHint, routeLabel, splitQueue, summaryLines, tabOf, waitingForStaff } from '../app/utils/staff'

describe('staff queue tabs (R2-08)', () => {
  const queue = [
    { id: 1, status: 'handed_off', waiting_since: '2026-12-02T10:00:00Z' },
    { id: 2, status: 'open', waiting_since: null },
    { id: 3, status: 'ai_answering', waiting_since: '2026-12-02T10:01:00Z' },
    { id: 4, status: 'handed_off', waiting_since: null },
  ]

  it('puts handed-off chats under "Waiting for staff" and the rest under the assistant', () => {
    const { waiting, assistant } = splitQueue(queue)
    expect(waiting.map((c) => c.id)).toEqual([1, 4])
    expect(assistant.map((c) => c.id)).toEqual([2, 3])
    expect(tabOf({ status: 'ai_answering' })).toBe('assistant')
  })

  it('counts only players waiting for staff (not chats the assistant is answering)', () => {
    expect(waitingForStaff(queue).map((c) => c.id)).toEqual([1])
  })
})

describe('labels and hints', () => {
  it('names the flags in plain words', () => {
    expect(flagLabel('asked_for_person')).toBe('Asked for a person')
    expect(flagLabel('suspicious')).toBe('Suspicious messages')
    expect(flagLabel('possible_underage')).toBe('Possible under-age')
    expect(flagLabel('unknown_flag')).toBe('unknown_flag')
  })

  it('shows the reply hint only when the player asked for a person (P3-02)', () => {
    expect(replyHint(['asked_for_person'], 'ACME')).toBe('This player asked for a person — you may introduce yourself as the ACME team.')
    expect(replyHint(['suspicious'], 'ACME')).toBeNull()
    expect(replyHint(undefined, 'ACME')).toBeNull()
  })

  it('explains each route', () => {
    expect(routeLabel('shortcut')).toBe('Instant answer')
    expect(routeLabel('dropped')).toBe('Dropped (staff replied first)')
  })

  it('splits the summary into its two lines', () => {
    expect(summaryLines('Money dispute · MS · ACME\n"pulangkan duit" · last withdrawal RM300.00 under review'))
      .toEqual(['Money dispute · MS · ACME', '"pulangkan duit" · last withdrawal RM300.00 under review'])
    expect(summaryLines(null)).toEqual([])
  })
})

describe('receiptFieldText (phase 6)', () => {
  it('shows amounts with the brand currency, and never guesses', () => {
    expect(receiptFieldText({ state: 'ok', minor: 125000, currency: 'MYR' }, 'amount')).toBe('RM1,250.00')
    expect(receiptFieldText({ state: 'ok', minor: 8000, currency: 'SGD' }, 'amount')).toBe('S$80.00')
    expect(receiptFieldText({ state: 'ok', minor: 8000, currency: null }, 'amount')).toBe('80.00 (currency not shown)')
    expect(receiptFieldText({ state: 'unclear', minor: null }, 'amount')).toBe('unclear')
    expect(receiptFieldText({ state: 'missing' })).toBe('not found')
    expect(receiptFieldText(null)).toBe('not found')
    expect(receiptFieldText({ state: 'ok', value: '2026-12-01' })).toBe('2026-12-01')
  })
})
