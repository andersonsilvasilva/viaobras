import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Loader2 } from 'lucide-react'
import { useState } from 'react'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { useToast } from '@/app/providers/ToastProvider'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { directionMeta, financeApi, TAX_LABELS, type Direction, type Title } from './api'
import { allocationSum, money, retentionPreview, TAX_KEYS, titleSchema, toBody, toForm, type TitleForm } from './form'
import { categoryTree } from './categories'

interface Props {
  direction: Direction
  /** Ausente = novo lançamento. */
  title?: Title
  /** Preenchimento inicial de um lançamento novo (ex.: a partir do extrato). */
  defaults?: Partial<TitleForm>
  onClose: () => void
  onSaved: (saved: Title) => void
}

export function TitleFormModal({ direction, title, defaults, onClose, onSaved }: Props) {
  const meta = directionMeta[direction]
  const payable = direction === 'payables'
  const moved = !!title?.transactions?.length
  const { notify } = useToast()
  const options = useQuery({ queryKey: ['finance', 'options'], queryFn: financeApi.options })
  const categories = useQuery({ queryKey: ['finance', 'categories'], queryFn: financeApi.categories })
  const costCenters = useQuery({ queryKey: ['finance', 'cost-centers'], queryFn: financeApi.costCenters })
  const form = useForm<TitleForm>({ resolver: zodResolver(titleSchema), defaultValues: { ...toForm(title), ...defaults } })
  const rows = useFieldArray({ control: form.control, name: 'allocations' })
  const allocations = useWatch({ control: form.control, name: 'allocations' })
  const [planning, setPlanning] = useState(title?.stage?.startsWith('plan:') ?? false)
  const errors = form.formState.errors
  const [company, party, project, amount, taxes] = useWatch({ control: form.control, name: ['company_uuid', 'party_uuid', 'project_uuid', 'amount', 'taxes'] })
  const preview = retentionPreview(amount, taxes)
  const stages = useQuery({ queryKey: ['finance', 'stages', project], queryFn: () => financeApi.stages(project), enabled: project !== '' })
  const stageList = (planning ? stages.data?.planning : stages.data?.base) ?? []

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
                  <SelectInput {...form.register('project_uuid', { onChange: () => form.setValue('stage', '') })}>
                    <option value="">Sem obra</option>
                    {projects.map((p) => <option key={p.uuid} value={p.uuid}>{p.code} — {p.name}</option>)}
                  </SelectInput>
                </FormField>
                {project && (
                  <div className="flex flex-col gap-1 sm:col-span-2">
                    <label className="flex items-center gap-2 text-sm">
                      <input type="checkbox" role="switch" className="accent-(--primary) size-4" checked={planning} onChange={(e) => { setPlanning(e.target.checked); form.setValue('stage', '') }} />
                      Etapas do planejamento (desmarcado: etapas da obra)
                    </label>
                    <FormField label={planning ? 'Etapa do planejamento' : 'Etapa da obra'} hint={stages.isSuccess && stageList.length === 0 ? (planning ? 'Esta obra ainda não tem planejamento.' : 'Esta obra ainda não tem orçamento com etapas.') : 'Opcional'}>
                      <SelectInput {...form.register('stage')} disabled={stageList.length === 0}>
                        <option value="">Sem etapa</option>
                        {stageList.map((s) => <option key={s.value} value={s.value}>{'\u00a0\u00a0'.repeat(s.depth) + s.name}</option>)}
                      </SelectInput>
                    </FormField>
                  </div>
                )}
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
              {!moved && (
                <FormField label="Competência" hint="Vazio: hoje">
                  <TextInput type="date" {...form.register('issue_date')} />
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
                  {categoryTree(categories.data ?? [])
                    .filter((c) => c.kind === meta.categoryKind && (c.status === 'active' || c.uuid === title?.category?.uuid))
                    .map((c) => <option key={c.uuid} value={c.uuid}>{c.path}</option>)}
                </SelectInput>
              </FormField>
              <FormField label="Documento" hint="Nota, boleto…">
                <TextInput {...form.register('document_number')} maxLength={60} />
              </FormField>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
              <FormField label="Linha digitável do boleto" hint="Opcional; aceita pontos e espaços" error={errors.boleto_line?.message}>
                <TextInput inputMode="numeric" {...form.register('boleto_line')} />
              </FormField>
              <FormField label="Chave ou código PIX" hint="Opcional; a chave ou o código copia e cola" error={errors.pix_code?.message}>
                <TextInput {...form.register('pix_code')} maxLength={600} />
              </FormField>
            </div>

            {(!moved || title?.taxes) && (
              <details className="rounded-lg border" open={!!title?.taxes}>
                <summary className="cursor-pointer px-3 py-2 text-sm font-medium">Impostos e taxas</summary>
                <div className="grid gap-3 border-t p-3 sm:grid-cols-3">
                  {TAX_KEYS.map((k) => (
                    <div key={k} className="flex flex-col gap-1">
                      <div className="flex items-center justify-between gap-2">
                        <label htmlFor={`tax-${k}`} className="text-sm">{TAX_LABELS[k]} (%)</label>
                        <label className="flex items-center gap-1 text-sm">
                          <input type="checkbox" disabled={moved} {...form.register(`taxes.${k}.retain`)} /> Reter
                        </label>
                      </div>
                      <TextInput id={`tax-${k}`} inputMode="decimal" className="text-right" disabled={moved} {...form.register(`taxes.${k}.percent`)} />
                      {errors.taxes?.[k]?.percent && <p className="text-destructive text-xs">{errors.taxes[k]?.percent?.message}</p>}
                    </div>
                  ))}
                  <p className="text-muted-foreground text-xs sm:col-span-3">
                    O percentual incide sobre o valor bruto. Os impostos marcados em "Reter" são descontados do valor a {payable ? 'pagar' : 'receber'}; os demais ficam só como informação.
                    {preview && preview.retained > 0 && <strong className="text-foreground"> Retido: {money(String(preview.retained))} · Líquido: {money(String(preview.net))}</strong>}
                  </p>
                </div>
              </details>
            )}

            <details className="rounded-lg border" open={rows.fields.length > 0}>
              <summary className="cursor-pointer px-3 py-2 text-sm font-medium">Centros de custo (rateio)</summary>
              <div className="flex flex-col gap-2 border-t p-3">
                {rows.fields.map((f, i) => (
                  <div key={f.id} className="flex items-center gap-2">
                    <SelectInput aria-label="Centro de custo" {...form.register(`allocations.${i}.cost_center_uuid`)}>
                      <option value="">Selecione…</option>
                      {(costCenters.data ?? [])
                        .filter((c) => c.status === 'active' || c.uuid === f.cost_center_uuid)
                        .map((c) => <option key={c.uuid} value={c.uuid}>{c.code} — {c.name}</option>)}
                    </SelectInput>
                    <TextInput aria-label="Percentual" inputMode="decimal" className="w-24 text-right" {...form.register(`allocations.${i}.percent`)} />
                    <span className="text-sm">%</span>
                    <Button type="button" size="sm" variant="ghost" onClick={() => rows.remove(i)}>Remover</Button>
                  </div>
                ))}
                <div className="flex flex-wrap items-center gap-3">
                  <Button type="button" size="sm" variant="outline" onClick={() => rows.append({ cost_center_uuid: '', percent: rows.fields.length === 0 ? '100' : '' })}>Adicionar centro</Button>
                  {rows.fields.length > 0 && <span className="text-muted-foreground text-xs">Soma: {String(allocationSum(allocations ?? [])).replace('.', ',')}% (precisa ser 100%)</span>}
                </div>
                {errors.allocations?.message && <p className="text-destructive text-xs">{errors.allocations.message}</p>}
                {errors.allocations?.root?.message && <p className="text-destructive text-xs">{errors.allocations.root.message}</p>}
                <p className="text-muted-foreground text-xs">Opcional. Divide o lançamento (e cada parcela) entre centros de custo cadastrados em Contas e categorias.</p>
              </div>
            </details>

            <FormField label="Observações">
              <TextArea {...form.register('notes')} />
            </FormField>
          </>
        )}
      </form>
    </Modal>
  )
}
