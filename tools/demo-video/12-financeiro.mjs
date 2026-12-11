import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body) => { const r = await call('POST', path, body); return r.ok ? (r.body?.data ?? r.body) : null }
const co = ids.empresa.uuid
const bank = await post('/finance/accounts', { company_uuid: co, kind: 'bank', name: 'Conta principal — Banco do Brasil', opening_balance: 850000, opening_date: d(-200) })
const caixa = await post('/finance/accounts', { company_uuid: co, kind: 'cash', name: 'Caixa da obra', opening_balance: 12000, opening_date: d(-200) })
ids.contas = { bank, caixa }
const cat = {}
for (const [k, n] of [['income','Medições de obra'],['income','Adiantamento de clientes'],['expense','Materiais de construção'],['expense','Mão de obra'],['expense','Locação de equipamentos'],['expense','Impostos e taxas']]) { const c = await post('/finance/categories', { kind: k, name: n }); if (c) cat[n] = c }
ids.categorias = cat
const P = ids.obras, F = ids.fornecedores, C = ids.clientes
const pagar = [
 [F[0],'NF 48213 — cimento e agregados', 6840, -3, 0, 'Materiais de construção'],[F[1],'NF 9921 — aço CA-50', 28400, -12, 0, 'Materiais de construção'],
 [F[4],'NF 3310 — concreto usinado', 41250, 6, 0, 'Materiais de construção'],[F[2],'NF 771 — material elétrico', 9870, 14, 0, 'Materiais de construção'],
 [F[5],'Locação de betoneira e andaime', 7400, -20, 0, 'Locação de equipamentos'],[F[3],'NF 5530 — tintas', 12560, 25, 1, 'Materiais de construção'],
 [F[0],'NF 48001 — tijolos', 18300, -30, 0, 'Materiais de construção'],[F[4],'NF 3208 — concreto usinado', 35900, -45, 0, 'Materiais de construção'],
]
const pagas = []
for (const [f, desc, v, dias, o, c] of pagar) { const t = await post('/finance/payables', { company_uuid: co, supplier_uuid: f.uuid, project_uuid: P[o].uuid, category_uuid: cat[c]?.uuid, description: desc, amount: v, due_date: d(dias), issue_date: d(dias - 10) }); if (t) { pagas.push([t, dias, v]) } }
console.log('a pagar', pagas.length)
const receber = [[C[0],'Medição nº 5 — Parque das Acácias',412000,-8,0,true],[C[0],'Medição nº 6 — Parque das Acácias',398000,22,0,false],[C[1],'Parcela 3 — Casa Duarte',160000,10,1,false],[C[2],'Medição nº 9 — Escola Nova Aurora',287000,-35,2,true],[C[2],'Medição nº 10 — Escola Nova Aurora',264000,5,2,false]]
const recs = []
for (const [c, desc, v, dias, o] of receber) { const t = await post('/finance/receivables', { company_uuid: co, customer_uuid: c.uuid, project_uuid: P[o].uuid, category_uuid: cat['Medições de obra']?.uuid, description: desc, amount: v, due_date: d(dias), issue_date: d(dias - 12) }); if (t) recs.push([t, dias, v, receber.find(x=>x[1]===desc)[5]]) }
console.log('a receber', recs.length)
for (const [t, dias, v] of pagas) if (dias < -10) await post(`/finance/payables/${t.uuid}/settlements`, { account_uuid: bank.uuid, amount: v, occurred_on: d(dias + 1), method: 'pix' })
for (const [t, dias, v, pago] of recs) if (pago) await post(`/finance/receivables/${t.uuid}/settlements`, { account_uuid: bank.uuid, amount: v, occurred_on: d(dias + 2), method: 'transfer' })
save(); console.log('ok')
