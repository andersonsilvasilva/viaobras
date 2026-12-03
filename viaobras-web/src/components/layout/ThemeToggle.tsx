import { Monitor, Moon, Sun } from 'lucide-react'
import { useSyncExternalStore } from 'react'
import { Button } from '@/components/ui/button'
import { getTheme, nextTheme, setTheme, subscribeTheme, type Theme } from '@/lib/theme'
import { cn } from '@/lib/utils'

const options: Record<Theme, { label: string; icon: typeof Sun }> = {
  light: { label: 'Claro', icon: Sun },
  dark: { label: 'Escuro', icon: Moon },
  auto: { label: 'Automático', icon: Monitor },
}

const useTheme = () => useSyncExternalStore(subscribeTheme, getTheme, getTheme)

/** Ordem do seletor em cápsula (a mesma do site): claro, automático, escuro. */
const ORDER: Theme[] = ['light', 'auto', 'dark']

/** As três opções em cápsula, só com ícones (menu lateral e telas sem sessão). */
export function ThemeToggle({ tone = 'default', className }: { tone?: 'default' | 'sidebar'; className?: string }) {
  const theme = useTheme()
  const sidebar = tone === 'sidebar'
  return (
    <div
      role="group"
      aria-label="Tema"
      className={cn('inline-flex w-fit items-center gap-0.5 rounded-full border p-0.5', sidebar ? 'border-sidebar-border' : 'bg-card', className)}
    >
      {ORDER.map((value) => {
        const { label, icon: Icon } = options[value]
        const selected = theme === value
        return (
          <button
            key={value}
            type="button"
            aria-pressed={selected}
            aria-label={label}
            title={value === 'auto' ? 'Automático: segue o tema do aparelho' : `Tema ${label.toLowerCase()}`}
            onClick={() => setTheme(value)}
            className={cn(
              'flex size-8 items-center justify-center rounded-full transition-colors',
              sidebar
                ? selected
                  ? 'bg-sidebar-primary text-sidebar-primary-foreground'
                  : 'hover:bg-sidebar-accent'
                : selected
                  ? 'bg-primary text-primary-foreground'
                  : 'text-muted-foreground hover:bg-muted',
            )}
          >
            <Icon className="size-4 shrink-0" aria-hidden />
          </button>
        )
      })}
    </div>
  )
}

/** Um botão só, que passa para o próximo tema (barra superior e menu recolhido). */
export function ThemeButton({ className }: { className?: string }) {
  const theme = useTheme()
  const { label, icon: Icon } = options[theme]
  const description = `Tema: ${label}. Mudar para ${options[nextTheme(theme)].label}`
  return (
    <Button variant="ghost" size="icon" className={className} aria-label={description} title={description} onClick={() => setTheme(nextTheme(theme))}>
      <Icon className="size-5" />
    </Button>
  )
}
