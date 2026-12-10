import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { Button } from '@/components/ui/button'
import { financeApi } from './api'
import { reportDefaults, reportDetails, reportKinds, reportQuery, ReportView } from './report'

/** Folha do relatório para imprimir ou salvar em PDF, sem o menu do app. */
export function ReportPrintPage() {
  const [params] = useSearchParams()
  const filters = Object.fromEntries(Object.entries(reportDefaults).map(([key, value]) => [key, params.get(key) ?? value])) as typeof reportDefaults
  const query = useQuery(reportQuery(filters))
  const header = useQuery({ queryKey: ['finance', 'report-header', filters.company_uuid], queryFn: () => financeApi.reportHeader(filters.company_uuid), staleTime: 0, gcTime: 0 })
  const options = useQuery({ queryKey: ['finance', 'options'], queryFn: financeApi.options })
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const project = options.data?.projects.find((p) => p.uuid === filters.project_uuid)
  const account = filters.kind === 'custom' ? accounts.data?.find((a) => a.uuid === filters.account_uuid)?.name : undefined

  return (
    <div className="mx-auto max-w-[100rem] p-4 print:p-0">
      <style>{'@page { size: A4 landscape; margin: 10mm }'}</style>
      <div className="mb-4 flex justify-between gap-2 print:hidden">
        <Link to={filters.kind === 'custom' ? '/financeiro/personalizados' : '/financeiro/relatorios'} className="link-text text-sm">Voltar aos relatórios</Link>
        <Button disabled={!header.data || !query.data} onClick={() => window.print()}>Imprimir ou salvar em PDF</Button>
      </div>
      <header className="border-primary mb-4 border-b-2 pb-3">
        <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-1">
          <div>
            <p className="text-lg font-semibold">{header.data?.name}</p>
            {header.data?.lines.map((line) => <p key={line} className="text-muted-foreground text-xs">{line}</p>)}
          </div>
          <p className="text-muted-foreground text-xs">{header.data?.issued}</p>
        </div>
        <h1 className="mt-3 text-base font-semibold">{params.get('title') || reportKinds[filters.kind]}</h1>
        {reportDetails(filters, project && `${project.code} · ${project.name}`, account).map((line) => <p key={line} className="text-xs">{line}</p>)}
      </header>
      <QueryBoundary query={query}>{(report) => <ReportView data={report} view={filters.view} />}</QueryBoundary>
    </div>
  )
}
