import { useCallback, useEffect, useRef, useState } from 'react'
import StudentPhoto from '../../Components/common/StudentPhoto/StudentPhoto'
import { Link, useParams } from 'react-router-dom'
import PageTitle from '../../Components/PageTitle'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import {
  TYPE_LABEL,
  closeSession,
  exportSessionExcel,
  getSessionView,
  scanStudent,
  startSession,
} from '../../Services/sessionService'
import { fmtTime } from '../../Utils/time12.jsx'
import { useToast } from '../../Components/Toast'

const STATUS_LABEL = { present: 'حاضر', late: 'متأخر', absent: 'غائب', pending: 'لم يُحسم' }
const SOUND_KEY = 'attendance-scan-sound'

// opened_at / scanned_at ممكن ييجوا ISO أو "YYYY-MM-DD HH:MM:SS"
function parseDateTime(value) {
  if (!value) return null
  const d = new Date(String(value).replace(' ', 'T'))
  return Number.isNaN(d.getTime()) ? null : d
}

function atTime(dateStr, hhmm) {
  if (!dateStr || !hhmm) return null
  const [h, m] = String(hhmm).split(':').map(Number)
  const d = new Date(`${dateStr}T00:00:00`)
  d.setHours(h || 0, m || 0, 0, 0)
  return Number.isNaN(d.getTime()) ? null : d
}

// مدة قصيرة للعدّادات: "12:05" أو "1:12:05"، والمدد الطويلة بالأيام
function fmtClock(ms) {
  const totalSec = Math.max(0, Math.floor(Math.abs(ms) / 1000))
  const days = Math.floor(totalSec / 86400)
  if (days > 0) {
    const h = Math.floor((totalSec % 86400) / 3600)
    const dayLabel = days === 1 ? 'يوم' : days === 2 ? 'يومين' : days <= 10 ? `${days} أيام` : `${days} يوم`
    return h > 0 ? `${dayLabel} و${h === 1 ? 'ساعة' : h === 2 ? 'ساعتين' : h <= 10 ? `${h} ساعات` : `${h} ساعة`}` : dayLabel
  }
  const h = Math.floor(totalSec / 3600)
  const m = Math.floor((totalSec % 3600) / 60)
  const s = totalSec % 60
  const p = (n) => String(n).padStart(2, '0')
  return h > 0 ? `${h}:${p(m)}:${p(s)}` : `${m}:${p(s)}`
}

// عدّاد بيتحرك من قيمته القديمة للجديدة بدل ما يقفز فجأة
function AnimatedCount({ value }) {
  const [shown, setShown] = useState(value)
  const [reducedMotion] = useState(
    () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false,
  )
  const shownRef = useRef(value)
  useEffect(() => {
    const from = shownRef.current
    if (from === value) return undefined
    if (reducedMotion) {
      shownRef.current = value
      return undefined
    }
    let raf
    const start = performance.now()
    const duration = 550
    const tick = (t) => {
      const k = Math.min(1, (t - start) / duration)
      const eased = 1 - (1 - k) ** 3
      const current = Math.round(from + (value - from) * eased)
      shownRef.current = current
      setShown(current)
      if (k < 1) raf = requestAnimationFrame(tick)
    }
    raf = requestAnimationFrame(tick)
    return () => cancelAnimationFrame(raf)
  }, [value, reducedMotion])
  return <>{reducedMotion ? value : shown}</>
}

// صوت تنبيه خفيف بـWebAudio من غير أي ملفات صوت
function playBeep(ok) {
  try {
    const Ctx = window.AudioContext || window.webkitAudioContext
    if (!Ctx) return
    const ctx = new Ctx()
    const osc = ctx.createOscillator()
    const gain = ctx.createGain()
    osc.type = 'sine'
    osc.frequency.value = ok ? 880 : 220
    gain.gain.setValueAtTime(0.0001, ctx.currentTime)
    gain.gain.exponentialRampToValueAtTime(0.12, ctx.currentTime + 0.02)
    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + (ok ? 0.18 : 0.3))
    osc.connect(gain).connect(ctx.destination)
    osc.start()
    osc.stop(ctx.currentTime + (ok ? 0.2 : 0.32))
    osc.onended = () => ctx.close().catch(() => {})
  } catch {
    // الصوت اختياري، لو المتصفح منعه ما نعطّلش التسجيل
  }
}

export default function Session() {
  const { id } = useParams()
  return <SessionPage key={id} id={decodeURIComponent(id)} />
}

