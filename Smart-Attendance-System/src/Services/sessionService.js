import { apiDownload, apiGet, apiPatch, apiPost } from './apiClient'
import { DAY_AR, TYPE_AR } from './scheduleService'

export const DAY_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat']
export const WEEK_ORDER = ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri']
export const DAY_LABEL = DAY_AR
export const TYPE_LABEL = TYPE_AR

const pad = (n) => String(n).padStart(2, '0')
export const toISODate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
export const toMinutes = (hhmm) => {
  const [h, m] = String(hhmm ?? '0:0').split(':').map(Number)
  return h * 60 + m
}

function mapSessionItem(s, countersOverride = null) {
  const schedule = s.schedule ?? {}
  const offering = schedule.offering ?? {}
  const course = offering.course ?? {}
  const room = schedule.room ?? {}
  const levels = Array.isArray(schedule.academic_levels) ? schedule.academic_levels : []
  const depts = Array.isArray(schedule.departments) ? schedule.departments : []

  return {
    id: s.id,
    scheduleId: s.schedule_id,
    courseId: offering.course_id ?? course.id ?? '',
    offeringId: offering.id ?? '',
    termId: offering.term_id ?? '',
    courseName: course.name ?? '',
    courseCode: course.code ?? '',
    type: schedule.type ?? 'lecture',
    year: levels.join('، '),
    academicLevels: levels,
    majors: depts.map((d) => d.name),
    room: room.name ?? '',
    from: String(schedule.start_time ?? '').slice(0, 5),
    to: String(schedule.end_time ?? '').slice(0, 5),
    date: s.date,
    status: s.status ?? 'scheduled',
    lateAfterMinutes: s.late_after_minutes ?? 15,
    startedAt: s.opened_at ?? null,
    closedAt: s.closed_at ?? null,
    counts: countersOverride ?? s.counters ?? { total: 0, present: 0, late: 0, absent: 0, pending: 0 },
  }
}

function mapWeekSlot(slot, date) {
  const offering = slot.offering ?? {}
  const course = offering.course ?? {}
  const room = slot.room ?? {}
  const levels = Array.isArray(slot.academic_levels) ? slot.academic_levels : []
  const depts = Array.isArray(slot.departments) ? slot.departments : []

  return {
    id: `${slot.id}_${date}`,
    scheduleId: slot.id,
    courseName: course.name ?? '',
    courseCode: course.code ?? '',
    type: slot.type ?? 'lecture',
    year: levels.join('، '),
    majors: depts.map((d) => d.name),
    room: room.name ?? '',
    from: String(slot.start_time ?? '').slice(0, 5),
    to: String(slot.end_time ?? '').slice(0, 5),
    date,
  }
}

function weekSaturdayOf(dateStr) {
  const d = new Date(dateStr + 'T00:00:00')
  d.setDate(d.getDate() - ((d.getDay() + 1) % 7))
  return toISODate(d)
}

export async function getDashboard(term, todayOverride, nowOverride) {
  const now = nowOverride instanceof Date ? nowOverride : new Date()
  const today = /^\d{4}-\d{2}-\d{2}$/.test(todayOverride ?? '') ? todayOverride : toISODate(now)
  const weekStart = weekSaturdayOf(today)

  const [todayRes, weekRes, holidaysRes, sessionsRes] = await Promise.all([
    apiGet(`/today?date=${encodeURIComponent(today)}`),
    apiGet(`/week?start=${encodeURIComponent(weekStart)}`),
    apiGet('/holidays'),
    apiGet('/sessions?per_page=100&status=open'),
  ])

  const holidays = holidaysRes?.data ?? []
  const holidayOn = (d) => holidays.find((h) => h.from_date <= d && d <= h.to_date) ?? null

  const rawTodaySessions = (todayRes?.sessions ?? []).filter(
    (s) => !term || !s.schedule?.offering?.term_id || s.schedule.offering.term_id === term.id,
  )

  const openRaw = rawTodaySessions.find((s) => s.status === 'open') ?? null
  // العدّادات بتيجي مع رد /today نفسه، فمفيش طلب تفاصيل إضافي
  const openSession = openRaw ? mapSessionItem(openRaw) : null

  const todaySessions = rawTodaySessions.map((s) =>
    openSession && s.id === openSession.id ? openSession : mapSessionItem(s),
  )

  const allSessions = sessionsRes?.data ?? []
  const staleOpen = allSessions
    .filter((s) => s.status === 'open' && s.date !== today)
    .filter((s) => !term || !s.schedule?.offering?.term_id || s.schedule.offering.term_id === term.id)
    .map((s) => ({
      id: s.id,
      date: s.date,
      courseName: s.schedule?.offering?.course?.name ?? '',
    }))

  const week = (weekRes?.days ?? []).map((d) => ({
    key: d.weekday,
    label: DAY_LABEL[d.weekday] ?? d.weekday_arabic ?? d.weekday,
    date: d.date,
    holiday: holidayOn(d.date),
    sessions: (d.slots ?? []).map((slot) => mapWeekSlot(slot, d.date)),
  }))

  return {
    today,
    nowMinutes: now.getHours() * 60 + now.getMinutes(),
    holiday: holidayOn(today) ?? (todayRes?.is_holiday ? { reason: 'إجازة رسمية' } : null),
    week,
    todaySessions,
    openSession,
    staleOpen,
  }
}

