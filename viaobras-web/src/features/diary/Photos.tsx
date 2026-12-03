import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Camera, Eye, Loader2, Trash2 } from 'lucide-react'
import { useRef, useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { diaryApi, type DiaryPhoto } from './api'
import { MAX_PHOTOS, shrinkPhoto } from './image'
import { PhotoImage } from './PhotoImage'
import { PhotoViewer } from './PhotoViewer'
import { usePhotos } from './usePhotos'

/** Fotos do RDO: envio (reduzidas no aparelho), legenda e remoção, só no rascunho de quem lança. */
export function Photos({ diary, canEdit }: { diary: string; canEdit: boolean }) {
  const { notify } = useToast()
  const client = useQueryClient()
  const input = useRef<HTMLInputElement>(null)
  const [caption, setCaption] = useState('')
  const [removing, setRemoving] = useState<DiaryPhoto | null>(null)
  const [viewing, setViewing] = useState<number | null>(null)
  const list = usePhotos(diary)
  const photos = list.data ?? []
  const refresh = () => {
    client.invalidateQueries({ queryKey: ['diaries', 'photos', diary] })
    client.invalidateQueries({ queryKey: ['diaries', 'list'] })
  }

  const upload = useMutation({
    mutationFn: async (files: File[]) => {
      // uma de cada vez: não estoura a memória do celular nem o limite de fotos fora de ordem
      for (const file of files) await diaryApi.addPhoto(diary, await shrinkPhoto(file), caption.trim())
    },
    onSuccess: () => {
      notify('success', 'Fotos enviadas.')
      setCaption('')
    },
    onError: (e) => notify('error', 'Não foi possível enviar a foto', getErrorMessage(e)),
    onSettled: () => {
      refresh()
      if (input.current) input.current.value = ''
    },
  })
  const remove = useMutation({
    mutationFn: (photo: DiaryPhoto) => diaryApi.removePhoto(diary, photo.uuid),
    onSuccess: refresh,
    onError: (e) => notify('error', getErrorMessage(e)),
  })

  const select = (files: FileList | null) => {
    const chosen = Array.from(files ?? [])
    if (chosen.length === 0) return
    if (photos.length + chosen.length > MAX_PHOTOS) {
      notify('warning', `O RDO aceita até ${MAX_PHOTOS} fotos.`)
      if (input.current) input.current.value = ''
      return
    }
    upload.mutate(chosen)
  }

  if (list.isPending) return <p className="text-muted-foreground text-sm">Carregando fotos…</p>
  if (list.isError) return <p role="alert" className="text-destructive text-sm">{getErrorMessage(list.error)}</p>

  return (
    <div className="space-y-3">
      {photos.length === 0 ? (
        <p className="text-muted-foreground text-sm">Nenhuma foto.</p>
      ) : (
        <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
          {photos.map((photo, index) => (
            <li key={photo.uuid} className="min-w-0">
              <button type="button" className="focus-visible:ring-ring/50 block w-full cursor-zoom-in rounded-lg outline-none focus-visible:ring-3" aria-label={`Ampliar foto: ${photo.caption}`} onClick={() => setViewing(index)}>
                <PhotoImage diary={diary} photo={photo} />
              </button>
              <div className="mt-1 flex items-start gap-1">
                <p className="min-w-0 flex-1 text-xs break-words">{photo.caption}</p>
                <Button type="button" variant="ghost" size="icon-sm" aria-label={`Ver foto: ${photo.caption}`} title="Ampliar" onClick={() => setViewing(index)}>
                  <Eye />
                </Button>
                {canEdit && (
                  <Button type="button" variant="ghost" size="icon-sm" aria-label={`Remover foto: ${photo.caption}`} onClick={() => setRemoving(photo)}>
                    <Trash2 />
                  </Button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      {canEdit && photos.length < MAX_PHOTOS && (
        <div className="flex flex-wrap items-center gap-2">
          <TextInput className="min-w-0 flex-1 sm:min-w-56" aria-label="Legenda das próximas fotos" placeholder="Legenda (opcional)" maxLength={200} value={caption} onChange={(e) => setCaption(e.target.value)} />
          <input ref={input} type="file" multiple accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => select(e.target.files)} />
          <Button type="button" variant="outline" size="lg" disabled={upload.isPending} onClick={() => input.current?.click()}>
            {upload.isPending ? <Loader2 className="size-4 animate-spin" /> : <Camera className="size-4" />} Adicionar fotos
          </Button>
        </div>
      )}
      {viewing !== null && <PhotoViewer diary={diary} photos={photos} index={viewing} onChange={setViewing} onClose={() => setViewing(null)} />}
      <ConfirmDialog
        open={removing !== null}
        title="Remover a foto?"
        description="Ela sai deste RDO."
        confirmLabel="Remover"
        destructive
        onCancel={() => setRemoving(null)}
        onConfirm={() => {
          if (removing) remove.mutate(removing)
          setRemoving(null)
        }}
      />
    </div>
  )
}
