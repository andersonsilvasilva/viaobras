import { useSearchParams } from 'react-router-dom'
import { PageHeader } from '@/components/layout/PageHeader'
import { cn } from '@/lib/utils'
import { OrderList } from './OrderList'
import { RequestList } from './RequestList'

const tabs = [
  { id: 'solicitacoes', label: 'Solicitações' },
  { id: 'pedidos', label: 'Pedidos de compra' },
] as const

/** Menu Suprimentos: solicitações de materiais e pedidos de compra das obras que a pessoa pode ver. */
export function SuppliesPage() {
  const [params, setParams] = useSearchParams()
  const tab = params.get('aba') === 'pedidos' ? 'pedidos' : 'solicitacoes'

  return (
    <>
      <PageHeader title="Suprimentos" description="Solicitações de materiais, cotações e pedidos de compra, com aprovação e acompanhamento." />
      <div role="tablist" aria-label="Suprimentos" className="mb-4 flex gap-1 border-b">
        {tabs.map((t) => (
          <button
            key={t.id}
            role="tab"
            type="button"
            aria-selected={tab === t.id}
            onClick={() => setParams(t.id === 'solicitacoes' ? {} : { aba: t.id })}
            className={cn('-mb-px border-b-2 px-4 py-2 text-sm font-medium', tab === t.id ? 'border-primary text-primary' : 'text-muted-foreground hover:text-foreground border-transparent')}
          >
            {t.label}
          </button>
        ))}
      </div>
      {tab === 'pedidos' ? <OrderList /> : <RequestList canCreate />}
    </>
  )
}
