/** O que dá para abrir na tela sem baixar: PDF e imagens. Word e Excel só baixam. */
export type PreviewKind = 'pdf' | 'image'

export function previewKind(fileName: string | null | undefined): PreviewKind | null {
  const ext = fileName?.split('.').pop()?.toLowerCase()
  if (ext === 'pdf') return 'pdf'
  if (ext && ['png', 'jpg', 'jpeg', 'gif', 'webp'].includes(ext)) return 'image'
  return null
}
