import { Users } from 'lucide-react'
import { useState } from 'react'
import { Modal } from '@/components/feedback/Modal'
import { FormField, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'

export interface CrewChoice {
  employee_uuid: string | null
  job_title_id: number | null
  label: string
  headcount: string
  hours: string
}

interface Props {
  team: { uuid: string; name: string }[]
  jobTitles: { id: number; name: string }[]
  /** Pessoas já lançadas neste diário. */
  taken: string[]
  onAdd: (rows: CrewChoice[]) => void
}

const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

/** Efetivos do dia: marca várias pessoas (ou cargos) de uma vez, com as mesmas horas. */
export function CrewPicker({ team, jobTitles, taken, onAdd }: Props) {
  const [open, setOpen] = useState(false)
  const [tab, setTab] = useState<'nome' | 'cargo'>('nome')
  const [search, setSearch] = useState('')
  const [hours, setHours] = useState('8')
  const [people, setPeople] = useState<string[]>([])
  const [jobs, setJobs] = useState<Record<number, string>>({})

  const items = tab === 'nome' ? team.filter((p) => !taken.includes(p.uuid)).map((p) => ({ key: p.uuid, name: p.name })) : jobTitles.map((j) => ({ key: String(j.id), name: j.name }))
  const shown = items.filter((i) => fold(i.name).includes(fold(search)))
  const checked = (key: string) => (tab === 'nome' ? people.includes(key) : jobs[Number(key)] !== undefined)
  const toggle = (key: string, on: boolean) => {
    if (tab === 'nome') setPeople((p) => (on ? [...p, key] : p.filter((k) => k !== key)))
    else
      setJobs((j) => {
        const next = { ...j }
        if (on) next[Number(key)] = '1'
        else delete next[Number(key)]
        return next
      })
  }
  const total = people.length + Object.keys(jobs).length

  const close = () => {
    setOpen(false)
    setPeople([])
    setJobs({})
    setSearch('')
  }
  const confirm = () => {
    onAdd([
      ...team.filter((p) => people.includes(p.uuid)).map((p) => ({ employee_uuid: p.uuid, job_title_id: null, label: p.name, headcount: '1', hours })),
      ...jobTitles.filter((j) => jobs[j.id] !== undefined).map((j) => ({ employee_uuid: null, job_title_id: j.id, label: j.name, headcount: jobs[j.id]! || '1', hours })),
    ])
    close()
  }

  return (
    <div className="px-4 py-2">
      <Button type="button" variant="outline" onClick={() => setOpen(true)}>
        <Users className="size-4" /> Selecionar vários efetivos
      </Button>
      {open && (
        <Modal open onClose={close} title="Efetivos do dia" size="lg">
          <div className="mb-3 flex flex-wrap items-end gap-2">
            <Button type="button" variant={tab === 'nome' ? 'default' : 'outline'} aria-pressed={tab === 'nome'} onClick={() => setTab('nome')}>
              Nome
            </Button>
            <Button type="button" variant={tab === 'cargo' ? 'default' : 'outline'} aria-pressed={tab === 'cargo'} onClick={() => setTab('cargo')}>
              Cargo/Função
            </Button>
            <TextInput className="min-w-40 flex-1" aria-label="Buscar" placeholder="Buscar" value={search} onChange={(e) => setSearch(e.target.value)} />
            <FormField label="Horas trabalhadas" className="w-36">
              <TextInput inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} />
            </FormField>
          </div>
          {tab === 'nome' && shown.length > 0 && (
            <Button type="button" variant="ghost" size="sm" onClick={() => setPeople((p) => [...new Set([...p, ...shown.map((i) => i.key)])])}>
              Marcar todos
            </Button>
          )}
          <ul className="max-h-72 divide-y overflow-y-auto rounded-lg border">
            {shown.length === 0 && <li className="text-muted-foreground p-3 text-sm">{tab === 'nome' ? 'Nenhuma pessoa da equipe da obra para escolher.' : 'Nenhum cargo encontrado.'}</li>}
            {shown.map((i) => (
              <li key={i.key} className="flex items-center gap-3 px-3 py-2 text-sm">
                <label className="flex flex-1 items-center gap-2">
                  <input type="checkbox" className="accent-primary size-4" checked={checked(i.key)} onChange={(e) => toggle(i.key, e.target.checked)} />
                  {i.name}
                </label>
                {tab === 'cargo' && checked(i.key) && (
                  <TextInput className="w-24" inputMode="numeric" aria-label={`Quantas pessoas — ${i.name}`} value={jobs[Number(i.key)] ?? ''} onChange={(e) => setJobs((j) => ({ ...j, [Number(i.key)]: e.target.value }))} />
                )}
              </li>
            ))}
          </ul>
          <div className="mt-4 flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={close}>
              Cancelar
            </Button>
            <Button type="button" disabled={total === 0} onClick={confirm}>
              Adicionar {total > 0 ? `(${total})` : ''}
            </Button>
          </div>
        </Modal>
      )}
    </div>
  )
}
