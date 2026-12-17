import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2, Send, Smartphone } from 'lucide-react'
import { useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { Panel } from '@/components/data-display/DataTable'
import { StatusBadge } from '@/components/data-display/indicators'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { FormField, TextInput } from '@/components/forms/fields'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { STATE_LABEL, whatsappApi, type WhatsappStatus } from './whatsapp'

const KEY = ['platform', 'whatsapp']
const errorText = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/** Plataforma → WhatsApp: conectar o celular do ViaObras (QR Code) e ver se está pronto para enviar avisos. */
export function WhatsappPage() {
  const client = useQueryClient()
  const { notify } = useToast()
  const [asking, setAsking] = useState(false)
  const [password, setPassword] = useState('')
  // enquanto não conectado, pede o QR Code e renova a cada 20 s; conectado, só confere a cada minuto
  const query = useQuery({
    queryKey: KEY,
    queryFn: async () => {
      const first = await whatsappApi.status(false)
      return first.state === 'open' || first.state === 'unavailable' ? first : whatsappApi.status(true)
    },
    refetchInterval: (q) => (q.state.data?.state === 'open' ? 60_000 : 20_000),
  })
  const disconnect = useMutation({
    mutationFn: () => whatsappApi.disconnect(password),
    onSuccess: (status) => {
      client.setQueryData(KEY, status)
      notify('success', 'Celular desconectado')
      setAsking(false)
      setPassword('')
      void client.invalidateQueries({ queryKey: KEY })
    },
  })
  const test = useMutation({
    mutationFn: whatsappApi.test,
    onSuccess: (r) => notify('success', 'Mensagem de teste enviada', `Enviada para ${r.sent_to}. Confira o WhatsApp.`),
    onError: (e) => notify('error', 'O teste falhou', errorText(e)),
  })
  const close = () => {
    setAsking(false)
    setPassword('')
    disconnect.reset()
  }

  return (
    <div className="space-y-6">
      <PageHeader title="WhatsApp" description="O celular do ViaObras que envia os avisos por WhatsApp." />
      <QueryBoundary query={query}>{(status) => <Body status={status} onDisconnect={() => setAsking(true)} onTest={() => test.mutate()} testing={test.isPending} />}</QueryBoundary>
      <Modal
        open={asking}
        onClose={close}
        title="Desconectar o celular"
        description="Os avisos por WhatsApp param até você conectar de novo. Confirme com a sua senha."
        footer={
          <>
            <Button variant="outline" onClick={close}>Cancelar</Button>
            <Button variant="destructive" disabled={!password || disconnect.isPending} onClick={() => disconnect.mutate()}>
              {disconnect.isPending && <Loader2 className="size-4 animate-spin" />} Desconectar
            </Button>
          </>
        }
      >
        {disconnect.isError && <Alert tone="danger">{errorText(disconnect.error)}</Alert>}
        <FormField label="Sua senha">
          <TextInput type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />
        </FormField>
      </Modal>
    </div>
  )
}

function Body({ status, onDisconnect, onTest, testing }: { status: WhatsappStatus; onDisconnect: () => void; onTest: () => void; testing: boolean }) {
  return (
    <>
      {!status.configured && (
        <Alert tone="warning">O serviço de WhatsApp ainda não foi ligado neste servidor. Quando for ligado, o celular poderá ser conectado aqui.</Alert>
      )}
      {status.configured && status.state === 'unavailable' && <Alert tone="danger">Não foi possível falar com o serviço de WhatsApp agora. Tente de novo em instantes.</Alert>}
      <Panel title="Celular conectado">
        <div className="p-4">
        <div className="mb-4 flex flex-wrap items-center gap-3">
          <StatusBadge tone={status.state === 'open' ? 'success' : status.state === 'unavailable' ? 'danger' : 'neutral'}>{STATE_LABEL[status.state]}</StatusBadge>
          {status.owner && <span className="text-muted-foreground text-sm">Número: {status.owner}</span>}
        </div>
        {status.state === 'open' ? (
          <>
            <p className="text-muted-foreground mb-3 text-sm">Os avisos saem por este celular para quem informou o número em “Meus avisos”.</p>
            <div className="flex flex-wrap gap-2">
              <Button disabled={testing} onClick={onTest}>
                {testing ? <Loader2 className="size-4 animate-spin" /> : <Send className="size-4" />} Enviar mensagem de teste
              </Button>
              <Button variant="outline" onClick={onDisconnect}>Desconectar este celular</Button>
            </div>
          </>
        ) : status.qr ? (
          <div className="space-y-3">
            <p className="text-sm">No celular do ViaObras, abra o WhatsApp → <b>Aparelhos conectados</b> → <b>Conectar um aparelho</b> e leia o código abaixo.</p>
            <img src={status.qr} alt="QR Code para conectar o WhatsApp" className="size-64 rounded-lg border bg-white p-2" />
            {status.code && <p className="text-muted-foreground text-sm">Ou use o código de pareamento: <span className="font-mono font-semibold">{status.code}</span></p>}
            <p className="text-muted-foreground flex items-center gap-1 text-xs"><Smartphone className="size-3.5" aria-hidden /> O código renova sozinho a cada 20 segundos.</p>
          </div>
        ) : (
          status.configured && status.state !== 'unavailable' && <p className="text-muted-foreground text-sm">Gerando o código de conexão…</p>
        )}
        </div>
      </Panel>
    </>
  )
}
