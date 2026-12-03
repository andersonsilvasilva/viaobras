import { Monitor, Moon, Sun } from 'lucide-react'
import { useSyncExternalStore } from 'react'
import { getTheme, setTheme, subscribeTheme, type Theme } from '../../lib/theme'

const OPTIONS: Array<{ value: Theme; label: string; icon: typeof Sun; title: string }> = [
  { value: 'light', label: 'Claro', icon: Sun, title: 'Tema claro' },
  { value: 'auto', label: 'Auto', icon: Monitor, title: 'Automático: segue o tema do aparelho' },
  { value: 'dark', label: 'Escuro', icon: Moon, title: 'Tema escuro' },
]

/** Claro | Auto | Escuro, só com ícones, em cápsula (mesmo desenho do site da HighTech). */
export function ThemeSwitch() {
  const theme = useSyncExternalStore(subscribeTheme, getTheme, getTheme)

  return (
    <div role="group" aria-label="Tema" className="inline-flex items-center gap-0.5 rounded-full border border-line bg-card p-0.5">
      {OPTIONS.map(({ value, label, icon: ThemeIcon, title }) => (
        <button
          key={value}
          type="button"
          aria-pressed={theme === value}
          aria-label={label}
          title={title}
          onClick={() => setTheme(value)}
          className={`flex size-9 items-center justify-center rounded-full transition-colors ${
            theme === value ? 'bg-ink text-page shadow-lp-sm' : 'text-muted-ink hover:text-ink'
          }`}
        >
          <ThemeIcon className="size-4 shrink-0" aria-hidden="true" />
        </button>
      ))}
    </div>
  )
}
