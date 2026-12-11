import { chromium } from 'playwright'
import fs from 'node:fs'
const W = 1440, H = 810
fs.rmSync('video', { recursive: true, force: true }); fs.mkdirSync('video'); fs.mkdirSync('frames', { recursive: true })
const browser = await chromium.launch({ channel: 'chrome', headless: true })
const ctx = await browser.newContext({ viewport: { width: W, height: H }, locale: 'pt-BR', storageState: 'browser-state.json', recordVideo: { dir: 'video', size: { width: W, height: H } } })
await ctx.addInitScript(() => {
  const css = `#__cap{position:fixed;left:50%;bottom:26px;transform:translateX(-50%);z-index:2147483647;max-width:78%;padding:14px 26px;border-radius:14px;background:rgba(10,46,102,.94);color:#fff;font:600 22px/1.3 Inter,system-ui,sans-serif;text-align:center;box-shadow:0 10px 30px rgba(0,0,0,.35);transition:opacity .35s;pointer-events:none}#__cap small{display:block;margin-top:4px;font-weight:400;font-size:16px;opacity:.85}#__cap.off{opacity:0}
  #__title{position:fixed;inset:0;z-index:2147483646;display:flex;flex-direction:column;align-items:center;justify-content:center;background:linear-gradient(140deg,#0A2E66,#0B4298 58%,#0F52BA);color:#fff;font-family:Inter,system-ui,sans-serif;text-align:center;transition:opacity .5s}#__title h1{font-size:60px;margin:0 0 14px;font-weight:700}#__title p{font-size:26px;margin:0;opacity:.9}#__title.off{opacity:0;pointer-events:none}`
  const build = () => { if (document.getElementById('__cap')) return; const s = document.createElement('style'); s.textContent = css; document.head.appendChild(s); const c = document.createElement('div'); c.id = '__cap'; c.className = 'off'; document.body.appendChild(c); const t = document.createElement('div'); t.id = '__title'; t.className = 'off'; document.body.appendChild(t) }
  const curtain = () => { if (document.getElementById('__curtain') || !document.body) return; const c = document.createElement('div'); c.id = '__curtain'; c.style.cssText = 'position:fixed;left:256px;top:0;right:0;bottom:0;background:#f2f3f5;z-index:2147483640'; document.body.appendChild(c) }
  window.__curtainOn = () => { sessionStorage.setItem('__c', '1'); curtain() }; window.__curtainOff = () => { sessionStorage.removeItem('__c'); document.getElementById('__curtain')?.remove() }
  document.addEventListener('DOMContentLoaded', () => { build(); if (sessionStorage.getItem('__c') === '1') curtain() }); window.__build = build
})
const T0 = Date.now(); const page = await ctx.newPage(); const segs = []; let segStart = null
const now = () => (Date.now() - T0) / 1000
const wait = (ms) => page.waitForTimeout(ms)
const cap = async (t, sub) => page.evaluate(([t, sub]) => { window.__build(); const c = document.getElementById('__cap'); if (!t) { c.className = 'off'; return } c.innerHTML = t + (sub ? `<small>${sub}</small>` : ''); c.className = '' }, [t, sub])
const title = async (h, p) => page.evaluate(([h, p]) => { window.__build(); const t = document.getElementById('__title'); if (!h) { t.className = 'off'; return } t.innerHTML = `<h1>${h}</h1><p>${p}</p>`; t.className = '' }, [h, p])
const ready = async () => { if (segStart === null) segStart = now(); await wait(1300); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForFunction(() => !document.body.innerText.includes('Carregando') && !document.querySelector('[class*=animate-pulse]'), null, { timeout: 20000 }).catch(() => console.log('! ainda carregando')); await wait(500); await page.evaluate(() => window.__curtainOff?.()); if (segStart !== null) { segs.push([segStart, now() - 0.05]); segStart = null }; await wait(300) }
const go = async (path) => { await page.evaluate(() => window.__curtainOn?.()).catch(() => {}); segStart = now(); await page.goto('http://localhost:5173' + path, { waitUntil: 'domcontentloaded' }).catch(() => {}); await ready() }
const click = async (sel, opt = {}) => { try { await page.locator(sel).first().click({ timeout: 6000, ...opt }); segStart = now(); await page.evaluate(() => window.__curtainOn?.()); await ready(); return true } catch (e) { console.log('! não achei', sel); return false } }
const scroll = async (px, ms = 2500) => { await page.evaluate(async ([px, ms]) => { const el = [...document.querySelectorAll('main, [class*=overflow-y], body')].find(e => e.scrollHeight > e.clientHeight + 20) || document.scrollingElement; const start = el.scrollTop, t0 = performance.now(); await new Promise(res => { const step = (n) => { const k = Math.min(1, (n - t0) / ms); el.scrollTop = start + px * (k < .5 ? 2*k*k : 1 - Math.pow(-2*k + 2, 2) / 2); k < 1 ? requestAnimationFrame(step) : res() }; requestAnimationFrame(step) }) }, [px, ms]) }
const shot = async (n) => page.screenshot({ path: `frames/${n}.png` })

