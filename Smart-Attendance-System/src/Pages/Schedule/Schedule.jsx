import { useEffect, useState } from 'react'
import Button from '../../Components/common/Button/Button'
import ConfirmDialog from '../../Components/common/ConfirmDialog/ConfirmDialog'
import DataTable from '../../Components/common/DataTable/DataTable'
import Modal from '../../Components/common/Modal/Modal'
import { useSchedule } from '../../Context/useSchedule'
import { useTerms } from '../../Context/useTerms'
import { MONTHS, WEEK_DAYS, dayName, fromISO, longDate, toISO } from '../../Utils/dates'
import { findConflict } from '../../Services/scheduleService'
import { termLabel } from '../../Utils/terms'
import { fmtTime } from '../../Utils/time12.jsx'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import './Schedule.css'

const TYPES = ['محاضرة', 'سكشن', 'معمل']
const EMPTY_FORM = { name: '', code: '', type: 'محاضرة', year: '1', major: '', day: 'السبت', from: '10:00', to: '12:00', room: '' }

const YEAR_LABEL = { 1: 'الأولى', 2: 'الثانية', 3: 'الثالثة', 4: 'الرابعة' }
const toMin = (hhmm) => {
  const [h, m] = String(hhmm ?? '0:0').split(':').map(Number)
  return (h || 0) * 60 + (m || 0)
}
const firstLevel = (s) => (Array.isArray(s.academicLevels) && s.academicLevels.length
  ? Number(s.academicLevels[0])
  : Number(String(s.year ?? '').split('،')[0]) || 0)

// لوحة الأسبوع: اليوم الحالي مميز، والجلسة الشغالة دلوقتي نابضة،
// وكل فرقة ليها لون. دوس على أي موعد لتعديله.
function WeekBoard({ sessions, onEdit }) {
  const [now, setNow] = useState(() => new Date())
  useEffect(() => {
    const id = setInterval(() => setNow(new Date()), 60000)
    return () => clearInterval(id)
  }, [])

  const todayName = dayName(now)
  const nowMin = now.getHours() * 60 + now.getMinutes()
  const byDay = WEEK_DAYS.map((day) => ({
    day,
    items: sessions
      .filter((s) => s.day === day)
      .sort((a, b) => a.from.localeCompare(b.from)),
  }))
  const liveToday = byDay.find((d) => d.day === todayName)?.items
    .find((s) => nowMin >= toMin(s.from) && nowMin < toMin(s.to))
  const nextToday = byDay.find((d) => d.day === todayName)?.items
    .find((s) => toMin(s.from) > nowMin)

  return (
    <section className="sch-card dyn2-week">
      <div className="sch-head">
        <h2>أسبوعك في لمحة</h2>
        <span className="dyn2-now-pill">
          <i className="bi bi-clock" aria-hidden="true" /> دلوقتي {fmtTime(now)}
          {liveToday
            ? <> · شغالة: <b>{liveToday.name}</b></>
            : nextToday
              ? <> · الجاية: <b>{nextToday.name}</b> {fmtTime(nextToday.from)}</>
              : <> · مفيش جلسات تانية النهارده</>}
        </span>
      </div>
      <div className="dyn2-week-grid">
        {byDay.map(({ day, items }) => {
          const isToday = day === todayName
          return (
            <div key={day} className={'dyn2-day' + (isToday ? ' is-today' : '')}>
              <div className="dyn2-day-head">
                <b>{day}</b>
                {isToday && <span className="dyn2-today-badge">النهارده</span>}
              </div>
              {isToday && (
                <div className="dyn2-now-line" aria-hidden="true">
                  <span style={{ insetInlineStart: `${Math.min(100, Math.max(0, ((nowMin - 480) / (1320 - 480)) * 100))}%` }} />
                </div>
              )}
              {items.length === 0 && <span className="dyn2-day-empty">لا يوجد</span>}
              {items.map((s) => {
                const live = isToday && nowMin >= toMin(s.from) && nowMin < toMin(s.to)
                const done = isToday && nowMin >= toMin(s.to)
                const level = firstLevel(s)
                return (
                  <button
                    key={s.id}
                    type="button"
                    className={'dyn2-slot' + (live ? ' is-live' : '') + (done ? ' is-done' : '')}
                    onClick={() => onEdit(s)}
                    title="دوس للتعديل"
                  >
                    <span className="dyn2-slot-top">
                      <b>{s.name}</b>
                      {live && <span className="dyn2-live-badge"><i /> شغالة دلوقتي</span>}
                    </span>
                    <small>{s.type} · <span className="time-range">{fmtTime(s.from)} – {fmtTime(s.to)}</span> · {s.room}</small>
                    {level > 0 && (
                      <span className={`dyn2-year-chip dyn2-year-${level}`}>
                        الفرقة {YEAR_LABEL[level] ?? level}
                      </span>
                    )}
                  </button>
                )
              })}
            </div>
          )
        })}
      </div>
      <div className="dyn2-year-legend">
        {[1, 2, 3, 4].map((level) => (
          <span key={level}><i className={`dyn2-year-dot dyn2-year-${level}`} /> الفرقة {YEAR_LABEL[level]}</span>
        ))}
        <span className="text-muted">دوس على أي موعد لتعديله</span>
      </div>
    </section>
  )
}

