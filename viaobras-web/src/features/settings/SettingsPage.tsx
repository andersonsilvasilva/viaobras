import { ArrowDown, ArrowUp, GripVertical, RotateCcw } from 'lucide-react'
import { useMemo, useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { applyMenuOrder, moveItem } from '@/app/menu-order'
import { filterNavigation, navigation } from '@/app/navigation'
import { Panel } from '@/components/data-display/DataTable'
import { PageHeader } from '@/components/layout/PageHeader'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'

/** Configurações pessoais: ordem do menu lateral, por arrastar (ou pelas setas, para quem usa teclado). */
export function SettingsPage() {
  const { can, menuOrder: saved, saveMenuOrder } = useAuth()
  const { notify } = useToast()
  const items = useMemo(() => applyMenuOrder(filterNavigation(navigation, can), saved), [can, saved])
  const [dragging, setDragging] = useState<number | null>(null)
  const [over, setOver] = useState<number | null>(null)

  const save = (order: string[]) => saveMenuOrder(order).catch(() => notify('error', 'Não foi possível salvar a ordem do menu'))
  const move = (from: number, to: number) => {
    void save(moveItem(items, from, to).map((i) => i.label))
  }

  return (
    <>
      <PageHeader title="Configurações" description="Personalize o seu menu. A ordem vale só para você e acompanha a sua conta em qualquer computador." />
      <Panel
        title="Ordem do menu"
        actions={
          <Button variant="outline" size="sm" disabled={saved.length === 0} onClick={() => void save([])}>
            <RotateCcw className="size-4" aria-hidden /> Restaurar ordem padrão
          </Button>
        }
      >
        <p className="text-muted-foreground px-4 pt-3 text-sm">Arraste os itens para a posição que preferir.</p>
        <ul className="p-4">
          {items.map((item, index) => {
            const Icon = item.icon
            return (
              <li
                key={item.label}
                draggable
                onDragStart={(e) => {
                  setDragging(index)
                  e.dataTransfer.effectAllowed = 'move'
                }}
                onDragOver={(e) => {
                  e.preventDefault()
                  setOver(index)
                }}
                onDrop={(e) => {
                  e.preventDefault()
                  if (dragging !== null) move(dragging, index)
                  setDragging(null)
                  setOver(null)
                }}
                onDragEnd={() => {
                  setDragging(null)
                  setOver(null)
                }}
                className={`bg-card mb-2 flex cursor-grab items-center gap-3 rounded-lg border px-3 py-2 text-sm active:cursor-grabbing ${over === index && dragging !== index ? 'border-primary border-dashed' : ''} ${dragging === index ? 'opacity-50' : ''}`}
              >
                <GripVertical className="text-muted-foreground size-4 shrink-0" aria-hidden />
                {Icon && <Icon className="text-muted-foreground size-4 shrink-0" aria-hidden />}
                <span className="flex-1">{item.label}</span>
                <Button variant="ghost" size="icon" aria-label={`Subir ${item.label}`} disabled={index === 0} onClick={() => move(index, index - 1)}>
                  <ArrowUp className="size-4" />
                </Button>
                <Button variant="ghost" size="icon" aria-label={`Descer ${item.label}`} disabled={index === items.length - 1} onClick={() => move(index, index + 1)}>
                  <ArrowDown className="size-4" />
                </Button>
              </li>
            )
          })}
        </ul>
      </Panel>
    </>
  )
}
