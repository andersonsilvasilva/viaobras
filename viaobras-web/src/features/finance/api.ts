import type { StatusTone } from '@/components/data-display/indicators'
import type { Page } from '@/features/registry/api'
import { http, httpDownload, type Query } from '@/lib/http'

/** Financeiro (Fase 8A). Valores chegam como TEXTO exato; a API decide o que cada um pode fazer. */

export type Direction = 'payables' | 'receivables'
export type TitleStatus = 'open' | 'partial' | 'paid' | 'canceled'
export type AccountKind = 'bank' | 'cash' | 'card'
export type CategoryKind = 'income' | 'expense'
export type Method = 'pix' | 'boleto' | 'transfer' | 'card' | 'cash' | 'check'

type Ref = { uuid: string; name: string }

export interface Transaction {
  uuid: string
  kind: 'payment' | 'receipt' | 'reversal'
  direction: 'in' | 'out'
  method: Method | null
  /** Forma de pagamento cadastrada escolhida na baixa (o tipo continua em `method`). */
  payment_method?: Ref | null
  /** Para onde foi o pagamento (conta ou PIX do fornecedor), como era na hora da baixa. */
  destination?: string | null
  occurred_on: string
  amount: string
  interest: string
  penalty: string
  discount: string
  reason: string | null
  reversed: boolean
  account?: Ref
  created_by?: Ref | null
  title?: { uuid: string; direction: Direction; description: string }
}

export const TAX_LABELS = {
  inss: 'INSS',
  iss: 'ISS',
  irrf: 'IRRF',
  retencao_tecnica: 'Retenção técnica',
  pis: 'PIS',
  cofins: 'COFINS',
  csll: 'CSLL',
} as const
export type TaxKey = keyof typeof TAX_LABELS
export interface TitleTax {
  key: TaxKey
  percent: string
  retain: boolean
  value: string
}

export interface Title {
  stage?: string | null
  uuid: string
  direction: Direction
  description: string
  document_number: string | null
  installment_number: number
  installments_total: number
  issue_date: string
  due_date: string
  amount: string
  interest: string
  penalty: string
  discount: string
  amount_paid: string
  taxes: TitleTax[] | null
  /** Soma dos impostos marcados para reter; já descontada de `balance`. */
  retention_total: string
  balance: string
  status: TitleStatus
  overdue: boolean
  notes: string | null
  cancel_reason: string | null
  party: (Ref & { bank_accounts?: { bank?: string | null; agency?: string | null; account?: string | null; pix_type?: string | null; pix_key?: string | null }[] }) | null
  company?: Ref
  project?: { uuid: string; code: string; name: string } | null
  contract?: { uuid: string; code: string } | null
  category?: Ref | null
  /** Linha digitável ou código de barras do boleto (só dígitos) e chave ou "copia e cola" do PIX. */
  boleto_line?: string | null
  pix_code?: string | null
  /** Rateio entre centros de custo (percentual e valor de cada um). */
  allocations?: TitleAllocation[]
  /** Veio de um pagamento do RH: muda só por lá. */
  from_hr?: boolean
  hr_payment_uuid?: string | null
  transactions?: Transaction[]
  abilities?: { edit: boolean; cancel: boolean; settle: boolean; reverse: boolean }
}

export interface TitleAllocation {
  cost_center: { uuid: string; code: string; name: string }
  percent: string
  amount: string
}

export interface PaymentMethod {
  uuid: string
  name: string
  kind: Method
  status: 'active' | 'inactive'
}

export interface CostCenter {
  uuid: string
  code: string
  name: string
  status: 'active' | 'inactive'
}

export interface Account {
  uuid: string
  name: string
  kind: AccountKind
  status: 'active' | 'inactive'
  opening_balance: string
  opening_date: string
  /** null = quem consulta não vê a organização inteira */
  balance: string | null
  account_number?: string | null
  branch?: BankBranch | null
  company: Ref
}

export interface Category {
  uuid: string
  name: string
  kind: CategoryKind
  status: 'active' | 'inactive'
  parent_uuid?: string | null
}

export interface Statement {
  uuid: string
  file_name: string
  status: 'open' | 'finished'
  period_start: string
  period_end: string
  account: Ref
  total: number
  pending: number
  /** só na resposta do envio: o arquivo parece ser de outra conta */
  warning?: string | null
}
export interface StatementCandidate {
  direction: Direction
  title_uuid: string
  transaction_uuid: string | null
  description: string
  date: string
  amount: string
}
export interface StatementLine {
  uuid: string
  posted_on: string
  amount: string
  description: string
  reconciled: { direction: Direction; title_uuid: string; description: string; date: string } | null
  candidates: StatementCandidate[]
}
export type StatementDetail = Statement & { lines: StatementLine[] }
export type Stage = { value: string; name: string; depth: number }

