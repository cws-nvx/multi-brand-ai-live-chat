// Login token storage: one token per brand, and the page survives blocked storage.
import { afterEach, describe, expect, it, vi } from 'vitest'
import { clearToken, getToken, setToken } from '../app/utils/session'

afterEach(() => {
  vi.restoreAllMocks()
  window.localStorage.clear()
})

describe('session token storage', () => {
  it('keeps a separate token per brand', () => {
    setToken('acme', 'player', 'token-for-acme')

    expect(getToken('acme')).toBe('token-for-acme')
    expect(getToken('orbit')).toBeNull()
  })

  it('keeps player and staff logins apart, so both tabs work in one browser', () => {
    setToken('acme', 'player', 'p')
    setToken('acme', 'staff', 's')

    expect(getToken('acme', 'player')).toBe('p')
    expect(getToken('acme', 'staff')).toBe('s')
  })

  it('logging out of one brand or role leaves the others alone', () => {
    setToken('acme', 'player', 'a')
    setToken('acme', 'staff', 's')
    setToken('orbit', 'player', 'o')
    clearToken('acme', 'player')

    expect(getToken('acme', 'player')).toBeNull()
    expect(getToken('acme', 'staff')).toBe('s')
    expect(getToken('orbit', 'player')).toBe('o')
  })

  it('does not crash when the browser switches storage off entirely', () => {
    // e.g. strict privacy settings: even touching window.localStorage throws
    vi.spyOn(window, 'localStorage', 'get').mockImplementation(() => { throw new Error('SecurityError') })

    expect(() => setToken('acme', 'player', 'x')).not.toThrow()
    expect(getToken('acme')).toBeNull()
    expect(() => clearToken('acme')).not.toThrow()
  })

  it('does not crash when storage exists but every call fails', () => {
    // e.g. storage full or blocked per call. (Spy on the real object: the
    // test browser does not route calls through Storage.prototype.)
    vi.spyOn(window.localStorage, 'getItem').mockImplementation(() => { throw new Error('blocked') })
    vi.spyOn(window.localStorage, 'setItem').mockImplementation(() => { throw new Error('blocked') })
    vi.spyOn(window.localStorage, 'removeItem').mockImplementation(() => { throw new Error('blocked') })

    expect(() => setToken('acme', 'player', 'x')).not.toThrow()
    expect(getToken('acme')).toBeNull()
    expect(() => clearToken('acme')).not.toThrow()
  })
})
