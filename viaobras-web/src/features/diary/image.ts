/**
 * Foto reduzida no navegador antes do envio (D-P149): lado maior até 1920 px, regravada em JPEG. Regravar remove os
 * dados embutidos (inclusive a localização); o original não é guardado.
 */

export const MAX_SIDE = 1920
export const MAX_PHOTOS = 30

export function fitSize(width: number, height: number, max = MAX_SIDE): { width: number; height: number } {
  const scale = Math.min(1, max / Math.max(width, height))
  return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) }
}

export async function shrinkPhoto(file: File): Promise<File> {
  const unreadable = new Error(`Não foi possível ler "${file.name}". Envie uma foto em JPG, PNG ou WebP.`)
  const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' }).catch(() => {
    throw unreadable
  })
  const { width, height } = fitSize(bitmap.width, bitmap.height)
  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = height
  const context = canvas.getContext('2d')
  if (!context) throw unreadable
  context.fillStyle = 'white' // PNG transparente não vira fundo preto no JPEG
  context.fillRect(0, 0, width, height)
  context.drawImage(bitmap, 0, 0, width, height)
  bitmap.close()
  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85))
  if (!blob) throw unreadable
  return new File([blob], `${file.name.replace(/\.[^.]+$/, '') || 'foto'}.jpg`, { type: 'image/jpeg' })
}