function SessionsTab() {
  const { data, addSession, updateSession, removeSession } = useSchedule()
  const [form, setForm] = useState(EMPTY_FORM)
  const [editing, setEditing] = useState(null)
  const [deleting, setDeleting] = useState(null)
  const [saving, setSaving] = useState(false)
  const [saveError, setSaveError] = useState('')
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value })

  const badTime = form.from >= form.to
  const conflict = badTime ? null : findConflict(data.sessions, form, editing?.id)
  const canSave = form.name.trim() && form.room.trim() && !badTime && !conflict && !saving

  async function save(e) {
    e.preventDefault()
    if (!canSave) return
    setSaving(true)
    setSaveError('')
    try {
      const values = { ...form, name: form.name.trim(), room: form.room.trim() }
      if (editing?.id) await updateSession(editing.id, values)
      else await addSession(values)
      close()
    } catch (err) {
      setSaveError(err?.message || 'حصلت مشكلة أثناء حفظ الموعد.')
    } finally {
      setSaving(false)
    }
  }

  function close() {
    setForm(EMPTY_FORM)
    setEditing(null)
    setSaveError('')
  }
  function openNew() {
    setForm(EMPTY_FORM)
    setSaveError('')
    setEditing({})
  }
  function edit(s) {
    setForm({ ...EMPTY_FORM, ...s })
    setSaveError('')
    setEditing(s)
  }

  async function confirmDelete() {
    if (!deleting || saving) return
    setSaving(true)
    try {
      await removeSession(deleting.id)
      setDeleting(null)
    } finally {
      setSaving(false)
    }
  }

  const rows = [...data.sessions].sort((a, b) => WEEK_DAYS.indexOf(a.day) - WEEK_DAYS.indexOf(b.day) || a.from.localeCompare(b.from))
  const columns = [
    {
      key: 'name',
      header: 'المادة',
      render: (s) => (
        <span className="dyn2-course-cell">
          {s.name}
          {firstLevel(s) > 0 && (
            <span className={`dyn2-year-chip dyn2-year-${firstLevel(s)}`}>
              الفرقة {YEAR_LABEL[firstLevel(s)] ?? firstLevel(s)}
            </span>
          )}
        </span>
      ),
    },
    { key: 'type', header: 'النوع' },
    { key: 'instructor', header: 'الدكتور / المعيد' },
    { key: 'time', header: 'اليوم والوقت', render: (s) => `${s.day} ${fmtTime(s.from)}–${fmtTime(s.to)}` },
    { key: 'room', header: 'القاعة' },
  ]

  return (
    <>
      <WeekBoard sessions={data.sessions} onEdit={edit} />
      <section className="sch-card">
        <div className="sch-head">
          <h2>المواعيد الحالية</h2>
          <Button onClick={openNew}><i className="bi bi-plus-lg" aria-hidden="true" />إضافة موعد</Button>
        </div>
        <DataTable
          caption="المواعيد الحالية"
          columns={columns}
          data={rows}
          emptyMessage="مفيش مواعيد لسه"
          rowActions={(s) => (
            <>
              <Button variant="outline" size="small" onClick={() => edit(s)} aria-label={`تعديل ${s.name}`}>تعديل</Button>
              <Button variant="danger" size="small" onClick={() => setDeleting(s)} aria-label={`حذف ${s.name}`}>حذف</Button>
            </>
          )}
        />
      </section>

      <Modal
        open={editing !== null}
        title={editing?.id ? 'تعديل موعد' : 'إضافة موعد'}
        onClose={close}
        footer={
          <>
            <Button variant="outline" onClick={close}>إلغاء</Button>
            <Button type="submit" form="session-form" disabled={!canSave}>
              {saving ? 'جاري الحفظ...' : 'حفظ الموعد'}
            </Button>
          </>
        }
      >
        <form id="session-form" onSubmit={save}>
          <div className="sch-grid">
            <label>المادة<input className="form-control" value={form.name} onChange={set('name')} data-autofocus /></label>
            <label>كود المادة (اختياري)<input className="form-control" value={form.code} onChange={set('code')} /></label>
            <label>النوع
              <select className="form-select" value={form.type} onChange={set('type')}>{TYPES.map((t) => <option key={t}>{t}</option>)}</select>
            </label>
            <label>الفرقة (مثال: 1 أو 2،3)<input className="form-control" value={form.year} onChange={set('year')} /></label>
            <label>التخصص (اختياري، لو فاضي يبقى كل التخصصات)<input className="form-control" value={form.major} onChange={set('major')} /></label>
            <label>اليوم
              <select className="form-select" value={form.day} onChange={set('day')}>{WEEK_DAYS.map((d) => <option key={d}>{d}</option>)}</select>
            </label>
            <label>من<input type="time" className="form-control" value={form.from} onChange={set('from')} /></label>
            <label>إلى<input type="time" className="form-control" value={form.to} onChange={set('to')} /></label>
            <label>القاعة<input className="form-control" value={form.room} onChange={set('room')} /></label>
          </div>
          {badTime && <div className="sch-alert" role="alert">وقت النهاية لازم يكون بعد وقت البداية.</div>}
          {conflict && form.name.trim() && (
            <div className="sch-alert" role="alert">
              عندك موعد تاني يوم {conflict.day} {fmtTime(conflict.from)}–{fmtTime(conflict.to)} ({conflict.name}). غيّر الوقت.
            </div>
          )}
          {saveError && <div className="sch-alert" role="alert">{saveError}</div>}
        </form>
      </Modal>

      <ConfirmDialog
        open={deleting !== null}
        title="حذف موعد"
        message={`متأكد إنك عايز تحذف موعد ${deleting?.name ?? ''} (${deleting?.day ?? ''} ${deleting?.from ? fmtTime(deleting.from) : ''})؟`}
        confirmLabel="حذف"
        onConfirm={confirmDelete}
        onCancel={() => setDeleting(null)}
      />
    </>
  )
}

