import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { StudentsContext } from './studentsContext'
import { useTerms } from './useTerms'
import { useUser } from './useUser'
import { bumpStoreVersion, useStoreVersion } from '../Services/useStore'
import { fetchScheduleRules, mapRuleToView } from '../Services/scheduleService'
import {
  createStudent,
  deleteStudent,
  enrollStudentInCourse,
  fetchCourses,
  fetchCourseStudents,
  fetchDepartments,
  fetchStudents,
  importCourseStudentsFile,
  mapStudent,
  updateEnrollmentStatus,
  updateStudent,
} from '../Services/studentsService'
import { importStudentsFile } from '../Services/setupService'

export default function StudentsProvider({ children }) {
  const { user } = useUser()
  const { currentTerm } = useTerms()
  const version = useStoreVersion('students')
  const termId = currentTerm?.id ?? null

  const [students, setStudents] = useState([])
  const [departments, setDepartments] = useState([])
  const [courses, setCourses] = useState([])
  const [enrollments, setEnrollments] = useState({})
  const [loading, setLoading] = useState(false)
  // آخر تحميل بدأ هو اللي يطبق نتيجته؛ تحميل قديم رجع متأخر
  // (قبل حفظ مثلاً) ما يغطيش البيانات الجديدة
  const loadSeq = useRef(0)

  const loadStudentsData = useCallback(async () => {
    if (!user) {
      return { students: [], departments: [], courses: [], enrollments: {} }
    }
    const [studentsRes, deptsRes, coursesRes, rulesRes] = await Promise.all([
      fetchStudents(),
      fetchDepartments(),
      fetchCourses(),
      fetchScheduleRules(),
    ])

    const mappedStudents = (studentsRes?.data ?? []).map(mapStudent)
    const rules = (rulesRes?.data ?? []).map(mapRuleToView)
    const rawCourses = coursesRes?.data ?? []

    const mappedCourses = rawCourses.map((c) => ({
      id: c.offering_id,
      offeringId: c.offering_id,
      courseId: c.course_id,
      code: c.course_code ?? '',
      name: c.course_name ?? '',
      studentsCount: c.students_count ?? 0,
      bySpecialization: c.students_by_specialization ?? {},
      sessions: rules
        .filter((r) => r.offeringId === c.offering_id)
        .map((r) => ({
          id: r.id,
          type: r.type,
          instructor: r.instructor,
          day: r.day,
          from: r.from,
          to: r.to,
          room: r.room,
        })),
    }))

    // التسجيلات بتيجي مع رد /courses نفسه؛ الطلب المنفصل لكل مادة
    // (N طلب في الطابور) بقى احتياطي بس لو الباك أقدم وما بعتهاش
    const embedded = new Map(rawCourses.map((c) => [c.offering_id, c.enrollments]))
    const courseStudentsLists = await Promise.all(
      mappedCourses.map(async (c) => {
        const list = embedded.get(c.offeringId)
        if (Array.isArray(list)) return [c.offeringId, list]
        try {
          const res = await fetchCourseStudents(c.offeringId)
          return [c.offeringId, res?.data ?? []]
        } catch {
          return [c.offeringId, []]
        }
      }),
    )

    const enrollMap = {}
    courseStudentsLists.forEach(([offeringId, list]) => {
      enrollMap[offeringId] = list.map((item) => ({
        enrollmentId: item.enrollment_id,
        studentId: item.student_id,
        method: item.source ?? 'auto',
        status: item.status ?? 'confirmed',
      }))
    })

    return {
      students: mappedStudents,
      departments: deptsRes?.data ?? [],
      courses: mappedCourses,
      enrollments: enrollMap,
    }
  }, [user])

  const refresh = useCallback(async () => {
    const seq = ++loadSeq.current
    setLoading(true)
    try {
      const next = await loadStudentsData()
      if (seq !== loadSeq.current) return
      setStudents(next.students)
      setDepartments(next.departments)
      setCourses(next.courses)
      setEnrollments(next.enrollments)
    } finally {
      if (seq === loadSeq.current) setLoading(false)
    }
  }, [loadStudentsData])

  useEffect(() => {
    let alive = true
    const seq = ++loadSeq.current
    Promise.resolve()
      .then(() => {
        if (alive && user) setLoading(true)
        return loadStudentsData()
      })
      .then((next) => {
        if (!alive || seq !== loadSeq.current) return
        setStudents(next.students)
        setDepartments(next.departments)
        setCourses(next.courses)
        setEnrollments(next.enrollments)
      })
      .catch(() => {})
      .finally(() => {
        if (alive && seq === loadSeq.current) setLoading(false)
      })
    return () => { alive = false }
  }, [loadStudentsData, user, termId, version])

  const studentsOf = useCallback(() => students, [students])
  const coursesOf = useCallback(() => courses, [courses])

  const api = useMemo(
    () => ({
      students,
      departments,
      courses,
      enrollments,
      loading,
      refresh,
      studentsOf,
      coursesOf,
      addStudent: async (values, offeringId = null) => {
        await createStudent(values, departments, offeringId)
        await refresh()
      },
      updateStudent: async (id, values) => {
        await updateStudent(id, values, departments)
        await refresh()
      },
      removeStudent: async (id) => {
        await deleteStudent(id)
        await refresh()
      },
      addToCourse: async (offeringId, studentId) => {
        const student = students.find((s) => s.id === studentId)
        if (!student) throw new Error('الطالب مش موجود.')
        await enrollStudentInCourse(offeringId, student)
        await refresh()
      },
      removeFromCourse: async (offeringId, studentId) => {
        const entry = (enrollments[offeringId] ?? []).find((e) => e.studentId === studentId)
        if (!entry?.enrollmentId) throw new Error('التسجيل مش موجود.')
        await updateEnrollmentStatus(entry.enrollmentId, 'removed')
        await refresh()
      },
      importStudents: async (file, dryRun = false) => {
        const res = await importStudentsFile(file, dryRun)
        if (!dryRun) {
          await refresh()
          // الاستيراد ممكن ينشئ تخصصات جديدة يحتاجها الجدول
          bumpStoreVersion('schedule')
        }
        return res
      },
      importToCourse: async (offeringId, file, dryRun = false) => {
        const res = await importCourseStudentsFile(offeringId, file, dryRun)
        if (!dryRun) {
          await refresh()
        }
        return res
      },
    }),
    [students, departments, courses, enrollments, loading, refresh, studentsOf, coursesOf],
  )

  return <StudentsContext.Provider value={api}>{children}</StudentsContext.Provider>
}
