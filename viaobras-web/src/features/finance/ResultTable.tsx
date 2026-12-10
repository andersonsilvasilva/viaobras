import { Panel } from '@/components/data-display/DataTable'
import { formatCurrency } from '@/utils/format'
import type { ResultBlock, ResultLine } from './api'

export const monthName = (month: string) => `${month.slice(5)}/${month.slice(0, 4)}`

/** Margem = resultado sobre a receita; sem receita não há margem. */
export function margin(block: ResultBlock) {
  const income = Number(block.income_total.total)
  return income > 0 ? `${((Number(block.result.total) / income) * 100).toFixed(1).replace('.', ',')}%` : '—'
}

function Value({ value }: { value: string }) {
  const n = Number(value)
  return <span className={n < 0 ? 'text-destructive' : ''}>{n === 0 ? '—' : formatCurrency(n)}</span>
}

function Row({ line, strong, indent }: { line: ResultLine; strong?: boolean; indent?: boolean }) {
  return (
    <tr className={`border-b last:border-0 ${strong ? 'font-semibold' : ''}`}>
      <th scope="row" className={`bg-card sticky left-0 px-3 py-1.5 text-left ${strong ? 'font-semibold' : 'font-normal'} ${indent ? 'pl-7' : ''}`}>{line.name}</th>
      {line.values.map((v, i) => (
        <td key={i} className="px-3 py-1.5 text-right tabular-nums"><Value value={v} /></td>
      ))}
      <td className="px-3 py-1.5 text-right font-semibold tabular-nums"><Value value={line.total} /></td>
    </tr>
  )
}

/** Um quadro de resultado: receitas e despesas por categoria, mês a mês. */
export function ResultTable({ title, months, block }: { title: string; months: string[]; block: ResultBlock }) {
  return (
    <Panel title={title}>
      <div className="overflow-x-auto">
        <table className="w-full text-sm whitespace-nowrap">
          <thead className="bg-muted">
            <tr>
              <th scope="col" className="bg-muted sticky left-0 px-3 py-2 text-left font-semibold">Categoria</th>
              {months.map((m) => (
                <th key={m} scope="col" className="px-3 py-2 text-right font-semibold">{monthName(m)}</th>
              ))}
              <th scope="col" className="px-3 py-2 text-right font-semibold">Total</th>
            </tr>
          </thead>
          <tbody>
            <Row line={block.income_total} strong />
            {block.income.map((line) => <Row key={line.name} line={line} indent />)}
            <Row line={block.expense_total} strong />
            {block.expense.map((line) => <Row key={line.name} line={line} indent />)}
            <Row line={block.result} strong />
          </tbody>
        </table>
      </div>
    </Panel>
  )
}

/** Comparação lado a lado das empresas ou das obras. */
export function ResultSummary({ title, blocks }: { title: string; blocks: ResultBlock[] }) {
  return (
    <Panel title={`Comparativo ${title}`}>
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-muted">
            <tr className="text-right">
              <th scope="col" className="px-3 py-2 text-left font-semibold">Nome</th>
              {['Receitas', 'Despesas', 'Resultado', 'Margem'].map((h) => <th key={h} scope="col" className="px-3 py-2 font-semibold">{h}</th>)}
            </tr>
          </thead>
          <tbody>
            {blocks.map((b) => (
              <tr key={b.name} className="border-b text-right tabular-nums last:border-0">
                <th scope="row" className="px-3 py-1.5 text-left font-medium">{b.name}</th>
                <td className="px-3 py-1.5"><Value value={b.income_total.total} /></td>
                <td className="px-3 py-1.5"><Value value={b.expense_total.total} /></td>
                <td className="px-3 py-1.5 font-semibold"><Value value={b.result.total} /></td>
                <td className="px-3 py-1.5">{margin(b)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Panel>
  )
}
