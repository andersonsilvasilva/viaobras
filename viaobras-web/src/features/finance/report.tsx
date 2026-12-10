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
export function reportCsvRows(data: ReportData, view: string): [string[], string[][]] {
  if ('tables' in data) {
    return [['Quadro', 'Nome'], data.tables.flatMap((t) => [['', '', ...t.columns], ...t.rows.map((r) => [t.title, r.label, ...r.cells.map((c) => c ?? '')])])]
  }
  const blocks = view === 'general' ? [data.total] : [...data.groups, data.total]
  const rows = blocks.flatMap((b) =>
    [b.income_total, ...b.income, b.expense_total, ...b.expense, b.result].map((line) => [b.name, line.name, ...line.values, line.total]),
  )
  return [['Grupo', 'Categoria', ...data.months.map(monthName), 'Total'], rows]
}
