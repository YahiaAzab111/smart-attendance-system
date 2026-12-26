import { apiDownload, apiUpload } from './apiClient'

export const exportBackupFile = () =>
  apiDownload('/backup/export', `نسخة-احتياطية-نظام-الحضور-${new Date().toISOString().slice(0, 10)}.sqlite`)

export const importBackupFile = (file) => apiUpload('/backup/import', file)
