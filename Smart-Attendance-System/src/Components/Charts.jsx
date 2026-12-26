// رسومات بيانية SVG/CSS من غير مكتبات، بياناتها حقيقية من الـAPI الحالي
// (اشتقاقها في chartsData.jsx). الألوان كلها متغيرات CSS عشان الليلي وثيمات
// الـaccent يشتغلوا، والحركة بتقف مع prefers-reduced-motion (في charts.css).
import { useEffect, useMemo, useState } from 'react'
import {
  absencePct,
  attendancePct,
  buildWeeklyByCourse,
  dateLabel,
  fetchClosedSessions,
  fetchCounters,
  fetchRecords,
  weekLabel,
} from './chartsData.jsx'
import './charts.css'

const SERIES_COUNT = 6
const STATUS_LABEL = { present: 'حاضر', late: 'متأخر', absent: 'غائب', pending: 'لم يُحسم' }

function ChartEmpty({ icon = 'bi-graph-up-arrow', title, text }) {
  return (
    <div className="ch-empty">
      <span className="ch-empty-icon" aria-hidden="true"><i className={`bi ${icon}`} /></span>
      <b>{title}</b>
      <span>{text}</span>
    </div>
  )
}

function ChartSkeleton({ label }) {
  return (
    <div className="ch-skeleton" role="status" aria-label={label}>
      <span className="ch-skeleton-bar" style={{ width: '38%' }} />
      <span className="ch-skeleton-bar" style={{ width: '72%' }} />
      <span className="ch-skeleton-bar" style={{ width: '55%' }} />
      <span className="ch-skeleton-note">{label}</span>
    </div>
  )
}

// بيانات أسبوعية لكل مادة من الجلسات المغلقة + عدّاداتها
function useWeeklyByCourse(termId) {
  const [state, setState] = useState({ status: 'loading' })
  useEffect(() => {
    let alive = true
    fetchClosedSessions(termId)
      .then(async ({ sessions, truncated }) => {
        const withCounters = await fetchCounters(sessions)
        if (!alive) return
        const { weeks, courses } = buildWeeklyByCourse(withCounters)
        setState({ status: 'ready', weeks, courses, truncated, closedCount: sessions.length })
      })
      .catch(() => { if (alive) setState({ status: 'error' }) })
    return () => { alive = false }
  }, [termId])
  return state
}

/* ===== 1) نسبة حضور كل مادة عبر الأسابيع (داشبورد) ===== */

