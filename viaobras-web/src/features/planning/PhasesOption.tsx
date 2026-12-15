/** Caixa "criar também as Fases da obra" (só aparece quando a obra ainda não tem nenhuma fase). */
export function PhasesOption({ checked, onChange }: { checked: boolean; onChange: (value: boolean) => void }) {
  return (
    <label className="flex items-start gap-2 text-sm">
      <input type="checkbox" className="accent-(--primary) mt-0.5 size-4" checked={checked} onChange={(e) => onChange(e.target.checked)} />
      <span>
        Criar também as <strong>Fases da obra</strong> com as etapas principais
        <span className="text-muted-foreground block text-xs">As fases ficam na aba Fases da obra e não mudam sozinhas se o planejamento mudar.</span>
      </span>
    </label>
  )
}
