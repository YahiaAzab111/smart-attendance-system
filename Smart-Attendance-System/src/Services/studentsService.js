import { apiDelete, apiGet, apiPatch, apiPost, apiUpload } from './apiClient'

const normText = (s) => String(s ?? '').trim().toLowerCase()

export const studentCode = (student) =>
  String(student?.university_id ?? student?.code ?? student?.universityCode ?? '').trim()

export function mapStudent(s) {
  return {
    id: s.id,
    code: s.university_id,
    university_id: s.university_id,
    name: s.name,
    email: s.email ?? '',
    year: s.academic_level ?? '',
    academic_level: s.academic_level ?? null,
    department_id: s.department_id ?? null,
    major: s.department?.name ?? 'عام',
    status: s.enrollment_status ?? 'active',
    photo_url: s.photo_url ?? null,
  }
}

export const fetchStudents = (q = '') =>
  apiGet(q ? `/students?q=${encodeURIComponent(q)}` : '/students')

export const fetchDepartments = () => apiGet('/departments')
export const fetchCourses = () => apiGet('/courses')
export const fetchCourseStudents = (offeringId) => apiGet(`/courses/${offeringId}/students`)

function findDepartmentId(majorName, departments = []) {
  const clean = normText(majorName)
  if (!clean || ['عام', 'كل', 'الكل'].includes(clean)) return null
  return departments.find((d) => normText(d.name) === clean)?.id ?? null
}

export async function createStudent(values, departments = [], offeringId = null) {
  const code = studentCode(values)
  const deptId = values.department_id ?? findDepartmentId(values.major, departments)
  // إنشاء مباشر دايمًا: القسم بالاسم لو جديد/عام، والتسجيل في المادة
  // بيحصل في نفس الطلب والمعاملة في الباك — مفيش CSV داخلي.
  const res = await apiPost('/students', {
    university_id: code,
    name: String(values.name ?? '').trim(),
    email: String(values.email ?? '').trim() || null,
    department_id: deptId,
    department_name: deptId ? null : String(values.major ?? '').trim() || null,
    offering_id: offeringId,
    academic_level: Number(values.year ?? values.academic_level) || null,
  })
  return res.data
}

export async function updateStudent(id, values, departments = []) {
  const code = studentCode(values)
  const deptId = values.department_id ?? findDepartmentId(values.major, departments)
  const payload = {
    name: String(values.name ?? '').trim(),
    email: String(values.email ?? '').trim() || null,
    academic_level: Number(values.year ?? values.academic_level) || null,
    // «عام» معناها تصفير القسم صراحة، مش سيب القديم
    department_id: deptId,
    department_name: deptId ? null : String(values.major ?? '').trim() || null,
  }
  if (code) payload.university_id = code
  return apiPatch(`/students/${id}`, payload)
}

export const deleteStudent = (id) => apiDelete(`/students/${id}`)

export const enrollStudentInCourse = (offeringId, student) =>
  apiPost(`/courses/${offeringId}/students`,
    student && typeof student === 'object'
      ? { student_id: student.id, university_id: studentCode(student) }
      : { university_id: String(student).trim() })

export const updateEnrollmentStatus = (enrollmentId, status) =>
  apiPatch(`/enrollments/${enrollmentId}`, { status })

export const importCourseStudentsFile = (offeringId, file, dryRun = false) =>
  apiUpload(`/courses/${offeringId}/students/import`, file, dryRun ? { dry_run: 1 } : {})
