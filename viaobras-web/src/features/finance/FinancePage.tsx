import { useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'react-router-dom'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { PageHeader } from '@/components/layout/PageHeader'
import { Tabs } from '@/components/layout/Tabs'
import { financeApi } from './api'
import { EntriesTab } from './EntriesTab'
import { RegistersTab } from './RegistersTab'
import { ReportsTab } from './ReportsTab'
import { SummaryTab } from './SummaryTab'
import { TitleList } from './TitleList'

const TABS = [
  { id: 'resumo', label: 'Resumo' },
  { id: 'lancamentos', label: 'Lançamentos' },
  { id: 'pagar', label: 'A pagar' },
  { id: 'receber', label: 'A receber' },
  { id: 'relatorios', label: 'Relatórios gerenciais' },
  { id: 'contas', label: 'Contas e categorias' },
]

/** Menu Financeiro (Fase 8A). A aba fica na URL, para os avisos da Visão geral abrirem direto nela. */
export function FinancePage() {
  const [params, setParams] = useSearchParams()
  const active = TABS.some((t) => t.id === params.get('aba')) ? params.get('aba')! : 'resumo'
  const project = params.get('obra') ?? ''
  const summary = useQuery({ queryKey: ['finance', 'summary'], queryFn: financeApi.summary })

  return (
    <>
      <PageHeader title="Financeiro" description="Contas a pagar, contas a receber, saldos e fluxo de caixa." />
      <Tabs tabs={TABS} active={active} onChange={(id) => setParams(id === 'pagar' || id === 'receber' ? { aba: id, ...(project ? { obra: project } : {}) } : { aba: id }, { replace: true })} label="Seções do Financeiro">
        {active === 'resumo' && <QueryBoundary query={summary}>{(data) => <SummaryTab summary={data} />}</QueryBoundary>}
        {active === 'lancamentos' && <EntriesTab />}
        {active === 'pagar' && <TitleList key={`payables-${project}`} direction="payables" projectUuid={project} onClearProject={() => setParams({ aba: 'pagar' }, { replace: true })} />}
        {active === 'receber' && <TitleList key={`receivables-${project}`} direction="receivables" projectUuid={project} onClearProject={() => setParams({ aba: 'receber' }, { replace: true })} />}
        {active === 'relatorios' && <ReportsTab />}
        {active === 'contas' && <RegistersTab seesOrganization={summary.data?.balance != null} />}
      </Tabs>
    </>
  )
}
