/**
 * Where login tokens are kept in the browser (decision P1-04).
 *
 * - One token per brand AND role ("chat.token.acme.player",
 *   "chat.token.acme.staff"): being logged in on ACME never sends an ACME
 *   token to ORBIT, and a player tab and a staff tab can be open side by side
 *   in the same browser (needed for the demo of outcome 3).
 * - Browser storage can be blocked (private mode, strict settings): every
 *   access is wrapped so the page still works - you are just logged out.
 * - Honest limit: scripts on the page can read this storage. Acceptable for a
 *   dummy-data demo; cookie-based login is the v2 hardening.
 */
export type Role = 'player' | 'staff'

const keyOf = (brandId: string, role: Role) => `chat.token.${brandId}.${role}`

function storage(): Storage | null {
  try {
    return typeof window !== 'undefined' ? window.localStorage : null
  } catch {
    return null
  }
}

export function getToken(brandId: string, role: Role = 'player'): string | null {
  try {
    return storage()?.getItem(keyOf(brandId, role)) ?? null
  } catch {
    return null
  }
}

export function setToken(brandId: string, role: Role, token: string): void {
  try {
    storage()?.setItem(keyOf(brandId, role), token)
  } catch {
    // Storage blocked: stay logged in for this page view only.
  }
}

export function clearToken(brandId: string, role: Role = 'player'): void {
  try {
    storage()?.removeItem(keyOf(brandId, role))
  } catch {
    // nothing to clear
  }
}

/*
 * Ending and switching logins (cross test 2026-12-07). Rules:
 * - a request answered 401 means this login has ended (expired after 24 h, or
 *   logged out in another tab): forget it and start the page again, so no page
 *   ever looks logged in without a working login (and live updates stop);
 * - another tab changing THIS login (log out, or log in as someone else) makes
 *   this page start again too, instead of silently acting as the new person;
 * - a short notice explains what happened, once.
 */
export type LoginNotice = 'ended' | 'changed'

const noticeKeyOf = (brandId: string, role: Role) => `chat.notice.${brandId}.${role}`

function sessionStore(): Storage | null {
  try {
    return typeof window !== 'undefined' ? window.sessionStorage : null
  } catch {
    return null
  }
}

export function setLoginNotice(brandId: string, role: Role, notice: LoginNotice): void {
  try {
    sessionStore()?.setItem(noticeKeyOf(brandId, role), notice)
  } catch {
    // Storage blocked: the page still starts again, just without the notice.
  }
}

/** The notice for this brand and role, shown once (then forgotten). */
export function takeLoginNotice(brandId: string, role: Role): LoginNotice | null {
  try {
    const store = sessionStore()
    const value = store?.getItem(noticeKeyOf(brandId, role)) ?? null
    store?.removeItem(noticeKeyOf(brandId, role))
    return value === 'ended' || value === 'changed' ? value : null
  } catch {
    return null
  }
}

export function loginNoticeText(notice: LoginNotice): string {
  return notice === 'ended'
    ? 'Your login has ended. Please log in again.'
    : 'You logged in or out in another tab, so this page was refreshed.'
}

export function isUnauthorized(e: unknown): boolean {
  const err = e as { statusCode?: number; response?: { status?: number } } | null
  return err?.statusCode === 401 || err?.response?.status === 401
}

/** The server refused this login (401): forget it, leave a notice, start again. */
export function endLogin(brandId: string, role: Role, reload: () => void = () => window.location.reload()): void {
  clearToken(brandId, role)
  setLoginNotice(brandId, role, 'ended')
  reload()
}

/**
 * For the browser's "storage" event (fired in OTHER tabs when one tab changes
 * storage): did this page's own login change since the page loaded?
 */
export function loginChangedElsewhere(
  e: { key: string | null; newValue: string | null },
  brandId: string,
  role: Role,
  tokenAtLoad: string | null,
): boolean {
  if (e.key === null) return getToken(brandId, role) !== tokenAtLoad // all storage cleared
  return e.key === keyOf(brandId, role) && e.newValue !== tokenAtLoad
}

/** What the brand page shows. A player can always log in, even while staff are logged in. */
export function homeView(s: { player: boolean; staff: boolean; demo: boolean }): 'chat' | 'login-list' | 'staff-card' | 'sign-in' {
  if (s.player) return 'chat'
  if (s.demo) return 'login-list'
  return s.staff ? 'staff-card' : 'sign-in'
}
