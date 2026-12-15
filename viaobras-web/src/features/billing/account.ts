import { http } from '@/lib/http'

/** Situação de cobrança da organização ativa (vem em /auth/me; sem valores). */
export interface BillingState {
  state: 'ok' | 'overdue' | 'read_only'
  overdue_days: number
  oldest_due_on: string | null
  last_normal_day: string | null
  grace_days: number
}

export interface AccountCharge {
  kind: 'pix' | 'link'
  expires_at: string | null
  qr_code: string | null
  qr_code_base64: string | null
  checkout_url: string | null
}

export interface AccountInvoice {
  uuid: string
  description: string
  kind: 'setup' | 'recurring'
  due_on: string
  amount: string
  paid_amount: string
  status: 'pending' | 'paid' | 'cancelled'
  situation: 'pending' | 'overdue' | 'paid' | 'cancelled'
  days_overdue: number
  paid_on: string | null
  payments: { amount: string; paid_on: string; method: string }[]
  charges: AccountCharge[]
}

export interface AccountSubscription {
  plan: string
  plan_label: string
  cycle: 'monthly' | 'annual'
  amount: string
  due_day: number
  since: string
  invoices: AccountInvoice[]
}

export interface AccountSubscriptionData {
  billing: BillingState
  subscription: AccountSubscription | null
}

const base = '/account/subscription'
type One = { data: AccountSubscriptionData }

export const accountApi = {
  get: () => http<One>(base).then((r) => r.data),
  charge: (invoice: string, kind: 'pix' | 'link') => http<One>(`${base}/invoices/${invoice}/charges`, { method: 'POST', body: { kind } }).then((r) => r.data),
  send: (invoice: string) => http<One>(`${base}/invoices/${invoice}/send`, { method: 'POST' }).then((r) => r.data),
}

const brDate = (iso: string) => iso.split('-').reverse().join('/')
const days = (n: number) => `${n} ${n === 1 ? 'dia' : 'dias'}`

/** Texto do aviso de atraso (null = em dia). `canPay`: a pessoa é administradora e pode ir a Minha assinatura. */
export function billingNotice(billing: BillingState | null | undefined, canPay: boolean): { tone: 'warning' | 'danger'; title: string; text: string } | null {
  if (!billing || billing.state === 'ok') return null
  const help = canPay ? 'Pague em Minha assinatura.' : 'Peça ao administrador da organização para regularizar.'

  if (billing.state === 'read_only') {
    return {
      tone: 'danger',
      title: 'Organização somente para consulta',
      text: `A cobrança está vencida há ${days(billing.overdue_days)}. Você pode ver tudo, mas não pode alterar nada até o pagamento. ${help}`,
    }
  }
  return {
    tone: 'warning',
    title: 'Há uma cobrança vencida',
    text: `Vencida há ${days(billing.overdue_days)}. ${billing.last_normal_day ? `Pague até ${brDate(billing.last_normal_day)} para a organização continuar liberada para edição. ` : ''}${help}`,
  }
}
