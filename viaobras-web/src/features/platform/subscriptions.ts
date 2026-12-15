import type { StatusTone } from '@/components/data-display/indicators'
import { http } from '@/lib/http'

/** Plataforma → Assinaturas: só o administrador da plataforma. Valores monetários chegam como texto (2 casas). */

export type Cycle = 'monthly' | 'annual'
export type Method = 'pix' | 'card' | 'boleto' | 'transfer' | 'cash' | 'other'

export interface Payment {
  uuid: string
  amount: string
  paid_on: string
  method: Method
  source: 'manual' | 'mercadopago'
  note: string | null
  reversed: boolean
  reversed_at: string | null
  reversal_reason: string | null
  fee_amount?: string | null
}

export type ChargeKind = 'pix' | 'link'

/** PIX ou link de pagamento gerado no Mercado Pago: só o mais recente de cada tipo; vencido não mostra o código. */
export interface Charge {
  uuid: string
  kind: ChargeKind
  status: 'pending' | 'paid' | 'expired' | 'cancelled'
  usable: boolean
  amount: string
  expires_at: string | null
  sent_at: string | null
  qr_code: string | null
  qr_code_base64: string | null
  checkout_url: string | null
}

/** Situação das credenciais do Mercado Pago (nunca traz o token nem o segredo). */
export interface ProviderStatus {
  provider: 'mercadopago'
  configured: boolean
  active: boolean
  account_label: string | null
  token_hint: string | null
  webhook_secret_set: boolean
  last_checked_at: string | null
  webhook_url: string
}

export interface Invoice {
  uuid: string
  sequence: number
  kind: 'setup' | 'recurring'
  description: string
  period_start: string | null
  period_end: string | null
  due_on: string
  amount: string
  paid_amount: string
  open_amount: string
  status: 'pending' | 'paid' | 'cancelled'
  situation: 'pending' | 'overdue' | 'paid' | 'cancelled'
  days_overdue: number
  paid_on: string | null
  cancel_reason: string | null
  automatic: boolean
  payments: Payment[]
  charges?: Charge[]
}

export interface Subscription {
  uuid: string
  organization: { uuid: string; name: string }
  plan: string
  plan_label: string
  cycle: Cycle
  amount: string
  setup_fee: string
  first_due_on: string
  due_day: number
  status: 'active' | 'cancelled'
  cancelled_at: string | null
  cancel_reason: string | null
  open_amount: string
  open_count: number
  overdue_count: number
  oldest_overdue_days: number
  next_due_on: string | null
  invoices?: Invoice[]
}

export interface SubscriptionList {
  data: Subscription[]
  available_organizations: { uuid: string; name: string; plan: string; plan_label: string }[]
  plans: { key: string; label: string; price: { monthly: string; annual: string } | null }[]
  setup_fee: string
}

export interface AiStatus {
  configured: boolean
  active: boolean
  key_hint: string | null
  model: string
  last_checked_at: string | null
}

const base = '/platform/subscriptions'
type One = { data: Subscription }

