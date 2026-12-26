import { useEffect, useState } from 'react'
import Button from '../../Components/common/Button/Button'
import ConfirmDialog from '../../Components/common/ConfirmDialog/ConfirmDialog'
import DataTable from '../../Components/common/DataTable/DataTable'
import PageHeader from '../../Components/common/PageHeader/PageHeader'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import Pagination from '../../Components/common/Pagination/Pagination'
import SearchInput from '../../Components/common/SearchInput/SearchInput'
import StatusBadge from '../../Components/common/StatusBadge/StatusBadge'
import { useTerms } from '../../Context/useTerms'
import { useToast } from '../../Components/Toast'
import { getCourseReport } from '../../Services/sessionService'
import { termLabel } from '../../Utils/terms'
import AddStudentModal from './AddStudentModal'
import CourseList from './CourseList'
import CourseSchedule from './CourseSchedule'
import ImportStudentsModal from './ImportStudentsModal'
import { toEnglishDigits } from './importStudents'
import { useCourseData } from './useCourseData'
import './Courses.css'

const PAGE_SIZE = 5

const COLUMNS = [
  {
    key: 'name',
    header: 'الطالب',
    render: (s) => (
      <span className="subjects-page__student">
        <span className="subjects-page__initial" aria-hidden="true">{s.name[0]}</span>
        {s.name}
      </span>
    ),
  },
  { key: 'code', header: 'الكود الجامعي' },
  { key: 'year', header: 'الفرقة' },
  { key: 'major', header: 'التخصص' },
  {
    key: 'method',
    header: 'طريقة الإضافة',
    render: (s) => s.method === 'manual'
      ? <StatusBadge status="scheduled" label="يدوي" />
      : <StatusBadge status="pending" label="تلقائي" />,
  },
]

