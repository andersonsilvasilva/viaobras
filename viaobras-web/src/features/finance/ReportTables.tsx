import { ChevronsDownUp, ChevronsUpDown } from 'lucide-react'
import { useState } from 'react'
import { Panel } from '@/components/data-display/DataTable'
import { Button } from '@/components/ui/button'
import { formatCurrency } from '@/utils/format'
import type { ReportTable } from './api'

/** Valores em dinheiro chegam como "1234.56"; o resto (percentual) já vem pronto. */
function Cell({ value, showZero, highlight }: { value: string | null; showZero?: boolean; highlight?: boolean }) {
  if (value === null) return <>—</>
  if (!/^-?\d+\.\d{2}$/.test(value)) return <>{value}</>
  const n = Number(value)
  if (n === 0 && !showZero) return <>—</>
  return <span className={n < 0 ? 'text-destructive' : n > 0 && highlight ? 'text-primary' : ''}>{formatCurrency(n)}</span>
}

/** Quadros dos relatórios gerenciais: a primeira coluna é o nome, as demais os valores. */
export function ReportTables({ tables }: { tables: ReportTable[] }) {
  const [collapsed, setCollapsed] = useState(false)
  // o relatório personalizado (com zeros à mostra) permite ficar só com os totais
  const custom = tables.some((t) => t.show_zero)

  return (
    <div className="flex flex-col gap-4">
      {custom && (
        <Button variant="outline" className="self-start print:hidden" aria-pressed={collapsed} onClick={() => setCollapsed((v) => !v)}>
          {collapsed ? <ChevronsUpDown className="size-4" /> : <ChevronsDownUp className="size-4" />} {collapsed ? 'Expandir todos' : 'Recolher todos'}
        </Button>
      )}
      {tables.map((table) => (
        <Panel key={table.title} title={table.title}>
          <div className="overflow-x-auto">
            <table className="w-full text-sm whitespace-nowrap">
              <thead className="bg-muted">
                <tr className="text-right">
                  <th scope="col" className="bg-muted sticky left-0 px-3 py-2 text-left font-semibold">{table.show_zero ? 'Categoria' : 'Nome'}</th>
                  {table.columns.map((c) => <th key={c} scope="col" className="px-3 py-2 font-semibold">{c}</th>)}
                </tr>
              </thead>
              <tbody>
                {table.rows
                  .filter((row) => !(table.show_zero && collapsed && !row.strong))
                  .map((row, index) => (
                    <tr key={index} className={`border-b text-right tabular-nums last:border-0 ${row.strong ? 'font-semibold' : ''}`}>
                      <th
                        scope="row"
                        style={row.indent ? { paddingLeft: `${0.75 + row.indent}rem` } : undefined}
                        className={`bg-card sticky left-0 px-3 py-1.5 text-left ${row.strong ? 'font-semibold' : 'font-normal'} ${row.strong && table.show_zero ? 'text-primary' : ''}`}
                      >
                        {row.label}
                      </th>
                      {row.cells.map((cell, i) => (
                        <td key={i} className="px-3 py-1.5"><Cell value={cell} showZero={table.show_zero} highlight={row.strong && table.show_zero} /></td>
                      ))}
                    </tr>
                  ))}
              </tbody>
            </table>
          </div>
        </Panel>
      ))}
    </div>
  )
}
