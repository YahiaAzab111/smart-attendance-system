import { useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import PageTitle from '../../Components/PageTitle'
import Button from '../../Components/common/Button/Button'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import { AbsenceHeatmap, StudentCurve } from '../../Components/Charts'
import { useStudents } from '../../Context/useStudents'
import { useTerms } from '../../Context/useTerms'
import { exportCourseReport, getAuditLogs, getCourseReport } from '../../Services/sessionService'
import { fmtDateTime } from '../../Utils/time12.jsx'

const AUDIT_ACTION_LABELS = {
  close_session: 'إغلاق جلسة',
  cancel_session: 'إلغاء جلسة',
  open_session: 'فتح جلسة',
  update_attendance_record: 'تعديل سجل حضور',
  create_session: 'إنشاء جلسة',
  delete_session: 'حذف جلسة',
}

const AUDIT_STATUS_LABELS = {
  scheduled: 'مجدولة',
  open: 'مفتوحة',
  closed: 'مغلقة',
  cancelled: 'ملغاة',
  pending: 'قيد الانتظار',
  present: 'حاضر',
  late: 'متأخر',
  absent: 'غائب',
}

const auditActionLabel = (action) => AUDIT_ACTION_LABELS[action] ?? action ?? '—'
const auditStatusLabel = (status) => (status ? (AUDIT_STATUS_LABELS[status] ?? status) : '—')

// عدّاد بيتحرك لقيمته بدل ما يقفز فجأة
function AnimatedNumber({ value, suffix = '' }) {
  const [shown, setShown] = useState(0)
  const [reduced] = useState(
    () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false,
  )
  const fromRef = useRef(0)
  useEffect(() => {
    if (reduced) return undefined
    const from = fromRef.current
    const start = performance.now()
    const duration = 650
    let raf
    const tick = (t) => {
      const k = Math.min(1, (t - start) / duration)
      const eased = 1 - (1 - k) ** 3
      const current = Math.round(from + (value - from) * eased)
      setShown(current)
      fromRef.current = current
      if (k < 1) raf = requestAnimationFrame(tick)
    }
    raf = requestAnimationFrame(tick)
    return () => cancelAnimationFrame(raf)
  }, [value, reduced])
  return <>{reduced ? value : shown}{suffix}</>
}

const rateTone = (rate, sessions) => (!sessions ? 'none' : rate >= 85 ? 'safe' : rate >= 75 ? 'watch' : 'danger')
const RATE_LABEL = { safe: 'آمن', watch: 'متابعة', danger: 'خطر', none: 'لسه مفيش جلسات مغلقة' }

export default function MyReports() {
  const { currentTerm } = useTerms()
  const { courses } = useStudents()
  const [params] = useSearchParams()
  const courseParam = params.get('course') ?? ''
  const [selectedCourse, setSelectedCourse] = useState(courseParam || 'all')
  const [reports, setReports] = useState([])
  const [auditLogs, setAuditLogs] = useState([])
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    let alive = true
    Promise.resolve()
      .then(() => {
        if (!currentTerm || !courses.length) return [[], { data: [] }]
        if (alive) setLoading(true)
        return Promise.all([
          Promise.all(
            courses.map(async (c) => {
              const rep = await getCourseReport(c.offeringId)
              return { course: c, report: rep }
            }),
          ),
          getAuditLogs(1, 20).catch(() => ({ data: [] })),
        ])
      })
      .then(([list, logsRes]) => {
        if (!alive) return
        setReports(list)
        setAuditLogs(logsRes?.data ?? [])
      })
      .finally(() => {
        if (alive) setLoading(false)
      })
    return () => { alive = false }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [currentTerm?.id, courses.map((c) => c.offeringId).join('|')])

  // اختيار مادة من الباليت الشاملة (?course=) بيتهيأ من الـURL،
  // والصفحة بتتركّب من جديد لما الـquery يتغير (مفتاح اللياوت)
  if (loading) return <LoadingState />

  const visible = reports.filter((item) => selectedCourse === 'all' || item.course.id === selectedCourse)

  const rows = visible.map(({ course, report }) => {
    const data = report?.data ?? []
    const present = data.reduce((s, r) => s + (r.present_count ?? 0), 0)
    const late = data.reduce((s, r) => s + (r.late_count ?? 0), 0)
    const absent = data.reduce((s, r) => s + (r.absent_count ?? 0), 0)
    const sessions = report?.summary?.total_sessions ?? 0
    const avg = report?.summary?.average_attendance ?? 0
    const below75 = report?.summary?.below_75_count ?? 0
    return { course, sessions, present, late, absent, avg, below75, students: data }
  })

  const allRows = reports.map(({ course, report }) => {
    const data = report?.data ?? []
    const present = data.reduce((sum, r) => sum + (r.present_count ?? 0), 0)
    const late = data.reduce((sum, r) => sum + (r.late_count ?? 0), 0)
    const absent = data.reduce((sum, r) => sum + (r.absent_count ?? 0), 0)
    const sessions = report?.summary?.total_sessions ?? 0
    const decidedCount = present + late + absent
    const avg = sessions
      ? (report?.summary?.average_attendance ?? (decidedCount ? Math.round(((present + late) / decidedCount) * 100) : 0))
      : 0
    return { course, sessions, avg, below75: report?.summary?.below_75_count ?? 0 }
  })

  const totals = rows.reduce(
    (sum, r) => ({
      sessions: sum.sessions + r.sessions,
      present: sum.present + r.present,
      late: sum.late + r.late,
      absent: sum.absent + r.absent,
    }),
    { sessions: 0, present: 0, late: 0, absent: 0 },
  )
  const decided = totals.present + totals.late + totals.absent
  const rate = decided ? Math.round(((totals.present + totals.late) / decided) * 100) : 0
  const selectedRow = selectedCourse !== 'all' ? rows[0] : null

  return (
    <div className="attendance-page">
      <PageTitle title="تقارير موادي" subtitle="ملخص الحضور والغياب لكل مادة في الترم الحالي" />
      <div className="attendance-toolbar flex-wrap">
        <label className="d-flex align-items-center gap-2">
          المادة
          <select
            className="form-select"
            style={{ minWidth: 220 }}
            value={selectedCourse}
            onChange={(event) => setSelectedCourse(event.target.value)}
          >
            <option value="all">كل المواد</option>
            {reports.map(({ course }) => (
              <option key={course.id} value={course.id}>{course.name}</option>
            ))}
          </select>
        </label>
        <div className="d-flex align-items-center gap-2">
          <span>عدد المواد: {visible.length}</span>
          {selectedRow && (
            <Button size="small" variant="outline" onClick={() => exportCourseReport(selectedRow.course.offeringId, selectedRow.course.name)}>
              <i className="bi bi-file-earmark-excel ms-1" /> تصدير تقرير المادة
            </Button>
          )}
        </div>
      </div>

      <div className="row g-3 mb-3">
        <div className="col-6 col-lg-3"><div className="attendance-stat h-100"><b><AnimatedNumber value={totals.sessions} /></b><span>الجلسات المغلقة</span></div></div>
        <div className="col-6 col-lg-3"><div className="attendance-stat h-100"><b><AnimatedNumber value={totals.present} /></b><span>حاضر</span></div></div>
        <div className="col-6 col-lg-3"><div className="attendance-stat h-100"><b><AnimatedNumber value={totals.late} /></b><span>متأخر</span></div></div>
        <div className="col-6 col-lg-3"><div className="attendance-stat h-100"><b><AnimatedNumber value={totals.absent} /></b><span>غائب</span></div></div>
      </div>


      <section className="attendance-panel dyn2-chart-panel mb-3">
        <div className="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
          <h5 className="mb-0">نسبة حضور كل مادة</h5>
          <div className="dyn2-chart-legend">
            <span><i className="dyn2-dot dyn2-dot-safe" /> آمن (85%+)</span>
            <span><i className="dyn2-dot dyn2-dot-watch" /> متابعة (75–84%)</span>
            <span><i className="dyn2-dot dyn2-dot-danger" /> خطر (أقل من 75%)</span>
            {selectedCourse !== 'all' && (
              <button type="button" className="dyn2-chip-reset" onClick={() => setSelectedCourse('all')}>
                <i className="bi bi-x-circle" aria-hidden="true" /> كل المواد
              </button>
            )}
          </div>
        </div>
        {allRows.length === 0 && <p className="text-center text-muted mb-0">لا توجد مواد مسجلة في الترم الحالي.</p>}
        <div className="dyn2-chart">
          {allRows.map((row, i) => {
            const tone = rateTone(row.avg, row.sessions)
            const selected = selectedCourse === row.course.id
            return (
              <button
                key={row.course.id}
                type="button"
                className={'dyn2-bar-row' + (selected ? ' is-selected' : '')}
                onClick={() => setSelectedCourse(selected ? 'all' : row.course.id)}
                aria-pressed={selected}
                title={`${row.course.name}: ${row.sessions ? `${row.avg}%` : RATE_LABEL.none} — دوس لعرض التقرير`}
              >
                <span className="dyn2-bar-label">
                  <b>{row.course.name}</b>
                  <small>{row.sessions} جلسة مغلقة{row.below75 ? ` · ${row.below75} طالب أقل من 75%` : ''}</small>
                </span>
                <span className="dyn2-bar-track">
                  <span
                    className={`dyn2-bar-fill dyn2-bar-${tone}`}
                    style={{ '--dyn2-w': `${Math.min(100, Math.max(0, row.avg))}%`, animationDelay: `${i * 90}ms` }}
                  />
                </span>
                <span className={`dyn2-bar-value dyn2-value-${tone}`}>
                  {row.sessions ? <><AnimatedNumber value={row.avg} />%</> : '—'}
                  <small>{RATE_LABEL[tone]}</small>
                </span>
              </button>
            )
          })}
        </div>
        <small className="text-muted">دوس على أي مادة لعرض تقرير طلابها تحت، ودوس عليها تاني للرجوع لكل المواد.</small>
      </section>

      <section className="attendance-panel mb-3">
        <div className="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
          <h5 className="mb-0">
            <i className="bi bi-grid-3x3-gap ms-1" aria-hidden="true" />
            خريطة الغياب بالأسابيع{selectedRow ? `: طلاب ${selectedRow.course.name}` : ' — كل المواد'}
          </h5>
          <small className="text-muted">
            {selectedRow ? 'كل صف طالب وكل عمود أسبوع، والأحمر خطر' : 'اختار مادة من فوق عشان تشوف طلابها صف صف'}
          </small>
        </div>
        <AbsenceHeatmap
          termId={currentTerm?.id}
          courseId={selectedRow ? (selectedRow.course.courseId ?? selectedRow.course.id) : null}
          courseName={selectedRow?.course.name ?? ''}
        />
      </section>

      <section className="attendance-panel table-responsive mb-3">
        <div className="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
          <h5 className="mb-0">تقرير الحضور حسب المادة</h5>
          <span>متوسط نسبة الحضور: {rate}%</span>
        </div>
        <table className="table align-middle">
          <thead>
            <tr>
              <th>المادة</th>
              <th>الجلسات</th>
              <th>حاضر</th>
              <th>متأخر</th>
              <th>غائب</th>
              <th>أقل من 75%</th>
              <th>متوسط الحضور</th>
              <th>تصدير</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.course.id}>
                <td>{row.course.name}</td>
                <td>{row.sessions}</td>
                <td>{row.present}</td>
                <td>{row.late}</td>
                <td>{row.absent}</td>
                <td>{row.below75}</td>
                <td>{row.sessions ? `${row.avg}%` : '—'}</td>
                <td>
                  <Button size="small" variant="outline" onClick={() => exportCourseReport(row.course.offeringId, row.course.name)}>
                    Excel
                  </Button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        {rows.length === 0 && <p className="text-center text-muted mb-0">لا توجد مواد مسجلة في الترم الحالي.</p>}
        <small className="text-muted">النسبة محسوبة من الجلسات المغلقة فقط.</small>
      </section>

      {selectedRow && (
        <section className="attendance-panel table-responsive mb-3">
          <h5 className="mb-3">تفاصيل طلاب: {selectedRow.course.name}</h5>
          <h6 className="mb-2"><i className="bi bi-activity ms-1" aria-hidden="true" /> منحنى حضور طالب طول الترم</h6>
          <StudentCurve
            termId={currentTerm?.id}
            courseId={selectedRow.course.courseId ?? selectedRow.course.id}
            courseName={selectedRow.course.name}
            students={selectedRow.students}
          />
          <table className="table align-middle">
            <thead>
              <tr>
                <th>الطالب</th>
                <th>الكود الجامعي</th>
                <th>الفرقة</th>
                <th>التخصص</th>
                <th>حاضر</th>
                <th>متأخر</th>
                <th>غائب</th>
                <th>النسبة</th>
              </tr>
            </thead>
            <tbody>
              {selectedRow.students.map((st) => (
                <tr key={st.student_id}>
                  <td>{st.name}</td>
                  <td dir="ltr">{st.university_id}</td>
                  <td>{st.academic_level ?? '—'}</td>
                  <td>{st.specialization}</td>
                  <td>{st.present_count}</td>
                  <td>{st.late_count}</td>
                  <td>{st.absent_count}</td>
                  <td className={st.attendance_percentage < 75 ? 'text-danger fw-bold' : ''}>
                    {st.attendance_percentage}%
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}

      {auditLogs.length > 0 && (
        <section className="attendance-panel table-responsive">
          <h5 className="mb-3">سجل التعديلات اليدوية (Audit Log)</h5>
          <table className="table align-middle">
            <thead>
              <tr>
                <th>العملية</th>
                <th>القيمة القديمة</th>
                <th>القيمة الجديدة</th>
                <th>التاريخ</th>
              </tr>
            </thead>
            <tbody>
              {auditLogs.map((log) => (
                <tr key={log.id}>
                  <td>{auditActionLabel(log.action)}</td>
                  <td>{auditStatusLabel(log.old_value?.status)}</td>
                  <td>{auditStatusLabel(log.new_value?.status)}{log.new_value?.excuse_note ? ` (${log.new_value.excuse_note})` : ''}</td>
                  <td>{log.created_at ? fmtDateTime(log.created_at) : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}
    </div>
  )
}
