import { useMutation, useQuery } from '@tanstack/react-query'
import { Loader2 } from 'lucide-react'
import { useState } from 'react'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { FormField, TextArea } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { formatQuantity } from '@/features/supplies/form'
import { getErrorMessage } from '@/lib/api-error'
import { actionMeta, diaryApi, type Diary, type DiaryAction, type ProgressLine } from './api'

interface Props {
  diary: Diary
  action: DiaryAction
  onClose: () => void
  onDone: (saved: Diary, progress: ProgressLine[]) => void
}

/** Confirmação de enviar, devolver (com motivo) e aprovar (mostrando o que vai ao cronograma, D-P143). */
export function WorkflowDialog({ diary, action, onClose, onDone }: Props) {
  const meta = actionMeta[action]
  const [reason, setReason] = useState('')
  const preview = useQuery({
    queryKey: ['diaries', 'preview', diary.uuid],
    queryFn: () => diaryApi.preview(diary.uuid),
    enabled: action === 'approve',
    staleTime: 0,
    gcTime: 0,
  })
  const run = useMutation({
    mutationFn: () => diaryApi.workflow(diary.uuid, action, reason.trim() || null),
    onSuccess: ({ data, progress }) => onDone(data, progress),
  })
  const blocked = (action === 'send_back' && !reason.trim()) || (action === 'approve' && !preview.isSuccess)

  return (
    <Modal
      open
      onClose={onClose}
      title={`${meta.label} — RDO nº ${diary.number}`}
      description={meta.help}
      size={action === 'approve' ? 'lg' : 'md'}
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Voltar</Button>
          <Button disabled={blocked || run.isPending} onClick={() => run.mutate()}>
            {run.isPending && <Loader2 className="size-4 animate-spin" />} {meta.label}
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {run.isError && <Alert tone="danger" title="Não foi possível concluir">{getErrorMessage(run.error)}</Alert>}

        {action === 'approve' &&
          (preview.isPending ? (
            <p className="text-muted-foreground text-sm">Calculando o avanço…</p>
          ) : preview.isError ? (
            <Alert tone="danger" title="Não é possível aprovar">{getErrorMessage(preview.error)}</Alert>
          ) : preview.data.length === 0 ? (
            <p className="text-sm">Este RDO não tem atividade executada: o cronograma não muda.</p>
          ) : (
            <div>
              <p className="mb-2 text-sm font-medium">O que será somado ao cronograma:</p>
              <ul className="divide-y rounded-lg border">
                {preview.data.map((line) => (
                  <li key={line.activity_id} className="px-3 py-2 text-sm">
                    <div className="flex flex-wrap justify-between gap-x-4">
                      <span className="min-w-0 font-medium break-words">{line.description}</span>
                      {line.from !== null && (
                        <span className="tabular-nums">
                          {formatQuantity(line.from)}% → {formatQuantity(line.to ?? '0')}% (+{formatQuantity(line.applied)})
                        </span>
                      )}
                    </div>
                    {line.warning && <p className="text-warning-strong text-xs">{line.warning}</p>}
                  </li>
                ))}
              </ul>
            </div>
          ))}

        {action === 'send_back' && (
          <FormField label="Motivo" required>
            <TextArea value={reason} maxLength={1000} onChange={(e) => setReason(e.target.value)} />
          </FormField>
        )}
      </div>
    </Modal>
  )
}
