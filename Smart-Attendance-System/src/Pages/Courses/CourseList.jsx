const rateTone = (avg, sessions) => (!sessions ? 'none' : avg >= 85 ? 'safe' : avg >= 75 ? 'watch' : 'danger')

export default function CourseList({ courses, selectedId, countOf, statsOf, onSelect, note }) {
  return (
    <aside className="subjects-page__card subjects-page__courses" aria-label="المواد">
      <ul className="subjects-page__course-list">
        {courses.map((course, i) => {
          const stats = statsOf?.(course.id) ?? null
          const tone = stats ? rateTone(stats.avg, stats.sessions) : 'none'
          return (
            <li key={course.id} className="dyn3-rise" style={{ animationDelay: `${i * 60}ms` }}>
              <button
                type="button"
                className="subjects-page__course dyn3-course-card"
                aria-pressed={course.id === selectedId}
                onClick={() => onSelect(course.id)}
              >
                <strong>{course.name}</strong>
                {course.code && <span className="dyn3-course-code" dir="ltr">{course.code}</span>}
                <span className="dyn3-course-meta">
                  <span><i className="bi bi-people-fill" aria-hidden="true" /> {countOf(course.id)} طالب</span>
                  {stats?.sessions > 0 && (
                    <span><i className="bi bi-calendar-check" aria-hidden="true" /> {stats.sessions} جلسة مغلقة</span>
                  )}
                </span>
                {stats?.sessions > 0 ? (
                  <>
                    <span className="dyn3-course-rate">
                      <span className="dyn3-course-track" aria-hidden="true">
                        <span
                          className={`dyn3-course-fill dyn3-fill-${tone}`}
                          style={{ width: `${Math.min(100, Math.max(0, stats.avg))}%` }}
                        />
                      </span>
                      <b className={`dyn3-rate-${tone}`}>{Math.round(stats.avg)}٪ حضور</b>
                    </span>
                    {stats.below75 > 0 && (
                      <span className="dyn3-course-warn">
                        <i className="bi bi-exclamation-triangle-fill" aria-hidden="true" />
                        {stats.below75} طالب أقل من 75٪
                      </span>
                    )}
                  </>
                ) : (
                  <span className="dyn3-course-norate">لسه مفيش جلسات مغلقة</span>
                )}
              </button>
            </li>
          )
        })}
        {courses.length === 0 && (
          <li className="dyn3-course-empty">مفيش مواد مطابقة للبحث أو الفلترة دي</li>
        )}
      </ul>
      <p className="subjects-page__note">{note}</p>
    </aside>
  )
}
