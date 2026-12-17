import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, Pencil } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { ErrorState, LoadingState } from '@/components/feedback/states'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'
import { directionMeta, financeApi, methodLabels, statusMeta, TAX_LABELS, transactionLabels, type Direction, type Title } from './api'
import { describePartyAccount, money, moneyInput, settlementBody, type SettlementForm } from './form'
import { TitleFormModal } from './TitleFormModal'
import { AttachmentsPanel } from '@/features/contracts/AttachmentsPanel'

type Mode = { kind: 'settle' } | { kind: 'cancel' } | { kind: 'reverse'; transaction: string } | null

const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/** Dados do lançamento, baixas e as ações que a API permite. */
export function TitleDetailModal({ direction, uuid, initial, onClose }: { direction: Direction; uuid: string; initial?: 'settle' | 'edit' | 'cancel'; onClose: () => void }) {
  const meta = directionMeta[direction]
  const client = useQueryClient()
  const [mode, setMode] = useState<Mode>(initial === 'settle' || initial === 'cancel' ? { kind: initial } : null)
  const [editing, setEditing] = useState(initial === 'edit')
  const query = useQuery({ queryKey: ['finance', 'title', direction, uuid], queryFn: () => financeApi.get(direction, uuid) })
  const refresh = () => {
    setMode(null)
    void client.invalidateQueries({ queryKey: ['finance'] })
    void client.invalidateQueries({ queryKey: ['overview'] })
  }

  const title = query.data
  const abilities = title?.abilities

  if (editing && title && abilities?.edit) {
    return <TitleFormModal direction={direction} title={title} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); refresh() }} />
  }

  return (
    <Modal open onClose={onClose} title={title?.description ?? 'Lançamento'} size="xl">
      {query.isPending ? (
        <LoadingState />
      ) : query.isError ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : (
        title && (
          <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-2">
              <StatusBadge tone={statusMeta[title.status].tone}>{statusMeta[title.status].label}</StatusBadge>
              {title.overdue && <StatusBadge tone="danger">Vencido</StatusBadge>}
              {title.installments_total > 1 && <span className="text-muted-foreground text-sm">Parcela {title.installment_number} de {title.installments_total}</span>}
            </div>
            {title.cancel_reason && <Alert tone="warning" title="Cancelado">{title.cancel_reason}</Alert>}

            <dl className="grid gap-3 text-sm sm:grid-cols-3">
              <Info label={meta.party} value={title.party?.name} />
              <Info label="Vencimento" value={formatDateOrDash(title.due_date)} />
              <Info label="Emissão" value={formatDateOrDash(title.issue_date)} />
              <Info label="Valor" value={money(title.amount)} />
              <Info label={meta.paid} value={money(title.amount_paid)} />
              {Number(title.retention_total) > 0 && <Info label="Impostos retidos" value={money(title.retention_total)} />}
              <Info label="Falta" value={money(title.balance)} />
              <Info label="Juros e multa" value={money(String(Number(title.interest) + Number(title.penalty)))} />
              <Info label="Desconto" value={money(title.discount)} />
              <Info label="Categoria" value={title.category?.name} />
              {title.allocations && title.allocations.length > 0 && (
                <Info label="Centros de custo" value={title.allocations.map((a) => `${a.cost_center.code} ${String(Number(a.percent)).replace('.', ',')}% (${money(a.amount)})`).join(' · ')} />
              )}
              <Info label="Empresa" value={title.company?.name} />
              <Info label="Obra" value={title.project ? `${title.project.code} — ${title.project.name}` : undefined} />
              <Info label="Contrato / documento" value={[title.contract?.code, title.document_number].filter(Boolean).join(' · ')} />
            </dl>
            {(title.boleto_line || title.pix_code) && (
              <div className="flex flex-col gap-2 rounded-lg border p-3 text-sm">
                {title.boleto_line && <CopyLine label="Boleto" value={title.boleto_line} shown={boletoPretty(title.boleto_line)} />}
                {title.pix_code && <CopyLine label="PIX" value={title.pix_code} shown={title.pix_code} />}
              </div>
            )}
            {title.party?.bank_accounts && title.party.bank_accounts.length > 0 && (
              <div className="rounded-lg border p-3 text-sm">
                <p className="font-medium">{title.direction === 'payables' ? 'Dados para pagamento' : 'Dados do cliente'}</p>
                <ul className="text-muted-foreground mt-1 space-y-0.5">
                  {title.party.bank_accounts.map((a, i) => (
                    <li key={i}>
                      {describePartyAccount(a)}
                    </li>
                  ))}
                </ul>
              </div>
            )}
            {title.taxes && (
              <p className="text-muted-foreground text-sm">
                Impostos: {title.taxes.map((t) => `${TAX_LABELS[t.key]} ${t.percent.replace('.', ',')}% = ${money(t.value)}${t.retain ? ' (retido)' : ''}`).join(' · ')}
              </p>
            )}
            {title.notes && <p className="text-sm whitespace-pre-line">{title.notes}</p>}

            <div className="flex flex-wrap gap-2">
              {abilities?.settle && <Button onClick={() => setMode({ kind: 'settle' })}>{meta.settle}</Button>}
              {abilities?.edit && <Button variant="outline" onClick={() => setEditing(true)}><Pencil className="size-4" /> Editar</Button>}
              {abilities?.cancel && <Button variant="ghost" onClick={() => setMode({ kind: 'cancel' })}>Cancelar lançamento</Button>}
            </div>

            {mode?.kind === 'settle' && abilities?.settle && <SettleBox title={title} label={meta.settle} onCancel={() => setMode(null)} onDone={refresh} />}
            {mode?.kind === 'cancel' && abilities?.cancel && (
              <ReasonBox
                label="Motivo do cancelamento"
                confirm="Cancelar lançamento"
                run={(reason) => financeApi.cancel(direction, title.uuid, reason)}
                success="Lançamento cancelado."
                onCancel={() => setMode(null)}
                onDone={refresh}
              />
            )}
            {mode?.kind === 'reverse' && (
              <ReasonBox
                label="Motivo do estorno"
                confirm="Confirmar estorno"
                run={(reason) => financeApi.reverse(mode.transaction, reason)}
                success="Baixa estornada."
                onCancel={() => setMode(null)}
                onDone={refresh}
              />
            )}

            <section>
              <h3 className="mb-2 text-sm font-semibold">Anexos (boleto, nota, comprovante)</h3>
              <AttachmentsPanel type={direction === 'payables' ? 'account_payable' : 'account_receivable'} linkKey={title.uuid} canEdit={Boolean(abilities?.edit)} suggestedTitle={`${direction === 'payables' ? 'Boleto' : 'Nota'} — ${title.description}`.slice(0, 200)} compact />
            </section>

            <section>
              <h3 className="mb-2 text-sm font-semibold">Movimentações</h3>
              {!title.transactions?.length ? (
                <p className="text-muted-foreground text-sm">Nenhuma baixa registrada.</p>
              ) : (
                <ul className="divide-y rounded-lg border">
                  {title.transactions.map((t) => (
                    <li key={t.uuid} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5 text-sm">
                      <div>
                        <p className="font-medium">
                          {transactionLabels[t.kind]} de {money(t.amount)}
                          {t.reversed && <span className="text-muted-foreground"> · estornado</span>}
                        </p>
                        <p className="text-muted-foreground text-xs">
                          {[formatDateOrDash(t.occurred_on), t.account?.name, t.payment_method?.name ?? (t.method && methodLabels[t.method]), t.destination && `para ${t.destination}`, t.created_by?.name].filter(Boolean).join(' · ')}
                          {t.reason && ` · ${t.reason}`}
                        </p>
                      </div>
                      {abilities?.reverse && t.kind !== 'reversal' && !t.reversed && (
                        <Button variant="outline" size="sm" onClick={() => setMode({ kind: 'reverse', transaction: t.uuid })}>Estornar</Button>
                      )}
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>
        )
      )}
    </Modal>
  )
}

function Info({ label, value }: { label: string; value?: string | null }) {
  return (
    <div>
      <dt className="text-muted-foreground text-xs">{label}</dt>
      <dd className="font-medium break-words">{value || '—'}</dd>
    </div>
  )
}

/** Agrupa a linha digitável de 47 dígitos como no boleto; outros tamanhos aparecem corridos. */
function boletoPretty(digits: string) {
  return digits.length === 47 ? digits.replace(/^(\d{5})(\d{5})(\d{5})(\d{6})(\d{5})(\d{6})(\d)(\d{14})$/, '$1.$2 $3.$4 $5.$6 $7 $8') : digits
}

function CopyLine({ label, value, shown }: { label: string; value: string; shown: string }) {
  const { notify } = useToast()
  const copy = () => {
    void navigator.clipboard
      .writeText(value)
      .then(() => notify('success', `${label} copiado.`))
      .catch(() => notify('error', 'Não foi possível copiar; selecione o texto e copie.'))
  }
  return (
    <div className="flex flex-wrap items-center justify-between gap-2">
      <p className="min-w-0 break-all"><span className="text-muted-foreground">{label}: </span><span className="font-mono text-xs">{shown}</span></p>
      <Button size="sm" variant="outline" onClick={copy}>Copiar</Button>
    </div>
  )
}

function SettleBox({ title, label, onCancel, onDone }: { title: Title; label: string; onCancel: () => void; onDone: () => void }) {
  const { notify } = useToast()
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const registered = useQuery({ queryKey: ['finance', 'payment-methods'], queryFn: financeApi.paymentMethods })
  const methods = (registered.data ?? []).filter((m) => m.status === 'active')
  const usable = (accounts.data ?? []).filter((a) => a.status === 'active' && a.company.uuid === title.company?.uuid)
  const [form, setForm] = useState<SettlementForm>({ account_uuid: '', amount: moneyInput(title.balance), interest: '', penalty: '', discount: '', occurred_on: '', method: '', destination: title.direction === 'payables' && title.party?.bank_accounts?.[0] ? describePartyAccount(title.party.bank_accounts[0]) : '' })
  const [invalid, setInvalid] = useState<string | null>(null)
  const set = (key: keyof SettlementForm) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const save = useMutation({
    mutationFn: (body: Record<string, unknown>) => financeApi.settle(title.direction, title.uuid, body),
    onSuccess: () => { notify('success', 'Baixa registrada.'); onDone() },
  })
  const submit = () => {
    const result = settlementBody(form)
    if ('error' in result) return setInvalid(result.error)
    setInvalid(null)
    save.mutate(result.body)
  }

  return (
    <fieldset className="flex flex-col gap-3 rounded-lg border p-3">
      <legend className="px-1 text-sm font-semibold">{label}</legend>
      {(invalid || save.isError) && <Alert tone="danger">{invalid ?? errorText(save.error)}</Alert>}
      <div className="grid gap-3 sm:grid-cols-3">
        <FormField label={title.direction === 'payables' ? 'Sai da conta' : 'Entra na conta'} required hint={accounts.isSuccess && usable.length === 0 ? 'Cadastre uma conta desta empresa na aba Contas.' : undefined}>
          <SelectInput value={form.account_uuid} onChange={set('account_uuid')}>
            <option value="">Selecione…</option>
            {usable.map((a) => <option key={a.uuid} value={a.uuid}>{a.name}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Valor (R$)" required hint="Menor que o total deixa o lançamento parcial">
          <TextInput inputMode="decimal" className="text-right" value={form.amount} onChange={set('amount')} />
        </FormField>
        <FormField label="Data" hint="Em branco = hoje">
          <TextInput type="date" value={form.occurred_on} onChange={set('occurred_on')} />
        </FormField>
        <FormField label="Juros (R$)"><TextInput inputMode="decimal" value={form.interest} onChange={set('interest')} /></FormField>
        <FormField label="Multa (R$)"><TextInput inputMode="decimal" value={form.penalty} onChange={set('penalty')} /></FormField>
        <FormField label="Desconto (R$)"><TextInput inputMode="decimal" value={form.discount} onChange={set('discount')} /></FormField>
        {title.direction === 'payables' && (
          <FormField label="Pagar para" className="sm:col-span-2" hint={title.party?.bank_accounts?.length ? 'Contas e PIX do cadastro do fornecedor' : 'Cadastre a conta do fornecedor em Cadastros → Fornecedores'}>
            <SelectInput value={form.destination} onChange={set('destination')}>
              <option value="">Não informar</option>
              {(title.party?.bank_accounts ?? []).map((a, i) => <option key={i} value={describePartyAccount(a)}>{describePartyAccount(a)}</option>)}
            </SelectInput>
          </FormField>
        )}
        <FormField label="Forma">
          <SelectInput value={form.method} onChange={set('method')}>
            <option value="">Não informar</option>
            {methods.length > 0
              ? methods.map((m) => <option key={m.uuid} value={m.uuid}>{m.name} ({methodLabels[m.kind]})</option>)
              : Object.entries(methodLabels).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </SelectInput>
        </FormField>
      </div>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={onCancel}>Voltar</Button>
        <Button disabled={save.isPending} onClick={submit}>{save.isPending && <Loader2 className="size-4 animate-spin" />} Confirmar</Button>
      </div>
    </fieldset>
  )
}

function ReasonBox({ label, confirm, run, success, onCancel, onDone }: {
  label: string
  confirm: string
  run: (reason: string) => Promise<unknown>
  success: string
  onCancel: () => void
  onDone: () => void
}) {
  const { notify } = useToast()
  const [reason, setReason] = useState('')
  const save = useMutation({ mutationFn: () => run(reason.trim()), onSuccess: () => { notify('success', success); onDone() } })

  return (
    <div className="flex flex-col gap-3 rounded-lg border p-3">
      {save.isError && <Alert tone="danger">{errorText(save.error)}</Alert>}
      <FormField label={label} required>
        <TextArea value={reason} onChange={(e) => setReason(e.target.value)} maxLength={1000} />
      </FormField>
      <div className="flex justify-end gap-2">
        <Button variant="ghost" onClick={onCancel}>Voltar</Button>
        <Button variant="destructive" disabled={save.isPending || !reason.trim()} onClick={() => save.mutate()}>{confirm}</Button>
      </div>
    </div>
  )
}