export function WeeklyCourseChart({ termId }) {
  const state = useWeeklyByCourse(termId)
  const [isolated, setIsolated] = useState(null)

  if (state.status === 'loading') return <ChartSkeleton label="بنجيب حضور المواد أسبوع بأسبوع…" />
  if (state.status === 'error') {
    return <ChartEmpty icon="bi-wifi-off" title="مش قادرين نرسم الحضور دلوقتي" text="البيانات ما وصلتش من السيرفر المحلي، جرّب تحدّث الصفحة." />
  }
  const { weeks, courses, truncated } = state
  if (!weeks.length || !courses.length) {
    return (
      <ChartEmpty
        title="لسه مفيش جلسات مغلقة نرسم منها"
        text="أول ما تقفل جلسات حضور، هنوريك هنا نسبة حضور كل مادة أسبوع بأسبوع عشان تلحق أي مادة بتنزل."
      />
    )
  }

  const W = 720
  const H = 300
  const padR = 46 // محور النسب على اليمين (اتجاه القراءة)
  const padL = 88 // مكان لقيمة آخر نقطة على الشمال
  const padT = 20
  const padB = 38
  const plotW = W - padR - padL
  const plotH = H - padT - padB
  // الزمن ماشي من اليمين للشمال: أقدم أسبوع يمين، وأحدث أسبوع شمال
  const x = (i) => (weeks.length === 1
    ? padL + plotW / 2
    : W - padR - 6 - (i * (plotW - 12)) / (weeks.length - 1))
  const y = (pct) => padT + ((100 - pct) / 100) * plotH
  const labelEvery = weeks.length <= 8 ? 1 : weeks.length <= 14 ? 2 : 3
  // قيم آخر نقطة لكل مادة، متباعدة رأسيًا لو اتزاحمت على نفس النسبة
  const endLabels = courses
    .map((course, ci) => {
      for (let i = weeks.length - 1; i >= 0; i -= 1) {
        const pct = attendancePct(course.byWeek.get(weeks[i]))
        if (pct !== null) return { id: course.id, ci, pct, lx: x(i) - 13, ly: y(pct) + 4 }
      }
      return null
    })
    .filter(Boolean)
    .sort((a, b) => a.ly - b.ly)
  for (let i = 1; i < endLabels.length; i += 1) {
    if (endLabels[i].ly - endLabels[i - 1].ly < 19) endLabels[i].ly = endLabels[i - 1].ly + 19
  }

  return (
    <div className="ch-wrap">
      <div className="ch-legend" role="group" aria-label="المواد — دوس على مادة لعزلها">
        {courses.map((course, ci) => (
          <button
            key={course.id}
            type="button"
            className={'ch-legend-chip' + (isolated === course.id ? ' is-on' : '')}
            aria-pressed={isolated === course.id}
            onClick={() => setIsolated(isolated === course.id ? null : course.id)}
            title={isolated === course.id ? 'دوس تاني لعرض كل المواد' : `عزل ${course.name}`}
          >
            <i className={`ch-swatch ch-s${ci % SERIES_COUNT}`} aria-hidden="true" />
            {course.name}
          </button>
        ))}
        {isolated && <span className="ch-legend-hint">دوس على المادة تاني للرجوع للكل</span>}
      </div>

      <svg
        className="ch-svg"
        viewBox={`0 0 ${W} ${H}`}
        role="img"
        aria-label={`رسم نسبة حضور ${courses.length} مادة عبر ${weeks.length} أسبوع`}
      >
        {/* منطقة الخطر تحت 75٪ */}
        <rect className="ch-danger-band" x={padL} y={y(75)} width={plotW} height={y(0) - y(75)} />
        {[0, 25, 50, 75, 100].map((g) => (
          <g key={g}>
            <line className={g === 75 ? 'ch-grid ch-grid-danger' : 'ch-grid'} x1={padL} x2={W - padR} y1={y(g)} y2={y(g)} />
            <text className="ch-axis-label" x={W - padR + 8} y={y(g) + 4}>{g}٪</text>
          </g>
        ))}
        <text className="ch-danger-label" x={(padL + W - padR) / 2} y={y(75) + 17}>حد الخطر 75٪</text>

        {weeks.map((week, i) => (
          i % labelEvery === 0 || i === weeks.length - 1 ? (
            <text key={week} className="ch-axis-label ch-week-label" x={x(i)} y={H - 12}>
              {weekLabel(week)}
            </text>
          ) : null
        ))}

        {courses.map((course, ci) => {
          const dimmed = isolated && isolated !== course.id
          const points = weeks.map((week, i) => {
            const cell = course.byWeek.get(week)
            const pct = attendancePct(cell)
            return pct === null ? null : { i, week, pct, cell }
          })
          // الخط بيتقسم عند الأسابيع اللي المادة ما كانش ليها جلسات فيها
          const segments = []
          let current = []
          points.forEach((p) => {
            if (p) current.push(p)
            else if (current.length) { segments.push(current); current = [] }
          })
          if (current.length) segments.push(current)
          return (
            <g key={course.id} className={'ch-series' + (dimmed ? ' is-dimmed' : '')}>
              {segments.filter((seg) => seg.length > 1).map((seg, si) => (
                <path
                  key={si}
                  className={`ch-line ch-s${ci % SERIES_COUNT}`}
                  d={seg.map((p, pi) => `${pi === 0 ? 'M' : 'L'}${x(p.i).toFixed(1)},${y(p.pct).toFixed(1)}`).join(' ')}
                  pathLength="1"
                  style={{ animationDelay: `${ci * 160}ms` }}
                />
              ))}
              {points.filter(Boolean).map((p) => (
                <g key={p.week}>
                  <circle className={`ch-dot ch-s${ci % SERIES_COUNT}`} cx={x(p.i)} cy={y(p.pct)} r="4.5"
                    style={{ animationDelay: `${ci * 160 + p.i * 60}ms` }} />
                  <circle className="ch-hit" cx={x(p.i)} cy={y(p.pct)} r="13">
                    <title>
                      {`${course.name} — أسبوع ${weekLabel(p.week)}: حضور ${p.pct}٪ (حاضر ${p.cell.present} · متأخر ${p.cell.late} · غائب ${p.cell.absent} في ${p.cell.sessions} جلسة)`}
                    </title>
                  </circle>
                </g>
              ))}
            </g>
          )
        })}
        {endLabels.map((l) => (
          <text
            key={l.id}
            className={`ch-end-label ch-s${l.ci % SERIES_COUNT}`}
            x={l.lx} y={l.ly}
            opacity={isolated && isolated !== l.id ? 0.13 : 1}
          >
            {l.pct}٪
          </text>
        ))}
      </svg>
      <small className="ch-footnote">
        النسبة = (حاضر + متأخر) ÷ كل المسجلين في الجلسات المغلقة، مجمعة بأسبوع يبدأ السبت.
        {weeks.length === 1 && ' لسه عندنا أسبوع واحد بس، الخط هيبان مع الأسابيع الجاية.'}
        {truncated && ' معروض أحدث الجلسات المغلقة بس.'}
      </small>
    </div>
  )
}

