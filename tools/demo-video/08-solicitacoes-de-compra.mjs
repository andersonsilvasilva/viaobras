import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body) => { const r = await call('POST', path, body); return r.ok ? (r.body?.data ?? r.body) : null }
const R = (n) => ids.insumos.find(i => i.name.startsWith(n)).uuid
for (const a of ['submit','approve']) await call('POST', `/budgets/${ids.orcamento.uuid}/workflow/${a}`, {})
const wh = await post('/warehouses', { name: 'Almoxarifado — Parque das Acácias', project_uuid: ids.obras[0].uuid }); ids.almox = wh
const wh2 = await post('/warehouses', { name: 'Depósito central', company_uuid: ids.empresa.uuid }); ids.deposito = wh2
console.log('almox', wh?.uuid)
const mk = async (obra, prioridade, dias, itens, notes) => post('/purchase-requests', { project_uuid: ids.obras[obra].uuid, priority: prioridade, needed_by: d(dias), notes, items: itens.map(([n, q]) => ({ resource_uuid: R(n), quantity: q })) })
const pr1 = await mk(0, 'high', 6, [['Cimento CP-II', 400], ['Areia média', 30], ['Brita 1', 25]], 'Concretagem da laje do 3º pavimento')
const pr2 = await mk(0, 'medium', 15, [['Tijolo cerâmico', 8000], ['Argamassa colante', 120]], 'Alvanaria do 2º pavimento')
const pr3 = await mk(1, 'urgent', 3, [['Tinta acrílica', 24], ['Fio flexível', 6]], 'Acabamentos e elétrica')
const pr4 = await mk(2, 'low', 25, [['Porcelanato', 220]], 'Piso das salas de aula')
console.log(!!pr1, !!pr2, !!pr3, !!pr4); ids.pedidos = { pr1, pr2, pr3, pr4 }; save()
for (const pr of [pr1, pr2, pr3, pr4]) { if (pr) { await call('POST', `/purchase-requests/${pr.uuid}/workflow/submit`, {}) } }
for (const pr of [pr1, pr2, pr3]) { if (pr) { const r = await call('POST', `/purchase-requests/${pr.uuid}/workflow/approve`, {}); if (!r.ok) break } }
const g = await call('GET', `/purchase-requests/${pr1.uuid}`); console.log(JSON.stringify(g.body).slice(0, 900))
