import { http } from '@/lib/http'

export interface PunchDay {
  date: string
  start_1: string | null
  end_1: string | null
  start_2: string | null
  end_2: string | null
  note: string | null
  worked_minutes: number
  overtime_minutes: number
}

export interface PunchSheet {
  month: string
  employee: { uuid: string; name: string; document_number: string | null; registration_number: string | null; job_title: string | null; department: string | null; ctps: string | null }
  company: { name: string; document_number: string | null; phone: string | null; email: string | null; address: string | null } | null
  days: PunchDay[]
  worked_minutes: number
  overtime_minutes: number
}

export type PunchField = 'start_1' | 'end_1' | 'start_2' | 'end_2'

export const punchApi = {
  month: (employee: string, month: string) => http<{ data: PunchSheet }>('/hr/punches', { query: { employee_uuid: employee, month } }).then((r) => r.data),
  save: (body: { employee_uuid: string; date: string; note?: string | null } & Partial<Record<PunchField, string | null>>) => http('/hr/punches', { method: 'PUT', body }),
}

export const paymentTypes = {
  payroll: 'Folha de pagamento',
  food_voucher: 'Vale alimentação',
  meal_voucher: 'Vale refeição',
  health_plan: 'Plano de saúde',
  life_insurance: 'Seguro de vida',
  transport: 'Auxílio transporte',
  cost_aid: 'Ajuda de custo',
  lodging: 'Hospedagem',
  advance: 'Adiantamento',
  day_laborer: 'Pagamento de diarista',
  weekly: 'Pagamento semanal',
  biweekly: 'Pagamento quinzenal',
  thirteenth_salary: '13º salário',
  fgts: 'FGTS',
  inss: 'INSS',
  vacation: 'Férias',
  productivity_bonus: 'Bônus de produtividade',
  family_allowance: 'Salário família',
  overtime: 'Hora extra',
} as const
export type PaymentType = keyof typeof paymentTypes

export const paymentStatus = {
  pending: { label: 'Pendente', tone: 'warning' },
  finalized: { label: 'Finalizado', tone: 'success' },
  canceled: { label: 'Cancelado', tone: 'neutral' },
} as const

export interface Payment {
  uuid: string
  paid_on: string
  competence: string
  type: PaymentType
  status: keyof typeof paymentStatus
  created_by: string | null
  approved_by: string | null
  total: string
}

export interface PaymentDetail extends Payment {
  items: { employee: string; amount: string; allocations: { project: string; amount: string }[] }[]
}

export interface Prefill {
  employees: { uuid: string; name: string; bank_name: string | null; receives_advance: boolean; base_salary: string | null; absences: { unexcused: number; excused: number; pending: number }; salary_discount: string; diary_excused: string; diary_total: string | null; diary_overtime: string | null; project_uuids: string[] }[]
  projects: { uuid: string; name: string }[]
}

export interface ByEmployee {
  uuid: string
  name: string
  values: Partial<Record<PaymentType, string>>
  total: string
}

export interface NewPayment {
  paid_on: string
  competence: string
  type: PaymentType
  items: { employee_uuid: string; amount: string; allocations?: { project_uuid: string; amount: string }[] }[]
}

const get = <T>(path: string, query?: Record<string, string>) => http<{ data: T }>(path, { query }).then((r) => r.data)

export const paymentApi = {
  list: () => get<Payment[]>('/hr/payments'),
  show: (uuid: string) => get<PaymentDetail>(`/hr/payments/${uuid}`),
  prefill: (competence: string) => get<Prefill>('/hr/payments/prefill', { competence }),
  byEmployee: (competence: string) => get<ByEmployee[]>('/hr/payments/by-employee', { competence }),
  create: (body: NewPayment) => http('/hr/payments', { method: 'POST', body }),
  finalize: (uuid: string) => http<void>(`/hr/payments/${uuid}/finalize`, { method: 'POST' }),
  cancel: (uuid: string) => http<void>(`/hr/payments/${uuid}/cancel`, { method: 'POST' }),
  remove: (uuid: string) => http<void>(`/hr/payments/${uuid}`, { method: 'DELETE' }),
}

/** "2026-01" → "01/2026". */
export const monthLabel = (month: string) => month.split('-').reverse().join('/')

/** Minutos → "01:30"; zero fica em branco. */
export const hoursLabel = (minutes: number) => (minutes > 0 ? `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}` : '')

export const currentMonth = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

/** Divide um valor entre as obras em centavos iguais; a sobra vai para a primeira. */
export function splitCents(total: number, parts: number): number[] {
  if (parts < 1) return []
  const share = Math.floor(total / parts)
  return Array.from({ length: parts }, (_, i) => (i === 0 ? total - share * (parts - 1) : share))
}

export const toCents = (value: string) => Math.round(Number(value.replace(',', '.') || 0) * 100)
export const fromCents = (cents: number) => (cents / 100).toFixed(2)
