import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowRightLeft } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { formatDateOrDash } from '@/utils/format'
import { financeApi, type Account } from './api'
import { money, parseMoney } from './form'

const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/** Transferências entre contas da mesma empresa (8B): movem saldo, não são receita nem despesa. */
export function TransfersPanel() {
  const { can } = useAuth()
  const client = useQueryClient()
  const { notify } = useToast()
  const [creating, setCreating] = useState(false)
  const [canceling, setCanceling] = useState<string | null>(null)
  const list = useQuery({ queryKey: ['finance', 'transfers'], queryFn: financeApi.transfers })
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['finance'] })
    void client.invalidateQueries({ queryKey: ['overview'] })
  }
  const canPay = can('finance.pay')

  return (
    <Panel
      title="Transferências entre contas"
      className="lg:col-span-2"
      actions={canPay ? <Button size="sm" variant="outline" onClick={() => setCreating(true)}><ArrowRightLeft className="size-4" /> Nova transferência</Button> : undefined}
    >
      <QueryBoundary query={list}>
        {(rows) =>
          rows.length === 0 ? (
            <p className="text-muted-foreground px-4 py-6 text-center text-sm">Nenhuma transferência. Use para mover dinheiro entre o banco e o caixa, por exemplo.</p>
          ) : (
            <ul className="divide-y">
              {rows.map((t) => (
                <li key={t.uuid} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm">
                  <div className="min-w-0">
                    <p className={t.canceled ? 'text-muted-foreground line-through' : ''}>
                      {t.from_account?.name} → {t.to_account?.name}
                      {t.description && <span className="text-muted-foreground"> · {t.description}</span>}
                    </p>
                    <p className="text-muted-foreground text-xs">
                      {formatDateOrDash(t.occurred_on)}
                      {t.created_by && ` · ${t.created_by.name}`}
                      {t.canceled && t.cancel_reason && ` · cancelada: ${t.cancel_reason}`}
                    </p>
                  </div>
                  <div className="flex items-center gap-3">
                    <span className="font-semibold tabular-nums">{money(t.amount)}</span>
                    {t.canceled ? <StatusBadge tone="neutral">Cancelada</StatusBadge> : canPay && <Button size="sm" variant="ghost" onClick={() => setCanceling(t.uuid)}>Cancelar</Button>}
                  </div>
                </li>
              ))}
            </ul>
          )
        }
      </QueryBoundary>
      {creating && <TransferModal onClose={() => setCreating(false)} onSaved={() => { setCreating(false); notify('success', 'Transferência registrada.'); refresh() }} />}
      {canceling && <CancelModal uuid={canceling} onClose={() => setCanceling(null)} onDone={() => { setCanceling(null); notify('success', 'Transferência cancelada: o saldo voltou.'); refresh() }} />}
    </Panel>
  )
}

function TransferModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: financeApi.accounts })
  const [form, setForm] = useState({ from: '', to: '', amount: '', occurred_on: '', description: '' })
  const [invalid, setInvalid] = useState<string | null>(null)
  const active = (accounts.data ?? []).filter((a) => a.status === 'active')
  const from = active.find((a) => a.uuid === form.from)
  const targets = active.filter((a) => a.uuid !== form.from && (!from || a.company.uuid === from.company.uuid))
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value, ...(key === 'from' ? { to: '' } : {}) }))
  const save = useMutation({ mutationFn: (body: Record<string, unknown>) => financeApi.transfer(body), onSuccess: onSaved })
  const label = (a: Account) => `${a.name} (${a.company.name})`

  const submit = () => {
    const amount = parseMoney(form.amount)
    if (!form.from || !form.to) return setInvalid('Escolha a conta de origem e a de destino.')
    if (amount === null || Number(amount) <= 0) return setInvalid('Informe um valor maior que zero.')
    setInvalid(null)
    save.mutate({ from_account_uuid: form.from, to_account_uuid: form.to, amount, occurred_on: form.occurred_on || undefined, description: form.description.trim() || undefined })
  }

  return (
    <Modal open onClose={onClose} title="Nova transferência" size="md">
      <div className="flex flex-col gap-3">
        {(invalid || save.isError) && <Alert tone="danger">{invalid ?? errorText(save.error)}</Alert>}
        <FormField label="Sai da conta" required>
          <SelectInput value={form.from} onChange={set('from')}>
            <option value="">Selecione…</option>
            {active.map((a) => <option key={a.uuid} value={a.uuid}>{label(a)}</option>)}
          </SelectInput>
        </FormField>
        <FormField label="Entra na conta" required hint="Só contas da mesma empresa">
          <SelectInput value={form.to} onChange={set('to')} disabled={!form.from}>
            <option value="">Selecione…</option>
            {targets.map((a) => <option key={a.uuid} value={a.uuid}>{label(a)}</option>)}
          </SelectInput>
        </FormField>
        <div className="grid gap-3 sm:grid-cols-2">
          <FormField label="Valor (R$)" required><TextInput inputMode="decimal" className="text-right" value={form.amount} onChange={set('amount')} /></FormField>
          <FormField label="Data" hint="Em branco = hoje"><TextInput type="date" value={form.occurred_on} onChange={set('occurred_on')} /></FormField>
        </div>
        <FormField label="Descrição"><TextInput maxLength={300} value={form.description} onChange={set('description')} placeholder="Ex.: reforço do caixa da obra" /></FormField>
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button disabled={save.isPending} onClick={submit}>Transferir</Button>
        </div>
      </div>
    </Modal>
  )
}

function CancelModal({ uuid, onClose, onDone }: { uuid: string; onClose: () => void; onDone: () => void }) {
  const [reason, setReason] = useState('')
  const run = useMutation({ mutationFn: () => financeApi.cancelTransfer(uuid, reason.trim()), onSuccess: onDone })
  return (
    <Modal open onClose={onClose} title="Cancelar transferência" size="md">
      <div className="flex flex-col gap-3">
        {run.isError && <Alert tone="danger">{errorText(run.error)}</Alert>}
        <FormField label="Motivo do cancelamento" required><TextArea value={reason} onChange={(e) => setReason(e.target.value)} maxLength={1000} /></FormField>
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button variant="destructive" disabled={run.isPending || reason.trim() === ''} onClick={() => run.mutate()}>Cancelar transferência</Button>
        </div>
      </div>
    </Modal>
  )
}
