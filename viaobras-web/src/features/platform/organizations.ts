import { http } from '@/lib/http'

/** Plataforma → Organizações: só o administrador da plataforma. Nenhum dado de negócio das organizações chega aqui. */

export interface Plan {
  key: string
  label: string
  max_users: number | null
  max_active_projects: number | null
}

export interface Organization {
  uuid: string
  name: string
  /** E-mail de contato da organização (não é o login de ninguém). */
  email: string | null
  status: 'trial' | 'active' | 'suspended' | 'canceled'
  plan: string | null
  max_users: number | null
  max_active_projects: number | null
  active_users: number
  active_projects: number
  /** Sem nenhum usuário ainda: só então a plataforma pode (re)enviar o convite. */
  awaiting_admin: boolean
  /** Por que NÃO pode ser excluída (null = pode: nunca foi usada). */
  delete_block: string | null
  admin_invitation: { email: string; expires_at: string; expired: boolean } | null
  created_at: string
}

export interface PlanChoice {
  /** vazio = sem limite */
  plan: string
  max_users: string
  max_active_projects: string
}

const base = '/platform/organizations'
type Saved = { data: Organization; email_sent: boolean }

export const organizationsApi = {
  list: () => http<{ data: Organization[]; plans: Plan[] }>(base),
  create: (body: Record<string, unknown>) => http<Saved>(base, { method: 'POST', body }),
  rename: (uuid: string, name: string, email: string) => http<{ data: Organization }>(`${base}/${uuid}`, { method: 'PUT', body: { name, email: email.trim() || null } }),
  suspend: (uuid: string, reason: string) => http<{ data: Organization }>(`${base}/${uuid}/suspend`, { method: 'POST', body: { reason } }),
  reactivate: (uuid: string) => http<{ data: Organization }>(`${base}/${uuid}/reactivate`, { method: 'POST' }),
  remove: (uuid: string, confirm_name: string) => http<{ message: string }>(`${base}/${uuid}`, { method: 'DELETE', body: { confirm_name } }),
  changePlan: (uuid: string, body: Record<string, unknown>) => http<{ data: Organization }>(`${base}/${uuid}/plan`, { method: 'PUT', body }),
  invite: (uuid: string, email: string) => http<Saved>(`${base}/${uuid}/admin-invitation`, { method: 'POST', body: { email } }),
}

const positive = (v: string) => (/^[1-9]\d{0,4}$/.test(v.trim()) ? Number(v.trim()) : null)

/** Só o plano Enterprise leva limites digitados; os demais vêm da tabela do servidor. */
export const planBody = (c: PlanChoice) => ({
  plan: c.plan || null,
  max_users: c.plan === 'enterprise' ? positive(c.max_users) : null,
  max_active_projects: c.plan === 'enterprise' ? positive(c.max_active_projects) : null,
})

/** A exclusão só vale com o nome digitado (sem diferenciar maiúsculas e espaços nas pontas), como a API confere. */
export const confirmsName = (typed: string, name: string) => typed.trim().toLowerCase() === name.trim().toLowerCase() && name.trim() !== ''

export const usage = (used: number, max: number | null) => (max === null ? `${used} (sem limite)` : `${used} de ${max}`)
