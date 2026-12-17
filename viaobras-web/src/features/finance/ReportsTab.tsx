import { keepPreviousData, useMutation, useQuery } from '@tanstack/react-query'
import { Download, Printer } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { Button, buttonVariants } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { saveBlob } from '@/lib/http'
import { financeApi, type ReportData } from './api'
import { LayoutList } from './LayoutList'
import { hasPeriod, reportTables, reportDefaults, reportDetails, reportKinds, reportQuery, ReportView } from './report'

/** Relatórios gerenciais (geral, por empresa e por obra) e, com `custom`, os montados pela organização. */
export function ReportsTab({ custom = false }: { custom?: boolean }) {
  const { notify } = useToast()
  const [filters, setFilters] = useState(() => (custom ? { ...reportDefaults, kind: 'custom' } : reportDefaults))
  const options = useQuery({ queryKey: ['finance', 'options'], queryFn: financeApi.options })
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const query = useQuery({ ...reportQuery(filters), placeholderData: keepPreviousData })
  const period = hasPeriod(filters.kind)
  // aviso a cada abertura da tela: só o confirmado aparece nos valores
  const [notice, setNotice] = useState(true)
  const pending = useQuery({ queryKey: ['finance', 'entries', 'pending'], queryFn: () => financeApi.entries({ status: 'unsettled', per_page: 1 }) })
  const waiting = pending.data?.meta.total ?? 0
  const set = (key: keyof typeof filters) => (e: { target: { value: string } }) => setFilters((f) => ({ ...f, [key]: e.target.value }))
  const layouts = useQuery({ queryKey: ['finance', 'layouts'], queryFn: financeApi.layouts, enabled: custom })
  const excel = useMutation({
    mutationFn: (data: ReportData) => {
      const title = custom ? (layouts.data?.find((l) => l.uuid === filters.layout)?.name ?? reportKinds.custom) : reportKinds[filters.kind as keyof typeof reportKinds]
      const project = options.data?.projects.find((p) => p.uuid === filters.project_uuid)
      const account = filters.kind === 'custom' ? accounts.data?.find((a) => a.uuid === filters.account_uuid)?.name : undefined
      const details = reportDetails(filters, project && `${project.code} · ${project.name}`, account)
      return financeApi.reportXlsx({ title, details, company_uuid: filters.company_uuid || null, tables: reportTables(data, filters.view) })
    },
    onSuccess: ({ blob, filename }) => saveBlob(blob, filename ?? 'relatorio.xlsx'),
    onError: (error) => notify('error', getErrorMessage(error)),
  })

  return (
    <div className="flex flex-col gap-4">
      <Modal
        open={notice}
        onClose={() => setNotice(false)}
        title="Atenção"
        size="md"
        footer={
          <>
            {waiting > 0 && <Link to="/financeiro?aba=lancamentos" className={buttonVariants({ variant: 'outline' })}>Ver lançamentos</Link>}
            <Button onClick={() => setNotice(false)}>Entendi</Button>
          </>
        }
      >
        <p className="text-sm">Para que os valores apareçam no relatório gerencial, os lançamentos precisam estar confirmados.</p>
        {pending.data && (
          <p className="mt-3 text-sm font-medium">
            {waiting === 0 ? 'Todos os lançamentos estão confirmados.' : waiting === 1 ? 'Há 1 lançamento aguardando confirmação.' : `Há ${waiting} lançamentos aguardando confirmação.`}
          </p>
        )}
        <p className="text-muted-foreground mt-3 text-xs">Fluxo de caixa, Contas em atraso e Orçado × realizado continuam mostrando também o que falta confirmar.</p>
      </Modal>
      <Panel className="grid gap-3 p-4 sm:grid-cols-3 xl:grid-cols-4">
        {!custom && (
          <FormField label="Relatório">
            <SelectInput value={filters.kind} onChange={set('kind')}>
              {Object.entries(reportKinds).filter(([value]) => value !== 'custom').map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </SelectInput>
          </FormField>
        )}
        <FormField label="Visão">
          <SelectInput value={filters.view} onChange={set('view')}>
            <option value="general">Geral</option>
            <option value="company">Por empresa</option>
            <option value="project">Por centro de custo (obra)</option>
            <option value="cost_center">Por centro de custo (cadastro)</option>
          </SelectInput>
        </FormField>
        {period && (
          <>
            <FormField label="De">
              <TextInput type="month" value={filters.from} onChange={set('from')} />
            </FormField>
            <FormField label="Até">
              <TextInput type="month" value={filters.to} onChange={set('to')} />
            </FormField>
          </>
        )}
        {filters.kind === 'custom' && (
          <>
          <FormField label="Data considerada">
            <SelectInput value={filters.date_by} onChange={set('date_by')}>
              <option value="confirmation">Confirmação</option>
              <option value="competence">Competência</option>
              <option value="due">Vencimento</option>
            </SelectInput>
          </FormField>
          <FormField label="Conta bancária">
            <SelectInput value={filters.account_uuid} onChange={set('account_uuid')}>
              <option value="">Todas</option>
              {accounts.data?.map((a) => <option key={a.uuid} value={a.uuid}>{a.name}</option>)}
            </SelectInput>
          </FormField>
          <FormField label="Colunas por">
            <SelectInput value={filters.group_by} onChange={set('group_by')}>
              <option value="day">Dia</option>
              <option value="week">Semana</option>
              <option value="month">Mês</option>
              <option value="quarter">Trimestre</option>
              <option value="year">Ano</option>
            </SelectInput>
          </FormField>
          </>
        )}
        {filters.kind === 'result' && (
          <FormField label="Considerar">
            <SelectInput value={filters.basis} onChange={set('basis')}>
              <option value="competence">Competência</option>
              <option value="cash">Caixa (pago e recebido)</option>
            </SelectInput>
          </FormField>
        )}
        <FormField label="Empresa">
          <SelectInput value={filters.company_uuid} onChange={set('company_uuid')}>
            <option value="">Todas</option>
            {options.data?.companies.map((c) => <option key={c.uuid} value={c.uuid}>{c.name}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Obra">
          <SelectInput value={filters.project_uuid} onChange={set('project_uuid')}>
            <option value="">Todas</option>
            <option value="none">Sem obra (administrativo)</option>
            {options.data?.projects.map((p) => <option key={p.uuid} value={p.uuid}>{p.code} · {p.name}</option>)}
          </SelectInput>
        </FormField>
      </Panel>

      {filters.kind === 'custom' && <LayoutList selected={filters.layout} onSelect={(layout) => setFilters((f) => ({ ...f, layout }))} />}

      {(filters.kind !== 'custom' || filters.layout !== '') && (
      <QueryBoundary query={query}>
        {(data) => (
          <>
            <div className="flex flex-wrap justify-end gap-2">
              <Button variant="outline" disabled={excel.isPending} onClick={() => excel.mutate(data)}><Download className="size-4" /> Excel</Button>
              <Link to={`/financeiro/relatorios/impressao?${new URLSearchParams({ ...filters, title: custom ? (layouts.data?.find((l) => l.uuid === filters.layout)?.name ?? '') : '' })}`} className={buttonVariants({ variant: 'outline' })}>
                <Printer className="size-4" aria-hidden /> PDF / imprimir
              </Link>
            </div>
            <ReportView data={data} view={filters.view} />
          </>
        )}
      </QueryBoundary>
      )}
    </div>
  )
}
