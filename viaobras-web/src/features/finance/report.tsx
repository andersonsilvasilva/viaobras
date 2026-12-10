import type { ReportTable } from './api'
import { EmptyState } from '@/components/feedback/states'
import { ReportTables } from './ReportTables'
import { monthName, ResultSummary, ResultTable } from './ResultTable'
import { financeApi, type ReportData } from './api'

const year = new Date().getFullYear()

export const reportDefaults = {
  kind: 'result',
  view: 'general',
  from: `${year}-01`,
  to: `${year}-12`,
  basis: 'competence',
  company_uuid: '',
  project_uuid: '',
  layout: '',
  group_by: 'month',
  date_by: 'competence',
  account_uuid: '',
}
export type ReportFilters = typeof reportDefaults

export const reportKinds: Record<string, string> = {
  result: 'Resultado',
  'cash-flow': 'Fluxo de caixa',
  overdue: 'Contas em atraso',
  budget: 'Orçado × realizado por obra',
  custom: 'Relatório personalizado',
}
/** Resultado, Fluxo de caixa e o personalizado são por período; os outros olham a situação de hoje. */
export const hasPeriod = (kind: string) => kind === 'result' || kind === 'cash-flow' || kind === 'custom'

export const reportQuery = (filters: ReportFilters) => ({
  queryKey: ['finance', 'report', filters],
  queryFn: (): Promise<ReportData> => financeApi.report(filters.kind, filters),
  enabled: filters.from !== '' && filters.to !== '' && (filters.kind !== 'custom' || filters.layout !== ''),
})

const isEmpty = (data: ReportData) => ('tables' in data ? data.tables.length === 0 : data.total.income.length + data.total.expense.length === 0)

export function ReportView({ data, view }: { data: ReportData; view: string }) {
  if (isEmpty(data)) return <EmptyState title="Nada para mostrar" description="Ajuste o período ou os filtros." />
  if ('tables' in data) return <ReportTables tables={data.tables} />
  return (
    <div className="flex flex-col gap-4">
      {view !== 'general' && <ResultSummary title={view === 'company' ? 'por empresa' : 'por obra'} blocks={data.groups} />}
      {view !== 'general' && data.groups.map((g) => <ResultTable key={g.name} title={g.name} months={data.months} block={g} />)}
      <ResultTable title={view === 'general' ? 'Resultado geral' : 'Total geral'} months={data.months} block={data.total} />
    </div>
  )
}

/** Cabeçalho e linhas da planilha. */
const dateByLabels: Record<string, string> = { confirmation: 'Confirmação', competence: 'Competência', due: 'Vencimento' }
const viewLabels: Record<string, string> = { general: 'Geral', company: 'Por empresa', project: 'Por obra' }

/** Linhas do cabeçalho que dizem o que o relatório considerou. Empresa e quem gerou vêm da API. */
export function reportDetails(filters: typeof reportDefaults, project?: string, account?: string): string[] {
  const basis =
    filters.kind === 'result' ? (filters.basis === 'cash' ? 'Caixa (pago e recebido)' : 'Competência') : filters.kind === 'custom' ? (dateByLabels[filters.date_by] ?? 'Competência') : null
  const month = (value: string) => value.split('-').reverse().join('/')
  return [
    hasPeriod(filters.kind) ? `Período: ${month(filters.from)} a ${month(filters.to)}` : '',
    basis ? `Data considerada: ${basis} · somente lançamentos confirmados` : '',
    `Visão: ${viewLabels[filters.view] ?? 'Geral'} · Obra: ${filters.project_uuid === 'none' ? 'Sem obra (administrativo)' : (project ?? 'Todas')}${account ? ` · Conta bancária: ${account}` : ''}`,
  ].filter(Boolean)
}

export function reportTables(data: ReportData, view: string): ReportTable[] {
  if ('tables' in data) return data.tables
  const columns = [...data.months.map(monthName), 'Total']
  const blocks = view === 'general' ? [data.total] : [...data.groups, data.total]
  return blocks.map((b) => {
    const row = (line: (typeof b)['result'], strong: boolean) => ({ label: line.name, cells: [...line.values, line.total], strong, indent: strong ? 0 : 1 })
    return {
      title: b.name,
      columns,
      rows: [row(b.income_total, true), ...b.income.map((l) => row(l, false)), row(b.expense_total, true), ...b.expense.map((l) => row(l, false)), row(b.result, true)],
    }
  })
}