function Calendar({ data }) {
  const today = new Date()
  const [month, setMonth] = useState(new Date(today.getFullYear(), today.getMonth(), 1))
  const first = (month.getDay() + 1) % 7
  const count = new Date(month.getFullYear(), month.getMonth() + 1, 0).getDate()
  const cells = [...Array(first).fill(null), ...Array.from({ length: count }, (_, i) => i + 1)]
  const move = (n) => setMonth(new Date(month.getFullYear(), month.getMonth() + n, 1))
  const iso = (d) => toISO(new Date(month.getFullYear(), month.getMonth(), d))

  return (
    <div className="sch-cal">
      <div className="sch-cal__head">
        <button onClick={() => move(1)} aria-label="الشهر اللي بعده"><i className="bi bi-chevron-double-right" /></button>
        <strong>{MONTHS[month.getMonth()]} {month.getFullYear()}</strong>
        <button onClick={() => move(-1)} aria-label="الشهر اللي قبله"><i className="bi bi-chevron-double-left" /></button>
      </div>
      <div className="sch-cal__grid">
        {['س', 'ح', 'ن', 'ث', 'ر', 'خ', 'ج'].map((d) => <b key={d}>{d}</b>)}
        {cells.map((d, i) => {
          const off = d && data.holidays.some((h) => h.from <= iso(d) && iso(d) <= h.to)
          const isToday = d && iso(d) === toISO(today)
          return <span key={i} className={(off ? 'is-off ' : '') + (isToday ? 'is-today' : '')}>{d}</span>
        })}
      </div>
    </div>
  )
}

