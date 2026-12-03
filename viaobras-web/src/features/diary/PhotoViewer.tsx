import { ChevronLeft, ChevronRight, ZoomIn, ZoomOut } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Modal } from '@/components/feedback/Modal'
import { Button } from '@/components/ui/button'
import type { DiaryPhoto } from './api'
import { PhotoImage } from './PhotoImage'

interface PhotoViewerProps {
  diary: string
  photos: DiaryPhoto[]
  index: number
  onChange: (index: number) => void
  onClose: () => void
}

/** Foto ampliada: cabe na tela e, com um clique, vai ao tamanho real para ver os detalhes. Setas passam as fotos. */
export function PhotoViewer({ diary, photos, index, onChange, onClose }: PhotoViewerProps) {
  const [zoomed, setZoomed] = useState(false)
  const photo = photos[index]
  const total = photos.length

  const go = (step: number) => {
    setZoomed(false)
    onChange((index + step + total) % total)
  }

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'ArrowLeft') go(-1)
      if (e.key === 'ArrowRight') go(1)
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  })

  if (!photo) return null

  return (
    <Modal
      open
      onClose={onClose}
      size="full"
      title={photo.caption}
      description={`Foto ${index + 1} de ${total}`}
      footer={
        <div className="flex w-full flex-wrap items-center justify-center gap-2">
          {total > 1 && (
            <Button type="button" variant="outline" size="icon-lg" aria-label="Foto anterior" onClick={() => go(-1)}>
              <ChevronLeft />
            </Button>
          )}
          <Button type="button" variant="outline" size="lg" onClick={() => setZoomed((v) => !v)}>
            {zoomed ? <ZoomOut className="size-4" /> : <ZoomIn className="size-4" />} {zoomed ? 'Ajustar à tela' : 'Tamanho real'}
          </Button>
          {total > 1 && (
            <Button type="button" variant="outline" size="icon-lg" aria-label="Próxima foto" onClick={() => go(1)}>
              <ChevronRight />
            </Button>
          )}
        </div>
      }
    >
      <div className={zoomed ? 'h-[65dvh] cursor-zoom-out overflow-auto' : 'flex h-[65dvh] cursor-zoom-in items-center justify-center'} onClick={() => setZoomed((v) => !v)}>
        {/* a chave troca a imagem junto com o estado de "indisponível" */}
        <PhotoImage key={photo.uuid} diary={diary} photo={photo} className={zoomed ? 'max-w-none' : 'max-h-full max-w-full rounded-lg object-contain'} />
      </div>
    </Modal>
  )
}
