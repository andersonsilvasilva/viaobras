import { Check, Copy, Eye, EyeOff } from 'lucide-react'
import { useRef, useState, type InputHTMLAttributes } from 'react'
import { useToast } from '@/app/providers/ToastProvider'
import { cn } from '@/lib/utils'
import { TextInput } from './fields'

const buttonCls =
  'text-muted-foreground hover:text-foreground focus-visible:ring-ring/30 flex size-8 items-center justify-center rounded-md outline-none focus-visible:ring-3'

/** Campo de senha com os botões de mostrar e copiar o que foi digitado (`copyable={false}` deixa só o olho). */
export function PasswordInput({ className, copyable = true, ...props }: Omit<InputHTMLAttributes<HTMLInputElement>, 'type'> & { copyable?: boolean }) {
  const { notify } = useToast()
  const box = useRef<HTMLDivElement>(null)
  const [visible, setVisible] = useState(false)
  const [copied, setCopied] = useState(false)

  const copy = async () => {
    const value = box.current?.querySelector('input')?.value
    if (!value) return
    try {
      await navigator.clipboard.writeText(value)
      setCopied(true)
      setTimeout(() => setCopied(false), 2000)
    } catch {
      notify('error', 'Não foi possível copiar', 'O navegador bloqueou o acesso à área de transferência.')
    }
  }

  return (
    <div ref={box} className="relative">
      {/* o olho próprio do Edge ficaria duplicado */}
      <TextInput {...props} type={visible ? 'text' : 'password'} spellCheck={false} autoCapitalize="none" className={cn(copyable ? 'pr-19' : 'pr-11', '[&::-ms-reveal]:hidden', className)} />
      <div className="absolute inset-y-0 right-1 flex items-center">
        <button type="button" className={buttonCls} aria-label={visible ? 'Ocultar senha' : 'Mostrar senha'} title={visible ? 'Ocultar senha' : 'Mostrar senha'} onClick={() => setVisible((v) => !v)}>
          {visible ? <EyeOff className="size-4" aria-hidden /> : <Eye className="size-4" aria-hidden />}
        </button>
        {copyable && <button type="button" className={buttonCls} aria-label={copied ? 'Senha copiada' : 'Copiar senha'} title={copied ? 'Senha copiada' : 'Copiar senha'} onClick={copy}>
          {copied ? <Check className="text-primary size-4" aria-hidden /> : <Copy className="size-4" aria-hidden />}
        </button>}
      </div>
    </div>
  )
}
