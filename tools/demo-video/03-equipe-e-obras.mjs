import { connect } from './api.mjs'
import { cnpj, cpf, ids, save, d } from './util.mjs'
const { call } = await connect('demo@horizonte.example', process.env.DEMO_PW)
const post = async (path, body) => { const r = await call('POST', path, body); return r.ok ? (r.body?.data ?? r.body) : null }
const co = ids.empresa.uuid
const cargo = (n) => ids.cargos.find(c => c.name === n)?.id
const setor = (n) => ids.setores.find(c => c.name === n)?.id
const gente = [
 ['Rafael Moreira','Engenheiro Civil','Engenharia',9800],['Camila Nogueira','Engenheiro Civil','Engenharia',9200],
 ['José Almeida','Mestre de Obras','Produção',5200],['Antônio Ferreira','Mestre de Obras','Produção',4900],
 ['Carlos Pereira','Pedreiro','Produção',3100],['Luciano Souza','Pedreiro','Produção',3100],['Wellington Lima','Pedreiro','Produção',3000],
 ['Edson Ribeiro','Servente','Produção',2200],['Márcio Barbosa','Servente','Produção',2200],['Paulo Henrique Dias','Eletricista','Produção',3600],
 ['Sandra Cavalcante','Almoxarife','Suprimentos',3300],['Fábio Teixeira','Técnico de Segurança','Administrativo',4300],
]
ids.funcionarios ??= []
if (!ids.funcionarios?.length) for (const [i,[name,c,s,sal]] of gente.entries()) {
  const e = await post('/employees', { company_uuid: co, name, document_number: cpf(100+i), registration_number: String(1001+i), job_title_id: cargo(c), department_id: setor(s), base_salary: sal, email: name.split(' ')[0].toLowerCase().normalize('NFD').replace(/[^a-z]/g,'') + '@horizonte.example' })
  if (e) ids.funcionarios.push(e)
}
console.log('func', ids.funcionarios.length)
const [cl1, cl2, cl3] = ids.clientes
const eng = ids.funcionarios.slice(0,2), mestres = ids.funcionarios.slice(2,4)
const obras = [
 { name: 'Residencial Parque das Acácias', description: 'Condomínio de 48 apartamentos, 2 torres.', customer_uuid: cl1.uuid, technical_manager_uuid: eng[0].uuid, foreman_uuid: mestres[0].uuid, contract_value: 6850000, built_area: 5400, duration_months: 20, start_date: d(-150), expected_end_date: d(450), progress: 28 },
 { name: 'Casa Duarte — Alphaville', description: 'Residência unifamiliar de alto padrão.', customer_uuid: cl2.uuid, technical_manager_uuid: eng[1].uuid, foreman_uuid: mestres[1].uuid, contract_value: 1920000, built_area: 380, duration_months: 12, start_date: d(-60), expected_end_date: d(300), progress: 14 },
 { name: 'Escola Nova Aurora — Bloco B', description: 'Ampliação com 8 salas de aula e laboratório.', customer_uuid: cl3.uuid, technical_manager_uuid: eng[0].uuid, foreman_uuid: mestres[0].uuid, contract_value: 3150000, built_area: 1750, duration_months: 10, start_date: d(-240), expected_end_date: d(60), progress: 82 },
]
ids.obras = []
for (const o of obras) { const p = await post('/projects', { company_uuid: co, ...o }); if (p) ids.obras.push(p) }
console.log('obras', ids.obras.length, JSON.stringify(ids.obras[0] ?? {}).slice(0, 250))
save()
