/**
 * Where the login token is kept in the browser (decision P1-04).
 *
 * - One token per brand ("chat.token.acme", "chat.token.orbit"), so being
 *   logged in on ACME never sends an ACME token to ORBIT.
 * - Browser storage can be blocked (private mode, strict settings): every
 *   access is wrapped so the page still works - you are just logged out.
 * - Honest limit: scripts on the page can read this storage. Acceptable for a
 *   dummy-data demo; cookie-based login is the v2 hardening.
 */
const KEY_PREFIX = 'chat.token.'

function storage(): Storage | null {
  try {
    return typeof window !== 'undefined' ? window.localStorage : null
  } catch {
    return null
  }
}

export function getToken(brandId: string): string | null {
  try {
    return storage()?.getItem(KEY_PREFIX + brandId) ?? null
  } catch {
    return null
  }
}

export function setToken(brandId: string, token: string): void {
  try {
    storage()?.setItem(KEY_PREFIX + brandId, token)
  } catch {
    // Storage blocked: stay logged in for this page view only.
  }
}

export function clearToken(brandId: string): void {
  try {
    storage()?.removeItem(KEY_PREFIX + brandId)
  } catch {
    // nothing to clear
  }
}
