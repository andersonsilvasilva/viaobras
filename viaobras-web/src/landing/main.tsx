import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { LandingPage } from './LandingPage'
import './landing.css'
import { applyTheme, getTheme } from '../lib/theme'

// Habilita o estado inicial de "revelação" (sem JS, o conteúdo permanece visível).
document.documentElement.classList.add('js')

applyTheme(getTheme())

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <LandingPage />
  </StrictMode>,
)
