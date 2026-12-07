import type { Role } from '../utils/session'

/**
 * Phase 6: receipt photos are never at a public address. The browser fetches
 * each one with the login token (the server checks who is asking) and shows
 * it from a temporary in-page address that is thrown away when the page closes.
 */
export function useImages(brandId: string, role: Role) {
  const config = useRuntimeConfig()
  const urls = ref<Record<number, string>>({})
  const failed = ref<Record<number, boolean>>({})
  const loading = new Set<number>()
  const base = role === 'staff' ? '/api/staff/attachments/' : '/api/chat/attachments/'

  async function load(id: number) {
    if (urls.value[id] || loading.has(id)) return
    loading.add(id)
    try {
      const token = getToken(brandId, role)
      const blob = await $fetch<Blob>(`${base}${id}`, {
        baseURL: config.public.apiBase as string,
        responseType: 'blob',
        headers: { 'X-Tenant': brandId, ...(token ? { Authorization: `Bearer ${token}` } : {}) },
      })
      urls.value = { ...urls.value, [id]: URL.createObjectURL(blob) }
    } catch {
      failed.value = { ...failed.value, [id]: true }
    } finally {
      loading.delete(id)
    }
  }

  onBeforeUnmount(() => Object.values(urls.value).forEach((u) => URL.revokeObjectURL(u)))

  return { urls, failed, load }
}
