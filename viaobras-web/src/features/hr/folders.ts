import { attachmentsApi } from '@/features/contracts/api'
import { http } from '@/lib/http'

export interface Folder {
  uuid: string
  name: string
  expired: boolean
  /** arquivos anexados em todos os itens */
  attachments: number
}

export interface FolderFile {
  id: number
  name: string
  description: string | null
  expires_at: string | null
  attachments: number
}

const data = <T,>(r: { data: T }) => r.data

export const folderApi = {
  list: () => http<{ data: Folder[] }>('/hr/folders').then(data),
  get: (uuid: string) => http<{ data: Folder & { files: FolderFile[] } }>(`/hr/folders/${uuid}`).then(data),
  save: (name: string, uuid?: string) => http(uuid ? `/hr/folders/${uuid}` : '/hr/folders', { method: uuid ? 'PUT' : 'POST', body: { name } }),
  duplicate: (uuid: string) => http(`/hr/folders/${uuid}/duplicate`, { method: 'POST' }),
  remove: (uuid: string) => http<void>(`/hr/folders/${uuid}`, { method: 'DELETE' }),
  saveFile: (uuid: string, body: Record<string, unknown>, id?: number) => http(id ? `/hr/folders/${uuid}/files/${id}` : `/hr/folders/${uuid}/files`, { method: id ? 'PUT' : 'POST', body }),
  removeFile: (uuid: string, id: number) => http<void>(`/hr/folders/${uuid}/files/${id}`, { method: 'DELETE' }),
}

/** Baixa um a um os arquivos de todos os itens da pasta, pelos links temporários. */
export async function downloadFolder(uuid: string) {
  const folder = await folderApi.get(uuid)
  for (const file of folder.files.filter((f) => f.attachments > 0)) {
    for (const doc of await attachmentsApi.list('hr_folder_file', String(file.id))) {
      if (!doc.current_version) continue
      const { url } = await attachmentsApi.url(doc.uuid, doc.current_version.version_number)
      const link = document.createElement('a')
      link.href = url
      link.download = doc.current_version.original_name
      link.click()
    }
  }
}