function SessionPage({ id }) {
  const [view, setView] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [late, setLate] = useState(15)
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState(null)
  const [lastScan, setLastScan] = useState(null)
  const [scanOverlayVisible, setScanOverlayVisible] = useState(false)
  const [shakeKey, setShakeKey] = useState(0)
  const [query, setQuery] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const [soundOn, setSoundOn] = useState(() => {
    try { return localStorage.getItem(SOUND_KEY) === '1' } catch { return false }
  })
  const [now, setNow] = useState(() => new Date())
  const [endSnoozeUntil, setEndSnoozeUntil] = useState(0)
  const toast = useToast()
  const inputRef = useRef(null)
  const pageRef = useRef(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const data = await getSessionView(id)
      setView(data)
      if (data?.session?.lateAfterMinutes !== undefined && data.session.lateAfterMinutes !== null) {
        setLate(data.session.lateAfterMinutes)
      }
      return data
    } catch (err) {
      setError(err?.message || 'الجلسة غير موجودة')
      return null
    } finally {
      setLoading(false)
    }
  }, [id])

  useEffect(() => {
    let alive = true
    getSessionView(id)
      .then((data) => {
        if (!alive) return
        setView(data)
        setError('')
        if (data?.session?.lateAfterMinutes !== undefined && data.session.lateAfterMinutes !== null) {
          setLate(data.session.lateAfterMinutes)
        }
      })
      .catch((err) => {
        if (alive) setError(err?.message || 'الجلسة غير موجودة')
      })
      .finally(() => {
        if (alive) setLoading(false)
      })
    return () => { alive = false }
  }, [id])

  const sessionOpen = view?.session?.status === 'open'

  // قارئ الـQR بيكتب زي الكيبورد، فلازم المؤشر يفضل في خانة المسح طول
  // الجلسة مفتوحة: لو الدكتور داس في حتة فاضية يرجع لها، ولو بدأ يكتب
  // (أو القارئ بدأ يبعت الكود) وهو واقف على زرار، ننقله للخانة قبل ما
  // أول رقم يضيع. الأزرار واللينكات نفسها بتفضل شغالة عادي.
  useEffect(() => {
    if (!sessionOpen) return undefined
    const interactive = 'button, a, input, select, textarea, [contenteditable="true"]'
    function onPointerDown(event) {
      if (event.target.closest(interactive)) return
      setTimeout(() => inputRef.current?.focus(), 0)
    }
    function onKeyDown(event) {
      if (event.ctrlKey || event.metaKey || event.altKey) return
      if (event.key.length !== 1) return
      const active = document.activeElement
      if (active === inputRef.current) return
      if (active && active.closest && active.closest('input, select, textarea, [contenteditable="true"]')) return
      inputRef.current?.focus()
    }
    document.addEventListener('pointerdown', onPointerDown)
    document.addEventListener('keydown', onKeyDown, true)
    return () => {
      document.removeEventListener('pointerdown', onPointerDown)
      document.removeEventListener('keydown', onKeyDown, true)
    }
  }, [sessionOpen])

  // مؤقّت حي كل ثانية طول الجلسة مفتوحة (حد التأخير ونهاية الجلسة)
  useEffect(() => {
    if (!sessionOpen) return undefined
    const t = setInterval(() => setNow(new Date()), 1000)
    return () => clearInterval(t)
  }, [sessionOpen])

  // اهتزاز الشاشة مع كل خطأ مسح جديد، من غير إعادة تركيب خانة المسح
  useEffect(() => {
    if (!shakeKey || !pageRef.current) return
    const el = pageRef.current
    el.classList.remove('dyn-shake')
    void el.offsetWidth
    el.classList.add('dyn-shake')
  }, [shakeKey])

  // كارت الاسكان الكبير: يظهر في الوش، يختفي لوحده بعد ثواني،
  // وكل اسكان جديد يبدله ويعيد المؤقت. التركيز يفضل على خانة الاسكان
  // طول الوقت عشان المسح المتتالي ما يتعطلش.
  useEffect(() => {
    if (!lastScan) return undefined
    setScanOverlayVisible(true)
    inputRef.current?.focus()
    const t = setTimeout(() => {
      setScanOverlayVisible(false)
      inputRef.current?.focus()
    }, 3500)
    return () => clearTimeout(t)
  }, [lastScan])

  function toggleSound() {
    setSoundOn((prev) => {
      const next = !prev
      try { localStorage.setItem(SOUND_KEY, next ? '1' : '0') } catch { /* التخزين اختياري */ }
      if (next) playBeep(true)
      return next
    })
  }

  if (loading && !view) return <LoadingState />

  if (error || !view?.session) {
    return (
      <div className="attendance-page">
        <PageTitle title={error || 'الجلسة غير موجودة'} />
        <Link to="/sessions" className="btn-outline-navy">العودة للكشوف</Link>
      </div>
    )
  }

  const { session, counters, records } = view
  const status = session.status ?? 'scheduled'
  const opened = status === 'open' || status === 'closed'
  const counts = counters ?? { present: 0, late: 0, pending: 0, absent: 0, total: 0 }
  const total = counts.total || records.length
  const attended = (counts.present ?? 0) + (counts.late ?? 0)
  const attendedPct = total > 0 ? Math.round((attended / total) * 100) : 0

  // آخر المسجلين: من recentScans لو موجودة، وإلا من records مرتبة بوقت المسح
  const recentSource = (view.recentScans?.length ? view.recentScans : records)
    .filter((row) => (row.status === 'present' || row.status === 'late') && row.scanned_at)
    .slice()
    .sort((a, b) => String(b.scanned_at).localeCompare(String(a.scanned_at)))
    .slice(0, 5)

  const startedAt = parseDateTime(session.startedAt)
  const lateDeadline = startedAt
    ? new Date(startedAt.getTime() + (session.lateAfterMinutes ?? 15) * 60000)
    : null
  const sessionEndsAt = atTime(session.date, session.to)
  const showEndPrompt = status === 'open'
    && sessionEndsAt
    && now >= sessionEndsAt
    && now.getTime() >= endSnoozeUntil

  const normalizedQuery = query.trim().replace(/\s+/g, ' ')
  const filteredRecords = records.filter((row) => {
    if (statusFilter !== 'all' && row.status !== statusFilter) return false
    if (!normalizedQuery) return true
    const name = row.student?.name ?? ''
    const uniId = String(row.student?.university_id ?? '')
    return name.includes(normalizedQuery) || uniId.includes(normalizedQuery.replace(/\s/g, ''))
  })

  async function start() {
    if (busy) return
    setBusy(true)
    setNotice(null)
    try {
      await startSession(id, late)
      await load()
      toast.success('تم فتح الجلسة وبدأ تسجيل الحضور.')
      setTimeout(() => inputRef.current?.focus(), 50)
    } catch (err) {
      toast.error(err?.message || 'تعذر فتح الجلسة.')
      setNotice({ type: 'bad', text: err?.message || 'تعذر فتح الجلسة.' })
    } finally {
      setBusy(false)
    }
  }

  async function scan(event) {
    event.preventDefault()
    if (!code.trim() || busy) return
    setBusy(true)
    try {
      const result = await scanStudent(id, code)
      setCode('')
      // الصورة مش بتيجي مع نتيجة المسح، بنجيبها من records بعد إعادة التحميل
      const fresh = await load()
      const row = fresh?.records?.find(
        (r) => String(r.student?.university_id ?? '') === String(result.student.university_id ?? ''),
      )
      setNotice(null)
      setLastScan({
        key: Date.now(),
        name: result.student.name,
        universityId: result.student.university_id,
        photoUrl: row?.student?.photo_url ?? null,
        status: result.status,
        // وقت المسح من الـrecord نفسه (ISO) عشان يطابق اللي في الجدول
        scannedAt: row?.scanned_at ?? result.scanned_at,
      })
      if (soundOn) playBeep(true)
    } catch (err) {
      setNotice({ type: 'bad', text: err?.message || 'تعذر تسجيل الطالب.' })
      setCode('')
      setShakeKey((k) => k + 1)
      if (soundOn) playBeep(false)
    } finally {
      setBusy(false)
      setTimeout(() => inputRef.current?.focus(), 30)
    }
  }

  async function close() {
    if (busy) return
    setBusy(true)
    setNotice(null)
    try {
      await closeSession(id)
      await load()
      toast.success('تم إغلاق الجلسة وتحويل باقي الطلاب لغياب.')
    } catch (err) {
      toast.error(err?.message || 'تعذر إغلاق الجلسة.')
      setNotice({ type: 'bad', text: err?.message || 'تعذر إغلاق الجلسة.' })
    } finally {
      setBusy(false)
    }
  }

  async function handleExport() {
    try {
      await exportSessionExcel(id, session.date)
      toast.success('اتصدّر كشف الجلسة Excel')
    } catch (err) {
      toast.error(err?.message || 'تعذر تصدير ملف الإكسيل.')
    }
  }

  return (
    <div className="attendance-page" ref={pageRef}>
      {lastScan && scanOverlayVisible && (
        <div
          key={lastScan.key}
          className={`dyn-scan-card dyn-scan-overlay dyn-scan-${lastScan.status === 'late' ? 'late' : 'present'}`}
          role="status"
        >
          <span className="dyn-scan-photo">
            <StudentPhoto photoUrl={lastScan.photoUrl} name={lastScan.name} fill />
          </span>
          <span className="dyn-scan-body">
            <b>{lastScan.name}</b>
            <span className="dyn-scan-meta">
              <span className={`status-badge status-${lastScan.status === 'late' ? 'late' : 'present'}`}>
                {lastScan.status === 'late' ? 'متأخر' : 'حاضر'}
              </span>
              <span dir="ltr" className="uni-code">{lastScan.universityId}</span>
              <span>اتسجل {fmtTime(parseDateTime(lastScan.scannedAt), { seconds: true })}</span>
            </span>
          </span>
          <i className="bi bi-check-circle-fill dyn-scan-check" aria-hidden="true" />
        </div>
      )}
      <PageTitle
        title={`${session.courseName || 'الجلسة'}: ${TYPE_LABEL[session.type] || ''}`}
        subtitle={`${session.date}${session.year ? ` · الفرقة ${session.year}` : ''} · ${session.room} · ${fmtTime(session.from)} - ${fmtTime(session.to)}`}
      />

      {!opened && status !== 'cancelled' && (
        <section className="attendance-panel dyn-rise">
          <div className="qr-symbol"><i className="bi bi-qr-code-scan" /></div>
          <h2>الجلسة لسه ما اتفتحتش</h2>
          <label className="form-label mt-3">حد التأخير (بالدقائق)</label>
          <input
            className="form-control mx-auto"
            style={{ maxWidth: 240 }}
            type="number"
            min="0"
            value={late}
            onChange={(e) => setLate(e.target.value)}
          />
          <p className="text-muted mt-2">اللي يمسح بعد المدة دي من بداية الجلسة بيتسجل متأخر</p>
          <button className="btn-navy w-100" onClick={start} disabled={busy}>
            {busy ? 'جاري الفتح...' : 'ابدأ الجلسة'}
          </button>
          {notice && <div className={`alert mt-3 ${notice.type === 'ok' ? 'alert-success' : 'alert-danger'}`}>{notice.text}</div>}
        </section>
      )}

      {status === 'cancelled' && (
        <section className="attendance-panel dyn-rise">
          <h2>الجلسة دي ملغية</h2>
          <p className="mb-0 text-muted">تم إلغاء الجلسة في اليوم ده (إجازة أو إلغاء يدوي).</p>
        </section>
      )}

      {opened && (
        <>
          <div className="attendance-toolbar flex-wrap dyn-rise">
            <span className={`live-badge${status === 'open' ? ' dyn-live-pulse' : ''}`}>
              ● {status === 'closed' ? 'الجلسة مغلقة' : 'الجلسة مفتوحة'}
            </span>
            <div className="d-flex gap-2 flex-wrap">
              <button
                type="button"
                className="btn-outline-navy"
                onClick={toggleSound}
                aria-pressed={soundOn}
                title={soundOn ? 'كتم صوت التنبيه' : 'تشغيل صوت التنبيه'}
              >
                <i className={`bi ${soundOn ? 'bi-volume-up-fill' : 'bi-volume-mute-fill'} ms-1`} />
                الصوت {soundOn ? 'شغال' : 'مقفول'}
              </button>
              <button className="btn-outline-navy" onClick={handleExport}>
                <i className="bi bi-file-earmark-excel ms-1" /> تصدير Excel
              </button>
              <button className="btn-outline-navy" onClick={close} disabled={status === 'closed' || busy}>
                قفل الجلسة
              </button>
            </div>
            {status === 'open' && <span className="text-muted small">القفل بيسجل غياب لكل اللي ما اتمسحش</span>}
          </div>

          <div className="row g-3 my-2">
            {[['present', 'حاضر'], ['late', 'متأخر'], ['absent', 'غائب'], ['pending', 'لم يُحسم']].map(([key, label], i) => (
              <div className="col-6 col-md-3 dyn-rise" style={{ animationDelay: `${i * 70}ms` }} key={key}>
                <div className={`attendance-stat dyn-stat-${key}`}>
                  <b><AnimatedCount value={counts[key] ?? 0} /></b>
                  <span>{label}</span>
                </div>
              </div>
            ))}
          </div>

          <section className="attendance-panel dyn-rise" style={{ animationDelay: '120ms' }}>
            <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
              <strong>تقدم الحضور: {attended} من {total} ({attendedPct}٪)</strong>
              {status === 'open' && (
                <div className="dyn-timers">
                  {lateDeadline && (
                    <span className={`dyn-timer${now >= lateDeadline ? ' dyn-timer-warn' : ''}`}>
                      <i className="bi bi-alarm" aria-hidden="true" />
                      {now < lateDeadline
                        ? <>فاضل على حد التأخير <b dir="auto">{fmtClock(lateDeadline - now)}</b></>
                        : <>بدأ احتساب التأخير من <b>{fmtTime(lateDeadline)}</b></>}
                    </span>
                  )}
                  {sessionEndsAt && (
                    <span className={`dyn-timer${now >= sessionEndsAt ? ' dyn-timer-warn' : ''}`}>
                      <i className="bi bi-hourglass-split" aria-hidden="true" />
                      {now < sessionEndsAt
                        ? <>فاضل على نهاية الجلسة <b dir="auto">{fmtClock(sessionEndsAt - now)}</b></>
                        : <>عدّى وقت نهاية الجلسة من <b dir="auto">{fmtClock(now - sessionEndsAt)}</b></>}
                    </span>
                  )}
                </div>
              )}
            </div>
            <div
              className="dyn-progress"
              role="progressbar"
              aria-valuemin={0}
              aria-valuemax={100}
              aria-valuenow={attendedPct}
              aria-label="تقدم حضور الجلسة"
            >
              <span style={{ width: `${total > 0 ? (attended / total) * 100 : 0}%` }} />
            </div>
          </section>

          {showEndPrompt && (
            <section className="dyn3-end-prompt dyn-rise" role="alertdialog" aria-label="وقت المحاضرة خلص">
              <span className="dyn3-end-icon"><i className="bi bi-alarm-fill" aria-hidden="true" /></span>
              <div className="dyn3-end-body">
                <b>وقت المحاضرة خلص، أقفل الجلسة؟</b>
                <span>
                  الجلسة كان معاد نهايتها {fmtTime(session.to)} ولسه مفتوحة.
                  القفل هيسجل غياب لكل اللي ما اتمسحش، ومفيش قفل تلقائي.
                </span>
              </div>
              <div className="dyn3-end-actions">
                <button type="button" className="btn-navy" onClick={close} disabled={busy}>
                  {busy ? 'جاري القفل...' : 'اقفل الجلسة دلوقتي'}
                </button>
                <button
                  type="button"
                  className="btn-outline-navy"
                  onClick={() => {
                    setEndSnoozeUntil(Date.now() + 10 * 60 * 1000)
                    toast.info('تمام، الجلسة هتفضل مفتوحة وهنسألك تاني بعد 10 دقايق.')
                    setTimeout(() => inputRef.current?.focus(), 30)
                  }}
                >
                  سيبها مفتوحة
                </button>
              </div>
            </section>
          )}

          {status === 'open' ? (
            <section className="attendance-panel dyn-rise" style={{ animationDelay: '180ms' }}>
              <h3>جاهز للمسح</h3>
              <p>امسح QR الطالب أو اكتب الكود الجامعي يدويًا</p>
              <form onSubmit={scan} className="d-flex gap-2">
                <input
                  ref={inputRef}
                  className="form-control"
                  autoFocus
                  value={code}
                  onChange={(e) => setCode(e.target.value)}
                  placeholder="مرر الكارنيه على القارئ أو اكتب الكود"
                />
                <button className="btn-navy" disabled={busy || !code.trim()}>تسجيل</button>
              </form>
              {notice && (
                <div
                  key={notice.type === 'bad' ? `bad-${shakeKey}` : 'ok'}
                  className={`alert mt-3 ${notice.type === 'ok' ? 'alert-success' : 'alert-danger dyn-alert-shake'}`}
                  role="alert"
                >
                  {notice.text}
                </div>
              )}
            </section>
          ) : (
            <section className="attendance-panel dyn-rise" style={{ animationDelay: '180ms' }}>
              <h3>الجلسة مقفولة</h3>
              <p className="mb-0">الحضور والغياب اتحسموا، مفيش تسجيل جديد على الجلسة دي. الكشف تحت للعرض بس.</p>
              {notice && <div className={`alert mt-3 ${notice.type === 'ok' ? 'alert-success' : 'alert-danger'}`}>{notice.text}</div>}
            </section>
          )}

          {recentSource.length > 0 && (
            <section className="attendance-panel dyn-rise" style={{ animationDelay: '240ms' }}>
              <h3>آخر المسجلين</h3>
              <ul className="dyn-recent">
                {recentSource.map((row) => (
                  <li
                    key={row.id}
                    className={lastScan && String(row.student?.university_id ?? '') === String(lastScan.universityId ?? '')
                      ? 'dyn-recent-last'
                      : undefined}
                  >
                    <StudentPhoto photoUrl={row.student?.photo_url} name={row.student?.name} size={44} />
                    <span className="dyn-recent-body">
                      <b>{row.student?.name ?? '—'}</b>
                      <span className="text-muted small">
                        {STATUS_LABEL[row.status] ?? row.status} · {fmtTime(row.scanned_at, { seconds: true })}
                      </span>
                    </span>
                    <span className={`status-badge status-${row.status}`}>{STATUS_LABEL[row.status] ?? row.status}</span>
                  </li>
                ))}
              </ul>
            </section>
          )}

          <section className="attendance-panel mt-3 dyn-rise" style={{ animationDelay: '300ms' }}>
            <div className="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
              <h3 className="mb-0">سجل الطلاب ({filteredRecords.length} من {records.length})</h3>
              <Link to={`/sessions/${encodeURIComponent(id)}`} className="btn-outline-navy btn-sm">
                إدارة وتعديل الكشف
              </Link>
            </div>
            <div className="dyn-record-tools">
              <div className="dyn-search">
                <i className="bi bi-search" aria-hidden="true" />
                <input
                  className="form-control"
                  type="search"
                  value={query}
                  onChange={(e) => setQuery(e.target.value)}
                  placeholder="ابحث بالاسم أو الكود الجامعي"
                  aria-label="ابحث بالاسم أو الكود الجامعي"
                />
              </div>
              <div className="dyn-filter-chips" role="group" aria-label="تصفية حسب الحالة">
                {[['all', 'الكل'], ['present', 'حاضر'], ['late', 'متأخر'], ['pending', 'لم يُحسم'], ['absent', 'غائب']].map(([key, label]) => (
                  <button
                    key={key}
                    type="button"
                    className={`dyn-chip${statusFilter === key ? ' dyn-chip-active' : ''}`}
                    aria-pressed={statusFilter === key}
                    onClick={() => setStatusFilter(key)}
                  >
                    {label}
                  </button>
                ))}
              </div>
            </div>
            <div className="table-responsive">
              <table className="table align-middle">
                <thead>
                  <tr>
                    <th>الطالب</th>
                    <th>الكود الجامعي</th>
                    <th>الحالة</th>
                    <th>وقت المسح</th>
                  </tr>
                </thead>
                <tbody>
                  {filteredRecords.map((row) => {
                    const isLast = lastScan
                      && String(row.student?.university_id ?? '') === String(lastScan.universityId ?? '')
                    return (
                      <tr key={row.id} className={isLast ? 'dyn-row-last' : undefined}>
                        <td><span className="student-cell"><StudentPhoto photoUrl={row.student?.photo_url} name={row.student?.name} />{row.student?.name ?? '—'}</span></td>
                        <td dir="ltr" className="uni-code">{row.student?.university_id ?? '—'}</td>
                        <td><span className={`status-badge status-${row.status}`}>{STATUS_LABEL[row.status] ?? row.status}</span></td>
                        <td className="scan-time">{row.scanned_at ? fmtTime(row.scanned_at, { seconds: true }) : '—'}</td>
                      </tr>
                    )
                  })}
                  {filteredRecords.length === 0 && (
                    <tr>
                      <td colSpan={4} className="text-center text-muted">
                        {records.length === 0
                          ? 'مفيش طلاب مؤهلين في الجلسة دي لسه.'
                          : 'مفيش طلاب مطابقين للبحث أو التصفية دي.'}
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </section>
        </>
      )}

      <div className="session-back">
        <Link to="/sessions" className="btn-outline-navy">العودة لكشوف الجلسات</Link>
      </div>
    </div>
  )
}
