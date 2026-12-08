// Logging in, out and switching (found by the 9-case cross test, 2026-12-07):
// an ended login must never leave a page that looks logged in, a login changed
// in another tab must not be used silently by an old tab, and the brand page
// must always let a player log in.
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  endLogin, getToken, homeView, isUnauthorized, loginChangedElsewhere, loginNoticeText,
  setLoginNotice, setToken, takeLoginNotice,
} from '../app/utils/session'
import { useApi } from '../app/composables/useApi'

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  window.localStorage.clear()
  window.sessionStorage.clear()
})

describe('an ended login (401)', () => {
  it('forgets only that brand and role, leaves a notice, and starts the page again', () => {
    setToken('acme', 'staff', 's-old')
    setToken('acme', 'player', 'p')
    setToken('orbit', 'staff', 'o')
    const reload = vi.fn()

    endLogin('acme', 'staff', reload)

    expect(getToken('acme', 'staff')).toBeNull()
    expect(getToken('acme', 'player')).toBe('p')
    expect(getToken('orbit', 'staff')).toBe('o')
    expect(reload).toHaveBeenCalledTimes(1)
    expect(takeLoginNotice('acme', 'staff')).toBe('ended')
  })

  it('recognises a 401 however the request library reports it', () => {
    expect(isUnauthorized({ statusCode: 401 })).toBe(true)
    expect(isUnauthorized({ response: { status: 401 } })).toBe(true)
    expect(isUnauthorized({ statusCode: 403 })).toBe(false)
    expect(isUnauthorized(new Error('network'))).toBe(false)
    expect(isUnauthorized(null)).toBe(false)
  })
})

describe('the API helper', () => {
  function stubFetch(status: number) {
    vi.stubGlobal('useRuntimeConfig', () => ({ public: { apiBase: 'http://localhost:8000' } }))
    vi.stubGlobal('$fetch', vi.fn(async (_path: string, opts: { onResponseError?: (c: { response: { status: number } }) => void }) => {
      opts.onResponseError?.({ response: { status } })
      throw Object.assign(new Error(`HTTP ${status}`), { statusCode: status })
    }))
  }

  it('ends the login when the server answers 401 to a logged-in request', async () => {
    setToken('acme', 'staff', 'expired')
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
    stubFetch(401)

    await expect(useApi('acme', 'staff')('/api/staff/conversations/1')).rejects.toThrow()

    expect(getToken('acme', 'staff')).toBeNull()
    expect(takeLoginNotice('acme', 'staff')).toBe('ended')
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('does nothing special for other errors, or when nobody was logged in', async () => {
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
    setToken('acme', 'player', 'p')
    stubFetch(500)
    await expect(useApi('acme', 'player')('/api/chat/conversation')).rejects.toThrow()
    expect(getToken('acme', 'player')).toBe('p')

    window.localStorage.clear()
    stubFetch(401)
    await expect(useApi('acme', 'player')('/api/me')).rejects.toThrow()

    expect(reload).not.toHaveBeenCalled()
    expect(takeLoginNotice('acme', 'player')).toBeNull()
  })
})

describe('login notices', () => {
  it('are shown once, per brand and role', () => {
    setLoginNotice('acme', 'player', 'changed')

    expect(takeLoginNotice('orbit', 'player')).toBeNull()
    expect(takeLoginNotice('acme', 'staff')).toBeNull()
    expect(takeLoginNotice('acme', 'player')).toBe('changed')
    expect(takeLoginNotice('acme', 'player')).toBeNull()
  })

  it('ignore anything that is not a known notice', () => {
    window.sessionStorage.setItem('chat.notice.acme.player', '<b>hi</b>')
    expect(takeLoginNotice('acme', 'player')).toBeNull()
  })

  it('say plainly what happened', () => {
    expect(loginNoticeText('ended')).toBe('Your login has ended. Please log in again.')
    expect(loginNoticeText('changed')).toBe('You logged in or out in another tab, so this page was refreshed.')
  })

  it('do not crash when the browser blocks storage', () => {
    vi.spyOn(window, 'sessionStorage', 'get').mockImplementation(() => { throw new Error('SecurityError') })
    expect(() => setLoginNotice('acme', 'player', 'ended')).not.toThrow()
    expect(takeLoginNotice('acme', 'player')).toBeNull()
  })
})

describe('a login changed in another tab', () => {
  const key = 'chat.token.acme.staff'

  it('is noticed when this page\'s own login is removed or replaced', () => {
    expect(loginChangedElsewhere({ key, newValue: null }, 'acme', 'staff', 'mine')).toBe(true)
    expect(loginChangedElsewhere({ key, newValue: 'someone-else' }, 'acme', 'staff', 'mine')).toBe(true)
    expect(loginChangedElsewhere({ key, newValue: 'new-login' }, 'acme', 'staff', null)).toBe(true)
  })

  it('is ignored for other brands, other roles, or no real change', () => {
    expect(loginChangedElsewhere({ key: 'chat.token.orbit.staff', newValue: null }, 'acme', 'staff', 'mine')).toBe(false)
    expect(loginChangedElsewhere({ key: 'chat.token.acme.player', newValue: null }, 'acme', 'staff', 'mine')).toBe(false)
    expect(loginChangedElsewhere({ key, newValue: 'mine' }, 'acme', 'staff', 'mine')).toBe(false)
    expect(loginChangedElsewhere({ key: 'something.else', newValue: 'x' }, 'acme', 'staff', 'mine')).toBe(false)
  })

  it('is noticed when another tab clears all storage', () => {
    // A cleared storage sends key = null; compare with what is stored now.
    expect(loginChangedElsewhere({ key: null, newValue: null }, 'acme', 'staff', 'mine')).toBe(true)
    setToken('acme', 'staff', 'mine')
    expect(loginChangedElsewhere({ key: null, newValue: null }, 'acme', 'staff', 'mine')).toBe(false)
  })
})

describe('the brand page', () => {
  it('shows the chat to a logged-in player', () => {
    expect(homeView({ player: true, staff: false, demo: true })).toBe('chat')
    expect(homeView({ player: true, staff: true, demo: true })).toBe('chat')
  })

  it('still lets a player log in while staff are logged in (case 8)', () => {
    expect(homeView({ player: false, staff: true, demo: true })).toBe('login-list')
  })

  it('falls back to the staff card or sign-in where demo login does not exist', () => {
    expect(homeView({ player: false, staff: true, demo: false })).toBe('staff-card')
    expect(homeView({ player: false, staff: false, demo: false })).toBe('sign-in')
    expect(homeView({ player: false, staff: false, demo: true })).toBe('login-list')
  })
})
