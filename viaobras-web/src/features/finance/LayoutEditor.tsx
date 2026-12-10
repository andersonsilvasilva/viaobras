import { useMutation, useQuery } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, Plus, Trash2, X } from 'lucide-react'
import { useState } from 'react'
import { Alert } from '@/components/feedback/Alert'
import { Modal } from '@/components/feedback/Modal'
import { LoadingState } from '@/components/feedback/states'
import { FormField, TextInput } from '@/components/forms/fields'
import { Button } from '@/components/ui/button'
import { getErrorMessage } from '@/lib/api-error'
import { financeApi, TAX_LABELS, type Category, type LayoutGroup, type LayoutNode, type ReportLayout } from './api'
import { dreTemplate, emptyNode, newGroup, taxKinds, taxLabel } from './layout'
import { categoryTree } from './categories'

interface Props {
  layout?: ReportLayout
  onClose: () => void
  onSaved: (uuid: string) => void
}

export function LayoutEditor(props: Props) {
  const categories = useQuery({ queryKey: ['finance', 'categories'], queryFn: financeApi.categories })
  if (!categories.data) {
    return (
      <Modal open onClose={props.onClose} title="Relatório" size="xl">
        <LoadingState />
      </Modal>
    )
  }
  return <Editor {...props} categories={categories.data} />
}

