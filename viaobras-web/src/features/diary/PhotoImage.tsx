import { useQuery } from '@tanstack/react-query'
import { ImageOff } from 'lucide-react'
import { useState } from 'react'
import { diaryApi, type DiaryPhoto } from './api'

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
