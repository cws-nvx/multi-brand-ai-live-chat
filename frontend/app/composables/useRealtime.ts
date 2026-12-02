import Pusher from 'pusher-js'
import type { Role } from '../utils/session'

/**
 * Live connection to one private channel (Pusher Channels, decision D-07).
 *
 * - Before the browser may listen, Pusher asks OUR backend
 *   (POST /api/chat/pusher-auth, with brand + login token). The backend
 *   decides; the Pusher secret never reaches the browser.
 * - Every event payload is { type, data }; handlers receive `data`.
 * - onSync() runs after the first successful subscribe and after every
 *   reconnect, so the page can fetch anything it missed (P2-06).
 * - If no Pusher key is configured, state is "off" and the page refreshes
 *   on a timer instead - and says so honestly (never a fake "live" badge).
 */
export type RealtimeState = 'off' | 'connecting' | 'connected' | 'reconnecting'

export function useRealtime(opts: {
  brandId: string
  role: Role
  channel: string
  on: Record<string, (data: any) => void>
  onSync: () => void
}) {
  const config = useRuntimeConfig()
  const key = (config.public.pusherKey as string) || ''
  const cluster = (config.public.pusherCluster as string) || ''
  const state = ref<RealtimeState>(key && cluster ? 'connecting' : 'off')

  if (!key || !cluster || typeof window === 'undefined') {
    return { state, stop: () => {} }
  }

  const pusher = new Pusher(key, {
    cluster,
    forceTLS: true,
    channelAuthorization: {
      customHandler: async ({ socketId, channelName }, callback) => {
        const token = getToken(opts.brandId, opts.role)
        try {
          const auth = await $fetch<{ auth: string }>('/api/chat/pusher-auth', {
            baseURL: config.public.apiBase as string,
            method: 'POST',
            body: { socket_id: socketId, channel_name: channelName },
            headers: {
              Accept: 'application/json',
              'X-Tenant': opts.brandId,
              ...(token ? { Authorization: `Bearer ${token}` } : {}),
            },
          })
          callback(null, auth)
        } catch (e) {
          callback(e as Error, null)
        }
      },
    },
  })

  let everConnected = false
  pusher.connection.bind('state_change', ({ current }: { previous: string; current: string }) => {
    if (current === 'connected') {
      state.value = 'connected'
      if (everConnected) opts.onSync() // reconnect: fetch what we missed
      everConnected = true
    } else if (current === 'failed') {
      state.value = 'off'
    } else if (everConnected) {
      state.value = 'reconnecting'
    }
  })

  const channel = pusher.subscribe(`private-${opts.channel}`)
  channel.bind('pusher:subscription_succeeded', () => opts.onSync())
  channel.bind('pusher:subscription_error', () => {
    state.value = 'off'
  })
  for (const [eventName, handler] of Object.entries(opts.on)) {
    channel.bind(eventName, (payload: { type?: string; data?: unknown }) => handler(payload?.data))
  }

  return {
    state,
    stop: () => {
      pusher.unsubscribe(`private-${opts.channel}`)
      pusher.disconnect()
    },
  }
}
