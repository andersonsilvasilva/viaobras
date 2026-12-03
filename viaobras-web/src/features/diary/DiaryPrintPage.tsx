import { useQuery } from '@tanstack/react-query'
import { ArrowLeft, Loader2, Printer } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ErrorState, LoadingState } from '@/components/feedback/states'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { diaryApi, statusMeta } from './api'
import { DiaryHeader, DiaryView } from './DiaryView'
import { longDate } from './form'
import { PhotoImage } from './PhotoImage'
import { usePhotos } from './usePhotos'

/** Papel é sempre claro, mesmo com o app no tema escuro. */
function useLightTheme() {
  useEffect(() => {
    const root = document.documentElement
    const dark = root.classList.contains('dark')
    root.classList.remove('dark')
    return () => {
      if (dark) root.classList.add('dark')
    }
  }, [])
}

/** Folha do RDO para imprimir ou salvar em PDF pelo navegador: conteúdo, fotos e espaço para assinaturas. */
export function DiaryPrintPage() {
  const { uuid = '' } = useParams()
  const { me } = useAuth()
  useLightTheme()
  const query = useQuery({ queryKey: ['diaries', 'detail', uuid], queryFn: () => diaryApi.get(uuid) })
  const photos = usePhotos(uuid)
  const [loaded, setLoaded] = useState(0)

  if (query.isPending) return <LoadingState />
  if (query.isError) return <ErrorState error={query.error} onRetry={() => query.refetch()} />

  const diary = query.data
  const list = photos.data ?? []
  const waiting = photos.isPending || loaded < list.length

  return (
    <div className="bg-card text-card-foreground mx-auto min-h-dvh max-w-4xl p-4 sm:p-8 print:min-h-0 print:max-w-none print:p-0">
      <div className="mb-4 flex flex-wrap justify-between gap-2 print:hidden">
        <Link to={`/diario-de-obras/${uuid}`} className="text-muted-foreground hover:text-primary inline-flex items-center gap-1 text-sm">
          <ArrowLeft className="size-4" /> Voltar ao RDO
        </Link>
        <Button size="lg" onClick={() => window.print()}>
          {waiting ? <Loader2 className="size-4 animate-spin" /> : <Printer className="size-4" />}
          {waiting ? 'Carregando fotos…' : 'Imprimir ou salvar PDF'}
        </Button>
      </div>

      <header className="mb-4 border-b pb-3">
        <p className="text-muted-foreground text-sm">{me?.active_tenant?.name}</p>
        <h1 className="text-xl font-semibold">Relatório Diário de Obra nº {diary.number}</h1>
        <p className="text-sm">
          {longDate(diary.date)} · {statusMeta[diary.status].label}
          {diary.approved_by_author ? ' (aprovado por quem lançou)' : ''}
        </p>
      </header>

      <div className="mb-4">
        <DiaryHeader diary={diary} />
      </div>
      <DiaryView diary={diary} />

      {list.length > 0 && (
        <section className="mt-4 break-inside-avoid" aria-label="Fotos">
          <h2 className="mb-2 text-sm font-semibold">Fotos</h2>
          <ul className="grid grid-cols-2 gap-3">
            {list.map((photo) => (
              <li key={photo.uuid} className="break-inside-avoid">
                <PhotoImage diary={uuid} photo={photo} className="max-h-72 w-full rounded-lg border object-contain" onSettled={() => setLoaded((n) => n + 1)} />
                <p className="mt-1 text-xs">{photo.caption}</p>
              </li>
            ))}
          </ul>
        </section>
      )}

      <section aria-label="Assinaturas" className="mt-16 grid break-inside-avoid grid-cols-1 gap-12 sm:grid-cols-3 print:grid-cols-3">
        {[
          ['Responsável técnico', diary.header.technical_manager],
          ['Encarregado', diary.header.foreman],
          ['Fiscalização / contratante', null],
        ].map(([role, name]) => (
          <div key={role} className="border-foreground border-t pt-1 text-center text-xs">
            <p className="font-medium">{role}</p>
            {name && <p>{name}</p>}
          </div>
        ))}
      </section>
    </div>
  )
}
