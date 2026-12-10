import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Paperclip, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel, TableToolbar } from '@/components/data-display/DataTable'
import { ConfirmDialog, Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { EmptyState } from '@/components/feedback/states'
import { SearchInput, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { AttachmentsPanel } from '@/features/contracts/AttachmentsPanel'
import { getErrorMessage } from '@/lib/api-error'
import { folderApi, type FolderFile } from './folders'

/** Itens de uma pasta do RH: nome, descrição, validade e arquivos. */
export function FolderPage() {
  const { uuid = '' } = useParams()
  const { can } = useAuth()
  const { notify } = useToast()
  const client = useQueryClient()
  const [search, setSearch] = useState('')
  const [newName, setNewName] = useState('')
  const [attaching, setAttaching] = useState<FolderFile | null>(null)
  const [removing, setRemoving] = useState<FolderFile | null>(null)
  const query = useQuery({ queryKey: ['hr', 'folders', uuid], queryFn: () => folderApi.get(uuid) })
  const manage = can('hr.manage')
  const refresh = () => client.invalidateQueries({ queryKey: ['hr', 'folders'] })
  const fail = (e: unknown) => notify('error', getErrorMessage(e))
  const add = useMutation({
    mutationFn: () => folderApi.saveFile(uuid, { name: newName.trim() }),
    onSuccess: () => {
      setNewName('')
      void refresh()
    },
    onError: fail,
  })
  const remove = useMutation({
    mutationFn: (id: number) => folderApi.removeFile(uuid, id),
    onSuccess: () => {
      notify('success', 'Item excluído.')
      void refresh()
    },
    onError: fail,
    onSettled: () => setRemoving(null),
  })

  return (
    <QueryBoundary query={query}>
      {(folder) => {
        const rows = folder.files.filter((f) => f.name.toLowerCase().includes(search.trim().toLowerCase()))
        return (
          <>
            <PageHeader title={folder.name} />
            <Panel>
              <TableToolbar>
                <SearchInput aria-label="Filtrar por nome" placeholder="Filtrar por nome" value={search} onChange={(e) => setSearch(e.target.value)} className="w-full sm:w-64" />
                {manage && (
                  <form className="flex w-full gap-2 sm:ml-auto sm:w-auto" onSubmit={(e) => { e.preventDefault(); if (newName.trim()) add.mutate() }}>
                    <TextInput aria-label="Nome do novo item" placeholder="Ex.: Contrato assinado" maxLength={120} value={newName} onChange={(e) => setNewName(e.target.value)} className="sm:w-56" />
                    <Button type="submit" disabled={!newName.trim() || add.isPending}><Plus className="size-4" /> Adicionar</Button>
                  </form>
                )}
              </TableToolbar>
              {rows.length === 0 ? (
                <EmptyState title="Nenhum item" description={folder.files.length === 0 ? 'Adicione o primeiro item da pasta.' : 'Ajuste o filtro.'} />
              ) : (
                <ul className="divide-y">
                  {rows.map((f) => (
                    <FileRow key={f.id} folderUuid={uuid} file={f} manage={manage} onSaved={refresh} onAttach={() => setAttaching(f)} onRemove={() => setRemoving(f)} />
                  ))}
                </ul>
              )}
            </Panel>

            <Modal open={attaching !== null} onClose={() => { setAttaching(null); void refresh() }} title={attaching?.name ?? 'Arquivos'}>
              {attaching && <AttachmentsPanel type="hr_folder_file" linkKey={String(attaching.id)} canEdit={manage} suggestedTitle={attaching.name} />}
            </Modal>
            <ConfirmDialog
              open={removing !== null}
              title="Excluir item"
              description={`Excluir "${removing?.name ?? ''}" desta pasta? Os arquivos continuam guardados em Documentos.`}
              confirmLabel="Excluir"
              destructive
              onConfirm={() => removing && remove.mutate(removing.id)}
              onCancel={() => setRemoving(null)}
            />
          </>
        )
      }}
    </QueryBoundary>
  )
}

function FileRow({ folderUuid, file, manage, onSaved, onAttach, onRemove }: {
  folderUuid: string
  file: FolderFile
  manage: boolean
  onSaved: () => Promise<unknown>
  onAttach: () => void
  onRemove: () => void
}) {
  const { can } = useAuth()
  const { notify } = useToast()
  const saved = { name: file.name, description: file.description ?? '', expires_at: file.expires_at ?? '' }
  const [draft, setDraft] = useState<typeof saved | null>(null)
  const value = draft ?? saved
  const save = useMutation({
    mutationFn: () => folderApi.saveFile(folderUuid, { name: value.name.trim(), description: value.description.trim() || null, expires_at: value.expires_at || null }, file.id),
    onSuccess: async () => {
      notify('success', 'Item salvo.')
      await onSaved()
      setDraft(null)
    },
    onError: (e) => notify('error', getErrorMessage(e)),
  })
  const set = (key: keyof typeof saved) => (e: { target: { value: string } }) => setDraft({ ...value, [key]: e.target.value })

  return (
    <li className="grid gap-2 px-4 py-3 sm:grid-cols-[1fr_1.4fr_10rem_auto] sm:items-center">
      <TextInput aria-label="Nome" maxLength={120} value={value.name} onChange={set('name')} disabled={!manage} />
      <TextInput aria-label="Descrição" placeholder="Descrição" maxLength={255} value={value.description} onChange={set('description')} disabled={!manage} />
      <TextInput type="date" aria-label="Validade" value={value.expires_at} onChange={set('expires_at')} disabled={!manage} />
      <span className="flex items-center justify-end gap-1">
        {draft && (
          <>
            <Button variant="outline" onClick={() => setDraft(null)}>Cancelar</Button>
            <Button disabled={!value.name.trim() || save.isPending} onClick={() => save.mutate()}>Salvar</Button>
          </>
        )}
        {can('documents.view') && (
          <Button variant="ghost" size="sm" aria-label={`Arquivos de ${file.name}`} title="Arquivos" onClick={onAttach}>
            <Paperclip className="size-4" /> {file.attachments}
          </Button>
        )}
        {manage && (
          <Button variant="ghost" size="icon-sm" aria-label={`Excluir ${file.name}`} title="Excluir" onClick={onRemove}><Trash2 /></Button>
        )}
      </span>
    </li>
  )
}