/** Monta os grupos do relatório; um grupo "resultado" soma tudo o que está acima dele. */
function Editor({ layout, onClose, onSaved, categories }: Props & { categories: Category[] }) {
  const [name, setName] = useState(layout?.name ?? '')
  const [incomeTax, setIncomeTax] = useState(layout?.income_tax ?? 'detail')
  const [expenseTax, setExpenseTax] = useState(layout?.expense_tax ?? 'gross')
  const [groups, setGroups] = useState<LayoutGroup[]>(() => layout?.structure ?? dreTemplate(categories))
  const save = useMutation({
    mutationFn: () => financeApi.saveLayout({ uuid: layout?.uuid, name: name.trim(), income_tax: incomeTax, expense_tax: expenseTax, structure: groups }),
    onSuccess: (saved) => onSaved(saved.uuid),
  })
  const change = (index: number, next: Partial<LayoutGroup>) => setGroups((list) => list.map((g, i) => (i === index ? { ...g, ...next } : g)))
  const move = (index: number, step: number) =>
    setGroups((list) => {
      const next = [...list]
      const [item] = next.splice(index, 1)
      next.splice(index + step, 0, item!)
      return next
    })
  const used = new Set(groups.flatMap((g) => [g, ...g.children].flatMap((n) => [...n.categories, ...n.taxes])))
  const names = new Map(categories.map((c) => [c.uuid, c.name]))
  const incomplete = !name.trim() || groups.length === 0 || groups.some((g) => !g.name.trim() || g.children.some((c) => !c.name.trim()))

  return (
    <Modal
      open
      onClose={onClose}
      title={layout ? 'Editar relatório' : 'Novo relatório'}
      size="xl"
      footer={
        <>
          <Button variant="outline" onClick={onClose}>Cancelar</Button>
          <Button disabled={incomplete || save.isPending} onClick={() => save.mutate()}>Salvar relatório</Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {save.isError && <Alert tone="danger">{getErrorMessage(save.error)}</Alert>}
        <FormField label="Nome do relatório" required>
          <TextInput maxLength={100} placeholder="Relatório gerencial" value={name} onChange={(e) => setName(e.target.value)} />
        </FormField>

        <div className="grid gap-3 rounded-lg border p-3 text-sm sm:grid-cols-2">
          <fieldset>
            <legend className="mb-1 font-semibold">Impostos retidos na receita</legend>
            <Radio name="income" checked={incomeTax === 'detail'} onChange={() => setIncomeTax('detail')} label="Detalhar e exibir o valor bruto da receita" />
            <Radio name="income" checked={incomeTax === 'net'} onChange={() => setIncomeTax('net')} label="Exibir apenas o valor líquido" />
          </fieldset>
          <fieldset>
            <legend className="mb-1 font-semibold">Impostos retidos na despesa</legend>
            <Radio name="expense" checked={expenseTax === 'detail'} onChange={() => setExpenseTax('detail')} label="Detalhar e exibir o valor líquido (pago ao fornecedor)" />
            <Radio name="expense" checked={expenseTax === 'gross'} onChange={() => setExpenseTax('gross')} label="Exibir apenas o valor bruto" />
          </fieldset>
        </div>

        {groups.map((group, index) => (
          <section key={index} className="rounded-lg border p-3">
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-sm font-semibold">({index + 1})</span>
              <TextInput aria-label={`Nome do grupo ${index + 1}`} maxLength={100} value={group.name} onChange={(e) => change(index, { name: e.target.value })} className="min-w-52 flex-1" />
              {group.kind === 'result' && <span className="text-muted-foreground text-xs">Resultado: soma dos grupos acima</span>}
              <Button variant="ghost" size="icon-sm" aria-label={`Subir ${group.name}`} title="Subir" disabled={index === 0} onClick={() => move(index, -1)}><ArrowUp /></Button>
              <Button variant="ghost" size="icon-sm" aria-label={`Descer ${group.name}`} title="Descer" disabled={index === groups.length - 1} onClick={() => move(index, 1)}><ArrowDown /></Button>
              <Button variant="ghost" size="icon-sm" aria-label={`Excluir ${group.name}`} title="Excluir grupo" onClick={() => setGroups((list) => list.filter((_, i) => i !== index))}><Trash2 /></Button>
            </div>
            {group.kind === 'sum' && (
              <>
                <NodeItems node={group} categories={categories} names={names} used={used} onChange={(next) => change(index, next)} />
                {group.children.map((child, c) => (
                  <div key={c} className="mt-2 ml-4 border-l-2 pl-3">
                    <div className="flex items-center gap-2">
                      <TextInput aria-label="Nome do subgrupo" maxLength={100} value={child.name} onChange={(e) => change(index, { children: group.children.map((x, i) => (i === c ? { ...x, name: e.target.value } : x)) })} />
                      <Button variant="ghost" size="icon-sm" aria-label={`Excluir ${child.name}`} title="Excluir subgrupo" onClick={() => change(index, { children: group.children.filter((_, i) => i !== c) })}><Trash2 /></Button>
                    </div>
                    <NodeItems node={child} categories={categories} names={names} used={used} onChange={(next) => change(index, { children: group.children.map((x, i) => (i === c ? { ...x, ...next } : x)) })} />
                  </div>
                ))}
                <Button variant="ghost" size="sm" className="mt-2" onClick={() => change(index, { children: [...group.children, emptyNode('Novo subgrupo')] })}><Plus className="size-4" /> Subgrupo</Button>
              </>
            )}
          </section>
        ))}

        <div className="flex flex-wrap gap-2">
          <Button variant="outline" onClick={() => setGroups((list) => [...list, newGroup('Novo grupo')])}><Plus className="size-4" /> Grupo</Button>
          <Button variant="outline" onClick={() => setGroups((list) => [...list, newGroup('Resultado', 'result')])}><Plus className="size-4" /> Linha de resultado</Button>
        </div>
      </div>
    </Modal>
  )
}

function Radio({ label, ...props }: { name: string; checked: boolean; onChange: () => void; label: string }) {
  return (
    <label className="flex items-start gap-2 py-0.5">
      <input type="radio" className="accent-(--primary) mt-0.5 size-4" {...props} />
      {label}
    </label>
  )
}

/** Categorias e impostos de um grupo; cada um entra em um grupo só, para nada somar duas vezes. */
function NodeItems({ node, categories, names, used, onChange }: {
  node: LayoutNode
  categories: Category[]
  names: Map<string, string>
  used: Set<string>
  onChange: (next: Partial<LayoutNode>) => void
}) {
  const [picking, setPicking] = useState<'categories' | 'taxes' | null>(null)
  const toggle = (key: 'categories' | 'taxes', value: string, on: boolean) => onChange({ [key]: on ? [...node[key], value] : node[key].filter((v) => v !== value) })
  const option = (key: 'categories' | 'taxes', value: string, label: string) => {
    const mine = node[key].includes(value)
    return (
      <label key={value} className={`flex items-center gap-2 py-0.5 text-sm ${!mine && used.has(value) ? 'text-muted-foreground' : ''}`}>
        <input type="checkbox" className="accent-(--primary) size-4" checked={mine} disabled={!mine && used.has(value)} onChange={(e) => toggle(key, value, e.target.checked)} />
        {label}
        {!mine && used.has(value) && <span className="text-xs">(em outro grupo)</span>}
      </label>
    )
  }

  return (
    <div className="mt-2">
      <div className="flex flex-wrap gap-1.5">
        {node.categories.map((id) => <Chip key={id} label={names.get(id) ?? 'Categoria'} onRemove={() => toggle('categories', id, false)} />)}
        {node.taxes.map((key) => <Chip key={key} label={taxLabel(key)} onRemove={() => toggle('taxes', key, false)} />)}
      </div>
      <div className="mt-1.5 flex gap-2">
        <Button variant="outline" size="sm" aria-expanded={picking === 'categories'} onClick={() => setPicking((p) => (p === 'categories' ? null : 'categories'))}>Categorias</Button>
        <Button variant="outline" size="sm" aria-expanded={picking === 'taxes'} onClick={() => setPicking((p) => (p === 'taxes' ? null : 'taxes'))}>Impostos</Button>
      </div>
      {picking === 'categories' && (
        <div className="mt-2 grid max-h-56 overflow-y-auto rounded-lg border p-2 sm:grid-cols-2">
          {categoryTree(categories).map((c) => option('categories', c.uuid, `${c.number}. ${c.name}${c.kind === 'income' ? ' (receita)' : ''}`))}
        </div>
      )}
      {picking === 'taxes' && (
        <div className="mt-2 grid max-h-56 overflow-y-auto rounded-lg border p-2 sm:grid-cols-2">
          {taxKinds.map((kind) => (
            <fieldset key={kind.prefix}>
              <legend className="text-sm font-semibold">{kind.label}</legend>
              {Object.entries(TAX_LABELS).map(([key, label]) => option('taxes', `${kind.prefix}:${key}`, label))}
            </fieldset>
          ))}
        </div>
      )}
    </div>
  )
}

function Chip({ label, onRemove }: { label: string; onRemove: () => void }) {
  return (
    <span className="bg-muted inline-flex items-center gap-1 rounded px-2 py-0.5 text-xs">
      {label}
      <button type="button" aria-label={`Tirar ${label}`} onClick={onRemove}><X className="size-3" /></button>
    </span>
  )
}
