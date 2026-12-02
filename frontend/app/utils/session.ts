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
