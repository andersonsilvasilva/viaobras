import { useMutation } from '@tanstack/react-query'
import { Loader2, Sparkles } from 'lucide-react'
import { useMemo, useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, TextArea, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { excludedKeys, proposalDays } from './ai'
import { planningApi, type AiProposal } from './api'
import { PhasesOption } from './PhasesOption'

const MIN = 30
const MAX = 4000

/**
 * Planejamento com IA (Fase 9): a pessoa descreve a obra, a IA propõe etapas e atividades e só depois da revisão
 * (com caixas para desmarcar) o planejamento é criado. Nada entra sem aprovação.
 */
export function AiPlanDialog({ uuid, hasPhases, onClose, onDone }: { uuid: string; hasPhases: boolean; onClose: () => void; onDone: () => void }) {
  const { notify } = useToast()
  const [description, setDescription] = useState('')
  const [days, setDays] = useState('')
  const [proposal, setProposal] = useState<AiProposal | null>(null)
  const [kept, setKept] = useState<Set<string>>(new Set())
  const [phases, setPhases] = useState(true)

  const propose = useMutation({
    mutationFn: () => planningApi.aiPropose(uuid, { description: description.trim(), ...(days.trim() ? { target_days: Number(days) } : {}) }),
    onSuccess: (p) => {
      setProposal(p)
      setKept(new Set(p.stages.flatMap((s) => s.activities.map((a) => a.key))))
    },
  })
  const apply = useMutation({
    mutationFn: () => planningApi.aiApply(uuid, proposal!.uuid, excludedKeys(proposal!, kept), !hasPhases && phases),
    onSuccess: () => (notify('success', 'Planejamento criado a partir da proposta.'), onDone()),
  })
  const discard = useMutation({
    mutationFn: () => planningApi.aiDiscard(uuid, proposal!.uuid),
    onSuccess: () => (setProposal(null), notify('info', 'Proposta descartada.')),
  })

  const names = useMemo(() => new Map((proposal?.stages ?? []).flatMap((s) => s.activities.map((a) => [a.key, a.name] as const))), [proposal])
  const toggle = (keys: string[], on: boolean) =>
    setKept((cur) => {
      const next = new Set(cur)
      keys.forEach((k) => (on ? next.add(k) : next.delete(k)))
      return next
    })
  const valid = description.trim().length >= MIN && (days.trim() === '' || (Number(days) >= 7 && Number(days) <= 3650))
  const error = propose.error ?? apply.error ?? discard.error

  return (
    <Modal
      open
      onClose={onClose}
      title="Planejamento com inteligência artificial"
      description={proposal ? 'Revise a proposta: desmarque o que não quiser. Nada é criado até você confirmar.' : 'Descreva a obra e a IA sugere etapas, atividades, durações e dependências.'}
      size="xl"
      footer={
        proposal ? (
          <>
            <Button variant="outline" size="lg" disabled={discard.isPending || apply.isPending} onClick={() => discard.mutate()}>
              Descartar proposta
            </Button>
            <Button size="lg" disabled={kept.size === 0 || apply.isPending} onClick={() => apply.mutate()}>
              {apply.isPending && <Loader2 className="size-4 animate-spin" />} Criar planejamento ({kept.size} atividades)
            </Button>
          </>
        ) : (
          <>
            <Button variant="outline" size="lg" onClick={onClose}>
              Cancelar
            </Button>
            <Button size="lg" disabled={!valid || propose.isPending} onClick={() => propose.mutate()}>
              {propose.isPending ? <Loader2 className="size-4 animate-spin" /> : <Sparkles className="size-4" />} {propose.isPending ? 'Gerando…' : 'Gerar proposta'}
            </Button>
          </>
        )
      }
    >
      {error && (
        <Alert tone="danger" className="mb-3">
          {getErrorMessage(error)}
        </Alert>
      )}
      {!proposal ? (
        <div className="flex flex-col gap-4">
          <FormField label="Descrição da obra" required hint={`Tipo, área, sistema construtivo, acabamento e restrições. Mínimo ${MIN} caracteres. Só este texto é enviado à IA (nada de dados de clientes ou valores).`}>
            <TextArea rows={7} maxLength={MAX} value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Ex.: Casa térrea de 120 m² em alvenaria estrutural, fundação em radier, cobertura cerâmica, acabamento padrão médio, equipe de 8 pessoas." />
          </FormField>
          <FormField label="Prazo total desejado (dias corridos)" hint="Opcional. A IA tenta caber neste prazo.">
            <TextInput type="number" min={7} max={3650} value={days} onChange={(e) => setDays(e.target.value)} className="max-w-40" />
          </FormField>
          <p className="text-muted-foreground text-xs">A geração leva alguns segundos. É uma sugestão de partida: confira durações e ordem antes de confirmar.</p>
        </div>
      ) : (
        <div className="flex flex-col gap-4">
          {proposal.summary && <p className="text-sm">{proposal.summary}</p>}
          {proposal.assumptions.length > 0 && (
            <Alert tone="info">
              <strong>Premissas da IA:</strong> {proposal.assumptions.join(' · ')}
            </Alert>
          )}
          <p className="text-muted-foreground text-xs">Soma das durações marcadas: {proposalDays(proposal, kept)} dias (as atividades em paralelo reduzem o prazo final). Início em {proposal.start_date.split('-').reverse().join('/')}.</p>
          {!hasPhases && <PhasesOption checked={phases} onChange={setPhases} />}
          <ul className="flex flex-col gap-3">
            {proposal.stages.map((stage) => {
              const keys = stage.activities.map((a) => a.key)
              const all = keys.every((k) => kept.has(k))
              const some = keys.some((k) => kept.has(k))
              return (
                <li key={stage.key} className="border-border rounded-lg border">
                  <label className="bg-muted/40 flex items-center gap-2 px-3 py-2 text-sm font-semibold">
                    <input
                      type="checkbox"
                      className="accent-(--primary) size-4"
                      checked={all}
                      ref={(el) => {
                        if (el) el.indeterminate = some && !all
                      }}
                      onChange={(e) => toggle(keys, e.target.checked)}
                    />
                    {stage.key}. {stage.name}
                  </label>
                  <ul className="divide-border divide-y">
                    {stage.activities.map((a) => (
                      <li key={a.key} className="px-3 py-2">
                        <label className="flex items-start gap-2 text-sm">
                          <input type="checkbox" className="accent-(--primary) mt-0.5 size-4" checked={kept.has(a.key)} onChange={(e) => toggle([a.key], e.target.checked)} />
                          <span className="flex-1">
                            <span className={kept.has(a.key) ? '' : 'text-muted-foreground line-through'}>
                              {a.key} {a.name}
                            </span>
                            {a.predecessors.length > 0 && <span className="text-muted-foreground block text-xs">Depois de: {a.predecessors.map((p) => names.get(p) ?? p).join(', ')}</span>}
                          </span>
                          <span className="text-muted-foreground shrink-0 text-xs">{a.duration_days} dia(s)</span>
                        </label>
                      </li>
                    ))}
                  </ul>
                </li>
              )
            })}
          </ul>
        </div>
      )}
    </Modal>
  )
}
