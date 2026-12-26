import { useStudents } from '../../Context/useStudents'

export function useCourseData() {
  const { students, departments, courses, enrollments, loading, addStudent, addToCourse, removeFromCourse, importToCourse } = useStudents()

  function studentsOf(courseId) {
    return (enrollments[courseId] ?? [])
      .map(({ studentId, method }) => {
        const student = students.find((item) => item.id === studentId)
        return student ? { ...student, method } : null
      })
      .filter(Boolean)
  }

  const createInCourse = (courseId, values) => addStudent(values, courseId)

  return { courses, registry: students, departments, loading, studentsOf, createInCourse, addToCourse, removeFromCourse, importToCourse }
}
