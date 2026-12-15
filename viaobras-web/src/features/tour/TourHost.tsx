import { CircleHelp, X } from 'lucide-react'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useLocation } from 'react-router-dom'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { OPEN_TOUR_EVENT, detectHint, isProjectDetail, markTourSeen, pickIndex, placePopover, tourFor, tourSeen, type Tour, type TourHint } from './tours'

type Box = { top: number; left: number; width: number; height: number }

const PAD = 6

/**
 * Na tela de uma obra as abas não mudam o endereço: descobre pela própria tela se o planejamento está aberto (e se está
 * na escolha do formato de criação ou já no cronograma). Observa mudanças da tela, sem pesar (um quadro por vez).
 */
function useProjectHint(pathname: string): TourHint | null {
  const [hint, setHint] = useState<TourHint | null>(null)
  const detail = isProjectDetail(pathname)

  useEffect(() => {
    if (!detail) return
    let frame = 0
    const read = () => {
      frame = 0
      const selected = document.querySelector('[role="tablist"][aria-label="Seções da obra"] [role="tab"][aria-selected="true"]')
      setHint(detectHint(selected?.textContent ?? null, !!document.querySelector('[data-tour="planning-start"]'), !!document.querySelector('[data-tour="planning-toolbar"]')))
    }
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(read)
    }
    read()
    const observer = new MutationObserver(schedule)
    observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-selected'] })
    return () => {
      observer.disconnect()
      if (frame) cancelAnimationFrame(frame)
      setHint(null)
    }
  }, [detail])

  return detail ? hint : null
}

/**
 * Passo a passo guiado da tela atual: abre sozinho na primeira visita de cada pessoa (e não volta depois de fechado ou
 * concluído) e pode ser refeito a qualquer hora pelo botão “?”. Destaca o elemento do passo, bloqueia o resto da tela
 * enquanto está aberto e fecha com Esc.
 */
export function TourHost() {
  const { pathname } = useLocation()
  const { me } = useAuth()
  const hint = useProjectHint(pathname)
  const tour = tourFor(pathname, hint)
  const userId = me?.user.uuid
  const [active, setActive] = useState<string | null>(null)

  // botões da própria tela (ex.: "Como funciona?" no planejamento) abrem o guia na hora
  useEffect(() => {
    const open = () => tour && setActive(tour.id)
    window.addEventListener(OPEN_TOUR_EVENT, open)
    return () => window.removeEventListener(OPEN_TOUR_EVENT, open)
  }, [tour])

  useEffect(() => {
    if (!tour || !userId || tourSeen(localStorage, userId, tour.id)) return
    const timer = setTimeout(() => setActive(tour.id), 900)
    return () => {
      clearTimeout(timer)
      setActive(null) // ao sair da tela, o guia não fica esperando para a próxima visita
    }
  }, [tour, userId])

  if (!tour) return null

  return (
    <>
      {active === null && (
        <button
          type="button"
          onClick={() => setActive(tour.id)}
          aria-label="Guia desta tela"
          title="Guia desta tela"
          className="bg-primary text-primary-foreground shadow-overlay hover:bg-primary/90 focus-visible:ring-ring/50 fixed right-4 bottom-4 z-40 flex size-11 items-center justify-center rounded-full outline-none focus-visible:ring-3"
        >
          <CircleHelp className="size-5" aria-hidden />
        </button>
      )}
      {active === tour.id && userId && (
        <TourRunner
          key={tour.id}
          tour={tour}
          onClose={(outcome) => {
            markTourSeen(localStorage, userId, tour.id, outcome)
            setActive(null)
          }}
        />
      )}
    </>
  )
}

