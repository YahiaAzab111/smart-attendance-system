// اشتقاق بيانات الرسومات من الـAPI الحالي من غير أي تعديل باك إند:
// - قائمة الجلسات: GET /sessions (فيها التاريخ والحالة والمادة والترم)
// - عدّادات كل جلسة مغلقة: GET /sessions/{id} (counters)
// - سجلات الطلاب في جلسة: GET /sessions/{id}/records (لمنحنى الطالب وخريطة الطلاب)
// الأسبوع بيبدأ السبت زي باقي البرنامج (weekSaturdayOf في sessionService).
import { apiGet } from '../Services/apiClient'

const MAX_SESSION_PAGES = 5 // 5 × 100 = 500 جلسة كحد أقصى للمسح
const MAX_CLOSED_WITH_COUNTERS = 160 // أحدث 160 جلسة مغلقة بس، عشان ما نغرقش السيرفر المحلي
export const MAX_WEEKS = 18

const countersCache = new Map() // sessionId -> counters
const recordsCache = new Map() // sessionId -> records[]

const pad = (n) => String(n).padStart(2, '0')
export const toISODate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`

// سبت بداية أسبوع التاريخ ده (YYYY-MM-DD)
export function weekStartOf(dateStr) {
  const d = new Date(`${dateStr}T00:00:00`)
  if (Number.isNaN(d.getTime())) return dateStr
  d.setDate(d.getDate() - ((d.getDay() + 1) % 7))
  return toISODate(d)
}

export function weekLabel(weekStart) {
  const d = new Date(`${weekStart}T00:00:00`)
  if (Number.isNaN(d.getTime())) return weekStart
  return d.toLocaleDateString('ar-EG-u-nu-latn', { day: 'numeric', month: 'short' })
}

export function dateLabel(dateStr) {
  const d = new Date(`${dateStr}T00:00:00`)
  if (Number.isNaN(d.getTime())) return dateStr
  return d.toLocaleDateString('ar-EG-u-nu-latn', { weekday: 'short', day: 'numeric', month: 'short' })
}

// تنفيذ مهام بحد تزامن، عشان طلبات العدّادات ما تطلعش كلها مرة واحدة
async function mapLimited(items, limit, fn) {
  const out = new Array(items.length)
  let next = 0
  async function worker() {
    while (next < items.length) {
      const i = next
      next += 1
      out[i] = await fn(items[i], i)
    }
  }
  await Promise.all(Array.from({ length: Math.min(limit, items.length) }, worker))
  return out
}

// كل الجلسات المغلقة في الترم الحالي (الأحدث أولاً من الـAPI، بنرجعها مرتبة زمنيًا)
export async function fetchClosedSessions(termId) {
  const all = []
  for (let page = 1; page <= MAX_SESSION_PAGES; page += 1) {
    const res = await apiGet(`/sessions?per_page=100&status=closed&page=${page}`)
    const rows = res?.data ?? []
    all.push(...rows)
    if (page >= (res?.last_page ?? 1) || rows.length === 0) break
  }
  const closed = all
    .filter((s) => s.status === 'closed' && s.date)
    .filter((s) => !termId || !s.schedule?.offering?.term_id || s.schedule.offering.term_id === termId)
    .map((s) => ({
      id: s.id,
      date: s.date,
      week: weekStartOf(s.date),
      courseId: s.schedule?.offering?.course_id ?? s.schedule?.offering?.course?.id ?? '',
      courseName: s.schedule?.offering?.course?.name ?? 'مادة',
      offeringId: s.schedule?.offering?.id ?? '',
      counters: s.counters ?? null,
    }))
    .sort((a, b) => (a.date < b.date ? -1 : a.date > b.date ? 1 : 0))
  const truncated = closed.length > MAX_CLOSED_WITH_COUNTERS
  return { sessions: truncated ? closed.slice(-MAX_CLOSED_WITH_COUNTERS) : closed, truncated }
}

export async function fetchCounters(sessions) {
  return mapLimited(sessions, 8, async (s) => {
    // العدّادات بتيجي مع قائمة الجلسات نفسها دلوقتي؛ الطلب المنفصل
    // احتياطي بس لو الرد ما فيهاش (باك أقدم)
    if (s.counters) return s
    if (!countersCache.has(s.id)) {
      try {
        const detail = await apiGet(`/sessions/${s.id}`)
        countersCache.set(s.id, detail?.counters ?? null)
      } catch {
        countersCache.set(s.id, null)
      }
    }
    return { ...s, counters: countersCache.get(s.id) }
  })
}

export async function fetchRecords(sessionId) {
  if (recordsCache.has(sessionId)) return recordsCache.get(sessionId)
  let rows = []
  try {
    const first = await apiGet(`/sessions/${sessionId}/records?per_page=100`)
    rows = first?.data ?? []
    const lastPage = first?.last_page ?? 1
    if (lastPage > 1) {
      const rest = await Promise.all(
        Array.from({ length: lastPage - 1 }, (_, i) =>
          apiGet(`/sessions/${sessionId}/records?per_page=100&page=${i + 2}`)),
      )
      rest.forEach((p) => { rows = rows.concat(p?.data ?? []) })
    }
  } catch {
    rows = []
  }
  const mapped = rows.map((r) => ({
    studentId: r.student_id,
    name: r.student?.name ?? '',
    status: r.status,
  }))
  recordsCache.set(sessionId, mapped)
  return mapped
}

// تجميع أسبوعي لكل مادة: [{ id, name, byWeek: Map(week -> {present,late,absent,sessions}) }]
// + قائمة الأسابيع مرتبة (آخر MAX_WEEKS أسبوع فيه بيانات)
export function buildWeeklyByCourse(sessionsWithCounters) {
  const weekSet = new Set()
  const courses = new Map()
  sessionsWithCounters.forEach((s) => {
    const c = s.counters
    if (!c) return
    const decided = (c.present ?? 0) + (c.late ?? 0) + (c.absent ?? 0)
    if (decided === 0) return // جلسة مغلقة فاضية: ما تدخلش النسب (زي تقرير المادة)
    weekSet.add(s.week)
    if (!courses.has(s.courseId)) {
      courses.set(s.courseId, { id: s.courseId, name: s.courseName, byWeek: new Map() })
    }
    const course = courses.get(s.courseId)
    const cell = course.byWeek.get(s.week) ?? { present: 0, late: 0, absent: 0, sessions: 0 }
    cell.present += c.present ?? 0
    cell.late += c.late ?? 0
    cell.absent += c.absent ?? 0
    cell.sessions += 1
    course.byWeek.set(s.week, cell)
  })
  const weeks = [...weekSet].sort().slice(-MAX_WEEKS)
  return { weeks, courses: [...courses.values()] }
}

export const attendancePct = (cell) => {
  if (!cell) return null
  const decided = cell.present + cell.late + cell.absent
  return decided ? Math.round(((cell.present + cell.late) / decided) * 100) : null
}

export const absencePct = (cell) => {
  if (!cell) return null
  const decided = cell.present + cell.late + cell.absent
  return decided ? Math.round((cell.absent / decided) * 100) : null
}
