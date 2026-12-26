import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import PageTitle from '../../Components/PageTitle'
import StatBox from '../../Components/StatBox'
import StatusBadge from '../../Components/StatusBadge'
import EmptyState from '../../Components/EmptyState'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import { WeeklyCourseChart } from '../../Components/Charts'
import { useUser } from '../../Context/useUser'
import { useTerms } from '../../Context/useTerms'
import { useStudents } from '../../Context/useStudents'
import { termLabel } from '../../Utils/terms'
import { getCourseReport, getDashboard, TYPE_LABEL, toMinutes } from '../../Services/sessionService'
import { fmtTime } from '../../Utils/time12.jsx'

const groupLabel = (s) => `الفرقة ${s.year} · ${s.majors.length ? s.majors.join(' و') : 'كل التخصصات'}`
const sessionLink = (s) => `/session/${encodeURIComponent(s.id)}`

// ساعة حية بتتحدث كل ثانية عشان العدّادات تفضل ماشية من غير إعادة تحميل
function useNow() {
  const [now, setNow] = useState(() => new Date())
  useEffect(() => {
    const t = setInterval(() => setNow(new Date()), 1000)
    return () => clearInterval(t)
  }, [])
  return now
}

function greetingFor(hour) {
  if (hour >= 5 && hour < 12) return 'صباح الخير'
  if (hour >= 12 && hour < 18) return 'أهلاً بيك'
  return 'مساء الخير'
}

// تاريخ + وقت "HH:MM" => Date محلي
function atTime(dateStr, hhmm) {
  const d = new Date(`${dateStr}T00:00:00`)
  d.setMinutes(toMinutes(hhmm))
  return d
}

// opened_at ممكن ييجي ISO أو "YYYY-MM-DD HH:MM:SS"
function parseDateTime(value) {
  if (!value) return null
  const d = new Date(String(value).replace(' ', 'T'))
  return Number.isNaN(d.getTime()) ? null : d
}

// مدة بالعربي المصري: "يوم و3 ساعات" / "ساعة و12 دقيقة و5 ثواني" / "30 ثانية"
function fmtDuration(ms) {
  const totalSec = Math.max(0, Math.floor(Math.abs(ms) / 1000))
  const days = Math.floor(totalSec / 86400)
  const h = Math.floor((totalSec % 86400) / 3600)
  const m = Math.floor((totalSec % 3600) / 60)
  const s = totalSec % 60
  const parts = []
  if (days > 0) parts.push(days === 1 ? 'يوم' : days === 2 ? 'يومين' : days <= 10 ? `${days} أيام` : `${days} يوم`)
  if (h > 0) parts.push(h === 1 ? 'ساعة' : h === 2 ? 'ساعتين' : h <= 10 ? `${h} ساعات` : `${h} ساعة`)
  if (days === 0 && m > 0) parts.push(m === 1 ? 'دقيقة' : m === 2 ? 'دقيقتين' : `${m} دقيقة`)
  // الثواني تبان في المدد القصيرة عشان العدّاد يتحرك قدام عين الدكتور
  if (days === 0 && h < 2 && s > 0) parts.push(s === 1 ? 'ثانية' : s === 2 ? 'ثانيتين' : `${s} ثانية`)
  return parts.length ? parts.join(' و') : 'دلوقتي'
}

function WeekPanel({ week, today }) {
  return (
    <section className="panel dyn-rise" style={{ animationDelay: '180ms' }}>
      <h3 className="panel-title">جدولي الأسبوعي</h3>
      {week.map((d) => (
        <div key={d.key} className={'week-row' + (d.date === today ? ' today' : '')}>
          <div className="week-day">
            {d.label}{d.date === today && <i className="bi bi-circle-fill today-dot" />}
          </div>
          <div className="week-body">
            {d.holiday && <><StatusBadge status="holiday" /> <span className="text-muted">{d.holiday.reason}</span></>}
            {!d.holiday && d.sessions.length === 0 && <span className="text-muted">لا يوجد</span>}
            {!d.holiday && d.sessions.map((s) => (
              <div key={s.id}>
                {s.courseName}: {TYPE_LABEL[s.type]} · <span className="time-range">{fmtTime(s.from)} – {fmtTime(s.to)}</span> · {s.room}
              </div>
            ))}
          </div>
        </div>
      ))}
    </section>
  )
}

