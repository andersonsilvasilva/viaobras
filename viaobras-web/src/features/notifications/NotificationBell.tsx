import { Popover } from '@base-ui/react/popover'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Bell, CheckCheck, Settings } from 'lucide-react'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { cn } from '@/lib/utils'
import { ago, badgeText, noticesApi, safeLink, type AppNotice } from './api'

const KEY = ['notifications']

/** Sino de avisos: contador de não lidos, lista dos mais recentes e "marcar todos como lidos". */
export function NotificationBell({ side = 'bottom', tone = 'default', className }: { side?: 'bottom' | 'right'; tone?: 'default' | 'sidebar'; className?: string }) {
  const client = useQueryClient()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const query = useQuery({ queryKey: KEY, queryFn: noticesApi.list, refetchInterval: 60_000, refetchOnWindowFocus: true })
  const refresh = () => client.invalidateQueries({ queryKey: KEY })
  const readOne = useMutation({ mutationFn: noticesApi.read, onSuccess: refresh })
  const readAll = useMutation({ mutationFn: noticesApi.readAll, onSuccess: refresh })
  const unread = query.data?.unread_count ?? 0
  const items = query.data?.data ?? []

  const choose = (notice: AppNotice) => {
    if (!notice.read) readOne.mutate(notice.uuid)
    const to = safeLink(notice.link)
    setOpen(false)
    if (to) navigate(to)
  }

  return (
    <Popover.Root open={open} onOpenChange={setOpen}>
      <Popover.Trigger
        aria-label={unread > 0 ? `Avisos: ${unread} não lido(s)` : 'Avisos'}
        title="Avisos"
        className={cn(
          'relative inline-flex size-9 items-center justify-center rounded-lg',
          tone === 'sidebar' ? 'hover:bg-sidebar-accent hover:text-sidebar-accent-foreground' : 'hover:bg-muted',
          className,
        )}
      >
        <Bell className="size-[18px]" aria-hidden />
        {unread > 0 && (
          <span className="bg-destructive text-destructive-foreground absolute -top-0.5 -right-0.5 min-w-4 rounded-full px-1 text-center text-[10px] leading-4 font-semibold tabular-nums">
            {badgeText(unread)}
          </span>
        )}
      </Popover.Trigger>
      <Popover.Portal>
        <Popover.Positioner side={side} align={side === 'right' ? 'end' : 'end'} sideOffset={8} className="z-50">
          <Popover.Popup className="bg-popover text-popover-foreground w-80 max-w-[calc(100vw-1.5rem)] rounded-lg border shadow-(--shadow-overlay) outline-none">
            <div className="flex items-center justify-between border-b px-3 py-2">
              <Popover.Title className="text-sm font-semibold">Avisos</Popover.Title>
              <button
                type="button"
                disabled={unread === 0 || readAll.isPending}
                onClick={() => readAll.mutate()}
                className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 text-xs disabled:opacity-50"
              >
                <CheckCheck className="size-3.5" aria-hidden /> Marcar todos como lidos
              </button>
            </div>
            <ul className="max-h-96 overflow-y-auto">
              {query.isError && <li className="text-muted-foreground px-3 py-6 text-center text-sm">Não foi possível carregar os avisos.</li>}
              {!query.isError && items.length === 0 && <li className="text-muted-foreground px-3 py-6 text-center text-sm">Nenhum aviso por enquanto.</li>}
              {items.map((n) => (
                <li key={n.uuid} className="border-b last:border-b-0">
                  <button type="button" onClick={() => choose(n)} className={cn('hover:bg-muted flex w-full gap-2 px-3 py-2.5 text-left', !n.read && 'bg-primary-soft')}>
                    <span className={cn('mt-1.5 size-2 shrink-0 rounded-full', n.read ? 'bg-transparent' : 'bg-primary')} aria-hidden />
                    <span className="min-w-0 flex-1">
                      <span className={cn('block text-sm', !n.read && 'font-semibold')}>{n.title}</span>
                      {n.body && <span className="text-muted-foreground block text-xs">{n.body}</span>}
                      <span className="text-muted-foreground mt-0.5 block text-[11px]">{ago(n.created_at)}</span>
                      {!n.read && <span className="sr-only"> (não lido)</span>}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
            <div className="border-t px-3 py-2">
              <button type="button" onClick={() => { setOpen(false); navigate('/meus-avisos') }} className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 text-xs">
                <Settings className="size-3.5" aria-hidden /> Meus avisos e WhatsApp
              </button>
            </div>
          </Popover.Popup>
        </Popover.Positioner>
      </Popover.Portal>
    </Popover.Root>
  )
}
