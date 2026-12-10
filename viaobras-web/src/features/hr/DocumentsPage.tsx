import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CloudDownload, Copy, Folder, Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel, TablePagination, TableToolbar } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { ConfirmDialog, Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { EmptyState } from '@/components/feedback/states'
import { FormField, SearchInput, SelectInput, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { getErrorMessage } from '@/lib/api-error'
import { downloadFolder, folderApi, type Folder as HrFolder } from './folders'

const PER_PAGE = 20

/** RH → Documentos: as pastas e a situação da documentação de cada uma. */
export function DocumentsPage() {
  const { can } = useAuth()
  const { notify } = useToast()
  const client = useQueryClient()
  const [search, setSearch] = useState('')
  const [situation, setSituation] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<{ uuid?: string; name: string } | null>(null)
  const [removing, setRemoving] = useState<HrFolder | null>(null)
  const query = useQuery({ queryKey: ['hr', 'folders'], queryFn: folderApi.list })
  const manage = can('hr.manage')
  const done = (message: string) => {
    notify('success', message)
    void client.invalidateQueries({ queryKey: ['hr', 'folders'] })
  }
  const fail = (e: unknown) => notify('error', getErrorMessage(e))
  const save = useMutation({
    mutationFn: (folder: { uuid?: string; name: string }) => folderApi.save(folder.name.trim(), folder.uuid),
    onSuccess: () => {
      done('Pasta salva.')
      setEditing(null)
    },
    onError: fail,
  })
  const duplicate = useMutation({ mutationFn: folderApi.duplicate, onSuccess: () => done('Pasta copiada.'), onError: fail })
  const remove = useMutation({ mutationFn: folderApi.remove, onSuccess: () => done('Pasta excluída.'), onError: fail, onSettled: () => setRemoving(null) })

  return (
    <>
      <PageHeader title="Documentos" description="Pastas de documentos do RH, com a validade de cada arquivo." />
      <Panel>
        <TableToolbar>
          <SearchInput aria-label="Filtrar por nome" placeholder="Filtrar por nome" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} className="w-full sm:w-64" />
          <SelectInput aria-label="Documentação" value={situation} onChange={(e) => { setSituation(e.target.value); setPage(1) }} className="w-full sm:w-44">
            <option value="">Todas as situações</option>
            <option value="regular">Regular</option>
            <option value="expired">Vencida</option>
          </SelectInput>
          {manage && (
            <Button className="sm:ml-auto" onClick={() => setEditing({ name: '' })}><Plus className="size-4" /> Nova pasta</Button>
          )}
        </TableToolbar>

        <QueryBoundary query={query}>
          {(folders) => {
            const rows = folders.filter((f) => f.name.toLowerCase().includes(search.trim().toLowerCase()) && (!situation || (situation === 'expired') === f.expired))
            const pages = Math.max(1, Math.ceil(rows.length / PER_PAGE))
            const current = Math.min(page, pages)
            return rows.length === 0 ? (
              <EmptyState title="Nenhuma pasta" description={folders.length === 0 ? 'Use "Nova pasta" para criar a primeira.' : 'Ajuste os filtros.'} />
            ) : (
              <>
                <ul className="divide-y">
                  {rows.slice((current - 1) * PER_PAGE, current * PER_PAGE).map((f) => (
                    <li key={f.uuid} className="flex flex-wrap items-center gap-3 px-4 py-2 text-sm">
                      <Link to={`/rh/documentos/${f.uuid}`} className="link-text flex min-w-0 flex-1 items-center gap-2 font-medium">
                        <Folder className="text-muted-foreground size-4 shrink-0" aria-hidden />
                        <span className="truncate">{f.name}</span>
                      </Link>
                      <StatusBadge tone={f.expired ? 'danger' : 'success'}>{f.expired ? 'Vencida' : 'Regular'}</StatusBadge>
                      <span className="flex w-36 justify-end">
                        {manage && (
                          <>
                            <Button variant="ghost" size="icon-sm" aria-label={`Renomear ${f.name}`} title="Renomear" onClick={() => setEditing({ uuid: f.uuid, name: f.name })}><Pencil /></Button>
                            <Button variant="ghost" size="icon-sm" aria-label={`Copiar ${f.name}`} title="Fazer uma cópia" disabled={duplicate.isPending} onClick={() => duplicate.mutate(f.uuid)}><Copy /></Button>
                          </>
                        )}
                        {f.attachments > 0 && can('documents.view') && (
                          <Button variant="ghost" size="icon-sm" aria-label={`Baixar arquivos de ${f.name}`} title="Baixar os arquivos" onClick={() => downloadFolder(f.uuid).catch(fail)}><CloudDownload /></Button>
                        )}
                        {manage && (
                          <Button variant="ghost" size="icon-sm" aria-label={`Excluir ${f.name}`} title="Excluir" onClick={() => setRemoving(f)}><Trash2 /></Button>
                        )}
                      </span>
                    </li>
                  ))}
                </ul>
                <TablePagination page={current} totalPages={pages} total={rows.length} pageSize={PER_PAGE} onPageChange={setPage} />
              </>
            )
          }}
        </QueryBoundary>
      </Panel>

      <Modal
        open={editing !== null}
        onClose={() => setEditing(null)}
        title={editing?.uuid ? 'Renomear pasta' : 'Nova pasta'}
        size="md"
        footer={
          <>
            <Button variant="outline" onClick={() => setEditing(null)}>Cancelar</Button>
            <Button disabled={!editing?.name.trim() || save.isPending} onClick={() => editing && save.mutate(editing)}>Salvar</Button>
          </>
        }
      >
        <FormField label="Nome" required>
          <TextInput autoFocus maxLength={120} placeholder="Documentação Maria" value={editing?.name ?? ''} onChange={(e) => setEditing((f) => f && { ...f, name: e.target.value })} />
        </FormField>
      </Modal>
      <ConfirmDialog
        open={removing !== null}
        title="Excluir pasta"
        description={`Excluir "${removing?.name ?? ''}" e os itens dela? Os arquivos continuam guardados em Documentos.`}
        confirmLabel="Excluir"
        destructive
        onConfirm={() => removing && remove.mutate(removing.uuid)}
        onCancel={() => setRemoving(null)}
      />
    </>
  )
}
