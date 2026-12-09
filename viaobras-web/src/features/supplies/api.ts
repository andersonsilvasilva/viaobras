import type { StatusTone } from '@/components/data-display/indicators'
import type { Page } from '@/features/registry/api'
import { http, type Query } from '@/lib/http'

/** Solicitações de materiais (Fase 7A). Quantidades chegam como TEXTO exato; a API decide o que cada um pode fazer. */

export type RequestStatus = 'draft' | 'pending' | 'approved' | 'quoting' | 'ordered' | 'rejected' | 'received' | 'canceled'
export type RequestPriority = 'low' | 'medium' | 'high' | 'urgent'
/** Passos que a própria compra registra no histórico da solicitação (7B). */
export const purchasingStepLabels: Record<string, string> = {
  open_quotation: 'Cotação aberta',
  cancel_quotation: 'Cotação cancelada',
  order: 'Pedido de compra feito',
  cancel_order: 'Pedido de compra desfeito',
  unreceive: 'Recebimento estornado: solicitação volta a "com pedido"',
}

export type RequestAction = 'submit' | 'approve' | 'send_back' | 'reject' | 'revoke_approval' | 'fulfill' | 'revert_fulfillment' | 'cancel'

type Person = { uuid: string; name: string }

export interface RequestItem {
  id: number
  resource_uuid: string | null
  description: string
  unit_code: string
  quantity: string
  approved_quantity: string | null
  notes: string | null
  task: { id: number; wbs: string; name: string } | null
}

export interface HistoryEntry {
  action: RequestAction
  from: RequestStatus
  to: RequestStatus
  reason: string | null
  at: string
  by: Person | null
}

export interface PurchaseRequest {
  uuid: string
  code: string
  status: RequestStatus
  priority: RequestPriority
  needed_by: string | null
  late: boolean
  notes: string | null
  created_at: string
  submitted_at: string | null
  decided_at: string | null
  fulfilled_on: string | null
  approved_by_requester: boolean
  project?: { uuid: string; code: string; name: string }
  requester?: Person
  decided_by?: Person | null
  items_count?: number
  documents_count?: number
  items?: RequestItem[]
  history?: HistoryEntry[]
  abilities?: { edit: boolean; delete: boolean; attach: boolean; actions: RequestAction[] }
  /** Cotações e pedidos desta solicitação (Fase 7B) */
  purchasing?: {
    quotations: { uuid: string; code: string; status: QuotationStatus }[]
    orders: { uuid: string; code: string; status: OrderStatus; total_value: string; supplier: string | null }[]
    can_quote: boolean
    can_order: boolean
  }
}

export interface RequestSummary {
  pending: number
  approved: number
  late: number
  urgent: number
  awaiting_my_approval: number
  requesters: Person[]
}

export interface PlanningTask {
  id: number
  wbs: string
  name: string
  kind: 'summary' | 'task' | 'milestone'
  materials: { resource_uuid: string; description: string; unit_code: string; planned: string; requested: string }[]
}

type Body = Record<string, unknown>
const one = (uuid: string) => `/purchase-requests/${uuid}`
const data = <T,>(r: { data: T }) => r.data

export const suppliesApi = {
  list: (query?: Query) => http<Page<PurchaseRequest>>('/purchase-requests', { query }),
  summary: (project_uuid?: string) => http<{ data: RequestSummary }>('/purchase-requests/summary', { query: { project_uuid } }).then(data),
  planning: (project_uuid: string) => http<{ data: PlanningTask[] }>('/purchase-requests/planning', { query: { project_uuid } }).then(data),
  get: (uuid: string) => http<{ data: PurchaseRequest }>(one(uuid)).then(data),
  create: (body: Body) => http<{ data: PurchaseRequest }>('/purchase-requests', { method: 'POST', body }).then(data),
  update: (uuid: string, body: Body) => http<{ data: PurchaseRequest }>(one(uuid), { method: 'PUT', body }).then(data),
  remove: (uuid: string) => http<void>(one(uuid), { method: 'DELETE' }),
  workflow: (uuid: string, action: RequestAction, body: Body = {}) => http<{ data: PurchaseRequest }>(`${one(uuid)}/workflow/${action}`, { method: 'POST', body }).then(data),
}

export const statusMeta: Record<RequestStatus, { label: string; tone: StatusTone }> = {
  draft: { label: 'Rascunho', tone: 'neutral' },
  pending: { label: 'Aguardando aprovação', tone: 'warning' },
  approved: { label: 'Aprovada', tone: 'success' },
  quoting: { label: 'Em cotação', tone: 'primary' },
  ordered: { label: 'Pedido feito', tone: 'primary' },
  rejected: { label: 'Recusada', tone: 'danger' },
  received: { label: 'Atendida', tone: 'primary' },
  canceled: { label: 'Cancelada', tone: 'neutral' },
}

export const priorityMeta: Record<RequestPriority, { label: string; tone: StatusTone }> = {
  low: { label: 'Baixa', tone: 'neutral' },
  medium: { label: 'Média', tone: 'primary' },
  high: { label: 'Alta', tone: 'warning' },
  urgent: { label: 'Urgente', tone: 'danger' },
}

