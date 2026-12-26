import { apiDownload, apiGet, apiPatch, apiPost, apiUpload } from './apiClient'

export const checkHealth = () => apiGet('/health', { skipToken: true })
export const getSetupStatus = () => apiGet('/setup/status')
export const setupOwner = (payload) => apiPost('/setup', payload)
export const getMe = () => apiGet('/me')
export const updateMe = (payload) => apiPatch('/me', payload)

export const downloadTemplate = (type) => {
  const filename = type === 'schedule' ? 'نموذج-استيراد-الجدول.xlsx' : 'نموذج-استيراد-الطلاب.xlsx'
  return apiDownload(`/imports/templates/${type}`, filename)
}

export const importScheduleFile = (file, dryRun = false) =>
  apiUpload('/schedule/import', file, dryRun ? { dry_run: 1 } : {})

export const importStudentsFile = (file, dryRun = false) =>
  apiUpload('/students/import', file, dryRun ? { dry_run: 1 } : {})
