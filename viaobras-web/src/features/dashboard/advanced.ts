import type { StatusTone } from '@/components/data-display/indicators'
import { http } from '@/lib/http'
import type { OverviewStatus } from './api'

/** Dashboard avançado (plano Pro em diante). Bloco `null` = a pessoa não tem a permissão do módulo. */

export type Light = 'ok' | 'warning' | 'danger'

export interface BoardProject {
  uuid: string
  code: string
  name: string
  status: OverviewStatus
  expected_end_date: string | null
  planned_percent: number | null
  physical_percent: number
  budget: string | null
  actual: string | null
  financial_percent: number | null
  deadline: Light | null
  cost: Light | null
}

interface Pair<T> {
  current: T
  previous: T
}

export interface Ranked {
  name: string
  value: string
}

export interface Advanced {
  available: true
  date: string
  from: string
  to: string
  previous: { from: string; to: string }
  options: { uuid: string; code: string; name: string }[]
  comparison: { cash_in: Pair<string> | null; cash_out: Pair<string> | null; tasks_completed: Pair<number> | null; diaries: Pair<number> | null }
  projects: BoardProject[] | null
  curve: { month: string; planned: string; actual: string | null }[] | null
  forecast: {
    balance: string | null
    overdue_in: string
    overdue_out: string
    periods: { days: number; in: string; out: string; projected: string | null }[]
  } | null
  costs: { total: string; by_category: Ranked[]; by_project: Ranked[]; suppliers: Ranked[] } | null
  orders: { count: number; value: string } | null
  stock: string | null
  labor: { days: number; total: string } | null
}

export interface AdvancedFilters {
  from: string
  to: string
  project_uuid: string
}

/** Só os filtros preenchidos; período pela metade não é enviado (o servidor usa o padrão). */
export function advancedQuery(filters: AdvancedFilters): string {
  const params = new URLSearchParams()
  if (filters.from && filters.to) {
    params.set('from', filters.from)
    params.set('to', filters.to)
  }
  if (filters.project_uuid) params.set('project_uuid', filters.project_uuid)
  const text = params.toString()
  return text ? `?${text}` : ''
}

export const advancedApi = {
  get: (filters: AdvancedFilters) => http<{ data: Advanced | { available: false } }>(`/overview/advanced${advancedQuery(filters)}`).then((r) => r.data),
}

/** Variação em relação ao período anterior; sem base de comparação, não inventa percentual. */
export function change(current: number, previous: number): string {
  if (previous === 0) return current === 0 ? 'igual ao período anterior' : 'sem movimento no período anterior'
  const percent = Math.round(((current - previous) / Math.abs(previous)) * 100)
  if (percent === 0) return 'igual ao período anterior'
  return `${percent > 0 ? '+' : '−'}${Math.abs(percent)}% sobre o período anterior`
}

export const lightInfo: Record<Light, { label: string; tone: StatusTone }> = {
  ok: { label: 'No previsto', tone: 'success' },
  warning: { label: 'Atenção', tone: 'warning' },
  danger: { label: 'Crítico', tone: 'danger' },
}
