import { apiDelete, apiGet, apiPatch, apiPost } from './apiClient'
import { toMinutes } from '../Utils/dates'

export const DAY_AR = {
  sat: 'السبت',
  sun: 'الأحد',
  mon: 'الاثنين',
  tue: 'الثلاثاء',
  wed: 'الأربعاء',
  thu: 'الخميس',
  fri: 'الجمعة',
}

export const DAY_KEY = {
  ...Object.fromEntries(Object.entries(DAY_AR).map(([key, label]) => [label, key])),
  'الإثنين': 'mon',
  'الاحد': 'sun',
  'الاربعاء': 'wed',
  sat: 'sat',
  sun: 'sun',
  mon: 'mon',
  tue: 'tue',
  wed: 'wed',
  thu: 'thu',
  fri: 'fri',
}

export const TYPE_AR = { lecture: 'محاضرة', section: 'سكشن', lab: 'معمل' }
export const TYPE_KEY = {
  ...Object.fromEntries(Object.entries(TYPE_AR).map(([key, label]) => [label, key])),
  lecture: 'lecture',
  section: 'section',
  lab: 'lab',
}

const splitMajors = (value) =>
  String(value ?? '')
    .split(/[،,]/)
    .map((item) => item.trim())
    .filter(Boolean)

const parseLevels = (value) => {
  if (Array.isArray(value)) return value.map(Number).filter((n) => n >= 1 && n <= 7)
  return String(value ?? '')
    .replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))
    .split(/[،,\s]+/)
    .map(Number)
    .filter((n) => Number.isFinite(n) && n >= 1 && n <= 7)
}

const normDay = (day) => (day === 'الإثنين' ? 'الاثنين' : day)

export function mapRuleToView(rule) {
  const levels = Array.isArray(rule.academic_levels) ? rule.academic_levels : []
  const departments = Array.isArray(rule.departments) ? rule.departments : []
  return {
    id: rule.id,
    offeringId: rule.offering_id,
    courseId: rule.offering?.course_id ?? '',
    termId: rule.offering?.term_id ?? '',
    roomId: rule.room_id,
    code: rule.offering?.course?.code ?? '',
    name: rule.offering?.course?.name ?? '',
    type: TYPE_AR[rule.type] ?? rule.type,
    typeKey: rule.type,
    instructor: rule.instructor?.name ?? '',
    day: DAY_AR[rule.weekday] ?? rule.weekday,
    weekday: rule.weekday,
    from: String(rule.start_time ?? '').slice(0, 5),
    to: String(rule.end_time ?? '').slice(0, 5),
    room: rule.room?.name ?? '',
    year: levels.join('، '),
    academicLevels: levels,
    majors: departments.map((d) => d.name),
    departmentIds: departments.map((d) => d.id),
    major: departments.map((d) => d.name).join('، '),
  }
}

export function findConflict(sessions, { day, from, to }, ignoreId = null) {
  const key = normDay(day)
  return (
    sessions.find(
      (session) =>
        session.id !== ignoreId &&
        normDay(session.day) === key &&
        toMinutes(from) < toMinutes(session.to) &&
        toMinutes(session.from) < toMinutes(to),
    ) ?? null
  )
}

export const fetchScheduleRules = () => apiGet('/schedule')
export const fetchHolidays = () => apiGet('/holidays')

// الإضافة والتعديل اليدوي بيروحوا مباشرة للباك بالأسماء اللي اتكتبت
// (مادة/كود/قاعة/تخصص)، والباك بينشئ الجديد منها وبيطبق الاسم/الكود
// على المادة. المسار القديم (CSV داخلي + استيراد، وحذف + إعادة استيراد
// عند التعديل) كان بيضيّع تعديل اسم المادة بصمت: الاستيراد بيلاقي
// المادة بالكود ويسيب اسمها القديم.
function slotPayload(values) {
  return {
    course_name: String(values.name ?? '').trim(),
    course_code: String(values.code ?? '').trim(),
    type: TYPE_KEY[values.type] ?? values.type ?? 'lecture',
    room_name: String(values.room ?? '').trim(),
    weekday: DAY_KEY[values.day] ?? values.day,
    start_time: String(values.from).slice(0, 5),
    end_time: String(values.to).slice(0, 5),
    academic_levels: parseLevels(values.year),
    department_names: splitMajors(values.major),
  }
}

export async function createScheduleSlot(values) {
  return apiPost('/schedule', slotPayload(values))
}

export async function updateScheduleSlot(id, values) {
  return apiPatch(`/schedule/${id}`, slotPayload(values))
}

export const deleteScheduleSlot = (id) => apiDelete(`/schedule/${id}`)

export const createHoliday = ({ from, to, reason }) =>
  apiPost('/holidays', {
    from_date: from,
    to_date: to,
    reason: reason?.trim() || null,
  })

export const deleteHoliday = (id) => apiDelete(`/holidays/${id}`)

export async function cancelSessionForRuleDate(scheduleRuleId, date) {
  const todayData = await apiGet(`/today?date=${encodeURIComponent(date)}`)
  const target = (todayData?.sessions ?? []).find((s) => s.schedule_id === scheduleRuleId)
  if (!target) {
    throw new Error('مفيش جلسة مجدولة في التاريخ ده (ممكن يكون إجازة أو خارج تواريخ الفصل).')
  }
  return apiPost(`/sessions/${target.id}/cancel`)
}
