import type { Role } from '../utils/session'

/**
 * Calls the backend API for one brand, as a player or as staff.
 * Every request carries the brand (X-Tenant) and, if logged in, that role's token.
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
    })
  }
}