// جلسات النهارده بس بطلب واحد (لصفحة أخد الحضور والسايدبار) بدل
// بيانات الداشبورد كاملة (4 طلبات) عشان معلومة واحدة
export async function getTodaySessions(term) {
  const today = toISODate(new Date())
  const res = await apiGet(`/today?date=${encodeURIComponent(today)}`)
  const sessions = (res?.sessions ?? [])
    .filter((s) => !term || !s.schedule?.offering?.term_id || s.schedule.offering.term_id === term.id)
    .map((s) => mapSessionItem(s))
  return {
    todaySessions: sessions,
    openSession: sessions.find((s) => s.status === 'open') ?? null,
  }
}

export function pickAttendanceSession({ openSession, todaySessions, nowMinutes }) {
  if (nowMinutes == null) {
    const now = new Date()
    nowMinutes = now.getHours() * 60 + now.getMinutes()
  }
  if (openSession) return openSession
  const today = (todaySessions ?? []).filter((s) => s.status !== 'cancelled')
  if (!today.length) return null
  const notClosed = today.find((s) => s.status !== 'closed' && toMinutes(s.to) > nowMinutes)
  if (notClosed) return notClosed
  return [...today].sort((a, b) => toMinutes(b.from) - toMinutes(a.from))[0]
}

export const getSessionsPage = (page = 1, perPage = 50, courseId = '') => {
  const params = new URLSearchParams({ page: String(page), per_page: String(perPage) })
  if (courseId) params.set('course_id', courseId)
  return apiGet(`/sessions?${params.toString()}`)
}

export async function getSessionView(id) {
  const [detail, recordsPage, recentRes] = await Promise.all([
    apiGet(`/sessions/${id}`),
    apiGet(`/sessions/${id}/records?per_page=100`),
    apiGet(`/sessions/${id}/recent-scans`),
  ])
  const session = detail.session
  let allRecords = recordsPage?.data ?? []
  const lastPage = recordsPage?.last_page ?? 1
  if (lastPage > 1) {
    const rest = await Promise.all(
      Array.from({ length: lastPage - 1 }, (_, i) => apiGet(`/sessions/${id}/records?per_page=100&page=${i + 2}`)),
    )
    rest.forEach((p) => {
      allRecords = allRecords.concat(p?.data ?? [])
    })
  }
  return {
    session: mapSessionItem(session, detail.counters),
    rawSession: session,
    counters: detail.counters,
    records: allRecords,
    recentScans: recentRes?.data ?? [],
  }
}

export const startSession = (id, lateAfterMinutes = 15) =>
  apiPost(`/sessions/${id}/open`, { late_after_minutes: Number(lateAfterMinutes) || 0 })

export const scanStudent = (id, code) =>
  apiPost(`/sessions/${id}/scan`, { code: String(code ?? '').trim() })

export const closeSession = (id) => apiPost(`/sessions/${id}/close`)

export const updateAttendanceRecord = (recordId, { status, excuse_note }) =>
  apiPatch(`/records/${recordId}`, {
    status,
    excuse_note: status === 'absent' ? (excuse_note?.trim() || null) : null,
  })

export const exportSessionExcel = (id, date = '') =>
  apiDownload(`/sessions/${id}/export`, `كشف-حضور-${date || id}.xlsx`)

export const getCourseReport = (offeringId) => apiGet(`/courses/${offeringId}/report`)

export const exportCourseReport = (offeringId, name = '') =>
  apiDownload(`/courses/${offeringId}/report/export`, `تقرير-حضور-${name || offeringId}.xlsx`)

export const getAuditLogs = (page = 1, perPage = 25) =>
  apiGet(`/audit-logs?page=${page}&per_page=${perPage}`)
