import { Menu } from 'lucide-react'
import { ThemeButton } from '@/components/layout/ThemeToggle'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { NotificationBell } from '@/features/notifications/NotificationBell'

/**
 * Barra superior só em telas estreitas (padrão, ajuste 3): abre a gaveta do menu e mostra a organização ativa.
 * Em telas largas a organização e o usuário ficam na sidebar (G2) e o título na página (G4).
 */
export function Topbar({ onOpenMenu }: { onOpenMenu: () => void }) {
  const { me } = useAuth()
  return (
    <header className="bg-card flex h-(--topbar-height) shrink-0 items-center gap-3 border-b px-3 lg:hidden">
      <Button variant="ghost" size="icon" onClick={onOpenMenu} aria-label="Abrir menu">
        <Menu className="size-5" />
      </Button>
      <img src="/brand/logo-simbolo.png" alt="ViaObras" width={209} height={178} className="h-7 w-auto shrink-0 rounded-md" />
      <span className="min-w-0 flex-1 truncate text-sm font-semibold">{me?.active_tenant?.name ?? 'ViaObras'}</span>
      <NotificationBell />
      <ThemeButton className="shrink-0" />
    </header>
  )
}
