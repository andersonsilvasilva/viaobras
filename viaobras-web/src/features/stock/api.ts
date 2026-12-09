import type { Page } from '@/features/registry/api'
import { http, type Query } from '@/lib/http'

/** Recebimento de material e estoque (Fase 7C). Quantidades e custos chegam como TEXTO exato; a API decide o que cada um pode fazer. */

type Body = Record<string, unknown>
type Person = { uuid: string; name: string }
type Ref = { uuid: string; code: string; name: string }
const data = <T,>(r: { data: T }) => r.data

export type ReceiptCondition = 'ok' | 'damaged' | 'rejected'
export type AdjustmentReason = 'count' | 'loss' | 'damage' | 'correction'
export type AdjustmentStatus = 'pending' | 'applied' | 'rejected'
export type MovementKind = 'receipt' | 'issue' | 'transfer_in' | 'transfer_out' | 'adjustment' | 'reversal'

export interface Warehouse {
  uuid: string
  code: string
  name: string
  status: 'active' | 'inactive'
  automatic: boolean
  project: Ref | null
  abilities: { manage: boolean; adjust: boolean }
}

export interface Balance {
  warehouse: { uuid: string; code: string; name: string }
  item: { uuid: string; description: string; unit_code: string; min_stock: string | null }
  quantity: string
  average_cost: string
  total_value: string
  below_minimum: boolean
}

export interface Movement {
  id: number
  kind: MovementKind
  occurred_on: string
  notes: string | null
  withdrawn_by: string | null
  warehouse: { uuid: string; code: string; name: string }
  project: Ref | null
  by: Person | null
  reversal: boolean
  created_at: string
  items: { description: string | null; unit_code: string | null; quantity: string; unit_cost: string | null }[]
}

export interface Adjustment {
  uuid: string
  code: string
  status: AdjustmentStatus
  reason: AdjustmentReason
  delta: string
  counted_quantity: string | null
  notes: string
  decision_note: string | null
  approved_by_creator: boolean
  decided_at: string | null
  warehouse: { uuid: string; code: string; name: string }
  item: { uuid: string; description: string; unit_code: string }
  created_by: Person | null
  decided_by: Person | null
  created_at: string
  can_decide: boolean
}

export interface StockSummary {
  below_minimum: number
  adjustments_pending: number
}

export interface ReceiptRow {
  uuid: string
  code: string
  status: 'posted' | 'canceled'
  received_on: string
  invoice_number: string | null
  order: { uuid: string; code: string } | null
  project: Ref | null
  supplier: { name: string } | null
  warehouse: { uuid: string; code: string; name: string } | null
}

export interface ReceiptDetail extends ReceiptRow {
  notes: string | null
  created_by: Person | null
  canceled: { at: string; by: Person | null; reason: string } | null
  documents_count: number
  items: { description: string | null; unit_code: string | null; quantity: string; condition: ReceiptCondition; unit_cost: string; stocked: boolean }[]
  abilities: { cancel: boolean; attach: boolean }
}

export const stockApi = {
  warehouses: (query?: Query) => http<{ data: Warehouse[] }>('/warehouses', { query }).then(data),
  createWarehouse: (body: Body) => http<{ data: Warehouse }>('/warehouses', { method: 'POST', body }).then(data),
  updateWarehouse: (uuid: string, body: Body) => http<{ data: Warehouse }>(`/warehouses/${uuid}`, { method: 'PUT', body }).then(data),
  balances: (query?: Query) => http<Page<Balance>>('/stock/balances', { query }),
  movements: (query?: Query) => http<Page<Movement>>('/stock/movements', { query }),
  summary: () => http<{ data: StockSummary }>('/stock/summary').then(data),
  setMinimum: (item: string, min_stock: string | null) => http<{ data: { uuid: string; min_stock: string | null } }>(`/stock/items/${item}`, { method: 'PUT', body: { min_stock } }).then(data),
  issue: (body: Body) => http<{ data: Movement }>('/stock/issues', { method: 'POST', body }).then(data),
  transfer: (body: Body) => http<{ data: { out: Movement; in: Movement } }>('/stock/transfers', { method: 'POST', body }).then(data),
  adjustments: (query?: Query) => http<Page<Adjustment>>('/stock/adjustments', { query }),
  adjust: (body: Body) => http<{ data: Adjustment }>('/stock/adjustments', { method: 'POST', body }).then(data),
  decide: (uuid: string, approve: boolean, note?: string) => http<{ data: Adjustment }>(`/stock/adjustments/${uuid}/decide`, { method: 'POST', body: { approve, note: note || null } }).then(data),
}

export const receiptsApi = {
  list: (query?: Query) => http<Page<ReceiptRow>>('/receipts', { query }),
  get: (uuid: string) => http<{ data: ReceiptDetail }>(`/receipts/${uuid}`).then(data),
  receive: (order: string, body: Body) => http<{ data: ReceiptDetail }>(`/purchase-orders/${order}/receipts`, { method: 'POST', body }).then(data),
  cancel: (uuid: string, reason: string) => http<{ data: ReceiptDetail }>(`/receipts/${uuid}/cancel`, { method: 'POST', body: { reason } }).then(data),
}

export const movementMeta: Record<MovementKind, { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral' | 'primary' }> = {
  receipt: { label: 'Recebimento', tone: 'success' },
  issue: { label: 'Saída para obra', tone: 'warning' },
  transfer_in: { label: 'Transferência (entrada)', tone: 'primary' },
  transfer_out: { label: 'Transferência (saída)', tone: 'primary' },
  adjustment: { label: 'Ajuste', tone: 'neutral' },
  reversal: { label: 'Estorno', tone: 'danger' },
}

export const reasonLabel: Record<AdjustmentReason, string> = { count: 'Contagem', loss: 'Perda', damage: 'Avaria', correction: 'Correção' }
export const adjustmentStatusMeta: Record<AdjustmentStatus, { label: string; tone: 'warning' | 'success' | 'danger' }> = {
  pending: { label: 'Aguardando aprovação', tone: 'warning' },
  applied: { label: 'Aplicado', tone: 'success' },
  rejected: { label: 'Recusado', tone: 'danger' },
}
export const conditionLabel: Record<ReceiptCondition, string> = { ok: 'Em bom estado', damaged: 'Avariado', rejected: 'Recusado' }