export default function Courses() {
  const { courses, registry, departments, loading: coursesLoading, studentsOf, addToCourse, createInCourse, removeFromCourse, importToCourse } = useCourseData()
  const { currentTerm } = useTerms()

  const [selectedId, setSelectedId] = useState(null)
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [dialog, setDialog] = useState(null)
  const [removing, setRemoving] = useState(null)
  const [busy, setBusy] = useState(false)
  const [courseSearch, setCourseSearch] = useState('')
  const [courseFilter, setCourseFilter] = useState('all')
  const [courseStats, setCourseStats] = useState({})
  const toast = useToast()

  // نسبة حضور كل مادة من تقريرها الحالي (جلسات مغلقة بس)
  useEffect(() => {
    let alive = true
    Promise.allSettled(courses.map((c) => getCourseReport(c.offeringId)))
      .then((results) => {
        if (!alive) return
        const map = {}
        results.forEach((res, i) => {
          if (res.status !== 'fulfilled') return
          const summary = res.value?.summary ?? {}
          map[courses[i].id] = {
            avg: summary.average_attendance ?? 0,
            sessions: summary.total_sessions ?? 0,
            // غياب فعلي بس، ملخص الباك إند بيعدّ اللي مالهمش سجل كمان
            below75: (res.value?.data ?? []).filter(
              (r) => r.absent_count > 0 && (r.attendance_percentage ?? 0) < 75,
            ).length,
          }
        })
        setCourseStats(map)
      })
    return () => { alive = false }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [courses.map((c) => c.id).join('|')])

  const activeId = courses.some((c) => c.id === selectedId) ? selectedId : courses[0]?.id
  const course = courses.find((c) => c.id === activeId)
  const students = activeId ? studentsOf(activeId) : []
  const query = toEnglishDigits(search.trim()).toLowerCase()
  const matches = students.filter((s) => s.name.toLowerCase().includes(query) || s.code.toLowerCase().includes(query))
  const totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE))
  const currentPage = Math.min(page, totalPages)
  const visible = matches.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE)

  const majorCounts = {}
  students.forEach((s) => { majorCounts[s.major] = (majorCounts[s.major] ?? 0) + 1 })

  const courseQuery = toEnglishDigits(courseSearch.trim()).toLowerCase()
  const visibleCourses = courses.filter((c) => {
    if (courseQuery && !c.name.toLowerCase().includes(courseQuery) && !String(c.code ?? '').toLowerCase().includes(courseQuery)) return false
    if (courseFilter === 'has-students') return studentsOf(c.id).length > 0
    if (courseFilter === 'no-students') return studentsOf(c.id).length === 0
    if (courseFilter === 'danger') {
      const st = courseStats[c.id]
      return Boolean(st?.sessions > 0 && st.avg < 75)
    }
    return true
  })

  function changeSearch(value) {
    setSearch(value)
    setPage(1)
  }

  function selectCourse(id) {
    setSelectedId(id)
    changeSearch('')
  }

  async function handleRemove() {
    if (!removing || !activeId || busy) return
    setBusy(true)
    try {
      await removeFromCourse(activeId, removing.id)
      toast.success(`اتشال ${removing.name} من ${course.name}`)
      setRemoving(null)
    } catch (err) {
      toast.error(err?.message || 'تعذر إزالة الطالب من المادة.')
    } finally {
      setBusy(false)
    }
  }

  if (!course && coursesLoading) return <LoadingState message="بنجيب المواد وطلابها…" />
  if (!course) return <PageHeader title="المواد وطلابها" description="مفيش مواد في الترم ده لسه — ارفع جدولك من الإعداد أو صفحة الجدول" />

  return (
    <div className="subjects-page">
      <PageHeader title="المواد وطلابها" description="الطلاب بيتضافوا للمادة تلقائي حسب الفرقة والتخصص" />

      <div className="dyn3-toolbar">
        <div className="dyn-search dyn3-search">
          <i className="bi bi-search" aria-hidden="true" />
          <input
            className="form-control"
            type="search"
            value={courseSearch}
            onChange={(e) => setCourseSearch(e.target.value)}
            placeholder="ابحث عن مادة بالاسم أو الكود"
            aria-label="ابحث عن مادة بالاسم أو الكود"
          />
        </div>
        <div className="dyn-filter-chips" role="group" aria-label="تصفية المواد">
          {[['all', 'كل المواد'], ['has-students', 'فيها طلاب'], ['no-students', 'من غير طلاب'], ['danger', 'حضورها خطر']].map(([key, label]) => (
            <button
              key={key}
              type="button"
              className={`dyn-chip${courseFilter === key ? ' dyn-chip-active' : ''}`}
              aria-pressed={courseFilter === key}
              onClick={() => setCourseFilter(key)}
            >
              {label}
            </button>
          ))}
        </div>
        <span className="dyn3-count">{visibleCourses.length} من {courses.length} مادة</span>
      </div>

      <div className="subjects-page__layout">
        <CourseList
          courses={visibleCourses}
          selectedId={activeId}
          countOf={(id) => studentsOf(id).length}
          statsOf={(id) => courseStats[id] ?? null}
          onSelect={selectCourse}
          note={`مواد ${currentTerm ? termLabel(currentTerm) : 'الترم الحالي'}، بتتضاف من الجدول`}
        />

        <section key={course.id} className="subjects-page__card subjects-page__panel dyn3-fade">
          <div className="subjects-page__panel-head">
            <div>
              <h2 className="subjects-page__title">{course.name}</h2>
              <div className="subjects-page__majors">
                {Object.entries(majorCounts).map(([major, count]) => (
                  <span key={major} className={`subjects-page__major${major === 'رياضيات' ? ' subjects-page__major--math' : ''}`}>
                    {major} {count}
                  </span>
                ))}
              </div>
            </div>
            <div className="subjects-page__actions">
              <Button onClick={() => setDialog('import')}>استيراد شيت الطلاب</Button>
              <Button variant="outline" onClick={() => setDialog('add')}>إضافة طالب للمادة</Button>
            </div>
          </div>

          <CourseSchedule key={course.id} course={course} />

          <SearchInput
            value={search}
            onChange={(e) => changeSearch(e.target.value)}
            onClear={() => changeSearch('')}
            placeholder="ابحث بالاسم أو الكود الجامعي"
          />

          <DataTable
            caption={`طلاب ${course.name}`}
            columns={COLUMNS}
            data={visible}
            emptyMessage={students.length ? 'مفيش نتايج للبحث ده' : 'مفيش طلاب في المادة دي لسه'}
            actionsHeader="إزالة من المادة"
            rowActions={(s) => (
              <Button variant="danger" size="small" onClick={() => setRemoving(s)} aria-label={`إزالة ${s.name} من المادة`}>
                إزالة من المادة
              </Button>
            )}
          />
        </section>
      </div>

      <footer className="subjects-page__footer">
        <p className="subjects-page__info">
          <i className="bi bi-info-circle-fill" aria-hidden="true" />
          الطالب اللي بيتشال من المادة حضوره السابق محفوظ في السجلات.
        </p>
        <span className="subjects-page__count">{visible.length} من {matches.length} طالب</span>
        <Pagination page={currentPage} totalPages={totalPages} onChange={setPage} label="صفحات طلاب المادة" />
      </footer>

      {dialog === 'add' && (
        <AddStudentModal
          courseName={course.name}
          students={registry}
          departments={departments}
          enrolled={students}
          onAdd={async (id) => {
            await addToCourse(activeId, id)
            changeSearch('')
            toast.success(`اتضاف الطالب لمادة ${course.name}`)
            setDialog(null)
          }}
          onCreate={async (values) => {
            await createInCourse(activeId, values)
            changeSearch('')
            toast.success(`اتعمل الطالب واتضاف لمادة ${course.name}`)
            setDialog(null)
          }}
          onClose={() => setDialog(null)}
        />
      )}

      {dialog === 'import' && (
        <ImportStudentsModal
          courseName={course.name}
          onCheck={(file) => importToCourse(activeId, file, true)}
          onImport={async (file) => {
            try {
              await importToCourse(activeId, file, false)
            } catch (err) {
              toast.error(err?.message || 'تعذر استيراد شيت الطلاب.')
              throw err
            }
            toast.success(`اتستورد شيت الطلاب لمادة ${course.name}`)
            changeSearch('')
            setDialog(null)
          }}
          onClose={() => setDialog(null)}
        />
      )}

      <ConfirmDialog
        open={removing !== null}
        title="إزالة من المادة"
        message={`متأكد إنك عايز تشيل ${removing?.name ?? ''} من ${course.name}؟`}
        confirmLabel="إزالة"
        onConfirm={handleRemove}
        onCancel={() => setRemoving(null)}
      />
    </div>
  )
}