// حلقة تقدم حضور الجلسة المفتوحة
function AttendanceRing({ attended, total }) {
  const pct = total > 0 ? Math.round((attended / total) * 100) : 0
  const r = 52
  const circumference = 2 * Math.PI * r
  const filled = (pct / 100) * circumference
  return (
    <div className="dyn-ring" role="img" aria-label={`نسبة الحضور ${pct}٪`}>
      <svg viewBox="0 0 120 120" width="120" height="120" aria-hidden="true">
        <circle cx="60" cy="60" r={r} className="dyn-ring-track" />
        <circle
          cx="60" cy="60" r={r}
          className="dyn-ring-fill"
          strokeDasharray={`${filled} ${circumference}`}
        />
      </svg>
      <div className="dyn-ring-center">
        <b>{pct}٪</b>
        <span>{attended} من {total}</span>
      </div>
    </div>
  )
}

// تنبيهات الغياب: من تقارير المواد الحالية (جلسات مغلقة بس).
// الخطر أقل من 75٪، والمتابعة 75-84٪، وبيعرض أعلى 5 محتاجين متابعة.
function WatchPanel({ watch }) {
  const [expanded, setExpanded] = useState(false)
  if (watch === null) {
    return (
      <section className="panel dyn3-watch dyn-rise mb-4" aria-label="طلاب محتاجين متابعة">
        <h3 className="panel-title"><i className="bi bi-heart-pulse" aria-hidden="true" /> طلاب محتاجين متابعة</h3>
        <p className="text-muted mb-0 p-3">بنجيب نسب حضور الطلاب من تقارير المواد…</p>
      </section>
    )
  }
  const { alerts, hasClosedSessions } = watch
  return (
    <section className="panel dyn3-watch dyn-rise mb-4" aria-label="طلاب محتاجين متابعة">
      <h3 className="panel-title">
        <i className="bi bi-heart-pulse" aria-hidden="true" /> طلاب محتاجين متابعة
        {alerts.length > 0 && <span className="dyn3-watch-count">{alerts.length}</span>}
      </h3>
      {alerts.length === 0 ? (
        <p className="dyn3-watch-ok mb-0">
          <i className="bi bi-check-circle-fill" aria-hidden="true" />
          {hasClosedSessions
            ? 'تمام، مفيش طالب نسبة حضوره أقل من 85٪ في موادك لحد دلوقتي.'
            : 'لسه مفيش جلسات مغلقة، أول ما تقفل جلسات هنراقب نسب حضور الطلاب هنا.'}
        </p>
      ) : (
        <ul className="dyn3-watch-list">
          {(expanded ? alerts : alerts.slice(0, 5)).map((a) => (
            <li key={`${a.courseId}-${a.studentId}`} className={`dyn3-watch-item dyn3-watch-${a.tone}`}>
              <span className="dyn3-watch-avatar" aria-hidden="true">{a.name?.[0] ?? '؟'}</span>
              <span className="dyn3-watch-body">
                <b>{a.name}</b>
                <small>{a.courseName} · غاب {a.absent} من {a.sessions} جلسة</small>
              </span>
              <span className={`dyn3-watch-pct dyn3-rate-${a.tone}`}>{Math.round(a.pct)}٪</span>
              <Link to={`/my-reports?course=${encodeURIComponent(a.courseId)}`} className="btn-outline-navy btn-sm">
                التقرير
              </Link>
            </li>
          ))}
        </ul>
      )}
      {alerts.length > 5 && (
        <div className="p-3 pt-0">
          <button type="button" className="btn-outline-navy btn-sm" onClick={() => setExpanded((v) => !v)} aria-expanded={expanded}>
            {expanded ? 'عرض أقل' : `عرض الكل (${alerts.length})`}
          </button>
        </div>
      )}
    </section>
  )
}

