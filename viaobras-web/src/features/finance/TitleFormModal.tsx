import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Loader2 } from 'lucide-react'
import { useForm, useWatch } from 'react-hook-form'
import { useToast } from '@/app/providers/ToastProvider'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { directionMeta, financeApi, type Direction, type Title } from './api'
import { titleSchema, toBody, toForm, type TitleForm } from './form'

interface Props {
  direction: Direction
  /** Ausente = novo lançamento. */
  title?: Title
  onClose: () => void
  onSaved: (saved: Title) => void
}

export function TitleFormModal({ direction, title, onClose, onSaved }: Props) {
  const meta = directionMeta[direction]
  const payable = direction === 'payables'
  const moved = !!title?.transactions?.length
  const { notify } = useToast()
  const options = useQuery({ queryKey: ['finance', 'options'], queryFn: financeApi.options })
  const categories = useQuery({ queryKey: ['finance', 'categories'], queryFn: financeApi.categories })
  const form = useForm<TitleForm>({ resolver: zodResolver(titleSchema), defaultValues: toForm(title) })
  const errors = form.formState.errors
  const [company, party, project] = useWatch({ control: form.control, name: ['company_uuid', 'party_uuid', 'project_uuid'] })

  const parties = ((payable ? options.data?.suppliers : options.data?.customers) ?? []).filter((p) => p.company_uuid === company)
  const projects = (options.data?.projects ?? []).filter((p) => p.company_uuid === company)
  const contracts = (options.data?.contracts ?? []).filter(
    (c) => c.kind === (payable ? 'supplier' : 'customer') && c.project_uuid === project && c.party_uuid === party,
  )

  const save = useMutation({
    mutationFn: (values: TitleForm) => financeApi.saveTitle(direction, toBody(values, direction, title), title?.uuid),
    onSuccess: (saved) => {
      notify('success', title ? 'Lançamento atualizado.' : 'Lançamento criado.')
      onSaved(saved)
    },
  })
  const submit = form.handleSubmit((values) => save.mutate(values))
  const details = save.error instanceof ApiError ? Object.values(save.error.details ?? {}).flat() : []
  const keep = { shouldUnregister: false }

  return (
    <Modal
      open
      onClose={onClose}
      title={title ? `Editar ${meta.title}` : `Nova ${meta.title}`}
      size="xl"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>Cancelar</Button>
          <Button disabled={save.isPending || options.isPending} onClick={() => submit()}>
            {save.isPending && <Loader2 className="size-4 animate-spin" />} Salvar
          </Button>
        </>
      }
    >
      <form onSubmit={submit} noValidate className="flex flex-col gap-4">
        {save.isError && (
          <Alert tone="danger" title={getErrorMessage(save.error)}>
            {details.length > 0 ? <ul className="list-disc pl-4">{details.map((d) => <li key={d}>{d}</li>)}</ul> : 'Revise os dados e tente novamente.'}
          </Alert>
        )}
        {moved && <Alert tone="warning" title="Lançamento já movimentado">Só é possível mudar vencimento, categoria, documento e observações.</Alert>}

        {options.isPending ? (
          <p className="text-muted-foreground text-sm">Carregando…</p>
        ) : (
          <>
            {!moved && (
              <div className="grid gap-4 sm:grid-cols-2">
                <FormField label="Empresa" required error={errors.company_uuid?.message}>
                  <SelectInput {...form.register('company_uuid', keep)} disabled={!!title}>
                    <option value="">Selecione…</option>
                    {options.data?.companies.map((c) => <option key={c.uuid} value={c.uuid}>{c.name}</option>)}
                  </SelectInput>
                </FormField>
                <FormField label={meta.party} required error={errors.party_uuid?.message} hint={company && parties.length === 0 ? `Cadastre o ${meta.party.toLowerCase()} nesta empresa.` : undefined}>
                  <SelectInput {...form.register('party_uuid')}>
                    <option value="">{company ? 'Selecione…' : 'Escolha a empresa primeiro'}</option>
                    {parties.map((p) => <option key={p.uuid} value={p.uuid}>{p.name}</option>)}
                  </SelectInput>
                </FormField>
                <FormField label="Descrição" required className="sm:col-span-2" error={errors.description?.message}>
                  <TextInput {...form.register('description')} maxLength={200} />
                </FormField>
                <FormField label="Obra" hint="Opcional">
                  <SelectInput {...form.register('project_uuid')}>
                    <option value="">Sem obra</option>
                    {projects.map((p) => <option key={p.uuid} value={p.uuid}>{p.code} — {p.name}</option>)}
                  </SelectInput>
                </FormField>
                <FormField label="Contrato" hint={contracts.length === 0 ? 'Escolha a obra e a parte para ver os contratos.' : 'Opcional'}>
                  <SelectInput {...form.register('contract_uuid')} disabled={contracts.length === 0}>
                    <option value="">Sem contrato</option>
                    {contracts.map((c) => <option key={c.uuid} value={c.uuid}>{c.code}</option>)}
                  </SelectInput>
                </FormField>
              </div>
            )}

            <div className="grid gap-4 sm:grid-cols-3">
              {!moved && (
                <FormField label={title ? 'Valor (R$)' : 'Valor total (R$)'} required error={errors.amount?.message}>
                  <TextInput inputMode="decimal" className="text-right" {...form.register('amount')} />
                </FormField>
              )}
              <FormField label={title ? 'Vencimento' : '1º vencimento'} required error={errors.due_date?.message}>
                <TextInput type="date" {...form.register('due_date')} />
              </FormField>
              {!title && (
                <FormField label="Parcelas" hint="Mensais, em partes iguais" error={errors.installments?.message}>
                  <TextInput inputMode="numeric" {...form.register('installments')} />
                </FormField>
              )}
              <FormField label="Categoria" hint="Opcional">
                <SelectInput {...form.register('category_uuid')}>
                  <option value="">Sem categoria</option>
                  {(categories.data ?? [])
                    .filter((c) => c.kind === meta.categoryKind && (c.status === 'active' || c.uuid === title?.category?.uuid))
                    .map((c) => <option key={c.uuid} value={c.uuid}>{c.name}</option>)}
                </SelectInput>
              </FormField>
              <FormField label="Documento" hint="Nota, boleto…">
                <TextInput {...form.register('document_number')} maxLength={60} />
              </FormField>
            </div>

            <FormField label="Observações">
              <TextArea {...form.register('notes')} />
            </FormField>
          </>
        )}
      </form>
    </Modal>
  )
}