function TourRunner({ tour, onClose }: { tour: Tour; onClose: (outcome: 'done' | 'skipped') => void }) {
  const [index, setIndex] = useState(0)
  const [measured, setMeasured] = useState<{ index: number; box: Box } | null>(null)
  const box = measured?.index === index ? measured.box : null
  const [pos, setPos] = useState<{ top: number; left: number }>({ top: 0, left: 0 })
  const popRef = useRef<HTMLDivElement>(null)
  const nextRef = useRef<HTMLButtonElement>(null)
  const targetRef = useRef<HTMLElement | null>(null)
  const step = tour.steps[index]
  const last = index === tour.steps.length - 1

  useEffect(() => {
    let cancelled = false
    let tries = 0
    let timer: ReturnType<typeof setTimeout> | undefined
    targetRef.current = null
    const target = step.target

    const measure = () => {
      const el = targetRef.current
      if (!el) return
      const r = el.getBoundingClientRect()
      setMeasured({ index, box: { top: r.top, left: r.left, width: r.width, height: r.height } })
    }
    const attempt = () => {
      if (cancelled || !target) return
      const nodes = [...document.querySelectorAll<HTMLElement>(target.selector)].filter((n) => n.getClientRects().length > 0)
      const found = pickIndex(nodes.map((n) => n.textContent ?? ''), target.text)
      if (found >= 0) {
        targetRef.current = nodes[found]
        nodes[found].scrollIntoView({ block: 'center', behavior: 'auto' })
        measure()
      } else if (++tries < 15) {
        timer = setTimeout(attempt, 100) // a tela pode ainda estar carregando
      }
    }

    attempt()
    window.addEventListener('resize', measure)
    window.addEventListener('scroll', measure, true)
    return () => {
      cancelled = true
      clearTimeout(timer)
      window.removeEventListener('resize', measure)
      window.removeEventListener('scroll', measure, true)
    }
  }, [step, index])

  useLayoutEffect(() => {
    const pop = popRef.current
    if (!pop) return
    setPos(placePopover(box, { width: pop.offsetWidth, height: pop.offsetHeight }, { width: window.innerWidth, height: window.innerHeight }))
  }, [box, index])

  useEffect(() => {
    nextRef.current?.focus()
  }, [index])

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose('skipped')
    }
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [onClose])

  return createPortal(
    <>
      <div className="fixed inset-0 z-[300]" aria-hidden onClick={(e) => e.stopPropagation()} />
      {box ? (
        <div
          aria-hidden
          className="pointer-events-none fixed z-[300] rounded-lg ring-2 ring-white/90 transition-all duration-200 motion-reduce:transition-none"
          style={{ top: box.top - PAD, left: box.left - PAD, width: box.width + PAD * 2, height: box.height + PAD * 2, boxShadow: '0 0 0 9999px rgba(0, 0, 0, 0.55)' }}
        />
      ) : (
        <div aria-hidden className="pointer-events-none fixed inset-0 z-[300] bg-black/55" />
      )}
      <div
        ref={popRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="tour-title"
        className="bg-card text-card-foreground shadow-[0_0_0_1px_color-mix(in_oklab,var(--primary)_40%,transparent),0_0_24px_4px_color-mix(in_oklab,var(--primary)_30%,transparent),0_12px_32px_rgba(0,0,0,0.35)] fixed z-[301] w-[min(22rem,calc(100vw-1.5rem))] rounded-xl border p-4"
        style={{ top: pos.top, left: pos.left }}
      >
        <div className="flex items-start justify-between gap-2">
          <h2 id="tour-title" className="text-base font-semibold">{step.title}</h2>
          <Button variant="ghost" size="icon-sm" aria-label="Fechar guia" onClick={() => onClose('skipped')}>
            <X className="size-4" />
          </Button>
        </div>
        <p className="text-muted-foreground mt-1.5 text-sm">{step.body}</p>
        <div className="mt-4 flex items-center justify-between gap-2">
          <span className="text-muted-foreground text-xs" aria-live="polite">{index + 1} de {tour.steps.length}</span>
          <div className="flex gap-2">
            {index > 0 && <Button variant="outline" onClick={() => setIndex((i) => i - 1)}>Voltar</Button>}
            <Button ref={nextRef} onClick={() => (last ? onClose('done') : setIndex((i) => i + 1))}>{last ? 'Concluir' : 'Próximo'}</Button>
          </div>
        </div>
      </div>
    </>,
    document.body,
  )
}