/** Botão e texto de confirmação de cada ação; `reason` = o motivo é obrigatório. */
export const actionMeta: Record<RequestAction, { label: string; past: string; help: string; reason: boolean; destructive?: boolean }> = {
  submit: { label: 'Enviar para aprovação', past: 'Enviada', help: 'Depois de enviada, os itens só mudam se a solicitação for devolvida.', reason: false },
  approve: { label: 'Aprovar', past: 'Aprovada', help: 'Reduza ou zere a quantidade de um item para aprovar em parte (informe o motivo).', reason: false },
  send_back: { label: 'Devolver para ajuste', past: 'Devolvida para ajuste', help: 'Volta a rascunho para quem pediu corrigir.', reason: true },
  reject: { label: 'Recusar', past: 'Recusada', help: 'A recusa é definitiva.', reason: true, destructive: true },
  revoke_approval: { label: 'Desfazer aprovação', past: 'Aprovação desfeita', help: 'Volta a aguardar aprovação e as quantidades aprovadas são limpas.', reason: true },
  fulfill: { label: 'Marcar como atendida', past: 'Marcada como atendida', help: 'Use quando o material tiver sido entregue.', reason: false },
  revert_fulfillment: { label: 'Desfazer atendimento', past: 'Atendimento desfeito', help: 'Volta a aprovada, aguardando atendimento.', reason: true },
  cancel: { label: 'Cancelar solicitação', past: 'Cancelada', help: 'A solicitação não é excluída: fica no histórico como cancelada.', reason: true, destructive: true },
}

/** Cancelar um rascunho não pede motivo (espelho de PurchaseRequestWorkflow). */
export const reasonRequired = (action: RequestAction, status: RequestStatus) => actionMeta[action].reason && !(action === 'cancel' && status === 'draft')

// ---------------------------------------------------------------- Fase 7B: cotações e pedidos de compra

export type QuotationStatus = 'open' | 'closed' | 'canceled'
export type OrderStatus = 'draft' | 'pending' | 'approved' | 'issued' | 'partially_received' | 'received' | 'rejected' | 'canceled'
export type OrderAction = 'submit' | 'approve' | 'send_back' | 'reject' | 'issue' | 'cancel'

type Ref = { uuid: string; code: string; name?: string }

export interface QuotationRow {
  uuid: string
  code: string
  status: QuotationStatus
  created_at: string
  closed_at: string | null
  request: { uuid: string; code: string; status: RequestStatus } | null
  project?: Ref
}

export interface QuotationItem {
  id: number
  description: string
  unit_code: string
  quantity: string
  /** preço unitário por fornecedor (uuid), texto exato */
  prices: Record<string, string>
  /** uuid do fornecedor de menor preço, quando há mais de uma proposta */
  lowest: string | null
}

export interface QuotationSupplier {
  uuid: string
  name: string
  delivery_days: number | null
  payment_terms: string | null
  notes: string | null
  /** só vem quando o fornecedor cotou todos os itens */
  total: string | null
}

export interface QuotationDetail extends QuotationRow {
  notes: string | null
  cancel_reason: string | null
  created_by: { uuid: string; name: string } | null
  items: QuotationItem[]
  suppliers: QuotationSupplier[]
  orders: { uuid: string; code: string; status: OrderStatus; total_value: string; supplier: { uuid: string; legal_name: string; trade_name: string | null } | null }[]
  abilities: { manage: boolean; order: boolean }
}

export interface OrderRow {
  uuid: string
  code: string
  status: OrderStatus
  total_value: string
  direct: boolean
  two_levels: boolean
  created_at: string
  submitted_at: string | null
  issued_on: string | null
  project?: Ref
  supplier: { uuid: string; name: string } | null
  request: { uuid: string; code: string } | null
  quotation: { uuid: string; code: string } | null
  items_count: number | null
}

export interface OrderDetail extends OrderRow {
  delivery_days: number | null
  payment_terms: string | null
  notes: string | null
  two_levels_limit: string | null
  created_by: { uuid: string; name: string } | null
  documents_count: number
  items: { id: number; description: string; unit_code: string; quantity: string; unit_price: string; total_value: string; quantity_received: string; in_catalog: boolean }[]
  receipts: { uuid: string; code: string; status: 'posted' | 'canceled'; received_on: string; invoice_number: string | null; warehouse: string | null }[]
  approvals: { cycle: number; level: 1 | 2; note: string | null; at: string; by: { uuid: string; name: string } | null; by_creator: boolean }[]
  history: { action: string; from: OrderStatus | null; to: OrderStatus; reason: string | null; at: string; by: { uuid: string; name: string } | null }[]
  title: { uuid: string; direction: 'payables'; status: string } | null
  categories: { uuid: string; name: string }[]
  today: string
  abilities: { edit: boolean; delete: boolean; attach: boolean; bill: boolean; receive: boolean; actions: OrderAction[] }
}

