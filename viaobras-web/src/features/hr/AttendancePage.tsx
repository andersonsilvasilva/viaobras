import { useState } from 'react'
import { FormField, TextInput } from '@/components/forms/fields'
import { Panel } from '@/components/data-display/DataTable'
import { PageHeader } from '@/components/layout/PageHeader'
import { DailyControl } from './DailyControl'

/** Presença do dia: o controle diário sozinho, para quem lança presença sem ver salários (permissão `hr.attendance`). */
export function AttendancePage() {
  const [name, setName] = useState('')
  return (
    <>
      <PageHeader title="Presença do dia" description="Quem está em obra no dia e o motivo das ausências. Não mostra valores." />
      <Panel className="mb-4 flex flex-wrap items-end gap-3 p-4">
        <FormField label="Buscar"><TextInput placeholder="Nome da pessoa ou obra" value={name} onChange={(e) => setName(e.target.value)} /></FormField>
      </Panel>
      <DailyControl search={name} />
    </>
  )
}
