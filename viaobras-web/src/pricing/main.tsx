import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { PricingPage } from './PricingPage'
import './pricing.css'
import { applyTheme, getTheme } from '../lib/theme'

// Habilita o estado inicial de "revelação" (sem JS, o conteúdo permanece visível).
document.documentElement.classList.add('js')

applyTheme(getTheme())

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <PricingPage />
  </StrictMode>,
)
