import { http } from '@/lib/http'

/** Medições (Fase 5B). Valores e quantidades chegam como TEXTO exato da API; quem calcula é o servidor. */

export type MeasurementStatus = 'draft' | 'submitted' | 'approved' | 'rejected' | 'canceled'
export type MeasurementAction = 'submit' | 'approve' | 'reject' | 'reopen' | 'cancel'

export interface MeasurementHeader {
  uuid: string
  number: number
  status: MeasurementStatus
  period_start: string
  period_end: string
  gross_value: string
  retention_percent: string
  retention_value: string
  net_value: string
  billed: boolean
}

export interface MeasurementLine {
  contract_item_id: number
  code: string | null
  description: string
  unit_code: string
  unit_price: string
  contracted: string
  previous: string
  period: string
  accumulated: string
  value: string
}

export interface Measurement extends MeasurementHeader {
  notes: string | null
  contract: { uuid: string; code: string; kind: 'customer' | 'supplier'; status: string }
  project: { uuid: string; code: string; name: string } | null
  created_by: { uuid: string; name: string } | null
  submitted_by: { uuid: string; name: string } | null
  title: { uuid: string; direction: 'payables' | 'receivables'; status: string } | null
  items: MeasurementLine[]
  categories: { uuid: string; name: string }[]
  history: { from: MeasurementStatus | null; to: MeasurementStatus; reason: string | null; at: string; by: { uuid: string; name: string } | null }[]
  abilities: Record<'edit' | 'submit' | 'approve' | 'reject' | 'reopen' | 'cancel' | 'bill', boolean>
}

export interface MeasurementList {
  data: MeasurementHeader[]
  meta: { contract_value: string; measured_value: string; balance: string; abilities: { create: boolean } }
}

type Body = Record<string, unknown>
const m = (uuid: string) => `/measurements/${uuid}`
const data = <T,>(r: { data: T }) => r.data

export const measurementsApi = {
  list: (contract: string) => http<MeasurementList>(`/contracts/${contract}/measurements`),
  create: (contract: string, body: Body) => http<{ data: Measurement }>(`/contracts/${contract}/measurements`, { method: 'POST', body }).then(data),
  get: (uuid: string) => http<{ data: Measurement }>(m(uuid)).then(data),
  update: (uuid: string, body: Body) => http<{ data: Measurement }>(m(uuid), { method: 'PUT', body }).then(data),
  items: (uuid: string, items: { contract_item_id: number; quantity: string }[]) => http<{ data: Measurement }>(`${m(uuid)}/items`, { method: 'PUT', body: { items } }).then(data),
  workflow: (uuid: string, action: MeasurementAction, reason?: string) =>
    http<{ data: Measurement }>(`${m(uuid)}/workflow/${action}`, { method: 'POST', body: { reason } }).then(data),
  bill: (uuid: string, body: Body) => http<{ data: Measurement }>(`${m(uuid)}/title`, { method: 'POST', body }).then(data),
}

export const measurementStatus: Record<MeasurementStatus, { label: string; tone: 'neutral' | 'primary' | 'success' | 'warning' | 'danger' }> = {
  draft: { label: 'Rascunho', tone: 'neutral' },
  submitted: { label: 'Enviada', tone: 'primary' },
  approved: { label: 'Aprovada', tone: 'success' },
  rejected: { label: 'Rejeitada', tone: 'warning' },
  canceled: { label: 'Cancelada', tone: 'danger' },
}

/** Percentual do contrato já medido, para exibição. */
export const measuredPercent = (measured: string, total: string) => (Number(total) > 0 ? (Number(measured) / Number(total)) * 100 : 0)

/** "1.234,5" → "1234.5"; vazio → "0"; negativo corrige medição anterior. Null se não for número com até 4 casas. */
export function parseQuantity(input: string): string | null {
  let value = input.trim().replace(/\s/g, '')
  if (value === '') return '0'
  if (value.includes(',')) value = value.replace(/\./g, '').replace(',', '.')
  return /^-?\d{1,11}(\.\d{1,4})?$/.test(value) ? value : null
}

/** Quantidade da API para o campo: "4.0000" → "4"; zero fica em branco. */
export const quantityInput = (value: string) => (Number(value) === 0 ? '' : Number(value).toLocaleString('pt-BR', { maximumFractionDigits: 4, useGrouping: false }))
