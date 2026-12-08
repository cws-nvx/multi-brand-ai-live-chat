import { endLogin, getToken } from '../utils/session'
import type { Role } from '../utils/session'

/**
 * Calls the backend API for one brand, as a player or as staff.
 * Every request carries the brand (X-Tenant) and, if logged in, that role's token.
 * A 401 to a logged-in request means the login has ended (expired, or logged
 * out in another tab): the login is forgotten and the page starts again with
 * a short notice, so no page keeps looking logged in (cross test 2026-12-07).
 */
export function useApi(brandId: string, role: Role = 'player') {
  const config = useRuntimeConfig()

  // A FormData body (phase 6: a receipt photo) is sent as a normal file upload.
  return function api<T>(path: string, options: { method?: 'GET' | 'POST'; body?: Record<string, unknown> | FormData } = {}) {
    const token = getToken(brandId, role)

    return $fetch<T>(path, {
      baseURL: config.public.apiBase as string,
      method: options.method ?? 'GET',
      body: options.body,
      headers: {
        Accept: 'application/json',
        'X-Tenant': brandId,
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      onResponseError({ response }) {
        if (token && response.status === 401) endLogin(brandId, role)
      },
    })
  }
}
