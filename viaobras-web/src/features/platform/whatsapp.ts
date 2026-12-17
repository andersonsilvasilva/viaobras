import { http } from '@/lib/http'

/** Plataforma → WhatsApp: o celular do ViaObras que envia os avisos (Evolution API). */

export type WhatsappState = 'open' | 'connecting' | 'close' | 'unavailable'

export interface WhatsappStatus {
  configured: boolean
  state: WhatsappState
  owner: string | null
  qr: string | null
  code: string | null
}

export const whatsappApi = {
  status: (qr = false) => http<{ data: WhatsappStatus }>(`/platform/whatsapp${qr ? '?qr=1' : ''}`).then((r) => r.data),
  test: () => http<{ data: { sent_to: string } }>('/platform/whatsapp/test', { method: 'POST' }).then((r) => r.data),
  disconnect: (current_password: string) => http<{ data: WhatsappStatus }>('/platform/whatsapp/disconnect', { method: 'POST', body: { current_password } }).then((r) => r.data),
}

export const STATE_LABEL: Record<WhatsappState, string> = {
  open: 'Conectado',
  connecting: 'Conectando…',
  close: 'Desconectado',
  unavailable: 'Indisponível',
}
