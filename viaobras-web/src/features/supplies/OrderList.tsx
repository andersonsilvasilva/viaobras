import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock, FileCheck2, Hourglass, Save } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel, TablePagination, TableToolbar } from '@/components/data-display/DataTable'
import { StatCard, StatusBadge } from '@/components/data-display/indicators'
import { EmptyState, ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { getErrorMessage } from '@/lib/api-error'
import { money, orderStatusMeta, purchasingApi } from './api'

const PER_PAGE = 25

/** Pedidos de compra de todas as obras que a pessoa vê, com indicadores e o limite de dois aprovadores. */
export function OrderList() {
  const { can } = useAuth()
  const navigate = useNavigate()
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)

  const query = useQuery({
    queryKey: ['purchase-orders', 'list', status, page],
    queryFn: () => purchasingApi.orders({ status: status || undefined, page, per_page: PER_PAGE }),
    placeholderData: keepPreviousData,
  })
  const summary = useQuery({ queryKey: ['purchase-orders', 'summary'], queryFn: () => purchasingApi.ordersSummary() })
  const rows = query.data?.data ?? []
  const count = (n: number | undefined) => (n === undefined ? '—' : String(n))

  return (
    <div className="flex flex-col gap-4">
      <div className="grid gap-3 sm:grid-cols-3">
        <StatCard label="Aguardando aprovação" value={count(summary.data?.pending)} icon={Clock} />
        <StatCard label="Aprovados, a emitir" value={count(summary.data?.approved)} icon={Hourglass} />
        <StatCard label="Emitidos" value={count(summary.data?.issued)} icon={FileCheck2} />
      </div>

      {can('settings.manage') && summary.data && <LimitPanel current={summary.data.two_level_limit} />}

      <Panel>
        <TableToolbar>
          <FormField label="Situação" className="w-full sm:w-52">
            <SelectInput value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
              <option value="">Todas</option>
              {Object.entries(orderStatusMeta).map(([k, m]) => <option key={k} value={k}>{m.label}</option>)}
            </SelectInput>
          </FormField>
        </TableToolbar>

        {query.isPending ? (
          <LoadingState />
        ) : query.isError ? (
          <ErrorState error={query.error} onRetry={() => query.refetch()} />
        ) : rows.length === 0 ? (
          <EmptyState
            title={status ? 'Nenhum pedido com este filtro' : 'Nenhum pedido de compra ainda'}
            description={status ? 'Ajuste o filtro.' : 'Abra a solicitação aprovada e faça uma cotação ou um pedido direto.'}
          />
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="w-full min-w-max text-sm">
                <caption className="sr-only">Pedidos de compra</caption>
                <thead>
                  <tr className="bg-muted/60 text-muted-foreground border-b text-left text-xs uppercase">
                    <th scope="col" className="px-3 py-2.5 font-medium">Número</th>
                    <th scope="col" className="px-3 py-2.5 font-medium">Obra</th>
                    <th scope="col" className="px-3 py-2.5 font-medium">Fornecedor</th>
                    <th scope="col" className="px-3 py-2.5 font-medium">Solicitação</th>
                    <th scope="col" className="px-3 py-2.5 text-right font-medium">Valor</th>
                    <th scope="col" className="px-3 py-2.5 font-medium">Situação</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((o) => (
                    <tr key={o.uuid} className="hover:bg-primary-soft/50 cursor-pointer border-b last:border-0" onClick={() => navigate(`/suprimentos/pedidos/${o.uuid}`)}>
                      <td className="px-3 py-2.5 font-medium">
                        <Link to={`/suprimentos/pedidos/${o.uuid}`} className="hover:text-primary underline-offset-2 hover:underline" onClick={(e) => e.stopPropagation()}>{o.code}</Link>
                        {o.direct && <span className="ml-2"><StatusBadge tone="warning">Sem cotação</StatusBadge></span>}
                      </td>
                      <td className="max-w-64 truncate px-3 py-2.5">{o.project?.name}</td>
                      <td className="px-3 py-2.5">{o.supplier?.name}</td>
                      <td className="px-3 py-2.5">{o.request?.code}</td>
                      <td className="px-3 py-2.5 text-right tabular-nums">{money(o.total_value)}</td>
                      <td className="px-3 py-2.5"><StatusBadge tone={orderStatusMeta[o.status].tone}>{orderStatusMeta[o.status].label}</StatusBadge></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <TablePagination page={query.data.meta.current_page} totalPages={query.data.meta.last_page} total={query.data.meta.total} pageSize={PER_PAGE} onPageChange={setPage} />
          </>
        )}
      </Panel>
    </div>
  )
}

/** Valor do pedido acima do qual são necessários dois aprovadores. Em branco = sempre um aprovador só. */
function LimitPanel({ current }: { current: string | null }) {
  const { notify } = useToast()
  const client = useQueryClient()
  const [value, setValue] = useState(current === null ? '' : String(Number(current)).replace('.', ','))
  const invalid = value.trim() !== '' && !/^\d{1,11}([.,]\d{1,2})?$/.test(value.trim())
  const save = useMutation({
    mutationFn: () => purchasingApi.saveLimit(value.trim().replace(',', '.')),
    onSuccess: () => {
      notify('success', 'Limite salvo. Vale para os próximos pedidos enviados.')
      client.invalidateQueries({ queryKey: ['purchase-orders', 'summary'] })
    },
    onError: (e) => notify('error', 'Não foi possível salvar', getErrorMessage(e)),
  })
  return (
    <Panel title="Limite para dois aprovadores">
      <div className="flex flex-wrap items-end gap-3 p-4">
        <FormField label="Pedidos acima de (R$)" hint="Em branco: um aprovador basta, qualquer que seja o valor." error={invalid ? 'Informe um valor, como 10.000,00' : undefined} className="w-56">
          <TextInput inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} />
        </FormField>
        <Button size="lg" variant="outline" disabled={invalid || save.isPending} onClick={() => save.mutate()}>
          <Save className="size-4" /> Salvar limite
        </Button>
      </div>
    </Panel>
  )
}