await go('/'); await title('ViaObras', 'Novas funcionalidades da plataforma'); await wait(3200); await title(); await wait(700)
// 1 Visão geral
await cap('Visão geral com dados reais da operação', 'Obras, orçamento, custos, contas e equipe em uma só tela'); await wait(3800); await shot('01a'); await scroll(520, 3000); await cap('Evolução financeira e orçado × realizado por obra'); await wait(3500); await shot('01b')
// 2 Obras
await click('a:has-text("Obras")'); await cap('Obras com custos reais', 'Saúde financeira, custo total e despesas do dia em cada obra'); await wait(4500); await shot('02a')
await scroll(250, 1500); await wait(2500); await shot('02b')
// 3 Orçamentos
await cap(null); await click('a:has-text("Orçamentos")'); await cap('Orçamentos com versões, aprovação e custo por etapa'); await wait(3500); await shot('03a')
await click('text=ORC-001/2026'); await wait(2500); await shot('03b'); await scroll(380, 2500); await wait(2500)
await cap('Curva ABC, Curva de Pareto e Curva S', 'Foco no que mais pesa e na evolução prevista dos custos'); await click('button:has-text("Diagramas"), [role=tab]:has-text("Diagramas")'); await wait(4500); await shot('03c')
await click('button:has-text("Curva ABC"), [role=tab]:has-text("Curva ABC")'); await wait(3000); await shot('03d')
// 4 Suprimentos
await cap(null); await click('a:has-text("Suprimentos")'); await cap('Compras: do pedido ao recebimento', 'Solicitação, aprovação, cotação, pedido de compra e recebimento'); await wait(4500); await shot('04a')
await click('text=SOL-001/2026'); await wait(3500); await shot('04b'); await cap('Solicitação, cotação e pedidos ligados entre si', 'Cada pedido mostra a situação: aguardando aprovação, recebido em parte…'); await scroll(300, 2000); await wait(3800); await shot('04c')
await go('/suprimentos'); await click('button:has-text("Pedidos de compra"), [role=tab]:has-text("Pedidos de compra")'); await cap('Pedidos de compra com aprovação e emissão'); await wait(4200); await shot('04d')
// 5 Estoque
await cap(null); await click('a:has-text("Estoque")'); await cap('Estoque alimentado pelo recebimento de materiais', 'Saldos por almoxarife, retiradas, transferências e ajustes'); await wait(5200); await shot('05a')
// 6 Diário de Obras
await cap(null); await click('a:has-text("Diário de Obras")'); await cap('Diário de Obra (RDO)', 'Clima, equipe, equipamentos e atividades do dia, com aprovação'); await wait(4200); await shot('06a')
await click('text=10/12/2026'); await wait(3500); await shot('06b'); await scroll(420, 2500); await wait(2200)
// 7 Financeiro
await cap(null); await go('/financeiro'); await cap('Financeiro integrado às obras', 'Saldos em contas, fluxo de caixa e contas a pagar e receber'); await wait(4800); await shot('07a')
await go('/financeiro/lancamentos'); await cap('Lançamentos com filtros, totais, etapa da obra e anexos'); await wait(4500); await shot('07b')
await go('/financeiro/conciliacao'); await cap('Conciliação bancária com extrato OFX'); await wait(4000); await shot('07c')
await go('/financeiro/relatorios'); await click('button:has-text("Entendi")'); await cap('Relatórios gerenciais: resultado, fluxo de caixa, DRE e orçado × realizado', 'Exportação em Excel e PDF'); await wait(2500)
try { const v = await page.locator('select').first().evaluate(el => [...el.options].find(o => /or[çc]ado/i.test(o.text))?.value); await page.locator('select').first().selectOption(v); await ready() } catch { console.log('! relatório select') }
await wait(2800); await shot('07d')
// 8 RH
await cap(null); await go('/rh/pagamentos'); await cap('RH: admissão, ponto, EPI, documentos e pagamentos', 'Pagamentos viram contas a pagar no Financeiro'); await wait(5000); await shot('08a')
// final
await cap(null); await title('ViaObras', 'Gestão inteligente de obras · viaobras.com.br'); await wait(4000)
fs.writeFileSync('segs.json', JSON.stringify(segs)); await ctx.close(); await browser.close()
const f = fs.readdirSync('video')[0]; fs.renameSync('video/' + f, 'raw.webm'); console.log('ok raw.webm')
