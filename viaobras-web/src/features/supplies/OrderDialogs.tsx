import { useMutation } from '@tanstack/react-query'
import { Loader2 } from 'lucide-react'
import { useState } from 'react'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, SelectInput, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { money, orderActionMeta, orderReasonRequired, purchasingApi, type OrderAction, type OrderDetail } from './api'

/** Confirmação de cada passo do pedido: motivo (quando exigido) e data de emissão. */
export function OrderActionDialog({ order, action, onClose, onDone }: { order: OrderDetail; action: OrderAction; onClose: () => void; onDone: (message: string) => void }) {
  const meta = orderActionMeta[action]
  const [reason, setReason] = useState('')
  const [issuedOn, setIssuedOn] = useState('')
  const mustExplain = orderReasonRequired(action, order.status)
  const secondLevel = action === 'approve' && order.two_levels && order.approvals.some((a) => a.level === 1 && a.cycle === Math.max(...order.approvals.map((x) => x.cycle)))

  const run = useMutation({
    mutationFn: () =>
      purchasingApi.orderWorkflow(order.uuid, action, {
        reason: reason.trim() || null,
        ...(action === 'issue' && issuedOn ? { issued_on: issuedOn } : {}),
      }),
    onSuccess: () => onDone(`${order.code}: ${meta.past.toLowerCase()}.`),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={`${meta.label} — ${order.code}`}
      description={meta.help}
      size="md"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button variant={meta.destructive ? 'destructive' : 'default'} disabled={(mustExplain && reason.trim() === '') || run.isPending} onClick={() => run.mutate()}>
            {run.isPending && <Loader2 className="size-4 animate-spin" />} {meta.label}
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {run.isError && <Alert tone="danger" title="Não foi possível concluir">{getErrorMessage(run.error)}</Alert>}
        {action === 'approve' && order.two_levels && (
          <Alert tone="info" title={secondLevel ? 'Segundo nível de aprovação' : 'Primeiro nível de aprovação'}>
            Este pedido passa de {order.two_levels_limit ? money(order.two_levels_limit) : 'o limite'} e precisa de duas pessoas diferentes
            {secondLevel ? '. Esta aprovação conclui o pedido.' : ', e quem criou o pedido não pode dar a segunda aprovação.'}
          </Alert>
        )}
        {action === 'issue' && (
          <FormField label="Data de emissão" hint="Em branco = hoje.">
            <TextInput type="date" value={issuedOn} max={order.today} onChange={(e) => setIssuedOn(e.target.value)} />
          </FormField>
        )}
        {action !== 'submit' && action !== 'issue' && (
          <FormField label={mustExplain ? 'Motivo' : 'Observação'} required={mustExplain} hint={mustExplain ? undefined : 'Opcional'}>
            <TextArea value={reason} maxLength={1000} onChange={(e) => setReason(e.target.value)} />
          </FormField>
        )}
      </div>
    </Modal>
  )
}

/** "Lançar no Financeiro": cria a conta a pagar do pedido, com vencimento e categoria escolhidos. */
export function BillDialog({ order, onClose, onDone }: { order: OrderDetail; onClose: () => void; onDone: () => void }) {
  const [dueDate, setDueDate] = useState('')
  const [category, setCategory] = useState('')
  const run = useMutation({
    mutationFn: () => purchasingApi.bill(order.uuid, { due_date: dueDate, category_uuid: category || null }),
    onSuccess: onDone,
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={`Lançar ${order.code} no Financeiro`}
      description={`Cria uma conta a pagar de ${money(order.total_value)}. Nada é lançado sozinho.`}
      size="md"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button disabled={dueDate === '' || run.isPending} onClick={() => run.mutate()}>
            {run.isPending && <Loader2 className="size-4 animate-spin" />} Lançar conta a pagar
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {run.isError && <Alert tone="danger" title="Não foi possível lançar">{getErrorMessage(run.error)}</Alert>}
        <FormField label="Vencimento" required>
          <TextInput type="date" value={dueDate} min={order.today} onChange={(e) => setDueDate(e.target.value)} />
        </FormField>
        <FormField label="Categoria" hint="Opcional. Só categorias de despesa ativas.">
          <SelectInput value={category} onChange={(e) => setCategory(e.target.value)}>
            <option value="">Sem categoria</option>
            {order.categories.map((c) => <option key={c.uuid} value={c.uuid}>{c.name}</option>)}
          </SelectInput>
        </FormField>
      </div>
    </Modal>
  )
}