export const subscriptionsApi = {
  list: () => http<SubscriptionList>(base),
  get: (uuid: string) => http<One>(`${base}/${uuid}`).then((r) => r.data),
  create: (body: Record<string, unknown>) => http<One>(base, { method: 'POST', body }).then((r) => r.data),
  cancel: (uuid: string, reason: string) => http<One>(`${base}/${uuid}/cancel`, { method: 'POST', body: { reason } }).then((r) => r.data),
  remove: (uuid: string, reason: string) => http<{ message: string }>(`${base}/${uuid}`, { method: 'DELETE', body: { reason } }),
  issue: (uuid: string) => http<One>(`${base}/${uuid}/invoices`, { method: 'POST' }).then((r) => r.data),
  cancelInvoice: (uuid: string, reason: string) => http<One>(`${base}/invoices/${uuid}/cancel`, { method: 'POST', body: { reason } }).then((r) => r.data),
  pay: (uuid: string, body: Record<string, unknown>) => http<One>(`${base}/invoices/${uuid}/payments`, { method: 'POST', body }).then((r) => r.data),
  provider: () => http<{ data: ProviderStatus }>(`${base}/provider`).then((r) => r.data),
  saveProvider: (body: { access_token?: string; webhook_secret?: string }) => http<{ data: ProviderStatus }>(`${base}/provider`, { method: 'PUT', body }).then((r) => r.data),
  removeProvider: () => http<{ data: ProviderStatus }>(`${base}/provider`, { method: 'DELETE' }).then((r) => r.data),
  ai: () => http<{ data: AiStatus }>('/platform/ai').then((r) => r.data),
  saveAi: (body: { api_key?: string; model?: string }) => http<{ data: AiStatus }>('/platform/ai', { method: 'PUT', body }).then((r) => r.data),
  removeAi: () => http<{ data: AiStatus }>('/platform/ai', { method: 'DELETE' }).then((r) => r.data),
  charge: (uuid: string, kind: ChargeKind) => http<One>(`${base}/invoices/${uuid}/charges`, { method: 'POST', body: { kind } }).then((r) => r.data),
  send: (uuid: string) => http<One>(`${base}/invoices/${uuid}/send`, { method: 'POST' }).then((r) => r.data),
  reverse: (uuid: string, reason: string) => http<One>(`${base}/payments/${uuid}/reverse`, { method: 'POST', body: { reason } }).then((r) => r.data),
}

/** Valor digitado (número) → texto com 2 casas, como a API espera. */
export const moneyBody = (value: number) => value.toFixed(2)

/** Texto "299.00" da API → número. */
export const moneyNumber = (value: string) => Number(value)

export const CYCLE_LABEL: Record<Cycle, string> = { monthly: 'Mensal', annual: 'Anual' }

/** O que mostrar de um PIX/link: valendo, vencido ou já pago. */
export function chargeSituation(charge: Pick<Charge, 'status' | 'usable'>): string {
  if (charge.status === 'paid') return 'Pago'
  if (charge.usable) return 'Válido'
  return charge.status === 'cancelled' ? 'Cancelado' : 'Vencido'
}

export const METHOD_LABEL: Record<Method, string> = {
  pix: 'Pix', card: 'Cartão', boleto: 'Boleto', transfer: 'Transferência', cash: 'Dinheiro', other: 'Outra',
}

export function invoiceSituation(invoice: Pick<Invoice, 'situation' | 'days_overdue'>): { label: string; tone: StatusTone } {
  switch (invoice.situation) {
    case 'paid':
      return { label: 'Paga', tone: 'success' }
    case 'cancelled':
      return { label: 'Cancelada', tone: 'neutral' }
    case 'overdue':
      return { label: `Vencida há ${invoice.days_overdue} ${invoice.days_overdue === 1 ? 'dia' : 'dias'}`, tone: 'danger' }
    default:
      return { label: 'Em aberto', tone: 'warning' }
  }
}

export function subscriptionSituation(s: Pick<Subscription, 'status' | 'overdue_count' | 'oldest_overdue_days'>): { label: string; tone: StatusTone } {
  if (s.status === 'cancelled') return { label: 'Cancelada', tone: 'neutral' }
  if (s.overdue_count > 0) return { label: `Em atraso há ${s.oldest_overdue_days} ${s.oldest_overdue_days === 1 ? 'dia' : 'dias'}`, tone: 'danger' }
  return { label: 'Em dia', tone: 'success' }
}

/** Data AAAA-MM-DD de hoje no horário do navegador (usada como padrão da data do pagamento). */
export function todayIso(now = new Date()): string {
  const p = (n: number) => String(n).padStart(2, '0')
  return `${now.getFullYear()}-${p(now.getMonth() + 1)}-${p(now.getDate())}`
}

/** Vencimento válido para todos os meses: dia 1 a 28 (espelho da regra da API). */
export const validDueDay = (iso: string) => {
  const day = Number(iso.slice(8, 10))
  return /^\d{4}-\d{2}-\d{2}$/.test(iso) && day >= 1 && day <= 28
}
