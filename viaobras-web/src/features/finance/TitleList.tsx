import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { Panel, TablePagination, TableToolbar } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { EmptyState } from '@/components/feedback/states'
import { SearchInput, SelectInput, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { formatDateOrDash } from '@/utils/format'
import { directionMeta, financeApi, statusMeta, type Direction } from './api'
import { money } from './form'
import { TitleDetailModal } from './TitleDetailModal'
import { TitleFormModal } from './TitleFormModal'

const PER_PAGE = 25

/** Contas a pagar ou a receber, por vencimento. */
export function TitleList({ direction, projectUuid, onClearProject }: { direction: Direction; projectUuid?: string; onClearProject?: () => void }) {
  const meta = directionMeta[direction]
  const { can } = useAuth()
  const client = useQueryClient()
  const [filters, setFilters] = useState({ q: '', status: 'unsettled', from: '', to: '' })
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [opened, setOpened] = useState<string | null>(null)
  const query = useQuery({
    queryKey: ['finance', 'titles', direction, filters, page, projectUuid ?? null],
    queryFn: () => financeApi.list(direction, { ...filters, project_uuid: projectUuid || undefined, page, per_page: PER_PAGE }),
    placeholderData: keepPreviousData,
  })
  const set = (key: keyof typeof filters) => (e: { target: { value: string } }) => {
    setFilters((f) => ({ ...f, [key]: e.target.value }))
    setPage(1)
  }

  return (
    <Panel>
      <TableToolbar>
        <SearchInput aria-label="Buscar por descrição ou documento" placeholder="Descrição ou documento" value={filters.q} onChange={set('q')} className="w-full sm:w-64" />
        <SelectInput aria-label="Situação" value={filters.status} onChange={set('status')} className="w-full sm:w-44">
          <option value="unsettled">Em aberto</option>
          <option value="overdue">Vencidos</option>
          <option value="paid">Quitados</option>
          <option value="canceled">Cancelados</option>
          <option value="">Todos</option>
        </SelectInput>
        <TextInput type="date" aria-label="Vencimento de" value={filters.from} onChange={set('from')} className="w-[calc(50%-0.4rem)] sm:w-40" />
        <TextInput type="date" aria-label="Vencimento até" value={filters.to} onChange={set('to')} className="w-[calc(50%-0.4rem)] sm:w-40" />
        {projectUuid && onClearProject && (
          <Button variant="outline" onClick={onClearProject}>Só desta obra · ver todas</Button>
        )}
        {can('finance.manage') && (
          <Button className="sm:ml-auto" onClick={() => setCreating(true)}><Plus className="size-4" /> Nova {meta.title}</Button>
        )}
      </TableToolbar>

      <QueryBoundary query={query}>
        {(result) =>
          result.data.length === 0 ? (
            <EmptyState title="Nenhum lançamento" description="Ajuste os filtros ou crie um lançamento." />
          ) : (
            <>
              <ul className="divide-y">
                {result.data.map((t) => (
                  <li key={t.uuid}>
                    <button type="button" onClick={() => setOpened(t.uuid)} className="hover:bg-primary-soft/50 grid w-full gap-1 px-4 py-3 text-left sm:grid-cols-[7rem_1fr_9rem_9rem] sm:items-center sm:gap-3">
                      <span className={t.overdue ? 'text-destructive text-sm font-semibold tabular-nums' : 'text-sm tabular-nums'}>{formatDateOrDash(t.due_date)}</span>
                      <span className="min-w-0">
                        <span className="block text-sm font-medium break-words">
                          {t.description}
                          {t.installments_total > 1 && <span className="text-muted-foreground"> ({t.installment_number}/{t.installments_total})</span>}
                        </span>
                        <span className="text-muted-foreground block text-xs">{[t.party?.name, t.project?.code, t.category?.name].filter(Boolean).join(' · ')}</span>
                      </span>
                      <span className="sm:text-right">
                        <span className="block text-sm font-semibold tabular-nums">{money(t.status === 'paid' || t.status === 'canceled' ? t.amount : t.balance)}</span>
                        {t.status === 'partial' && <span className="text-muted-foreground block text-xs">de {money(t.amount)}</span>}
                      </span>
                      <span className="sm:text-right">
                        <StatusBadge tone={t.overdue ? 'danger' : statusMeta[t.status].tone}>{t.overdue ? 'Vencido' : statusMeta[t.status].label}</StatusBadge>
                      </span>
                    </button>
                  </li>
                ))}
              </ul>
              <TablePagination page={result.meta.current_page} totalPages={result.meta.last_page} total={result.meta.total} pageSize={PER_PAGE} onPageChange={setPage} />
            </>
          )
        }
      </QueryBoundary>

      {creating && (
        <TitleFormModal
          direction={direction}
          onClose={() => setCreating(false)}
          onSaved={() => {
            setCreating(false)
            void client.invalidateQueries({ queryKey: ['finance'] })
            void client.invalidateQueries({ queryKey: ['overview'] })
          }}
        />
      )}
      {opened && <TitleDetailModal direction={direction} uuid={opened} onClose={() => setOpened(null)} />}
    </Panel>
  )
}
