import { PageHeader } from '@/components/layout/PageHeader'
import { DiaryList } from './DiaryList'

/** Menu Diário de Obras: os RDOs de todas as obras que a pessoa pode ver (D-P150). */
export function DiaryPage() {
  return (
    <>
      <PageHeader title="Diário de Obras" description="Relatório diário de cada obra: clima, equipe, atividades, materiais, ocorrências e fotos." />
      <DiaryList />
    </>
  )
}