function HolidaysTab() {
  const { data, addHoliday, removeHoliday, cancelSession } = useSchedule()
  const { currentTerm } = useTerms()
  const [h, setH] = useState({ from: currentTerm?.startDate ?? '', to: currentTerm?.startDate ?? '', reason: '' })
  const [c, setC] = useState({ sessionId: '', date: '', reason: '' })
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')

  const badRange = !h.from || !h.to || h.to < h.from
  const session = data.sessions.find((s) => s.id === c.sessionId)
  const dates = []
  if (session) {
    const d = new Date()
    for (let i = 0; i < 56; i++, d.setDate(d.getDate() + 1)) {
      if (dayName(d) === session.day) dates.push(new Date(d))
    }
  }

  async function handleAddHoliday() {
    if (badRange || busy) return
    setBusy(true)
    setMsg('')
    try {
      await addHoliday({ ...h, reason: h.reason.trim() })
      setH({ ...h, reason: '' })
    } catch (err) {
      setMsg(err?.message || 'تعذر حفظ الإجازة.')
    } finally {
      setBusy(false)
    }
  }

  async function handleCancelSession() {
    if (!session || !c.date || busy) return
    setBusy(true)
    setMsg('')
    try {
      await cancelSession({ ...c, reason: c.reason.trim() })
      setC({ sessionId: '', date: '', reason: '' })
    } catch (err) {
      setMsg(err?.message || 'تعذر إلغاء الجلسة.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="sch-two">
      <div>
        <section className="sch-card">
          <h2>إضافة إجازة</h2>
          <div className="sch-grid sch-grid--2">
            <label>من تاريخ<input type="date" className="form-control" value={h.from} onChange={(e) => setH({ ...h, from: e.target.value })} /></label>
            <label>إلى تاريخ<input type="date" className="form-control" value={h.to} onChange={(e) => setH({ ...h, to: e.target.value })} /></label>
          </div>
          <label className="d-block mt-2">السبب<input className="form-control" value={h.reason} onChange={(e) => setH({ ...h, reason: e.target.value })} /></label>
          <div className="sch-info"><i className="bi bi-info-circle-fill" /> مفيش جلسات هتتولّد في الأيام دي</div>
          {badRange && <div className="sch-alert" role="alert">اختار تاريخ بداية ونهاية صح (النهاية بعد البداية).</div>}
          <Button disabled={badRange || busy} onClick={handleAddHoliday}>حفظ الإجازة</Button>
        </section>

        <section className="sch-card">
          <h2>إلغاء جلسة ليوم واحد</h2>
          <label className="d-block">المادة
            <select className="form-select" value={c.sessionId} onChange={(e) => setC({ ...c, sessionId: e.target.value, date: '' })}>
              <option value="">اختار الجلسة</option>
              {data.sessions.map((s) => <option key={s.id} value={s.id}>{s.name} • {s.type} • {s.day} {fmtTime(s.from)}</option>)}
            </select>
          </label>
          <label className="d-block mt-2">التاريخ
            <select className="form-select" value={c.date} onChange={(e) => setC({ ...c, date: e.target.value })} disabled={!session}>
              <option value="">اختار التاريخ</option>
              {dates.map((d) => <option key={toISO(d)} value={toISO(d)}>{longDate(d)}</option>)}
            </select>
          </label>
          <label className="d-block mt-2">السبب<input className="form-control" value={c.reason} onChange={(e) => setC({ ...c, reason: e.target.value })} /></label>
          {msg && <div className="sch-alert mt-2" role="alert">{msg}</div>}
          <Button className="mt-3" variant="danger" disabled={!session || !c.date || busy} onClick={handleCancelSession}>إلغاء الجلسة</Button>
        </section>
      </div>

      <div>
        <section className="sch-card">
          <h2>الإجازات المسجّلة</h2>
          <ul className="sch-list">
            {data.holidays.map((x) => (
              <li key={x.id}>
                <span>{x.reason || 'إجازة'} • {x.from === x.to ? longDate(fromISO(x.from)) : `${x.from} → ${x.to}`}</span>
                <Button size="small" variant="danger" disabled={busy} onClick={() => removeHoliday(x.id)}>حذف</Button>
              </li>
            ))}
            {data.cancelled.map((x) => {
              const s = data.sessions.find((y) => y.id === x.sessionId)
              return (
                <li key={x.id}>
                  <span>جلسة ملغية • {s?.name ?? '—'} • {longDate(fromISO(x.date))}</span>
                </li>
              )
            })}
            {data.holidays.length + data.cancelled.length === 0 && <li className="text-muted">مفيش إجازات مسجلة.</li>}
          </ul>
        </section>
        <Calendar data={data} />
      </div>
    </div>
  )
}

export default function Schedule() {
  const { currentTerm } = useTerms()
  const { data, loading: scheduleLoading } = useSchedule()
  const [tab, setTab] = useState('sessions')

  return (
    <div className="schedule">
      <div className="page-title">
        <h1 className="h2">الجدول والإجازات</h1>
        <p>{currentTerm ? termLabel(currentTerm) : ''} • مواعيدك أنت بس</p>
      </div>
      <div className="sch-tabs" role="tablist">
        <button role="tab" aria-selected={tab === 'sessions'} className={tab === 'sessions' ? 'on' : ''} onClick={() => setTab('sessions')}>المواعيد</button>
        <button role="tab" aria-selected={tab === 'holidays'} className={tab === 'holidays' ? 'on' : ''} onClick={() => setTab('holidays')}>الإجازات</button>
      </div>
      {scheduleLoading && data.sessions.length === 0 ? <LoadingState message="بنجيب الجدول…" /> : tab === 'sessions' ? <SessionsTab /> : <HolidaysTab />}
    </div>
  )
}
