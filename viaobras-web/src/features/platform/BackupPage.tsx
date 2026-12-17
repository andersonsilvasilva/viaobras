import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { DatabaseBackup, Loader2, ShieldCheck } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { DataTable, Panel, type Column } from '@/components/data-display/DataTable'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { ACTION_LABEL, backupApi, isBusy, isStale, stamp, type BackupAction, type BackupStatus } from './backup'

const KEY = ['platform', 'backup']
const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/** Plataforma → Backup: situação das cópias, backup manual e teste de restauração. */
export function BackupPage() {
  const client = useQueryClient()
  const { notify } = useToast()
  const [asking, setAsking] = useState<BackupAction | null>(null)
  const [password, setPassword] = useState('')
  const query = useQuery({
    queryKey: KEY,
    queryFn: backupApi.status,
    refetchInterval: (q) => (isBusy(q.state.data) ? 5_000 : 60_000),
  })
  const request = useMutation({
    mutationFn: (action: BackupAction) => backupApi.request(action, password),
    onSuccess: (status, action) => {
      client.setQueryData(KEY, status)
      notify('success', ACTION_LABEL[action], 'Pedido enviado ao servidor.')
      setAsking(null)
      setPassword('')
    },
  })
  const close = () => {
    setAsking(null)
    setPassword('')
    request.reset()
  }

  return (
    <div className="space-y-6">
      <PageHeader title="Backup" description="Situação das cópias de segurança e pedidos manuais." />
      <QueryBoundary query={query}>
        {(status) => <Body status={status} onAsk={setAsking} />}
      </QueryBoundary>
      <Modal
        open={asking !== null}
        onClose={close}
        title={asking ? ACTION_LABEL[asking] : ''}
        description="Confirme com a sua senha. O servidor atende o pedido em até um minuto."
        footer={
          <>
            <Button variant="outline" onClick={close}>Cancelar</Button>
            <Button disabled={!password || request.isPending} onClick={() => asking && request.mutate(asking)}>
              {request.isPending && <Loader2 className="size-4 animate-spin" />} Confirmar
            </Button>
          </>
        }
      >
        {request.isError && <Alert tone="danger">{errorText(request.error)}</Alert>}
        <FormField label="Sua senha">
          <TextInput type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />
        </FormField>
      </Modal>
    </div>
  )
}

function Body({ status, onAsk }: { status: BackupStatus; onAsk: (action: BackupAction) => void }) {
  const busy = isBusy(status)
  const stale = isStale(status)
  const rows: [string, string][] = [
    ['Última cópia concluída', stamp(status.last_backup_at)],
    ['Última falha', stamp(status.last_failure_at)],
    ['Última verificação de integridade', stamp(status.last_integrity_at)],
    ['Servidor atualizou o status em', stamp(status.updated_at)],
  ]
  const columns: Column<BackupStatus['snapshots'][number]>[] = [
    { key: 'id', header: 'Cópia', cell: (s) => s.id },
    { key: 'time', header: 'Data e hora', cell: (s) => stamp(s.time) },
  ]

  return (
    <>
      {!status.connected && <Alert tone="warning">O servidor de backup ainda não respondeu. Quando ele estiver ligado a esta tela, a situação aparece aqui.</Alert>}
      {status.connected && stale && <Alert tone="warning">O servidor não atualiza a situação há mais de 20 minutos. Confira o backup no servidor.</Alert>}
      {status.pending?.unanswered && <Alert tone="danger">O pedido de “{ACTION_LABEL[status.pending.action]}” não foi atendido pelo servidor. Confira se ele está ligado.</Alert>}
      {status.running && <Alert tone="info"><Loader2 className="mr-2 inline size-4 animate-spin" />Em andamento: {ACTION_LABEL[status.running.action]}…</Alert>}
      {status.pending && !status.pending.unanswered && !status.running && <Alert tone="info">Pedido enviado: {ACTION_LABEL[status.pending.action]}. Aguardando o servidor…</Alert>}
      {status.last_request && !busy && (
        <Alert tone={status.last_request.ok ? 'success' : 'danger'}>
          {ACTION_LABEL[status.last_request.action]} ({stamp(status.last_request.finished_at)}): {status.last_request.message ?? (status.last_request.ok ? 'concluído.' : 'falhou.')}
        </Alert>
      )}
      <Panel title="Situação">
        <div className="p-4">
        <dl className="grid gap-3 sm:grid-cols-2">
          {rows.map(([label, value]) => (
            <div key={label}>
              <dt className="text-sm text-muted-foreground">{label}</dt>
              <dd className="font-medium">{value}</dd>
            </div>
          ))}
        </dl>
        <div className="mt-4 flex flex-wrap gap-2">
          <Button disabled={busy || !status.connected} onClick={() => onAsk('run')}><DatabaseBackup className="size-4" /> {ACTION_LABEL.run}</Button>
          <Button variant="outline" disabled={busy || !status.connected} onClick={() => onAsk('restore-test')}><ShieldCheck className="size-4" /> {ACTION_LABEL['restore-test']}</Button>
        </div>
        <p className="mt-2 text-sm text-muted-foreground">O teste de restauração só confere se a cópia pode ser restaurada, em um banco separado; não mexe na produção.</p>
        </div>
      </Panel>
      <Panel title={`Cópias guardadas${status.snapshots_updated_at ? ` (lista de ${stamp(status.snapshots_updated_at)})` : ''}`}>
        <DataTable caption="Cópias guardadas" columns={columns} rows={status.snapshots} rowKey={(s) => s.id} emptyTitle="Nenhuma cópia listada" emptyDescription="A lista aparece quando o servidor a enviar." />
      </Panel>
    </>
  )
}
