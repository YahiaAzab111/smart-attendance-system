import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { ScheduleContext } from './scheduleContext'
import { useTerms } from './useTerms'
import { useUser } from './useUser'
import { bumpStoreVersion, useStoreVersion } from '../Services/useStore'
import { apiGet } from '../Services/apiClient'
import {
  cancelSessionForRuleDate,
  createHoliday,
  createScheduleSlot,
  deleteHoliday,
  deleteScheduleSlot,
  fetchHolidays,
  fetchScheduleRules,
  mapRuleToView,
  updateScheduleSlot,
} from '../Services/scheduleService'
import { fetchDepartments } from '../Services/studentsService'
import { importScheduleFile } from '../Services/setupService'

const EMPTY = { sessions: [], holidays: [], cancelled: [] }

export default function ScheduleProvider({ children }) {
  const { user } = useUser()
  const { currentTerm } = useTerms()
  const version = useStoreVersion('schedule')
  const termId = currentTerm?.id ?? null

  const [allRules, setAllRules] = useState([])
  const [holidays, setHolidays] = useState([])
  const [cancelled, setCancelled] = useState([])
  const [departments, setDepartments] = useState([])
  const [loading, setLoading] = useState(false)
  // آخر تحميل بدأ هو اللي يطبق نتيجته؛ تحميل قديم رجع متأخر
  // (قبل حفظ مثلاً) ما يغطيش البيانات الجديدة
  const loadSeq = useRef(0)

  const loadScheduleData = useCallback(async () => {
    if (!user) {
      return { rules: [], depts: [], holidays: [], cancelled: [] }
    }
    const [rulesRes, holidaysRes, deptsRes, sessionsRes] = await Promise.all([
      fetchScheduleRules(),
      fetchHolidays(),
      fetchDepartments(),
      apiGet('/sessions?per_page=100&status=cancelled'),
    ])
    return {
      rules: (rulesRes?.data ?? []).map(mapRuleToView),
      depts: deptsRes?.data ?? [],
      holidays: (holidaysRes?.data ?? []).map((h) => ({
        id: h.id,
        from: h.from_date,
        to: h.to_date,
        reason: h.reason ?? '',
      })),
      cancelled: (sessionsRes?.data ?? [])
        .map((s) => ({
          id: s.id,
          sessionId: s.schedule_id,
          date: s.date,
          reason: '',
        })),
    }
  }, [user])

  const refresh = useCallback(async () => {
    const seq = ++loadSeq.current
    setLoading(true)
    try {
      const next = await loadScheduleData()
      if (seq !== loadSeq.current) return
      setAllRules(next.rules)
      setDepartments(next.depts)
      setHolidays(next.holidays)
      setCancelled(next.cancelled)
    } finally {
      if (seq === loadSeq.current) setLoading(false)
    }
  }, [loadScheduleData])

  useEffect(() => {
    let alive = true
    const seq = ++loadSeq.current
    Promise.resolve()
      .then(() => {
        if (alive && user) setLoading(true)
        return loadScheduleData()
      })
      .then((next) => {
        if (!alive || seq !== loadSeq.current) return
        setAllRules(next.rules)
        setDepartments(next.depts)
        setHolidays(next.holidays)
        setCancelled(next.cancelled)
      })
      .catch(() => {})
      .finally(() => {
        if (alive && seq === loadSeq.current) setLoading(false)
      })
    return () => { alive = false }
  }, [loadScheduleData, user, termId, version])

  const scheduleOf = useCallback(
    (id) => {
      if (!id) return EMPTY
      const sessions = allRules.filter((r) => !r.termId || r.termId === id)
      const ids = new Set(sessions.map((s) => s.id))
      return {
        sessions,
        holidays,
        cancelled: cancelled.filter((c) => ids.has(c.sessionId)),
      }
    },
    [allRules, holidays, cancelled],
  )

  const data = useMemo(() => scheduleOf(termId), [scheduleOf, termId])

  const api = useMemo(
    () => ({
      data,
      loading,
      error: null,
      refresh,
      reset: async () => {
        await refresh()
      },
      scheduleOf,
      importSchedule: async (file, dryRun = false) => {
        const res = await importScheduleFile(file, dryRun)
        if (!dryRun) {
          await refresh()
          bumpStoreVersion('students')
        }
        return res
      },
      clearSchedule: async (id = termId) => {
        const targets = allRules.filter((r) => !id || r.termId === id)
        for (const rule of targets) {
          await deleteScheduleSlot(rule.id)
        }
        await refresh()
        bumpStoreVersion('students')
      },
      addSession: async (values) => {
        await createScheduleSlot(values, allRules, departments)
        await refresh()
        bumpStoreVersion('students')
      },
      updateSession: async (id, values) => {
        await updateScheduleSlot(id, values, allRules, departments)
        await refresh()
        bumpStoreVersion('students')
      },
      removeSession: async (id) => {
        await deleteScheduleSlot(id)
        await refresh()
        bumpStoreVersion('students')
      },
      addHoliday: async (holiday) => {
        await createHoliday(holiday)
        await refresh()
        bumpStoreVersion('students')
      },
      removeHoliday: async (id) => {
        await deleteHoliday(id)
        await refresh()
        bumpStoreVersion('students')
      },
      cancelSession: async ({ sessionId, date }) => {
        await cancelSessionForRuleDate(sessionId, date)
        await refresh()
        bumpStoreVersion('students')
      },
    }),
    [data, loading, refresh, scheduleOf, termId, allRules, departments],
  )

  return <ScheduleContext.Provider value={api}>{children}</ScheduleContext.Provider>
}
