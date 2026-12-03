import { Monitor, Moon, Sun } from 'lucide-react'
import { useSyncExternalStore } from 'react'
import { getTheme, setTheme, subscribeTheme, type Theme } from '../../lib/theme'

const OPTIONS: Array<{ value: Theme; label: string; icon: typeof Sun; title: string }> = [
  { value: 'light', label: 'Claro', icon: Sun, title: 'Tema claro' },
  { value: 'dark', label: 'Escuro', icon: Moon, title: 'Tema escuro' },
  { value: 'auto', label: 'Auto', icon: Monitor, title: 'Automático: segue o tema do aparelho' },
]

/** Claro | Escuro | Auto. `labels="wide"` mostra só os ícones até a tela ter espaço para os nomes. */
export function ThemeSwitch({ labels = 'always' }: { labels?: 'always' | 'wide' }) {
  const theme = useSyncExternalStore(subscribeTheme, getTheme, getTheme)

  return (
    <div role="group" aria-label="Tema" className="flex gap-0.5 rounded-lg border border-line bg-card p-0.5">
      {OPTIONS.map(({ value, label, icon: ThemeIcon, title }) => (
        <button
          key={value}
          type="button"
          aria-pressed={theme === value}
          title={title}
          onClick={() => setTheme(value)}
          className={`flex min-h-9 flex-1 items-center justify-center gap-1.5 rounded-md px-2.5 text-xs font-semibold transition-colors ${
            theme === value ? 'bg-brand text-white' : 'text-muted-ink hover:bg-brand-soft hover:text-accent'
          }`}
        >
          <ThemeIcon className="size-3.5 shrink-0" aria-hidden="true" />
          <span className={labels === 'wide' ? 'sr-only xl:not-sr-only' : undefined}>{label}</span>
        </button>
      ))}
    </div>
  )
}