/* ===== 2) خريطة حرارية للغياب بالأسابيع (تقارير) ===== */

const heatBucket = (pct) => (pct === null ? 'none' : pct === 0 ? 0 : pct <= 10 ? 1 : pct <= 20 ? 2 : pct <= 25 ? 3 : 4)

function HeatLegend() {
  return (
    <div className="ch-heat-legend" aria-hidden="true">
      <span>نسبة الغياب 0٪ (حضور كامل)</span>
      <span className="ch-heat-scale">
        <i className="ch-heat-0" /><i className="ch-heat-1" /><i className="ch-heat-2" />
        <i className="ch-heat-3" /><i className="ch-heat-4" />
      </span>
      <span className="ch-heat-danger-label">الأرقام دي نسبة غياب: أكتر من 25٪ غياب = حضور أقل من 75٪ (خطر)</span>
    </div>
  )
}

function HeatTable({ weeks, rows, rowHeader }) {
  return (
    <>
      <div className="ch-heat-scroll">
        <table className="ch-heat-table">
          <thead>
            <tr>
              <th scope="col" className="ch-heat-corner">{rowHeader}</th>
              {weeks.map((week) => (
                <th key={week} scope="col" title={`أسبوع يبدأ ${week}`}>{weekLabel(week)}</th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.id}>
                <th scope="row" className="ch-heat-rowhead" title={row.name}>{row.name}</th>
                {weeks.map((week) => {
                  const cell = row.byWeek.get(week)
                  const pct = absencePct(cell)
                  return (
                    <td
                      key={week}
                      className={`ch-heat-cell ch-heat-${heatBucket(pct)}`}
                      title={pct === null
                        ? `${row.name} — أسبوع ${weekLabel(week)}: مفيش جلسات مغلقة`
                        : `${row.name} — أسبوع ${weekLabel(week)}: نسبة الغياب ${pct}٪ ونسبة الحضور ${100 - pct}٪ (حاضر ${cell.present} · متأخر ${cell.late} · غائب ${cell.absent})`}
                    >
                      {pct === null ? '—' : `${pct}٪`}
                    </td>
                  )
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <HeatLegend />
    </>
  )
}

// كل المواد: مواد × أسابيع من عدّادات الجلسات المغلقة
function CourseHeatmap({ termId }) {
  const state = useWeeklyByCourse(termId)
  if (state.status === 'loading') return <ChartSkeleton label="بنرسم خريطة الغياب…" />
  if (state.status === 'error') {
    return <ChartEmpty icon="bi-wifi-off" title="مش قادرين نرسم خريطة الغياب دلوقتي" text="البيانات ما وصلتش من السيرفر المحلي، جرّب تحدّث الصفحة." />
  }
  if (!state.weeks.length || !state.courses.length) {
    return (
      <ChartEmpty
        icon="bi-grid-3x3-gap"
        title="لسه مفيش جلسات مغلقة نرسم منها"
        text="أول ما تقفل جلسات، هتشوف هنا غياب كل مادة أسبوع بأسبوع، والأحمر يعني مادة محتاجة تدخل."
      />
    )
  }
  return <HeatTable weeks={state.weeks} rows={state.courses} rowHeader="المادة \ الأسبوع" />
}

// مادة مختارة: طلاب × أسابيع من سجلات جلسات المادة المغلقة
const MAX_HEAT_STUDENTS = 60

function StudentHeatmap({ termId, courseId, courseName }) {
  const [state, setState] = useState({ status: 'loading' })
  useEffect(() => {
    let alive = true
    fetchClosedSessions(termId)
      .then(async ({ sessions }) => {
        const mine = sessions.filter((s) => s.courseId === courseId)
        const perSession = await Promise.all(
          mine.map(async (s) => ({ session: s, records: await fetchRecords(s.id) })),
        )
        if (!alive) return
        const weekSet = new Set()
        const students = new Map()
        perSession.forEach(({ records }) => {
          records.forEach((r) => {
            if (!students.has(r.studentId)) {
              students.set(r.studentId, { id: r.studentId, name: r.name || 'طالب', byWeek: new Map(), absentTotal: 0 })
            }
          })
        })
        perSession.forEach(({ session, records }) => {
          if (!records.length) return
          weekSet.add(session.week)
          const byStudent = new Map(records.map((r) => [r.studentId, r.status]))
          students.forEach((st) => {
            // من غير سجل في جلسة مغلقة = غائب، زي تقرير المادة
            const status = byStudent.get(st.id)
            const effective = !status || status === 'pending' ? 'absent' : status
            const cell = st.byWeek.get(session.week) ?? { present: 0, late: 0, absent: 0, sessions: 0 }
            if (cell[effective] !== undefined) cell[effective] += 1
            cell.sessions += 1
            if (effective === 'absent') st.absentTotal += 1
            st.byWeek.set(session.week, cell)
          })
        })
        const rows = [...students.values()].sort((a, b) => b.absentTotal - a.absentTotal)
        setState({
          status: 'ready',
          weeks: [...weekSet].sort(),
          rows: rows.slice(0, MAX_HEAT_STUDENTS),
          totalStudents: rows.length,
        })
      })
      .catch(() => { if (alive) setState({ status: 'error' }) })
    return () => { alive = false }
  }, [termId, courseId])

  if (state.status === 'loading') return <ChartSkeleton label={`بنرسم غياب طلاب ${courseName} أسبوع بأسبوع…`} />
  if (state.status === 'error') {
    return <ChartEmpty icon="bi-wifi-off" title="مش قادرين نرسم خريطة الغياب دلوقتي" text="البيانات ما وصلتش من السيرفر المحلي، جرّب تحدّث الصفحة." />
  }
  if (!state.weeks.length || !state.rows.length) {
    return (
      <ChartEmpty
        icon="bi-grid-3x3-gap"
        title={`لسه مفيش جلسات مغلقة في ${courseName}`}
        text="أول ما تقفل جلسات المادة دي، هتشوف هنا غياب كل طالب أسبوع بأسبوع، والأحمر يعني طالب في خطر."
      />
    )
  }
  return (
    <>
      <HeatTable weeks={state.weeks} rows={state.rows} rowHeader="الطالب \ الأسبوع" />
      <small className="ch-footnote">الطالب اللي مالوش سجل في جلسة مغلقة بيتحسب غائب، زي تقرير المادة.</small>
      {state.totalStudents > MAX_HEAT_STUDENTS && (
        <small className="ch-footnote">معروض أعلى {MAX_HEAT_STUDENTS} طالب غيابًا من {state.totalStudents}.</small>
      )}
    </>
  )
}

export function AbsenceHeatmap({ termId, courseId = null, courseName = '' }) {
  return courseId
    ? <StudentHeatmap termId={termId} courseId={courseId} courseName={courseName} />
    : <CourseHeatmap termId={termId} />
}

/* ===== 3) منحنى حضور طالب طول الترم (تقارير، مادة مختارة) ===== */

export function StudentCurve({ termId, courseId, courseName, students }) {
  const sorted = useMemo(
    () => [...(students ?? [])].sort((a, b) => (a.attendance_percentage ?? 0) - (b.attendance_percentage ?? 0)),
    [students],
  )
  const [studentId, setStudentId] = useState('')
  const [state, setState] = useState({ status: 'loading' })

  // الافتراضي: أقل طالب نسبة عنده غياب فعلي، عشان المنحنى يبقى مفيد على طول
  const effectiveId = studentId || sorted.find((s) => (s.absent_count ?? 0) > 0)?.student_id || sorted[0]?.student_id || ''
  const student = sorted.find((s) => String(s.student_id) === String(effectiveId))

  useEffect(() => {
    let alive = true
    if (!effectiveId) return undefined
    fetchClosedSessions(termId)
      .then(async ({ sessions }) => {
        const mine = sessions.filter((s) => s.courseId === courseId)
        const perSession = await Promise.all(
          mine.map(async (s) => ({ session: s, records: await fetchRecords(s.id) })),
        )
        if (!alive) return
        let attended = 0
        let decided = 0
        const counts = { present: 0, late: 0, absent: 0 }
        const points = []
        perSession.forEach(({ session, records }) => {
          const rec = records.find((r) => String(r.studentId) === String(effectiveId))
          // جلسة مغلقة الطالب مالوش فيها سجل بتتحسب غائب، زي تقرير المادة بالظبط
          const status = !rec || rec.status === 'pending' ? 'absent' : rec.status
          decided += 1
          if (status === 'present' || status === 'late') attended += 1
          if (counts[status] !== undefined) counts[status] += 1
          points.push({
            date: session.date,
            status,
            noRecord: !rec,
            pct: Math.round((attended / decided) * 100),
          })
        })
        setState({ status: 'ready', points, counts })
      })
      .catch(() => { if (alive) setState({ status: 'error' }) })
    return () => { alive = false }
  }, [termId, courseId, effectiveId])

  if (!sorted.length) return null

  const W = 720
  const H = 260
  const padR = 46
  const padL = 88
  const padT = 20
  const padB = 38
  const plotW = W - padR - padL
  const plotH = H - padT - padB
  const points = state.status === 'ready' ? state.points : []
  const x = (i) => (points.length <= 1
    ? padL + plotW / 2
    : W - padR - 6 - (i * (plotW - 12)) / (points.length - 1))
  const y = (pct) => padT + ((100 - pct) / 100) * plotH
  const line = points.map((p, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(p.pct).toFixed(1)}`).join(' ')
  const area = points.length > 1
    ? `${line} L${x(points.length - 1).toFixed(1)},${y(0)} L${x(0).toFixed(1)},${y(0)} Z`
    : ''
  const last = points[points.length - 1]

  return (
    <div className="ch-wrap">
      <div className="ch-curve-head">
        <label className="d-flex align-items-center gap-2">
          الطالب
          <select
            className="form-select"
            style={{ minWidth: 220 }}
            value={effectiveId}
            onChange={(e) => setStudentId(e.target.value)}
          >
            {sorted.map((s) => (
              <option key={s.student_id} value={s.student_id}>
                {s.name} — {Math.round(s.attendance_percentage ?? 0)}٪
              </option>
            ))}
          </select>
        </label>
        {state.status === 'ready' && points.length > 0 && (
          <div className="ch-curve-stats" aria-label="ملخص حضور الطالب">
            <span className="ch-stat ch-stat-present">حاضر {state.counts.present}</span>
            <span className="ch-stat ch-stat-late">متأخر {state.counts.late}</span>
            <span className="ch-stat ch-stat-absent">غائب {state.counts.absent}</span>
            <span className={'ch-stat ' + (last.pct < 75 ? 'ch-stat-absent' : 'ch-stat-present')}>
              النسبة دلوقتي {last.pct}٪
            </span>
          </div>
        )}
      </div>

      {state.status === 'loading' && <ChartSkeleton label="بنرسم منحنى حضور الطالب…" />}
      {state.status === 'error' && (
        <ChartEmpty icon="bi-wifi-off" title="مش قادرين نرسم المنحنى دلوقتي" text="البيانات ما وصلتش من السيرفر المحلي، جرّب تحدّث الصفحة." />
      )}
      {state.status === 'ready' && points.length === 0 && (
        <ChartEmpty
          icon="bi-person-dash"
          title={`${student?.name ?? 'الطالب'} لسه مالوش سجل في جلسات مغلقة`}
          text={`أول ما تتقفل جلسات في ${courseName} ويتسجل حضوره أو غيابه، منحنى نسبته طول الترم هيبان هنا.`}
        />
      )}
      {state.status === 'ready' && points.length > 0 && (
        <>
          <svg
            className="ch-svg"
            viewBox={`0 0 ${W} ${H}`}
            role="img"
            aria-label={`منحنى نسبة حضور ${student?.name ?? 'الطالب'} التراكمية في ${courseName} عبر ${points.length} جلسة مغلقة، وآخر نسبة ${last.pct}٪`}
          >
            <rect className="ch-danger-band" x={padL} y={y(75)} width={plotW} height={y(0) - y(75)} />
            {[0, 25, 50, 75, 100].map((g) => (
              <g key={g}>
                <line className={g === 75 ? 'ch-grid ch-grid-danger' : 'ch-grid'} x1={padL} x2={W - padR} y1={y(g)} y2={y(g)} />
                <text className="ch-axis-label" x={W - padR + 8} y={y(g) + 4}>{g}٪</text>
              </g>
            ))}
            <text className="ch-danger-label" x={(padL + W - padR) / 2} y={y(75) + 17}>حد الخطر 75٪</text>
            {area && <path className="ch-area" d={area} />}
            {points.length > 1 && <path className="ch-line ch-curve-line" d={line} pathLength="1" />}
            {points.map((p, i) => (
              <g key={`${p.date}-${i}`}>
                <circle
                  className={`ch-dot ch-dot-${p.status}`}
                  cx={x(i)} cy={y(p.pct)} r="5"
                  style={{ animationDelay: `${i * 70}ms` }}
                />
                <circle className="ch-hit" cx={x(i)} cy={y(p.pct)} r="13">
                  <title>{`${dateLabel(p.date)}: ${p.noRecord ? 'مالوش سجل (محسوب غائب زي التقرير)' : (STATUS_LABEL[p.status] ?? p.status)} — النسبة التراكمية بعد الجلسة ${p.pct}٪`}</title>
                </circle>
                {(i === 0 || i === points.length - 1) && (
                  <text className="ch-axis-label ch-week-label" x={x(i)} y={H - 12}>{dateLabel(p.date)}</text>
                )}
              </g>
            ))}
            <text className="ch-end-label ch-curve-end" x={x(points.length - 1) - 12} y={y(last.pct) + 4}>
              {last.pct}٪
            </text>
          </svg>
          <small className="ch-footnote">
            كل نقطة جلسة مغلقة في {courseName} (أخضر حاضر، أصفر متأخر، أحمر غائب)،
            والخط هو نسبة الحضور التراكمية لحد الجلسة دي.
          </small>
        </>
      )}
    </div>
  )
}

/* ===== 4) فلوتشارت رحلة الدكتور (الإعداد الأول) ===== */

const FLOW_STEPS = [
  { icon: 'bi-clipboard2-check', title: 'فورم التسجيل', text: 'الطالب يسجل بياناته وصورته بنفسه' },
  { icon: 'bi-file-earmark-spreadsheet', title: 'رفع الشيت', text: 'جدولك وطلابك من ملفات Excel' },
  { icon: 'bi-person-vcard', title: 'طباعة الكارنيهات', text: 'كارنيه لكل طالب عليه QR' },
  { icon: 'bi-qr-code-scan', title: 'اسكان الحضور', text: 'امسح الكارنيه في الجلسة ويتسجل' },
  { icon: 'bi-bar-chart-line', title: 'التقارير', text: 'نسب الحضور وخطر الغياب أول بأول' },
]

export function SetupFlowchart() {
  return (
    <section className="ch-flow" aria-label="رحلتك في البرنامج من التسجيل للتقارير">
      <div className="ch-flow-head">
        <b>رحلتك في البرنامج</b>
        <span>خمس خطوات من تسجيل الطالب لحد تقرير الحضور</span>
      </div>
      <ol className="ch-flow-list">
        {FLOW_STEPS.map((step, i) => (
          <li key={step.title} className="ch-flow-item" style={{ animationDelay: `${i * 130}ms` }}>
            {i > 0 && (
              <span className="ch-flow-arrow" aria-hidden="true">
                <i className="bi bi-arrow-left" />
                <span className="ch-flow-pulse" style={{ animationDelay: `${i * 0.45}s` }} />
              </span>
            )}
            <span className="ch-flow-node">
              <span className="ch-flow-icon" aria-hidden="true"><i className={`bi ${step.icon}`} /></span>
              <b>{step.title}</b>
              <small>{step.text}</small>
              <span className="ch-flow-num" aria-hidden="true">{i + 1}</span>
            </span>
          </li>
        ))}
      </ol>
    </section>
  )
}
