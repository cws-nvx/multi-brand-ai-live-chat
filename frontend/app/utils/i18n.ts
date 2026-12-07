/**
 * Player page labels in English, Malay and Chinese (decision P2-11).
 * Back-translations of every Malay/Chinese label: docs/seed-data.md, section 5.
 * Staff page is English only.
 */
export type Lang = 'en' | 'ms' | 'zh'

export const LANGS: { code: Lang; label: string }[] = [
  { code: 'en', label: 'EN' },
  { code: 'ms', label: 'BM' },
  { code: 'zh', label: '中文' },
]

const labels = {
  en: {
    placeholder: 'Type a message…',
    send: 'Send',
    sending: 'Sending…',
    failed: 'Not sent. Tap to try again.',
    newConversation: 'New conversation',
    earlier: 'Load earlier messages',
    typing: '{name} is typing…',
    read: 'Read',
    sent: 'Sent',
    connected: 'Connected',
    reconnecting: 'Reconnecting…',
    liveOff: 'Live updates are off. The page refreshes regularly.',
    logout: 'Log out',
    empty: 'Say hello! {name} is here to help.',
    tooLong: 'This message is too long.',
    rateLimited: 'You are sending messages too fast. Please wait a moment.',
    loadFailed: 'Could not load the chat. Please refresh the page.',
    sendPhoto: 'Send a photo (e.g. a receipt)',
    photo: 'Photo',
    photoRejected: 'Only JPEG, PNG or WebP photos up to 5 MB can be sent.',
  },
  ms: {
    placeholder: 'Taip mesej…',
    send: 'Hantar',
    sending: 'Menghantar…',
    failed: 'Tidak dihantar. Tekan untuk cuba lagi.',
    newConversation: 'Perbualan baharu',
    earlier: 'Muat mesej terdahulu',
    typing: '{name} sedang menaip…',
    read: 'Dibaca',
    sent: 'Dihantar',
    connected: 'Bersambung',
    reconnecting: 'Menyambung semula…',
    liveOff: 'Kemas kini langsung tidak aktif. Halaman dikemas kini secara berkala.',
    logout: 'Log keluar',
    empty: 'Hai! {name} sedia membantu anda.',
    tooLong: 'Mesej ini terlalu panjang.',
    rateLimited: 'Anda menghantar mesej terlalu cepat. Sila tunggu sebentar.',
    loadFailed: 'Perbualan tidak dapat dimuatkan. Sila muat semula halaman.',
    sendPhoto: 'Hantar foto (cth. resit)',
    photo: 'Foto',
    photoRejected: 'Hanya foto JPEG, PNG atau WebP sehingga 5 MB boleh dihantar.',
  },
  zh: {
    placeholder: '输入消息…',
    send: '发送',
    sending: '发送中…',
    failed: '未发送，点击重试。',
    newConversation: '新的对话',
    earlier: '加载更早的消息',
    typing: '{name} 正在输入…',
    read: '已读',
    sent: '已发送',
    connected: '已连接',
    reconnecting: '正在重新连接…',
    liveOff: '实时更新未开启，页面会定期刷新。',
    logout: '退出登录',
    empty: '您好！{name} 很乐意为您服务。',
    tooLong: '这条消息太长了。',
    rateLimited: '您发送消息太快了，请稍候。',
    loadFailed: '无法加载对话，请刷新页面。',
    sendPhoto: '发送照片（例如收据）',
    photo: '照片',
    photoRejected: '仅可发送5 MB以内的JPEG、PNG或WebP照片。',
  },
} as const

export type LabelKey = keyof typeof labels.en

export function t(lang: Lang, key: LabelKey, vars: Record<string, string> = {}): string {
  const text: string = labels[lang]?.[key] ?? labels.en[key]
  return text.replace(/\{(\w+)\}/g, (_, name: string) => vars[name] ?? '')
}

export function isLang(value: unknown): value is Lang {
  return value === 'en' || value === 'ms' || value === 'zh'
}
