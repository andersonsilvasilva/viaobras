import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus, Table2, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { EmptyState } from '@/components/feedback/states'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { getErrorMessage } from '@/lib/api-error'
import { financeApi, type ReportLayout } from './api'
import { LayoutEditor } from './LayoutEditor'

/** Lista dos relatórios montados pela organização: visualizar na tabela, editar e excluir. */
export function LayoutList({ selected, onSelect }: { selected: string; onSelect: (uuid: string) => void }) {
  const { can } = useAuth()
  const { notify } = useToast()
  const client = useQueryClient()
  const layouts = useQuery({ queryKey: ['finance', 'layouts'], queryFn: financeApi.layouts })
  const [editing, setEditing] = useState<ReportLayout | 'new' | null>(null)
  const [removing, setRemoving] = useState<ReportLayout | null>(null)
  const manage = can('finance.manage')
  const refresh = () => client.invalidateQueries({ queryKey: ['finance'] })
  const remove = useMutation({
    mutationFn: financeApi.removeLayout,
    onSuccess: (_, uuid) => {
      if (uuid === selected) onSelect('')
      notify('success', 'Relatório excluído.')
      void refresh()
    },
    onError: (e) => notify('error', getErrorMessage(e)),
    onSettled: () => setRemoving(null),
  })

  return (
    <Panel
      title="Meus relatórios"
      actions={manage && <Button size="sm" onClick={() => setEditing('new')}><Plus className="size-4" /> Adicionar</Button>}
    >
      <QueryBoundary query={layouts}>
        {(list) =>
          list.length === 0 ? (
            <EmptyState title="Nenhum relatório criado" description='Use "Adicionar" para montar o primeiro.' />
          ) : (
            <ul className="divide-y">
              {list.map((l) => (
                <li key={l.uuid} className={`flex items-center gap-2 px-4 py-2 text-sm ${l.uuid === selected ? 'bg-primary-soft/50' : ''}`}>
                  <span className="min-w-0 flex-1 truncate font-medium">{l.name}</span>
                  <Button variant="ghost" size="icon-sm" aria-label={`Visualizar ${l.name} na tabela`} aria-pressed={l.uuid === selected} title="Visualizar o relatório na tabela" onClick={() => onSelect(l.uuid)}><Table2 /></Button>
                  {manage && (
                    <>
                      <Button variant="ghost" size="icon-sm" aria-label={`Editar ${l.name}`} title="Editar" onClick={() => setEditing(l)}><Pencil /></Button>
                      {!l.standard && <Button variant="ghost" size="icon-sm" aria-label={`Excluir ${l.name}`} title="Excluir" onClick={() => setRemoving(l)}><Trash2 /></Button>}
                    </>
                  )}
                </li>
              ))}
            </ul>
          )
        }
      </QueryBoundary>
      {editing && (
        <LayoutEditor
          layout={editing === 'new' ? undefined : editing}
          onClose={() => setEditing(null)}
          onSaved={(uuid) => {
            setEditing(null)
            onSelect(uuid)
            notify('success', 'Relatório salvo.')
            void refresh()
          }}
        />
      )}
      <ConfirmDialog
        open={removing !== null}
        title="Excluir relatório"
        description={`Excluir "${removing?.name ?? ''}"? Os lançamentos não são afetados.`}
        confirmLabel="Excluir"
        destructive
        onConfirm={() => removing && remove.mutate(removing.uuid)}
        onCancel={() => setRemoving(null)}
      />
    </Panel>
  )
}
