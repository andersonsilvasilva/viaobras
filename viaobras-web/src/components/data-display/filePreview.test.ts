import { describe, expect, it } from 'vitest'
import { previewKind } from '@/utils/previewKind'

describe('abrir arquivo na tela (olhinho)', () => {
  it('PDF e imagens abrem na tela; Word e Excel só baixam', () => {
    expect(previewKind('comprovante.PDF')).toBe('pdf')
    for (const n of ['foto.jpg', 'foto.JPEG', 'planta.png']) expect(previewKind(n), n).toBe('image')
    for (const n of ['contrato.docx', 'planilha.xlsx', 'sem-extensao', '', null, undefined]) expect(previewKind(n), String(n)).toBeNull()
  })
})
