import { Loader2 } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Alert } from '@/components/feedback/Alert'
import { ApiError, getErrorMessage } from '@/lib/api-error'
import { AuthCard } from './AuthCard'
import { authService } from './auth-service'

/** Destino do link do e-mail de confirmação do novo e-mail de acesso (`/confirm-email?token=…`). */
export function ConfirmEmailPage() {
  const [params] = useSearchParams()
  const token = params.get('token') ?? ''
  const [state, setState] = useState<{ kind: 'loading' } | { kind: 'done'; email: string } | { kind: 'error'; message: string }>(
    token ? { kind: 'loading' } : { kind: 'error', message: 'Este link está incompleto. Abra o link do e-mail novamente.' },
  )
  const sent = useRef(false)

  useEffect(() => {
    // o link vale uma vez: um único envio, mesmo com o React em modo de desenvolvimento
    if (!token || sent.current) return
    sent.current = true
    authService
      .confirmEmailChange(token)
      .then((r) => setState({ kind: 'done', email: r.email }))
      .catch((e) => setState({ kind: 'error', message: e instanceof ApiError && e.status === 429 ? 'Muitas tentativas. Aguarde um minuto e abra o link de novo.' : getErrorMessage(e) }))
  }, [token])

  return (
    <AuthCard title="Novo e-mail de acesso">
      {state.kind === 'loading' && (
        <p className="mt-4 flex items-center gap-2 text-sm" role="status">
          <Loader2 className="size-4 animate-spin" aria-hidden /> Confirmando…
        </p>
      )}
      {state.kind === 'done' && <Alert tone="success" className="mt-4">E-mail de acesso alterado para {state.email}. Entre com o novo e-mail e a mesma senha.</Alert>}
      {state.kind === 'error' && <Alert tone="danger" className="mt-4">{state.message}</Alert>}
      {state.kind !== 'loading' && (
        <Link to="/login" className="link-text mt-4 inline-block text-sm">
          Ir para o login
        </Link>
      )}
    </AuthCard>
  )
}
