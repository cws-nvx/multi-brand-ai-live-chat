// Player page labels: complete in all three languages, and free of banned words.
import { describe, expect, it } from 'vitest'
import { isLang, t } from '../app/utils/i18n'

const keys = ['placeholder', 'send', 'sending', 'failed', 'newConversation', 'earlier', 'typing', 'read', 'sent', 'connected', 'reconnecting', 'liveOff', 'logout', 'empty', 'tooLong', 'rateLimited', 'loadFailed'] as const

describe('player labels', () => {
  it.each(['en', 'ms', 'zh'] as const)('has every label in %s', (lang) => {
    for (const key of keys) {
      expect(t(lang, key, { name: 'Aina' }).trim(), `${lang}.${key}`).not.toBe('')
    }
  })

  it('fills placeholders', () => {
    expect(t('en', 'typing', { name: 'Aina' })).toBe('Aina is typing…')
    expect(t('zh', 'empty', { name: 'Daniel' })).toContain('Daniel')
  })

  it.each(['en', 'ms', 'zh'] as const)('never uses AI / bot / agent / transfer words in %s', (lang) => {
    const all = keys.map((k) => t(lang, k, { name: 'X' })).join(' ').toLowerCase()
    expect(all).not.toMatch(/\b(ai|bot|robot|agent|ejen|transfer|pindah)\b|机器人|人工智能|代理|转账|转接/)
  })

  it('recognises supported languages only', () => {
    expect(isLang('ms')).toBe(true)
    expect(isLang('fr')).toBe(false)
    expect(isLang(null)).toBe(false)
  })
})
