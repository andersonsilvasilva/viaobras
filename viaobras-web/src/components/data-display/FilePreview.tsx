import { ExternalLink, Loader2 } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { previewKind } from '@/utils/previewKind'

interface Props {
  title: string
  fileName: string
  /** Pede o link temporário do arquivo (o link vale poucos minutos e fica registrado na auditoria). */
  loadUrl: () => Promise<string>
  onClose: () => void
}

/** Janela para ver PDF ou imagem na própria tela, sem baixar; com atalho para abrir em outra aba. */
export function FilePreview({ title, fileName, loadUrl, onClose }: Props) {
  const kind = previewKind(fileName)
  const [url, setUrl] = useState<string | null>(null)
  const [error, setError] = useState<unknown>(null)

  useEffect(() => {
    let alive = true
    loadUrl().then((u) => alive && setUrl(u)).catch((e) => alive && setError(e))
    return () => {
      alive = false
    }
    // o link é pedido uma vez, ao abrir
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return (
    <Modal
      open
      onClose={onClose}
      title={title}
      description={fileName}
      size="xl"
      footer={
        <>
          {url && (
            <Button variant="outline" onClick={() => window.open(url, '_blank', 'noopener')}>
              <ExternalLink className="size-4" /> Abrir em outra aba
            </Button>
          )}
          <Button onClick={onClose}>Fechar</Button>
        </>
      }
    >
      {error ? (
        <Alert tone="danger" title="Não foi possível abrir o arquivo">{getErrorMessage(error)}</Alert>
      ) : !url ? (
        <div className="text-muted-foreground flex h-40 items-center justify-center gap-2 text-sm"><Loader2 className="size-4 animate-spin" /> Abrindo…</div>
      ) : kind === 'image' ? (
        <img src={url} alt={title} className="mx-auto max-h-[70vh] max-w-full object-contain" />
      ) : (
        <iframe src={url} title={title} className="h-[70vh] w-full rounded-lg border" />
      )}
    </Modal>
  )
}
