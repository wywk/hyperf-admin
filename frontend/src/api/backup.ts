import { downloadFile, http } from '@/api/http'

export interface BackupFile {
  name: string
  size: number
  created_at: string
}

export interface BackupCreated {
  name: string
  size: number
  tables: number
}

export function fetchBackups(): Promise<{ items: BackupFile[] }> {
  return http.get<{ items: BackupFile[] }>('/backups')
}

export function createBackup(): Promise<BackupCreated> {
  return http.post<BackupCreated>('/backups')
}

export function restoreBackup(name: string): Promise<{ tables: number }> {
  return http.post<{ tables: number }>(`/backups/${encodeURIComponent(name)}/restore`)
}

export function deleteBackup(name: string): Promise<null> {
  return http.delete<null>(`/backups/${encodeURIComponent(name)}`)
}

export async function downloadBackup(name: string): Promise<void> {
  const blob = await downloadFile(`/backups/${encodeURIComponent(name)}/download`)
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}
