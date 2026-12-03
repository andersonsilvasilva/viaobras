import { Loader2, Save } from 'lucide-react'
import type { ReactNode } from 'react'
import { Button } from '@/components/ui/button'

interface SaveBarProps {
  message: string
  label: string
  saving: boolean
  disabled?: boolean
  onSave: () => void
  /** Avisos acima do botão (ex.: o que corrigir antes de salvar). */
  children?: ReactNode
}

/**
 * Barra de salvar fixa no fim da tela, padrão da plataforma: preenchida na cor da marca para não se confundir com os
 * cartões do formulário.
 */
export function SaveBar({ message, label, saving, disabled, onSave, children }: SaveBarProps) {
  return (
    <div className="bg-primary text-primary-foreground shadow-overlay sticky bottom-0 z-10 flex flex-col gap-2 rounded-xl p-3">
      {children}
      <div className="flex flex-wrap items-center justify-end gap-3">
        <span className="mr-auto text-sm font-medium">{message}</span>
        <Button type="button" size="lg" className="bg-card text-primary hover:bg-primary-soft" disabled={disabled || saving} onClick={onSave}>
          {saving ? <Loader2 className="size-4 animate-spin" /> : <Save className="size-4" />} {label}
        </Button>
      </div>
    </div>
  )
}
