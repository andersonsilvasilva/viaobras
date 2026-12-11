import { connect } from './api.mjs'
import { ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const data = (r) => r.ok ? (r.body?.data ?? r.body) : null
const F = ids.fornecedores // 0 Casa do Cimento 1 Aço Forte 2 Elétrica 3 Tintas 4 Concreto Mix 5 Locações
const items = async (pr) => (data(await call('GET', `/purchase-requests/${pr.uuid}`))).items
const it1 = await items(ids.pedidos.pr1), it2 = await items(ids.pedidos.pr2), it3 = await items(ids.pedidos.pr3)
const price = (v) => v.toFixed(2)
async function cotar(pr, its, forn, fatores) {
  const q = data(await call('POST', '/quotations', { request_uuid: pr.uuid, notes: 'Cotação com 3 fornecedores' })); if (!q) return null
  for (const [i, f] of forn.entries()) await call('PUT', `/quotations/${q.uuid}/suppliers`, { supplier_uuid: F[f].uuid, delivery_days: 2 + i * 2, payment_terms: ['À vista','28 dias','30/60 dias'][i], prices: its.map((x) => ({ item_id: x.id, unit_price: price(base(x) * fatores[i]) })) })
  return q
}
const base = (x) => ({ 'Cimento CP-II 50 kg': 38.9, 'Areia média lavada': 118, 'Brita 1': 132, 'Tijolo cerâmico 9x19x19': 1.15, 'Argamassa colante AC-II 20 kg': 31.5, 'Tinta acrílica premium 18 L': 389, 'Fio flexível 2,5 mm² (rolo 100 m)': 289 }[x.description] ?? 50)
const q1 = await cotar(ids.pedidos.pr1, it1, [0, 4, 5], [1.0, 0.97, 1.06])
const q2 = await cotar(ids.pedidos.pr2, it2, [0, 3, 2], [1.02, 0.99, 1.08])
console.log('cotações', !!q1, !!q2)
const ord = await call('POST', `/quotations/${q1.uuid}/order`, { choices: it1.map((x, i) => ({ item_id: x.id, supplier_uuid: F[i === 0 ? 4 : 0].uuid })) })
console.log('order', ord.status, JSON.stringify(ord.body).slice(0, 400))
ids.q1 = q1; ids.q2 = q2; save()