export interface BankBranch {
  cnpj: string
  code: string | null
  name: string | null
  bank_code: string
  bank: string
  state: string
  city: string
  address: string
}

export interface Options {
  companies: (Ref & { state?: string | null; city?: string | null })[]
  suppliers: (Ref & { company_uuid: string | null })[]
  customers: (Ref & { company_uuid: string | null })[]
  projects: (Ref & { code: string; company_uuid: string | null })[]
  contracts: { uuid: string; code: string; kind: 'customer' | 'supplier'; project_uuid: string | null; party_uuid: string | null }[]
}

export interface EntryTotals {
  income_open: string
  expense_open: string
  income_confirmed: string
  expense_confirmed: string
  result: string
  income_total: string
  expense_total: string
}
export type EntryGroup = { name: string; income: string; expense: string }
export type Entry = Title & { entry_date: string; running_balance: string }
export type Entries = Page<Entry> & { previous_balance: string; totals: EntryTotals; by_category: EntryGroup[]; by_project: EntryGroup[]; by_cost_center: EntryGroup[] }

export type ResultLine = { name: string; values: string[]; total: string }
export interface ResultBlock {
  name: string
  income: ResultLine[]
  expense: ResultLine[]
  income_total: ResultLine
  expense_total: ResultLine
  result: ResultLine
}
export type ResultReport = { months: string[]; total: ResultBlock; groups: ResultBlock[] }
export type ReportTable = { title: string; columns: string[]; show_zero?: boolean; rows: { label: string; cells: (string | null)[]; strong: boolean; indent?: number }[] }
export type ReportData = ResultReport | { tables: ReportTable[] }
export interface LayoutNode {
  name: string
  categories: string[]
  /** "due:iss" (a pagar) ou "retained:iss" (retido) */
  taxes: string[]
}
export type LayoutGroup = LayoutNode & { kind: 'sum' | 'result'; children: LayoutNode[] }
export interface ReportLayout {
  uuid: string
  /** o modelo padrão do sistema: editável, sem exclusão */
  standard?: boolean
  name: string
  structure: LayoutGroup[]
  income_tax: 'detail' | 'net'
  expense_tax: 'detail' | 'gross'
}

export type Total = { count: number; value: string }
export type Totals = { open: Total; overdue: Total; next_7_days: Total }
export type CashMonth = { month: string; realized_in: string; realized_out: string; forecast_in: string; forecast_out: string }

export interface Summary {
  date: string
  payables: Totals
  receivables: Totals
  balance: string | null
  cash_flow: CashMonth[] | null
}

type Body = Record<string, unknown>
const data = <T,>(r: { data: T }) => r.data
const send = <T,>(path: string, body: Body, method: 'POST' | 'PUT' = 'POST') => http<{ data: T }>(`/finance${path}`, { method, body }).then(data)
const get = <T,>(path: string) => http<{ data: T }>(`/finance${path}`).then(data)

export interface Transfer {
  uuid: string
  amount: string
  occurred_on: string
  description: string | null
  from_account: { uuid: string; name: string } | null
  to_account: { uuid: string; name: string } | null
  created_by: { uuid: string; name: string } | null
  canceled: boolean
  canceled_at: string | null
  cancel_reason: string | null
}

