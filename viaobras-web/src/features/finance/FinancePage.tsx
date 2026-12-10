import { useQuery } from '@tanstack/react-query'
import { useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { PageHeader } from '@/components/layout/PageHeader'
import { Tabs } from '@/components/layout/Tabs'
import { financeApi } from './api'
import { EntriesTab } from './EntriesTab'
import { ReconciliationTab } from './ReconciliationTab'
import { RegistersTab } from './RegistersTab'
import { ReportsTab } from './ReportsTab'
import { SummaryTab } from './SummaryTab'
import { TitleList } from './TitleList'

const TABS = [
  { id: 'resumo', label: 'Resumo' },
  { id: 'lancamentos', label: 'Lançamentos' },
  { id: 'pagar', label: 'A pagar' },
  { id: 'receber', label: 'A receber' },
  { id: 'personalizados', label: 'Relatórios personalizados' },
  { id: 'conciliacao', label: 'Conciliação' },
  { id: 'relatorios', label: 'Relatórios gerenciais' },
  { id: 'contas', label: 'Contas e categorias' },
]

/** Menu Financeiro (Fase 8A). A aba fica no endereço (/financeiro/lancamentos); os links antigos com ?aba= continuam valendo. */
export function FinancePage() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const { aba } = useParams()
  const wanted = aba ?? params.get('aba')
  const active = TABS.some((t) => t.id === wanted) ? wanted! : 'resumo'
  const project = params.get('obra') ?? ''
  const summary = useQuery({ queryKey: ['finance', 'summary'], queryFn: financeApi.summary })

  return (
    <>
      <PageHeader title="Financeiro" description="Contas a pagar, contas a receber, saldos e fluxo de caixa." />
      <Tabs tabs={TABS} active={active} onChange={(id) => navigate(`/financeiro${id === 'resumo' ? '' : `/${id}`}${(id === 'pagar' || id === 'receber') && project ? `?obra=${project}` : ''}`, { replace: true })} label="Seções do Financeiro">
        {active === 'resumo' && <QueryBoundary query={summary}>{(data) => <SummaryTab summary={data} />}</QueryBoundary>}
        {active === 'lancamentos' && <EntriesTab />}
        {active === 'pagar' && <TitleList key={`payables-${project}`} direction="payables" projectUuid={project} onClearProject={() => navigate(`/financeiro/${active}`, { replace: true })} />}
        {active === 'receber' && <TitleList key={`receivables-${project}`} direction="receivables" projectUuid={project} onClearProject={() => navigate(`/financeiro/${active}`, { replace: true })} />}
        {active === 'personalizados' && <ReportsTab key="personalizados" custom />}
        {active === 'conciliacao' && <ReconciliationTab />}
        {active === 'relatorios' && <ReportsTab key="gerenciais" />}
        {active === 'contas' && <RegistersTab seesOrganization={summary.data?.balance != null} />}
      </Tabs>
    </>
  )
}