export default function Dashboard() {
  const { user } = useUser()
  const { currentTerm } = useTerms()
  const { courses } = useStudents()
  const [watch, setWatch] = useState(null)
  const [params] = useSearchParams()
  const override = params.get('today') ?? params.get('date')
  const [data, setData] = useState(null)
  const [error, setError] = useState(params.get('state') === 'error')
  const [attempt, setAttempt] = useState(0)
  const now = useNow()
  const [mountedAt] = useState(() => Date.now())
  const [chartReady, setChartReady] = useState(false)
  useEffect(() => {
    const t = setTimeout(() => setChartReady(true), 700)
    return () => clearTimeout(t)
  }, [])

  useEffect(() => {
    let cancelled = false
    getDashboard(currentTerm, override)
      .then((d) => { if (!cancelled) setData(d) })
      .catch(() => { if (!cancelled) setError(true) })
    return () => { cancelled = true }
  }, [currentTerm, override, attempt])

  // تحديث صامت كل 30 ثانية من غير وميض: البيانات القديمة تفضل باينة لحد
  // ما الجديدة توصل، ولو التحديث فشل ما نبوّظش الشاشة. مع override التاريخ
  // في الـURL مفيش تحديث، عشان العرض التجريبي يفضل ثابت.
  useEffect(() => {
    if (override) return undefined
    let cancelled = false
    const t = setInterval(() => {
      getDashboard(currentTerm, null)
        .then((d) => { if (!cancelled) setData(d) })
        .catch(() => {})
    }, 30000)
    return () => { cancelled = true; clearInterval(t) }
  }, [currentTerm, override])

  // تنبيهات الغياب من تقارير كل مواد الدكتور في الترم الحالي
  const courseIdsKey = courses.map((c) => c.id).join('|')
  useEffect(() => {
    let alive = true
    if (!courses.length) return undefined
    // تنبيهات الغياب ثانوية: تتأجل لحظة عشان طلباتها (تقرير لكل مادة)
    // ما تزاحمش بيانات النهارده الأساسية في طابور السيرفر المحلي
    const timer = setTimeout(() => {
    Promise.allSettled(courses.map((c) => getCourseReport(c.offeringId)))
      .then((results) => {
        if (!alive) return
        const alerts = []
        let hasClosedSessions = false
        results.forEach((res, i) => {
          if (res.status !== 'fulfilled') return
          const sessions = res.value?.summary?.total_sessions ?? 0
          if (sessions > 0) hasClosedSessions = true
          if (!sessions) return
          ;(res.value?.data ?? []).forEach((row) => {
            const pct = row.attendance_percentage ?? 0
            // غياب فعلي بس: طالب مالوش سجل في الجلسة المغلقة نسبته 0٪ شكليًا
            if (pct >= 85 || !(row.absent_count > 0)) return
            alerts.push({
              studentId: row.student_id,
              name: row.name,
              courseId: courses[i].id,
              courseName: courses[i].name,
              absent: row.absent_count ?? 0,
              sessions,
              pct,
              tone: pct < 75 ? 'danger' : 'watch',
            })
          })
        })
        alerts.sort((a, b) => a.pct - b.pct || b.absent - a.absent)
        setWatch({ alerts, hasClosedSessions })
      })
      .catch(() => { if (alive) setWatch({ alerts: [], hasClosedSessions: false }) })
    }, 500)
    return () => { alive = false; clearTimeout(timer) }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [courseIdsKey])

  function retry() {
    setError(false)
    setData(null)
    setAttempt((a) => a + 1)
  }

  const title = `${greetingFor(now.getHours())} يا ${user.name}`

  if (error) {
    return (
      <>
        <PageTitle title={title} />
        <EmptyState
          tone="error"
          title="البرنامج مش قادر يكلم السيرفر المحلي"
          text="اقفل البرنامج وافتحه تاني. لو المشكلة فضلت، كلم المسؤول."
          actionLabel="جرب تاني"
          onAction={retry}
        />
      </>
    )
  }
  if (!data) {
    return (
      <>
        <PageTitle title={title} />
        <LoadingState message="بنجيب جلسات النهارده…" />
      </>
    )
  }

  const { today, nowMinutes, holiday, week, todaySessions, openSession: open } = data
  const staleOpen = data.staleOpen ?? []
  const dateLabel = new Date(today + 'T00:00:00').toLocaleDateString('ar-EG-u-nu-latn', {
    weekday: 'long', day: 'numeric', month: 'long', year: 'numeric',
  })
  const subtitle = `${dateLabel} · ${termLabel(currentTerm)}`

  // الوقت الفعّال للعدّادات: الوقت الحقيقي، أو مع override تاريخ نبدأ من
  // nowMinutes اللي جت مع البيانات ونمشي منها بالثواني
  const effectiveNow = override
    ? new Date(atTime(today, '00:00').getTime() + nowMinutes * 60000 + (now.getTime() - mountedAt))
    : now
  const liveMinutes = effectiveNow.getHours() * 60 + effectiveNow.getMinutes() + effectiveNow.getSeconds() / 60

  // جلسة اتفتحت يوم فات واتنسيت مفتوحة: مالهاش علاقة بالنهارده، بس لازم تبان عشان تتقفل
  const staleNotice = staleOpen.length > 0 && (
    <div className="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="status">
      <i className="bi bi-exclamation-circle-fill" aria-hidden="true" />
      <span className="flex-grow-1">
        فيه جلسة مفتوحة من يوم {staleOpen[0].date} ({staleOpen[0].courseName}) لسه ما اتقفلتش.
      </span>
      <Link to={sessionLink(staleOpen[0])} className="btn btn-sm btn-outline-navy">افتحها واقفلها</Link>
    </div>
  )

  // رسم نسبة حضور كل مادة عبر الأسابيع (من الجلسات المغلقة)
  const weeklyChart = (
    <section className="panel dyn-rise dyn-chart-hero mb-4" style={{ animationDelay: '60ms' }} aria-label="نسبة حضور المواد عبر الأسابيع">
      <h3 className="panel-title"><i className="bi bi-graph-up-arrow" aria-hidden="true" /> حضور موادك أسبوع بأسبوع <small className="dyn-chart-hero-sub">كل ما الخط يطلع لفوق الحضور أحسن (100٪ فوق)، وتحت 75٪ خطر</small></h3>
      {chartReady ? <WeeklyCourseChart termId={currentTerm?.id} /> : <p className="text-muted mb-0 p-3">بنجيب حضور المواد أسبوع بأسبوع…</p>}
    </section>
  )

  const sortedToday = [...todaySessions].sort((a, b) => toMinutes(a.from) - toMinutes(b.from))
  // الجلسة الجاية النهارده: لسه ما اتفتحتش ووقتها ما خلصش
  const nextToday = sortedToday.find(
    (s) => s.status === 'scheduled' && toMinutes(s.to) > liveMinutes,
  ) ?? null
  const canStartNext = nextToday
    && liveMinutes >= toMinutes(nextToday.from) - 15
    && liveMinutes < toMinutes(nextToday.to)

  if (!open && todaySessions.length === 0) {
    // مفيش جلسات النهارده: نوري الجلسة الجاية في الأسبوع بدل شاشة فاضية
    let nextInWeek = null
    for (const day of week) {
      if (day.date < today || day.holiday) continue
      const slots = [...day.sessions].sort((a, b) => toMinutes(a.from) - toMinutes(b.from))
      for (const slot of slots) {
        const startsAt = atTime(day.date, slot.from)
        if (startsAt > effectiveNow) {
          nextInWeek = { ...slot, dayLabel: day.label, startsAt }
          break
        }
      }
      if (nextInWeek) break
    }
    return (
      <>
        <PageTitle title={title} subtitle={subtitle} />
        {staleNotice}
        <section className="dyn-hero dyn-rise mb-4">
          <span className="dyn-hero-kicker">
            <i className="bi bi-calendar-week" aria-hidden="true" />
            {holiday ? 'النهارده إجازة' : 'مفيش جلسات النهارده'}
          </span>
          {holiday && <p className="text-muted mb-2">{holiday.reason}</p>}
          {nextInWeek ? (
            <>
              <h2 className="h4 fw-bold my-2">
                الجلسة الجاية: {nextInWeek.courseName}: {TYPE_LABEL[nextInWeek.type]}
              </h2>
              <div className="mb-2"><span className="chip">{groupLabel(nextInWeek)}</span></div>
              <div className="text-muted mb-3">
                {nextInWeek.dayLabel} · {nextInWeek.room} ·{' '}
                <span className="time-range">{fmtTime(nextInWeek.from)} – {fmtTime(nextInWeek.to)}</span>
              </div>
              <div className="dyn-countdown">
                <span>فاضل عليها</span>
                <b>{fmtDuration(nextInWeek.startsAt - effectiveNow)}</b>
              </div>
            </>
          ) : (
            <p className="mb-0">مفيش جلسات باقية في الأسبوع ده. تقدر تراجع كشوف الجلسات القديمة أو تجهز الأسبوع الجاي.</p>
          )}
          <div className="d-flex flex-wrap gap-2 mt-3">
            <Link to="/schedule" className="btn-outline-navy">شوف جدولي</Link>
            <Link to="/sessions" className="btn-outline-navy">كشوف الجلسات</Link>
          </div>
        </section>
        {weeklyChart}
        <WatchPanel watch={watch ?? (courses.length ? null : { alerts: [], hasClosedSessions: false })} />
        <WeekPanel week={week} today={today} />
      </>
    )
  }

  const openAttended = open ? (open.counts.present ?? 0) + (open.counts.late ?? 0) : 0
  const openTotal = open
    ? (open.counts.total ?? openAttended + (open.counts.pending ?? 0) + (open.counts.absent ?? 0))
    : 0
  const openStartedAt = open ? (parseDateTime(open.startedAt) ?? atTime(today, open.from)) : null
  const openEndsAt = open ? atTime(today, open.to) : null

  function timelineState(s) {
    if (open && s.id === open.id) return { key: 'live', label: 'شغالة دلوقتي' }
    if (s.status === 'closed') return { key: 'done', label: 'خلصت' }
    if (s.status === 'cancelled') return { key: 'cancelled', label: 'ملغاة' }
    if (nextToday && s.id === nextToday.id) return { key: 'next', label: 'الجاية' }
    if (liveMinutes >= toMinutes(s.to)) return { key: 'done', label: 'عدّى وقتها' }
    return { key: 'later', label: 'لسه' }
  }

  return (
    <>
      <PageTitle title={title} subtitle={subtitle} />
      {staleNotice}
      {open ? (
        <section className="open-card dyn-rise mb-4">
          <div className="row g-3 align-items-center">
            <div className="col-12 col-lg-auto order-2 order-lg-1 d-flex flex-lg-column align-items-center gap-3">
              <AttendanceRing attended={openAttended} total={openTotal} />
              <div className="d-grid gap-2 flex-grow-1">
                <Link to={sessionLink(open)} className="btn-navy">متابعة أخد الحضور</Link>
                <Link to={`/sessions/${encodeURIComponent(open.id)}`} className="btn-outline-navy">كشف الجلسة</Link>
              </div>
            </div>
            <div className="col-12 col-lg order-1 order-lg-2">
              <span className="live-badge dyn-live-pulse"><i className="bi bi-circle-fill" /> جلسة مفتوحة الآن</span>
              <h2 className="h4 fw-bold my-2">{open.courseName}: {TYPE_LABEL[open.type]}</h2>
              <div className="mb-2"><span className="chip">{groupLabel(open)}</span></div>
              <div className="text-muted mb-3">
                {open.room} · <span className="time-range">{fmtTime(open.from)} – {fmtTime(open.to)}</span> · حد التأخير {open.lateAfterMinutes} دقيقة
              </div>
              <div className="dyn-timers mb-3">
                <span className="dyn-timer">
                  <i className="bi bi-stopwatch" aria-hidden="true" />
                  عدّى من فتحها <b>{fmtDuration(effectiveNow - openStartedAt)}</b>
                </span>
                <span className="dyn-timer">
                  <i className="bi bi-hourglass-split" aria-hidden="true" />
                  {openEndsAt > effectiveNow
                    ? <>فاضل على نهايتها <b>{fmtDuration(openEndsAt - effectiveNow)}</b></>
                    : <>عدّى وقت نهايتها من <b>{fmtDuration(effectiveNow - openEndsAt)}</b></>}
                </span>
              </div>
              <div
                className="dyn-progress"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={openTotal > 0 ? Math.round((openAttended / openTotal) * 100) : 0}
                aria-label="تقدم حضور الجلسة المفتوحة"
              >
                <span style={{ width: `${openTotal > 0 ? (openAttended / openTotal) * 100 : 0}%` }} />
              </div>
              <div className="row g-2 mt-1">
                <div className="col-4"><StatBox value={open.counts.present} label="حاضر" tone="present" /></div>
                <div className="col-4"><StatBox value={open.counts.late} label="متأخر" tone="late" /></div>
                <div className="col-4"><StatBox value={open.counts.pending} label="لم يُحسم" tone="pending" /></div>
              </div>
            </div>
          </div>
        </section>
      ) : nextToday ? (
        <section className="dyn-hero dyn-rise mb-4">
          <span className="dyn-hero-kicker">
            <i className="bi bi-alarm" aria-hidden="true" /> الجلسة الجاية النهارده
          </span>
          <h2 className="h4 fw-bold my-2">{nextToday.courseName}: {TYPE_LABEL[nextToday.type]}</h2>
          <div className="mb-2"><span className="chip">{groupLabel(nextToday)}</span></div>
          <div className="text-muted mb-3">
            {nextToday.room} · <span className="time-range">{fmtTime(nextToday.from)} – {fmtTime(nextToday.to)}</span>
          </div>
          <div className="d-flex flex-wrap align-items-center gap-3">
            <div className="dyn-countdown">
              {atTime(today, nextToday.from) > effectiveNow ? (
                <><span>فاضل على بدايتها</span><b>{fmtDuration(atTime(today, nextToday.from) - effectiveNow)}</b></>
              ) : (
                <><span>بدأ وقتها من</span><b>{fmtDuration(effectiveNow - atTime(today, nextToday.from))}</b></>
              )}
            </div>
            {canStartNext && <Link to={sessionLink(nextToday)} className="btn-navy">ابدأ الجلسة</Link>}
          </div>
        </section>
      ) : (
        <section className="dyn-hero dyn-rise mb-4">
          <span className="dyn-hero-kicker">
            <i className="bi bi-check2-circle" aria-hidden="true" /> جلسات النهارده خلصت
          </span>
          <p className="mb-0 mt-2">مفيش جلسات جاية النهارده. تقدر تراجع الكشوف أو تجهز لبكره.</p>
        </section>
      )}

      <section className="panel dyn-rise mb-4" style={{ animationDelay: '90ms' }}>
            <h3 className="panel-title">جلسات النهارده</h3>
            <ol className="dyn-timeline">
              {sortedToday.map((s) => {
                const state = timelineState(s)
                const canStart = s.status === 'scheduled'
                  && liveMinutes >= toMinutes(s.from) - 15
                  && liveMinutes < toMinutes(s.to)
                return (
                  <li key={s.id} className={`dyn-tl-item dyn-tl-${state.key}`}>
                    <span className="dyn-tl-dot" aria-hidden="true" />
                    <div className="dyn-tl-body">
                      <div className="d-flex flex-wrap align-items-center gap-2">
                        <strong>
                          <span className="time-range">{fmtTime(s.from)} – {fmtTime(s.to)}</span> · {s.courseName}
                        </strong>
                        <span className={`dyn-tl-state dyn-tl-state-${state.key}`}>{state.label}</span>
                      </div>
                      <div className="text-muted small">{TYPE_LABEL[s.type]} · {groupLabel(s)} · {s.room}</div>
                    </div>
                    <div className="dyn-tl-action">
                      {open && s.id === open.id
                        ? <Link to={sessionLink(s)} className="btn-navy btn-sm">متابعة الحضور</Link>
                        : canStart
                          ? <Link to={sessionLink(s)} className="btn-outline-navy btn-sm">ابدأ الجلسة</Link>
                          : s.status === 'closed'
                            ? <Link to={`/sessions/${encodeURIComponent(s.id)}`} className="btn-outline-navy btn-sm">الكشف</Link>
                            : s.status === 'cancelled'
                              ? null
                              : <StatusBadge status={s.status} />}
                    </div>
                  </li>
                )
              })}
            </ol>
      </section>

      {weeklyChart}
      <WatchPanel watch={watch ?? (courses.length ? null : { alerts: [], hasClosedSessions: false })} />
      <WeekPanel week={week} today={today} />
    </>
  )
}
