import type { StatusTone } from '@/components/data-display/indicators'
import type { CashMonth, Summary } from '@/features/finance/api'
import { projectStatusMeta } from '@/features/shared'
import { http } from '@/lib/http'

/** Visão geral: números do que o sistema já registra. Bloco `null` = a pessoa não tem a permissão do módulo. */

export type OverviewStatus = 'planning' | 'in_progress' | 'paused' | 'delayed' | 'completed' | 'canceled'

export interface OverviewProject {
  uuid: string
  code: string
  name: string
  status: OverviewStatus
  progress: number
  expected_end_date: string | null
  late: boolean
  late_tasks: number | null
}

export interface OverviewCharts {
  budget_vs_actual: { project: string; budget: string; actual: string }[] | null
  budget_totals: { budget: string; actual: string } | null
  monthly_performance: { month: string; completed: number }[] | null
  cost_distribution: { name: string; value: string }[] | null
  recent_projects: { uuid: string; code: string; name: string; status: OverviewStatus; progress: number }[] | null
  pending_tasks: { name: string; planned_end: string; percent: number; project: { uuid: string; name: string } }[] | null
  recent_transactions: { kind: string; direction: 'in' | 'out'; amount: string; occurred_on: string; description: string | null }[] | null
}

type Contracts = { active: number; value: string }

export interface Overview {
  date: string
  projects: {
    total: number
    in_progress: number
    completed: number
    late: number
    by_status: { status: OverviewStatus; total: number }[]
    open: OverviewProject[]
  } | null
  schedule: { late_tasks: number } | null
  budgets: { total: number; in_review: number; approved: number; approved_value: string } | null
  contracts: { customer: Contracts; supplier: Contracts } | null
  supplies: { pending: number; late: number; urgent: number; awaiting_my_approval: number } | null
  measurements: { submitted: number; awaiting_my_approval: number; to_bill: number | null } | null
  diaries: { drafts: number; submitted: number; awaiting_my_approval: number; projects_without_today: number } | null
  finance: (Pick<Summary, 'payables' | 'receivables' | 'balance'> & { cash_flow?: CashMonth[] | null }) | null
  employees: { active: number } | null
  charts: OverviewCharts
}

export const overviewApi = { get: () => http<{ data: Overview }>('/overview').then((r) => r.data) }

export const statusInfo = (status: OverviewStatus): { label: string; tone: StatusTone } =>
  status === 'canceled' ? { label: 'Cancelada', tone: 'neutral' } : projectStatusMeta[status]

export interface Attention {
  key: string
  tone: 'danger' | 'warning' | 'primary'
  text: string
  to: string
}

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`

/** O que pede ação agora, do mais grave ao informativo; só o que tem quantidade. */
export function attentionItems(o: Overview): Attention[] {
  const items: [number, Attention['tone'], string, string, string, string][] = [
    [o.projects?.late ?? 0, 'danger', 'late-projects', 'obra em atraso', 'obras em atraso', '/obras'],
    [o.schedule?.late_tasks ?? 0, 'danger', 'late-tasks', 'atividade do cronograma vencida', 'atividades do cronograma vencidas', '/obras'],
    [o.finance?.payables.overdue.count ?? 0, 'danger', 'late-payables', 'conta a pagar vencida', 'contas a pagar vencidas', '/financeiro?aba=pagar'],
    [o.finance?.receivables.overdue.count ?? 0, 'warning', 'late-receivables', 'conta a receber vencida', 'contas a receber vencidas', '/financeiro?aba=receber'],
    [o.measurements?.awaiting_my_approval ?? 0, 'warning', 'measurements-approval', 'medição aguardando a sua aprovação', 'medições aguardando a sua aprovação', '/obras'],
    [o.measurements?.to_bill ?? 0, 'primary', 'measurements-to-bill', 'medição aprovada fora do Financeiro', 'medições aprovadas fora do Financeiro', '/obras'],
    [o.supplies?.late ?? 0, 'danger', 'late-requests', 'solicitação de material atrasada', 'solicitações de material atrasadas', '/suprimentos'],
    [o.supplies?.awaiting_my_approval ?? 0, 'warning', 'approve-requests', 'solicitação aguardando a sua aprovação', 'solicitações aguardando a sua aprovação', '/suprimentos'],
    [o.diaries?.awaiting_my_approval ?? 0, 'warning', 'approve-diaries', 'RDO aguardando a sua aprovação', 'RDOs aguardando a sua aprovação', '/diario-de-obras'],
    [o.diaries?.projects_without_today ?? 0, 'warning', 'missing-diary', 'obra em andamento sem o RDO de hoje', 'obras em andamento sem o RDO de hoje', '/diario-de-obras'],
    [o.budgets?.in_review ?? 0, 'primary', 'budgets-review', 'orçamento em revisão', 'orçamentos em revisão', '/orcamentos'],
  ]
  return items.flatMap(([n, tone, key, one, many, to]) => (n > 0 ? [{ key, tone, to, text: plural(n, one, many) }] : []))
}