export interface OrderSummary {
  pending: number
  approved: number
  issued: number
  awaiting_my_approval: number
  two_level_limit: string | null
}

export const purchasingApi = {
  quotations: (query?: Query) => http<Page<QuotationRow>>('/quotations', { query }),
  quotation: (uuid: string) => http<{ data: QuotationDetail }>(`/quotations/${uuid}`).then(data),
  openQuotation: (request_uuid: string, notes?: string) => http<{ data: QuotationDetail }>('/quotations', { method: 'POST', body: { request_uuid, notes: notes || null } }).then(data),
  saveProposal: (uuid: string, body: Body) => http<{ data: QuotationDetail }>(`/quotations/${uuid}/suppliers`, { method: 'PUT', body }).then(data),
  removeProposal: (uuid: string, supplier: string) => http<{ data: QuotationDetail }>(`/quotations/${uuid}/suppliers/${supplier}`, { method: 'DELETE' }).then(data),
  cancelQuotation: (uuid: string, reason: string) => http<{ data: QuotationDetail }>(`/quotations/${uuid}/cancel`, { method: 'POST', body: { reason } }).then(data),
  orderFromQuotation: (uuid: string, choices: { item_id: number; supplier_uuid: string }[]) => http<{ data: QuotationDetail }>(`/quotations/${uuid}/order`, { method: 'POST', body: { choices } }).then(data),

  orders: (query?: Query) => http<Page<OrderRow>>('/purchase-orders', { query }),
  ordersSummary: () => http<{ data: OrderSummary }>('/purchase-orders/summary').then(data),
  order: (uuid: string) => http<{ data: OrderDetail }>(`/purchase-orders/${uuid}`).then(data),
  createDirect: (body: Body) => http<{ data: OrderDetail }>('/purchase-orders', { method: 'POST', body }).then(data),
  updateOrder: (uuid: string, body: Body) => http<{ data: OrderDetail }>(`/purchase-orders/${uuid}`, { method: 'PUT', body }).then(data),
  removeOrder: (uuid: string) => http<void>(`/purchase-orders/${uuid}`, { method: 'DELETE' }),
  orderWorkflow: (uuid: string, action: OrderAction, body: Body = {}) => http<{ data: OrderDetail }>(`/purchase-orders/${uuid}/workflow/${action}`, { method: 'POST', body }).then(data),
  bill: (uuid: string, body: Body) => http<{ data: OrderDetail }>(`/purchase-orders/${uuid}/title`, { method: 'POST', body }).then(data),
  saveLimit: (value: string) => http<{ data: { key: string; value: string } }>('/tenant/settings/purchasing.two_level_limit', { method: 'PUT', body: { value } }),
}

export const quotationStatusMeta: Record<QuotationStatus, { label: string; tone: StatusTone }> = {
  open: { label: 'Aberta', tone: 'warning' },
  closed: { label: 'Encerrada', tone: 'success' },
  canceled: { label: 'Cancelada', tone: 'neutral' },
}

export const orderStatusMeta: Record<OrderStatus, { label: string; tone: StatusTone }> = {
  draft: { label: 'Rascunho', tone: 'neutral' },
  pending: { label: 'Aguardando aprovação', tone: 'warning' },
  approved: { label: 'Aprovado', tone: 'success' },
  issued: { label: 'Emitido', tone: 'primary' },
  partially_received: { label: 'Recebido em parte', tone: 'warning' },
  received: { label: 'Recebido', tone: 'success' },
  rejected: { label: 'Recusado', tone: 'danger' },
  canceled: { label: 'Cancelado', tone: 'neutral' },
}

export const orderActionMeta: Record<OrderAction, { label: string; past: string; help: string; reason: boolean; destructive?: boolean }> = {
  submit: { label: 'Enviar para aprovação', past: 'Enviado para aprovação', help: 'Depois de enviado, os preços só mudam se o pedido for devolvido.', reason: false },
  approve: { label: 'Aprovar', past: 'Aprovado', help: 'Confirma o pedido. Acima do limite da organização, são necessárias duas pessoas diferentes.', reason: false },
  send_back: { label: 'Devolver para ajuste', past: 'Devolvido para ajuste', help: 'Volta a rascunho para corrigir.', reason: true },
  reject: { label: 'Recusar', past: 'Recusado', help: 'A solicitação volta a ficar disponível para novo pedido.', reason: true, destructive: true },
  issue: { label: 'Marcar como emitido', past: 'Emitido', help: 'Use depois de enviar o pedido ao fornecedor (PDF ou impressão).', reason: false },
  cancel: { label: 'Cancelar pedido', past: 'Cancelado', help: 'O pedido fica no histórico como cancelado e a solicitação volta a ficar disponível.', reason: true, destructive: true },
}

/** Valor em reais vindo da API como texto ("1234.50"). */
export const money = (value: string | number) => Number(value).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })

/** Cancelar um rascunho não pede motivo (espelho de PurchaseOrderWorkflow). */
export const orderReasonRequired = (action: OrderAction, status: OrderStatus) => orderActionMeta[action].reason && !(action === 'cancel' && status === 'draft')
