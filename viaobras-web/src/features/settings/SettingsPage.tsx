import { useMutation } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, GripVertical, Loader2, RotateCcw } from 'lucide-react'
import { useMemo, useState } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { applyMenuOrder, moveItem } from '@/app/menu-order'
import { filterNavigation, navigation } from '@/app/navigation'
import { Panel } from '@/components/data-display/DataTable'
import { PageHeader } from '@/components/layout/PageHeader'
import { Alert } from '@/components/feedback/Alert'
import { FormField, TextInput } from '@/components/forms/fields'
import { PasswordInput } from '@/components/forms/PasswordInput'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { authService } from '@/features/auth/auth-service'
import { ApiError, getErrorMessage } from '@/lib/api-error'

/** Configurações pessoais: e-mail de acesso e ordem do menu lateral (por arrastar, ou pelas setas para quem usa teclado). */
export function SettingsPage() {
  const { me, can, menuOrder: saved, saveMenuOrder } = useAuth()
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
      <PageHeader title="Configurações" description="Seus dados de acesso e a ordem do seu menu. Valem só para você e acompanham a sua conta em qualquer computador." />
      {me && <EmailPanel email={me.user.email} locked={me.is_platform_admin === true} />}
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

const emailError = (e: unknown) => {
  const details = e instanceof ApiError ? Object.values(e.details ?? {}).flat() : []
  return details.length ? details.join(' ') : getErrorMessage(e)
}

/** Troca do e-mail de acesso: pede com a senha atual; só vale depois do link enviado ao e-mail novo. */
function EmailPanel({ email, locked }: { email: string; locked: boolean }) {
  const [next, setNext] = useState('')
  const [password, setPassword] = useState('')
  const request = useMutation({
    mutationFn: () => authService.requestEmailChange(next.trim(), password),
    onSuccess: () => setPassword(''),
  })

  return (
    <Panel title="E-mail de acesso">
      <div className="flex max-w-md flex-col gap-4 p-4">
        <p className="text-sm">
          Você entra com <strong>{email}</strong>.
        </p>
        {locked ? (
          <Alert tone="info">O e-mail do administrador da plataforma é definido na configuração do servidor e não pode ser trocado por aqui.</Alert>
        ) : (
          <form
            className="flex flex-col gap-4"
            onSubmit={(e) => {
              e.preventDefault()
              request.mutate()
            }}
          >
            {request.isSuccess && <Alert tone="success">{request.data.message}</Alert>}
            {request.isError && <Alert tone="danger">{emailError(request.error)}</Alert>}
            <FormField label="Novo e-mail" required hint="Enviamos um link de confirmação para este endereço. O e-mail de acesso só muda depois que você abrir o link.">
              <TextInput type="email" required maxLength={190} autoComplete="off" value={next} onChange={(e) => setNext(e.target.value)} />
            </FormField>
            <FormField label="Senha atual" required hint="Para confirmar que é você.">
              <PasswordInput autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
            </FormField>
            <div>
              <Button type="submit" disabled={request.isPending}>
                {request.isPending && <Loader2 className="size-4 animate-spin" aria-hidden />} Enviar link de confirmação
              </Button>
            </div>
          </form>
        )}
      </div>
    </Panel>
  )
}
