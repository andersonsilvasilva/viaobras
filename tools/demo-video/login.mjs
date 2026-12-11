// Faz o login uma única vez pela tela e guarda a sessão em browser-state.json (o login tem limite de 5 por minuto).
import { chromium } from 'playwright'
const BASE = process.env.WEB_URL ?? 'http://localhost:5173'
const browser = await chromium.launch({ channel: 'chrome', headless: true })
const ctx = await browser.newContext({ viewport: { width: 1440, height: 810 }, locale: 'pt-BR' })
const page = await ctx.newPage()
await page.goto(`${BASE}/login`)
await page.fill('input[name=email]', process.env.DEMO_EMAIL ?? 'demo@horizonte.example')
await page.fill('input[name=password]', process.env.DEMO_PW)
await page.click('button:has-text("Entrar")')
await page.waitForURL((u) => !u.pathname.includes('login'), { timeout: 20000 })
await ctx.storageState({ path: 'browser-state.json' })
console.log('sessão salva em browser-state.json')
await browser.close()
