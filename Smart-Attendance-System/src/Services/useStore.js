import { useSyncExternalStore } from 'react'

// نسخ منفصلة لكل نطاق: تعديل في الجدول يعيد تحميل بيانات الطلاب/المواد
// بس، والعكس، بدل ما كل تعديل يعيد تحميل كل حاجة مرتين (مرة refresh
// صريح في نفس الـprovider ومرة من bump عام).
const versions = { all: 0, students: 0, schedule: 0 }
const listeners = new Set()

export function bumpStoreVersion(scope = 'all') {
  if (scope in versions) versions[scope] += 1
  else versions.all += 1
  listeners.forEach((l) => l())
}

export function useStoreVersion(scope = 'all') {
  return useSyncExternalStore(
    (l) => {
      listeners.add(l)
      return () => listeners.delete(l)
    },
    () => versions.all + (versions[scope] ?? 0),
    () => versions.all + (versions[scope] ?? 0),
  )
}

export function useHealth() {
  return []
}
