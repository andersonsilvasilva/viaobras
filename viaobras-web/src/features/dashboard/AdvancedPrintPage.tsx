import { useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { advancedApi } from './advanced'
import { AdvancedReport } from './AdvancedDashboard'

/** Folha do Dashboard avançado para imprimir ou salvar em PDF, sem o menu do app. */
export function AdvancedPrintPage() {
  const { me } = useAuth()
  const [params] = useSearchParams()
  const filters = { from: params.get('from') ?? '', to: params.get('to') ?? '', project_uuid: params.get('project_uuid') ?? '' }
  const query = useQuery({ queryKey: ['overview', 'advanced', filters], queryFn: () => advancedApi.get(filters) })
  const data = query.data?.available ? query.data : null
  const project = data?.options.find((p) => p.uuid === filters.project_uuid)

  return (
    <div className="mx-auto flex max-w-[100rem] flex-col gap-4 p-4 print:p-0">
      <style>{'@page { size: A4 landscape; margin: 10mm }'}</style>
      <div className="flex justify-between gap-2 print:hidden">
        <Link to="/?aba=avancado" className="link-text text-sm">Voltar ao dashboard</Link>
        <Button disabled={!data} onClick={() => window.print()}>Imprimir ou salvar em PDF</Button>
      </div>
      <header className="border-primary border-b-2 pb-3">
        <p className="text-lg font-semibold">{me?.active_tenant?.name}</p>
        <h1 className="text-base font-semibold">Dashboard avançado</h1>
        <p className="text-xs">{project ? `Obra: ${project.code} · ${project.name}` : 'Todas as obras'}</p>
      </header>
      <QueryBoundary query={query}>
        {(result) => (result.available ? <AdvancedReport data={result} printing /> : <p className="text-sm">O Dashboard avançado faz parte do plano Pro.</p>)}
      </QueryBoundary>
    </div>
  )
}
