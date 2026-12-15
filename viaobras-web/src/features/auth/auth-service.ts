import type { BillingState } from '@/features/billing/account'
import { http } from '@/lib/http'

export interface TenantSummary {
  uuid: string
  name: string
  slug: string
  status: string
}

/** Resposta de /auth/me, do login e da troca de organização (MePayload no backend). */
export interface Me {
  user: { uuid: string; name: string; email: string }
  tenants: TenantSummary[]
  active_tenant: TenantSummary | null
  /** Permissões no tenant ativo (null sem tenant ativo). */
  permissions: string[] | null
  /** Situação de cobrança da organização ativa: aviso de atraso e modo somente consulta. */
  billing?: BillingState | null
  /** Administrador da plataforma (lista do servidor): independe da organização. */
  is_platform_admin?: boolean
  /** Preferências pessoais, valem em qualquer organização. */
  preferences?: { menu_order: string[] }
}

export interface AcceptedInvitation {
  tenant: { uuid: string; name: string }
  account_existed: boolean
}

export const authService = {
  me: () => http<Me>('/auth/me'),
  login: (email: string, password: string) => http<Me>('/auth/login', { method: 'POST', body: { email, password } }),
  savePreferences: (menu_order: string[]) => http<Me>('/auth/preferences', { method: 'PUT', body: { menu_order } }),
  logout: () => http<void>('/auth/logout', { method: 'POST' }),
  selectTenant: (tenantUuid: string) => http<Me>('/session/tenant', { method: 'POST', body: { tenant_uuid: tenantUuid } }),
  forgotPassword: (email: string) => http<{ message: string }>('/auth/forgot-password', { method: 'POST', body: { email } }),
  resetPassword: (body: { token: string; email: string; password: string; password_confirmation: string }) =>
    http<{ message: string }>('/auth/reset-password', { method: 'POST', body }),
  requestEmailChange: (email: string, current_password: string) =>
    http<{ message: string }>('/auth/email-change', { method: 'POST', body: { email, current_password } }),
  confirmEmailChange: (token: string) => http<{ message: string; email: string }>('/auth/email-change/confirm', { method: 'POST', body: { token } }),
  acceptInvitation: (body: { token: string; name?: string; password?: string; password_confirmation?: string }) =>
    http<{ data: AcceptedInvitation }>('/invitations/accept', { method: 'POST', body }).then((r) => r.data),
}
