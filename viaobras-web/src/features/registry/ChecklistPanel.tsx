import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Paperclip, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { LoadingState } from '@/components/feedback/states'
import { TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { AttachmentsPanel } from '@/features/contracts/AttachmentsPanel'
import { getErrorMessage } from '@/lib/api-error'
import { checklistApi, type ChecklistItem } from './api'

type Svc = ReturnType<typeof checklistApi>

/** RH: ficha de documentos do funcionário. Cada linha é gravada ao sair do campo. */
export function ChecklistPanel({ employee }: { employee: string }) {
  const client = useQueryClient()
  const svc = checklistApi(employee)
  const key = ['checklist', employee]
  const list = useQuery({ queryKey: key, queryFn: () => svc.all() })
  const [error, setError] = useState<string | null>(null)
  const [open, setOpen] = useState<string | null>(null)
  const [removing, setRemoving] = useState<ChecklistItem | null>(null)
  const [name, setName] = useState('')
  const refresh = () => client.invalidateQueries({ queryKey: key })
  const onError = (e: unknown) => setError(getErrorMessage(e))

  // gravações em fila e só com o campo alterado: uma não desfaz a outra
  const save = useMutation({
    scope: { id: `checklist-${employee}` },
    mutationFn: (body: Parameters<Svc['save']>[0]) => svc.save(body),
    onSuccess: () => {
      setError(null)
      return refresh()
    },
    onError,
  })
  const remove = useMutation({
    mutationFn: (id: number) => svc.remove(id),
    onSuccess: refresh,
    onError,
    onSettled: () => setRemoving(null),
  })

  const change = (item: ChecklistItem, patch: Omit<Parameters<Svc['save']>[0], 'name'>) => save.mutate({ name: item.name, ...patch })

  // anexar exige o item gravado
  const toggleFiles = (item: ChecklistItem) => {
    if (open === item.name) {
      setOpen(null)
      refresh()
      return
    }
    if (item.id === null) change(item, {})
    setOpen(item.name)
  }

  if (list.isPending) return <LoadingState />

  return (
    <div className="space-y-3">
      {(error || list.isError) && <Alert tone="danger">{error ?? getErrorMessage(list.error)}</Alert>}
      <ul className="divide-y rounded-lg border">
        {(list.data ?? []).filter((i) => !i.removed).map((item) => (
          <li key={item.name} className="px-3 py-2">
            <div className="grid items-center gap-2 text-sm sm:grid-cols-[1fr_12rem_9.5rem_auto_auto_auto]">
              <span className="font-medium">
                {item.name} {item.expired && <StatusBadge tone="danger">Vencido</StatusBadge>}
              </span>
              <TextInput
                key={`d-${item.description ?? ''}`}
                aria-label={`Descrição de ${item.name}`}
                placeholder="Descrição"
                maxLength={255}
                defaultValue={item.description ?? ''}
                onBlur={(e) => {
                  if (e.target.value !== (item.description ?? '')) change(item, { description: e.target.value || null })
                }}
              />
              <TextInput
                key={`v-${item.expires_at ?? ''}`}
                type="date"
                aria-label={`Validade de ${item.name}`}
                defaultValue={item.expires_at ?? ''}
                onBlur={(e) => {
                  if (e.target.value !== (item.expires_at ?? '')) change(item, { expires_at: e.target.value || null })
                }}
              />
              <label className="flex items-center gap-1">
                <input type="checkbox" className="accent-(--primary) size-4" checked={item.checked} onChange={(e) => change(item, { checked: e.target.checked })} aria-label={`${item.name} conferido`} />
                OK
              </label>
              <Button variant="ghost" size="icon-sm" aria-label={`Arquivos de ${item.name}`} title="Anexos" aria-expanded={open === item.name} onClick={() => toggleFiles(item)}>
                <Paperclip />
                {item.files_count > 0 && <span className="text-xs">{item.files_count}</span>}
              </Button>
              <Button variant="ghost" size="icon-sm" aria-label={`Retirar ${item.name}`}
                title={item.default ? 'Não se aplica: retirar da ficha' : 'Excluir'}
                onClick={() => (item.default ? change(item, { removed: true }) : setRemoving(item))}
              >
                <Trash2 />
              </Button>
            </div>
            {open === item.name && item.id !== null && (
              <div className="pt-2">
                <AttachmentsPanel type="employee_document" linkKey={String(item.id)} canEdit suggestedTitle={item.name} compact />
              </div>
            )}
          </li>
        ))}
      </ul>
      {(list.data ?? []).some((i) => i.removed) && (
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <span className="text-muted-foreground">Retirados da ficha (clique para voltar):</span>
          {list.data!.filter((i) => i.removed).map((i) => (
            <Button key={i.name} type="button" variant="outline" size="sm" onClick={() => change(i, { removed: false })}>
              <Plus className="size-3" /> {i.name}
            </Button>
          ))}
        </div>
      )}
      <form
        className="flex flex-wrap gap-2"
        onSubmit={(e) => {
          e.preventDefault()
          if (!name.trim()) return
          save.mutate({ name: name.trim() })
          setName('')
        }}
      >
        <TextInput className="min-w-56 flex-1" aria-label="Nome do outro documento" placeholder="Outro documento" maxLength={120} value={name} onChange={(e) => setName(e.target.value)} />
        <Button type="submit" variant="outline" size="lg" disabled={!name.trim()}>
          <Plus className="size-4" /> Adicionar
        </Button>
      </form>
      <ConfirmDialog
        open={removing !== null}
        title="Excluir documento"
        description={`Excluir "${removing?.name ?? ''}" da ficha? Os arquivos anexados continuam guardados em Documentos.`}
        confirmLabel="Excluir"
        destructive
        onConfirm={() => {
          if (removing?.id != null) remove.mutate(removing.id)
          setOpen(null)
        }}
        onCancel={() => setRemoving(null)}
      />
    </div>
  )
}
