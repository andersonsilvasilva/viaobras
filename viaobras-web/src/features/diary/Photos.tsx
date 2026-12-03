import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Camera, ImageOff, Loader2, Trash2 } from 'lucide-react'
import { useRef, useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { ConfirmDialog } from '@/components/feedback/Modal'
import { TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { diaryApi, type DiaryPhoto } from './api'
import { MAX_PHOTOS, shrinkPhoto } from './image'
import { usePhotos } from './usePhotos'

/** Link temporário da foto (5 min, emissão auditada): pedido uma vez e reaproveitado enquanto vale. */
const usePhotoUrl = (diary: string, photo: string) =>
  useQuery({
    queryKey: ['diaries', 'photo-url', diary, photo],
    queryFn: () => diaryApi.photoUrl(diary, photo),
    staleTime: 4 * 60_000,
    gcTime: 4 * 60_000,
    refetchOnWindowFocus: false,
  })

export function PhotoImage({ diary, photo, className, onSettled }: { diary: string; photo: DiaryPhoto; className?: string; onSettled?: () => void }) {
  const url = usePhotoUrl(diary, photo.uuid)
  const [broken, setBroken] = useState(false)

  if (url.isError || broken) {
    return (
      <span className="bg-muted text-muted-foreground flex aspect-4/3 w-full items-center justify-center gap-1 rounded-lg text-xs">
        <ImageOff className="size-4" aria-hidden /> Foto indisponível
      </span>
    )
  }
  if (!url.data) return <span className="bg-muted block aspect-4/3 w-full animate-pulse rounded-lg" />
  return (
    <img
      src={url.data.url}
      alt={photo.caption}
      className={className ?? 'aspect-4/3 w-full rounded-lg object-cover'}
      onLoad={onSettled}
      onError={() => {
        setBroken(true)
        onSettled?.()
      }}
    />
  )
}

/** Fotos do RDO: envio (reduzidas no aparelho), legenda e remoção, só no rascunho de quem lança. */
export function Photos({ diary, canEdit }: { diary: string; canEdit: boolean }) {
  const { notify } = useToast()
  const client = useQueryClient()
  const input = useRef<HTMLInputElement>(null)
  const [caption, setCaption] = useState('')
  const [removing, setRemoving] = useState<DiaryPhoto | null>(null)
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
          {photos.map((photo) => (
            <li key={photo.uuid} className="min-w-0">
              <PhotoImage diary={diary} photo={photo} />
              <div className="mt-1 flex items-start gap-1">
                <p className="min-w-0 flex-1 text-xs break-words">{photo.caption}</p>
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
