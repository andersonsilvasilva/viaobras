import { ArrowLeft, ArrowRight, Menu, X } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { APP_URL, HIGHTECH_URL, NAV_LINKS, SECTION_IDS } from '../content'
import { ButtonLink } from './primitives'
import { ThemeSwitch } from './ThemeSwitch'

const MENU_ID = 'menu-mobile'

interface NavbarProps {
  links?: ReadonlyArray<{ label: string; href: string }>
  homeHref?: string
  homeLabel?: string
}

export function Navbar({ links = NAV_LINKS, homeHref = `#${SECTION_IDS.top}`, homeLabel = 'ViaObras — voltar ao início' }: NavbarProps) {
  const [open, setOpen] = useState(false)
  const [scrolled, setScrolled] = useState(false)
  const toggleRef = useRef<HTMLButtonElement>(null)

  useEffect(() => {
    const onScroll = () => setScrolled(window.scrollY > 8)
    onScroll()
    window.addEventListener('scroll', onScroll, { passive: true })
    return () => window.removeEventListener('scroll', onScroll)
  }, [])

  // Esc fecha o menu mobile e devolve o foco ao botão; fechar também ao voltar para telas largas.
  useEffect(() => {
    if (!open) return
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setOpen(false)
        toggleRef.current?.focus()
      }
    }
    const mq = window.matchMedia('(min-width: 1024px)')
    const onChange = () => mq.matches && setOpen(false)
    document.addEventListener('keydown', onKey)
    mq.addEventListener('change', onChange)
    return () => {
      document.removeEventListener('keydown', onKey)
      mq.removeEventListener('change', onChange)
    }
  }, [open])

  const close = () => setOpen(false)

  return (
    <header
      className={`sticky top-0 z-50 border-b transition-[background-color,box-shadow,border-color] duration-200 ${
        scrolled ? 'border-line bg-page/85 shadow-lp-sm backdrop-blur-md dark:bg-page' : 'border-transparent bg-page'
      }`}
    >
      <div className="hidden border-b border-line bg-brand-soft lg:block xl:hidden">
        <a
          href={HIGHTECH_URL}
          className="mx-auto flex h-8 w-full max-w-7xl items-center gap-1.5 px-8 text-xs font-medium text-muted-ink transition-colors hover:text-accent"
        >
          <ArrowLeft className="size-3.5" aria-hidden="true" />
          Voltar ao site da HighTech
        </a>
      </div>
      <nav aria-label="Principal" className="mx-auto flex h-16 w-full max-w-7xl items-center justify-between px-4 sm:px-6 lg:px-8">
        <a href={homeHref} aria-label={homeLabel} className="shrink-0 rounded-md">
          <img src="/brand/logo-completa.png" alt="ViaObras" width={806} height={240} className="h-9 w-auto dark:hidden" />
          <img src="/brand/logo-negativa.png" alt="ViaObras" width={440} height={146} className="hidden h-9 w-auto mix-blend-lighten dark:block" />
        </a>

        <ul className="hidden items-center gap-1 lg:flex">
          <li className="mr-2 hidden border-r border-line pr-3 xl:block">
            <a
              href={HIGHTECH_URL}
              className="inline-flex items-center gap-1.5 rounded-md px-2 py-2 text-sm font-medium text-muted-ink transition-colors hover:bg-brand-soft hover:text-accent"
            >
              <ArrowLeft className="size-4" aria-hidden="true" />
              Site da HighTech
            </a>
          </li>
          {links.map((link) => (
            <li key={link.href}>
              <a
                href={link.href}
                className="rounded-md px-2 py-2 text-sm font-medium text-ink xl:px-3 transition-colors hover:bg-brand-soft hover:text-accent"
              >
                {link.label}
              </a>
            </li>
          ))}
          <li className="ml-2">
            <ThemeSwitch />
          </li>
          <li className="ml-2">
            <ButtonLink href={APP_URL} className="lp-cta">
              Acessar sistema
              <ArrowRight className="size-4" aria-hidden="true" />
            </ButtonLink>
          </li>
        </ul>

        <button
          ref={toggleRef}
          type="button"
          className="inline-flex size-11 items-center justify-center rounded-lg text-ink hover:bg-brand-soft lg:hidden"
          aria-expanded={open}
          aria-controls={MENU_ID}
          aria-label={open ? 'Fechar menu' : 'Abrir menu'}
          onClick={() => setOpen((v) => !v)}
        >
          {open ? <X className="size-6" aria-hidden="true" /> : <Menu className="size-6" aria-hidden="true" />}
        </button>
      </nav>

      <div id={MENU_ID} hidden={!open} className="border-t border-line bg-page lg:hidden">
        <ul className="mx-auto flex max-w-7xl flex-col gap-1 px-4 py-3 sm:px-6">
          <li>
            <a
              href={HIGHTECH_URL}
              className="flex min-h-11 items-center gap-2 rounded-md px-3 text-base font-medium text-muted-ink hover:bg-brand-soft hover:text-accent"
            >
              <ArrowLeft className="size-4" aria-hidden="true" />
              Voltar ao site da HighTech
            </a>
          </li>
          {links.map((link) => (
            <li key={link.href}>
              <a
                href={link.href}
                onClick={close}
                className="flex min-h-11 items-center rounded-md px-3 text-base font-medium text-ink hover:bg-brand-soft hover:text-accent"
              >
                {link.label}
              </a>
            </li>
          ))}
          <li className="pt-2">
            <ThemeSwitch />
          </li>
          <li className="pt-2">
            <ButtonLink href={APP_URL} className="lp-cta w-full">
              Acessar sistema
              <ArrowRight className="size-4" aria-hidden="true" />
            </ButtonLink>
          </li>
        </ul>
      </div>
    </header>
  )
}
