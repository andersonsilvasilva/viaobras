import fs from 'node:fs'
const dv = (digits, weights) => { const s = digits.reduce((a, d, i) => a + d * weights[i], 0) % 11; return s < 2 ? 0 : 11 - s }
export function cnpj(n) { const b = String(10000000 + n * 7919).slice(0, 8).split('').map(Number).concat([0, 0, 0, 1]); const d1 = dv(b, [5,4,3,2,9,8,7,6,5,4,3,2]); const d2 = dv([...b, d1], [6,5,4,3,2,9,8,7,6,5,4,3,2]); return [...b, d1, d2].join('') }
export function cpf(n) { const b = String(100000000 + n * 7727).slice(0, 9).split('').map(Number); const d1 = dv(b, [10,9,8,7,6,5,4,3,2]); const d2 = dv([...b, d1], [11,10,9,8,7,6,5,4,3,2]); return [...b, d1, d2].join('') }
const F = 'ids.json'
export const ids = fs.existsSync(F) ? JSON.parse(fs.readFileSync(F, 'utf8')) : {}
export const save = () => fs.writeFileSync(F, JSON.stringify(ids, null, 1))
export const d = (offset) => { const t = new Date(); t.setDate(t.getDate() + offset); return t.toISOString().slice(0, 10) }