export const financeApi = {
  transfers: () => get<Transfer[]>('/transfers'),
  transfer: (body: Body) => send<Transfer>('/transfers', body),
  cancelTransfer: (uuid: string, reason: string) => send<Transfer>(`/transfers/${uuid}/cancel`, { reason }),
  summary: () => get<Summary>('/summary'),
  options: () => get<Options>('/options'),
  accounts: () => get<Account[]>('/accounts'),
  categories: () => get<Category[]>('/categories'),
  paymentMethods: () => get<PaymentMethod[]>('/payment-methods'),
  savePaymentMethod: (body: Body, uuid?: string) => send<PaymentMethod>(uuid ? `/payment-methods/${uuid}` : '/payment-methods', body, uuid ? 'PUT' : 'POST'),
  costCenters: () => get<CostCenter[]>('/cost-centers'),
  saveCostCenter: (body: Body, uuid?: string) => send<CostCenter>(uuid ? `/cost-centers/${uuid}` : '/cost-centers', body, uuid ? 'PUT' : 'POST'),
  stages: (project_uuid: string) => http<{ data: { base: Stage[]; planning: Stage[] } }>('/finance/stages', { query: { project_uuid } }).then(data),
  statements: () => get<Statement[]>('/statements'),
  statement: (uuid: string, query: Query) => http<{ data: StatementDetail }>(`/finance/statements/${uuid}`, { query }).then(data),
  uploadStatement: (account: string, file: File) => {
    const body = new FormData()
    body.append('account_uuid', account)
    body.append('file', file)
    return http<{ data: Statement }>('/finance/statements', { method: 'POST', body }).then(data)
  },
  reconcile: (statement: string, line: string, body: Body) => http<void>(`/finance/statements/${statement}/lines/${line}/reconcile`, { method: 'POST', body }),
  unreconcile: (statement: string, line: string) => http<void>(`/finance/statements/${statement}/lines/${line}/reconcile`, { method: 'DELETE' }),
  reconcileAll: (statement: string, body: Body) => http<{ data: { reconciled: number } }>(`/finance/statements/${statement}/reconcile-all`, { method: 'POST', body }).then(data),
  finishStatement: (uuid: string) => http<void>(`/finance/statements/${uuid}/finish`, { method: 'POST' }),
  reopenStatement: (uuid: string) => http<void>(`/finance/statements/${uuid}/reopen`, { method: 'POST' }),
  removeStatement: (uuid: string) => http<void>(`/finance/statements/${uuid}`, { method: 'DELETE' }),
  bankCities: (state: string) => http<{ data: string[] }>('/finance/banks/cities', { query: { state } }).then(data),
  banks: (state: string, city: string) => http<{ data: { code: string; name: string }[] }>('/finance/banks', { query: { state, city } }).then(data),
  bankBranches: (state: string, city: string, bank_code: string) => http<{ data: BankBranch[] }>('/finance/bank-branches', { query: { state, city, bank_code } }).then(data),
  saveAccount: (body: Body, uuid?: string) => send<Account>(uuid ? `/accounts/${uuid}` : '/accounts', body, uuid ? 'PUT' : 'POST'),
  saveCategory: (body: Body, uuid?: string) => send<Category>(uuid ? `/categories/${uuid}` : '/categories', body, uuid ? 'PUT' : 'POST'),
  list: (direction: Direction, query?: Query) => http<Page<Title>>(`/finance/${direction}`, { query }),
  layouts: () => get<ReportLayout[]>('/report-layouts'),
  saveLayout: ({ uuid, ...body }: Omit<ReportLayout, 'uuid' | 'standard'> & { uuid?: string }) => send<ReportLayout>(uuid ? `/report-layouts/${uuid}` : '/report-layouts', body, uuid ? 'PUT' : 'POST'),
  removeLayout: (uuid: string) => http<void>(`/finance/report-layouts/${uuid}`, { method: 'DELETE' }),
  reportHeader: (company_uuid: string) => http<{ data: { name: string; lines: string[]; issued: string } }>('/finance/reports/header', { query: { company_uuid } }).then(data),
  reportXlsx: (body: Body) => httpDownload('/finance/reports/xlsx', { method: 'POST', body }),
  report: (kind: string, query: Query) => http<{ data: ReportData }>(`/finance/reports/${kind}`, { query }).then(data),
  entries: (query?: Query) => http<Entries>('/finance/entries', { query }),
  get: (direction: Direction, uuid: string) => get<Title>(`/${direction}/${uuid}`),
  saveTitle: (direction: Direction, body: Body, uuid?: string) => send<Title>(uuid ? `/${direction}/${uuid}` : `/${direction}`, body, uuid ? 'PUT' : 'POST'),
  cancel: (direction: Direction, uuid: string, reason: string) => send<Title>(`/${direction}/${uuid}/cancel`, { reason }),
  settle: (direction: Direction, uuid: string, body: Body) => send<Title>(`/${direction}/${uuid}/settlements`, body),
  reverse: (transaction: string, reason: string) => send<Transaction>(`/transactions/${transaction}/reversal`, { reason }),
  transactions: (query?: Query) => http<Page<Transaction>>('/finance/transactions', { query }),
}

export const directionMeta = {
  payables: { tab: 'A pagar', title: 'conta a pagar', party: 'Fornecedor', settle: 'Registrar pagamento', paid: 'Pago', categoryKind: 'expense' as CategoryKind },
  receivables: { tab: 'A receber', title: 'conta a receber', party: 'Cliente', settle: 'Registrar recebimento', paid: 'Recebido', categoryKind: 'income' as CategoryKind },
}

export const statusMeta: Record<TitleStatus, { label: string; tone: StatusTone }> = {
  open: { label: 'Em aberto', tone: 'neutral' },
  partial: { label: 'Parcial', tone: 'warning' },
  paid: { label: 'Quitado', tone: 'success' },
  canceled: { label: 'Cancelado', tone: 'neutral' },
}

export const methodLabels: Record<Method, string> = { pix: 'PIX', boleto: 'Boleto', transfer: 'Transferência', card: 'Cartão', cash: 'Dinheiro', check: 'Cheque' }
export const accountKindLabels: Record<AccountKind, string> = { bank: 'Banco', cash: 'Caixa', card: 'Cartão' }
export const transactionLabels = { payment: 'Pagamento', receipt: 'Recebimento', reversal: 'Estorno' }
