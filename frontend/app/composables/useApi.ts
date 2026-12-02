/**
 * Calls the backend API for one brand.
 * Every request carries the brand (X-Tenant) and, if logged in, the token.
 */
export function useApi(brandId: string) {
  const config = useRuntimeConfig()

  return function api<T>(path: string, options: { method?: 'GET' | 'POST'; body?: Record<string, unknown> } = {}) {
    const token = getToken(brandId)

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
