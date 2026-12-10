/** Baixa um CSV; o BOM faz a planilha reconhecer os acentos. */
export function download(name: string, content: string) {
  const url = URL.createObjectURL(new Blob(['\ufeff', content], { type: 'text/csv;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = name
  link.click()
  URL.revokeObjectURL(url)
}
