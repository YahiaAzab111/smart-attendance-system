import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import PageTitle from '../../Components/PageTitle'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import { useTerms } from '../../Context/useTerms'
import { getSessionsPage, TYPE_LABEL } from '../../Services/sessionService'
import { fmtTime } from '../../Utils/time12.jsx'

const STATUS_AR = {
  scheduled: 'مجدولة',
  open: 'مفتوحة',
  closed: 'مغلقة',
  cancelled: 'ملغية',
}

const STATUS_ICON = {
  scheduled: 'bi-calendar-event',
  open: 'bi-broadcast',
  closed: 'bi-check2-circle',
  cancelled: 'bi-x-circle',
}

const normalize = (value) => String(value ?? '')
  .replace(/[أإآ]/g, 'ا')
  .replace(/ة/g, 'ه')
  .replace(/ى/g, 'ي')
  .replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))
  .toLowerCase()
  .trim()

export default function Sessions() {
  const { currentTerm } = useTerms()
  const [items, setItems] = useState([])
  const [loading, setLoading] = useState(true)
  const [filter, setFilter] = useState('all')
  const [query, setQuery] = useState('')
  const [courseFilter, setCourseFilter] = useState('all')
  const [dateFilter, setDateFilter] = useState('')

  useEffect(() => {
    let alive = true
    Promise.resolve()
      .then(() => {
        if (!currentTerm) return []
        if (alive) setLoading(true)
        // طلب واحد بس: العدّادات بتيجي مع القائمة، وكانت الصفحة قبل كده
        // بتستنى بيانات داشبورد كاملة + عدّادات لحد 40 جلسة طلب طلب
        return getSessionsPage(1, 100).then((pageRes) =>
          (pageRes?.data ?? []).filter(
            (s) => !s.schedule?.offering?.term_id || s.schedule.offering.term_id === currentTerm.id,
          ),
        )
      })
      .then((all) => {
        if (alive) setItems(all)
      })
      .catch(() => {
        if (alive) setItems([])
      })
      .finally(() => {
        if (alive) setLoading(false)
      })
    return () => { alive = false }
  }, [currentTerm])

  if (loading) return <LoadingState />

  const courseNames = [...new Set(items.map((s) => s.schedule?.offering?.course?.name).filter(Boolean))]
  const q = normalize(query)
  const shown = items.filter((s) => {
    if (filter !== 'all' && s.status !== filter) return false
    const courseName = s.schedule?.offering?.course?.name ?? ''
    if (courseFilter !== 'all' && courseName !== courseFilter) return false
    if (dateFilter && s.date !== dateFilter) return false
    if (q && !normalize(courseName).includes(q) && !normalize(s.date).includes(q)) return false
    return true
  })

  const hasFilters = filter !== 'all' || query || courseFilter !== 'all' || dateFilter
  const clearFilters = () => {
    setFilter('all')
    setQuery('')
    setCourseFilter('all')
    setDateFilter('')
  }

  return (
    <div className="attendance-page">
      <PageTitle title="كشوف الجلسات" subtitle="اختار جلسة لعرض تفاصيل الحضور والغياب" />
      <div className="attendance-toolbar flex-wrap dyn3-sessions-toolbar">
        <div className="dyn-search dyn3-search">
          <i className="bi bi-search" aria-hidden="true" />
          <input
            className="form-control"
            type="search"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="ابحث باسم المادة أو التاريخ"
            aria-label="ابحث باسم المادة أو التاريخ"
          />
        </div>
        <div className="dyn-filter-chips" role="group" aria-label="تصفية حسب الحالة">
          {[['all', 'الكل'], ['open', 'مفتوحة'], ['scheduled', 'مجدولة'], ['closed', 'مغلقة'], ['cancelled', 'ملغية']].map(([key, label]) => (
            <button
              key={key}
              type="button"
              className={`dyn-chip${filter === key ? ' dyn-chip-active' : ''}`}
              aria-pressed={filter === key}
              onClick={() => setFilter(key)}
            >
              {label}
            </button>
          ))}
        </div>
        <select
          className="form-select dyn3-select"
          value={courseFilter}
          onChange={(e) => setCourseFilter(e.target.value)}
          aria-label="تصفية حسب المادة"
        >
          <option value="all">كل المواد</option>
          {courseNames.map((name) => <option key={name} value={name}>{name}</option>)}
        </select>
        <input
          className="form-control dyn3-date"
          type="date"
          value={dateFilter}
          onChange={(e) => setDateFilter(e.target.value)}
          aria-label="تصفية حسب التاريخ"
        />
        {hasFilters && (
          <button type="button" className="dyn3-clear" onClick={clearFilters}>
            <i className="bi bi-x-circle" aria-hidden="true" /> مسح الفلاتر
          </button>
        )}
        <span className="dyn3-count">{shown.length} من {items.length} جلسة</span>
      </div>

      {shown.length === 0 ? (
        <section className="attendance-panel text-center py-4">
          <p className="text-muted mb-2">
            {items.length === 0 ? 'لا توجد جلسات مسجلة حتى الآن.' : 'مفيش جلسات مطابقة للبحث أو الفلاتر دي.'}
          </p>
          {hasFilters && items.length > 0 && (
            <button type="button" className="btn-outline-navy btn-sm" onClick={clearFilters}>مسح الفلاتر</button>
          )}
        </section>
      ) : (
        <div className="dyn3-session-grid">
          {shown.map((s, i) => {
            const c = s.counters
            const attended = c ? (c.present ?? 0) + (c.late ?? 0) : null
            const pct = c && c.total > 0 ? Math.round((attended / c.total) * 100) : null
            const tone = pct === null ? 'none' : pct >= 85 ? 'safe' : pct >= 75 ? 'watch' : 'danger'
            return (
              <article
                key={s.id}
                className={`dyn3-session-card dyn3-session-${s.status} dyn3-rise`}
                style={{ animationDelay: `${Math.min(i, 12) * 45}ms` }}
              >
                <div className="dyn3-session-head">
                  <span className={`dyn3-session-status dyn3-status-${s.status}`}>
                    {s.status === 'open' && <span className="dyn3-live-dot" aria-hidden="true" />}
                    <i className={`bi ${STATUS_ICON[s.status] ?? 'bi-calendar'}`} aria-hidden="true" />
                    {STATUS_AR[s.status] ?? s.status}
                  </span>
                  <span className="dyn3-session-date">{s.date}</span>
                </div>
                <h3 className="dyn3-session-title">{s.schedule?.offering?.course?.name ?? '—'}</h3>
                <div className="dyn3-session-meta">
                  <span>{TYPE_LABEL[s.schedule?.type] || s.schedule?.type || '—'}</span>
                  <span className="time-range">{fmtTime(s.schedule?.start_time)} – {fmtTime(s.schedule?.end_time)}</span>
                  {s.schedule?.room?.name && <span>{s.schedule.room.name}</span>}
                </div>
                {pct !== null ? (
                  <div className="dyn3-session-rate">
                    <span className="dyn3-course-track" aria-hidden="true">
                      <span className={`dyn3-course-fill dyn3-fill-${tone}`} style={{ width: `${pct}%` }} />
                    </span>
                    <span><b className={`dyn3-rate-${tone}`}>{pct}٪</b> حضور ({attended} من {c.total})</span>
                  </div>
                ) : (
                  <div className="dyn3-course-norate">
                    {s.status === 'scheduled' ? 'لسه ما اتفتحتش' : s.status === 'cancelled' ? 'اتلغت في اليوم ده' : 'نسبة الحضور مش متاحة'}
                  </div>
                )}
                <div className="dyn3-session-actions">
                  <Link to={`/session/${encodeURIComponent(s.id)}`} className="btn-navy btn-sm">
                    {s.status === 'open' ? 'متابعة المسح' : s.status === 'scheduled' ? 'بدء الجلسة' : 'صفحة الجلسة'}
                  </Link>
                  <Link to={`/sessions/${encodeURIComponent(s.id)}`} className="btn-outline-navy btn-sm">
                    فتح الكشف
                  </Link>
                </div>
              </article>
            )
          })}
        </div>
      )}
    </div>
  )
}
