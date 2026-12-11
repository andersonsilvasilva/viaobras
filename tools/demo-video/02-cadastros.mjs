import { connect } from './api.mjs'
import { cnpj, cpf, ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body) => { const r = await call('POST', path, body); return r.ok ? (r.body?.data ?? r.body) : null }
const co = ids.empresa.uuid
ids.units ??= {}
for (const [code, name] of [['m2','Metro quadrado'],['m3','Metro cúbico'],['m','Metro'],['kg','Quilograma'],['un','Unidade'],['sc','Saco'],['h','Hora'],['vb','Verba'],['L','Litro']]) {
  const u = await post('/units', { code, name }); if (u) ids.units[code] = u
}
const cl = []
for (const [i, [n, t]] of [['Residencial Parque das Acácias SPE Ltda','company'],['Marcelo e Patrícia Duarte','person'],['Instituto Educacional Nova Aurora','company']].entries()) {
  const c = await post('/customers', { company_uuid: co, type: t, name: n, ...(t==='company' ? { document_number: cnpj(20+i) } : { document_number: cpf(20+i) }) }); if (c) cl.push(c)
}
ids.clientes = cl
const sp = []
for (const [i, n] of ['Casa do Cimento Materiais de Construção','Aço Forte Siderúrgica','Elétrica Central Distribuidora','Tintas Brasil Comércio','Concreto Mix Usinas','Locações Terra Firme'].entries()) {
  const s = await post('/suppliers', { company_uuid: co, type: 'company', legal_name: n + ' Ltda', trade_name: n, document_number: cnpj(40+i) }); if (s) sp.push(s)
}
ids.fornecedores = sp
ids.cargos = []; for (const n of ['Engenheiro Civil','Mestre de Obras','Pedreiro','Servente','Eletricista','Almoxarife','Técnico de Segurança']) { const j = await post('/job-titles', { name: n }); if (j) ids.cargos.push(j) }
ids.setores = []; for (const n of ['Engenharia','Produção','Suprimentos','Administrativo']) { const j = await post('/departments', { name: n }); if (j) ids.setores.push(j) }
save(); console.log(Object.keys(ids.units).length, cl.length, sp.length, ids.cargos.length, ids.setores.length)
console.log(JSON.stringify(ids.cargos[0]), JSON.stringify(cl[0]).slice(0,200))
