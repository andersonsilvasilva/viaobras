import { http } from '@/lib/http'

/** Avisos do sino: só os da própria pessoa, na organização ativa. */

export interface AppNotice {
  uuid: string
  type: string
  title: string
  body: string | null
  link: string | null
  read: boolean
  created_at: string | null
}

export interface NoticeList {
  unread_count: number
  data: AppNotice[]
}

export const noticesApi = {
  list: () => http<NoticeList>('/notifications'),
  read: (uuid: string) => http<{ message: string }>(`/notifications/${uuid}/read`, { method: 'POST' }),
  readAll: () => http<{ message: string }>('/notifications/read-all', { method: 'POST' }),
}

/** "agora", "há 5 min", "há 3 h", "ontem" ou a data. */
export function ago(iso: string | null, now = Date.now()): string {
  if (!iso) return ''
  const time = new Date(iso).getTime()
  if (Number.isNaN(time)) return ''
  const minutes = Math.floor((now - time) / 60_000)
  if (minutes < 1) return 'agora'
  if (minutes < 60) return `há ${minutes} min`
  const hours = Math.floor(minutes / 60)
  if (hours < 24) return `há ${hours} h`
  const days = Math.floor(hours / 24)
  if (days === 1) return 'ontem'
  if (days < 7) return `há ${days} dias`
  return new Date(time).toLocaleDateString('pt-BR')
}

/** Só caminhos do próprio app: nunca navega para fora. */
export function safeLink(link: string | null): string | null {
  return link && link.startsWith('/') && !link.startsWith('//') ? link : null
}

/** "9+" a partir de dez, para caber no sino. */
export function badgeText(count: number): string {
  return count > 9 ? '9+' : String(count)
}
