import { Link } from 'react-router-dom'
import { useAuth } from '@/features/auth/auth-context'
import { billingNotice } from '@/features/billing/account'
import { cn } from '@/lib/utils'

/** Aviso de cobrança vencida (e do modo somente consulta) para todos da organização, acima do conteúdo. */
export function SubscriptionBanner() {
  const { me, can } = useAuth()
  const canPay = can('tenant.update')
  const notice = billingNotice(me?.billing, canPay)
  if (!notice) return null

  return (
    <div
      role={notice.tone === 'danger' ? 'alert' : 'status'}
      className={cn(
        'flex flex-wrap items-center justify-between gap-3 border-b px-4 py-2 text-sm',
        notice.tone === 'danger' ? 'bg-destructive-soft text-destructive border-destructive/30' : 'bg-warning-soft text-warning-strong border-warning/30',
      )}
    >
      <p>
        <strong>{notice.title}.</strong> {notice.text}
      </p>
      {canPay && (
        <Link to="/minha-assinatura" className="font-medium underline underline-offset-2">
          Abrir Minha assinatura
        </Link>
      )}
    </div>
  )
}
