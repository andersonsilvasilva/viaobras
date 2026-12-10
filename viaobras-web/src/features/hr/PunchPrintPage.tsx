import { useQuery } from '@tanstack/react-query'
import { Printer } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { QueryBoundary } from '@/components/feedback/QueryBoundary'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/features/auth/auth-context'
import { formatDateOrDash } from '@/utils/format'
import { hoursLabel, monthLabel, punchApi, type PunchSheet } from './payroll'

const EARNINGS = [
  ['Domingo/Feriado', 'Hora Extra (50%)', 'Hora Extra (100%)', 'M.O Especializada'],
  ['Horas In Itinere', 'Bônus Noturno', 'Bônus Insalubridade'],
]
const DEDUCTIONS = ['Adiantamentos', 'Faltas', 'Atrasos']

/** Folha de ponto para imprimir ou salvar em PDF, em duas páginas. */
export function PunchPrintPage() {
  const { uuid = '', month = '' } = useParams()
  const { me } = useAuth()
  const [generatedAt] = useState(() => new Date().toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }))
  const query = useQuery({ queryKey: ['hr', 'punches', uuid, month], queryFn: () => punchApi.month(uuid, month) })

  return (
    <div className="mx-auto min-h-dvh max-w-4xl bg-white p-4 text-xs text-black sm:p-8 print:min-h-0 print:max-w-none print:p-0">
      <QueryBoundary query={query}>
        {(sheet) => (
          <>
            <div className="mb-4 flex justify-end print:hidden">
              <Button size="lg" onClick={() => window.print()}>
                <Printer className="size-4" /> Imprimir ou salvar em PDF
              </Button>
            </div>
            <Company sheet={sheet} />
            <h1 className="my-2 text-center text-sm font-bold">Folha de ponto · {monthLabel(sheet.month)}</h1>
            <dl className="mb-3 grid grid-cols-2 gap-x-6 gap-y-1">
              {[
                ['Nome', sheet.employee.name],
                ['Cargo/Função', sheet.employee.job_title],
                ['CPF', sheet.employee.document_number],
                ['Setor', sheet.employee.department],
                ['Matrícula', sheet.employee.registration_number],
                ['CTPS', sheet.employee.ctps],
              ].map(([label, value]) => (
                <div key={label} className="flex gap-2 border-b border-neutral-400">
                  <dt className="font-bold">{label}:</dt>
                  <dd>{value ?? '-'}</dd>
                </div>
              ))}
            </dl>
            <table className="w-full border-collapse">
              <thead>
                <tr className="border-b border-black text-left">
                  {['Data', 'Início turno 1', 'Fim turno 1', 'Início turno 2', 'Fim turno 2', 'Horas extras', 'Observações'].map((h) => (
                    <th key={h} scope="col" className="py-1 pr-2">
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {sheet.days.map((d) => (
                  <tr key={d.date} className="border-b border-neutral-400">
                    <td className="py-0.5 pr-2">{formatDateOrDash(d.date)}</td>
                    <td>{d.start_1}</td>
                    <td>{d.end_1}</td>
                    <td>{d.start_2}</td>
                    <td>{d.end_2}</td>
                    <td>{hoursLabel(d.overtime_minutes)}</td>
                    <td className="max-w-52 break-words">{d.note}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <Footer user={me?.user.name} at={generatedAt} page={1} />

            <section className="mt-10 break-before-page">
              <Company sheet={sheet} />
              <div className="mt-3 grid grid-cols-3 gap-6 border-t border-black pt-2">
                {EARNINGS.map((column, i) => (
                  <div key={i}>
                    <p className="mb-1 font-bold">{i === 0 ? 'Vencimentos' : ' '}</p>
                    {column.map((item) => (
                      <p key={item} className="border-b border-black py-1 font-semibold">
                        {item}
                      </p>
                    ))}
                  </div>
                ))}
                <div>
                  <p className="mb-1 font-bold">Descontos</p>
                  {DEDUCTIONS.map((item) => (
                    <p key={item} className="border-b border-black py-1 font-semibold">
                      {item}
                    </p>
                  ))}
                </div>
              </div>
              <p className="mt-10 border-b border-black pb-1 font-semibold">
                Nos termos da Portaria MTB nr. 3.162, de 08/09/1982 e 3.081, de 11/04/1984, o presente Cartão de Ponto substitui o Quadro de Horário de Trabalho, inclusive o de menores.
              </p>
              <div className="mx-auto mt-14 w-80 space-y-14 text-center">
                <p className="border-t border-black pt-1">Assinatura do funcionário</p>
                <p className="border-t border-black pt-1">Assinatura do responsável</p>
              </div>
              <Footer user={me?.user.name} at={generatedAt} page={2} />
            </section>
          </>
        )}
      </QueryBoundary>
    </div>
  )
}

function Company({ sheet }: { sheet: PunchSheet }) {
  const c = sheet.company
  if (!c) return null
  return (
    <header>
      <p className="text-base font-bold">{c.name}</p>
      {[c.address, c.phone, c.email, c.document_number && `CNPJ: ${c.document_number}`].filter(Boolean).map((line) => (
        <p key={line}>{line}</p>
      ))}
    </header>
  )
}

function Footer({ user, at, page }: { user?: string; at: string; page: number }) {
  return (
    <p className="mt-6 flex justify-between border-t border-black pt-1">
      <span>
        Relatório gerado por {user ?? '-'} em {at}
      </span>
      <span>Página {page} de 2</span>
    </p>
  )
}
