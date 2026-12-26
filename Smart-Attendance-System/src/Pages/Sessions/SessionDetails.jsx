import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import PageTitle from '../../Components/PageTitle'
import Button from '../../Components/common/Button/Button'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import Modal from '../../Components/common/Modal/Modal'
import StudentPhoto from '../../Components/common/StudentPhoto/StudentPhoto'
import { exportSessionExcel, getSessionView, updateAttendanceRecord } from '../../Services/sessionService'
import { useToast } from '../../Components/Toast'
import { fmtTime } from '../../Utils/time12.jsx'

const STATUS_LABEL = {
  present: 'حاضر',
  late: 'متأخر',
  absent: 'غائب',
  pending: 'لم يُحسم',
}

export default function SessionDetails() {
  const { id } = useParams()
  const sid = decodeURIComponent(id)

  const [view, setView] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [editing, setEditing] = useState(null)
  const [status, setStatus] = useState('present')
  const [excuseNote, setExcuseNote] = useState('')
  const [saving, setSaving] = useState(false)
  const [saveError, setSaveError] = useState('')
  const [query, setQuery] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const toast = useToast()

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const data = await getSessionView(sid)
      setView(data)
    } catch (err) {
      setError(err?.message || 'كشف الجلسة غير موجود')
    } finally {
      setLoading(false)
    }
  }, [sid])

  useEffect(() => {
    let alive = true
    getSessionView(sid)
      .then((data) => {
        if (!alive) return
        setView(data)
        setError('')
      })
      .catch((err) => {
        if (alive) setError(err?.message || 'كشف الجلسة غير موجود')
      })
      .finally(() => {
        if (alive) setLoading(false)
      })
    return () => { alive = false }
  }, [sid])

  if (loading && !view) return <LoadingState />

  if (error || !view?.session) {
    return (
      <div className="attendance-page">
        <PageTitle title={error || 'كشف الجلسة غير موجود'} />
        <Link to="/sessions" className="btn-outline-navy">رجوع</Link>
      </div>
    )
  }

  const { session, counters, records } = view
  const q = query.trim()
  const shownRecords = records.filter((rec) => {
    if (statusFilter !== 'all' && rec.status !== statusFilter) return false
    if (!q) return true
    return (rec.student?.name ?? '').includes(q) || String(rec.student?.university_id ?? '').includes(q.replace(/\s/g, ''))
  })
  const attendedPct = counters.total > 0
    ? Math.round((((counters.present ?? 0) + (counters.late ?? 0)) / counters.total) * 100)
    : 0

  function openEdit(rec) {
    setEditing(rec)
    setStatus(rec.status === 'pending' ? 'present' : rec.status)
    setExcuseNote(rec.excuse_note ?? '')
    setSaveError('')
  }

  async function saveEdit(e) {
    e.preventDefault()
    if (!editing || saving) return
    setSaving(true)
    setSaveError('')
    try {
      await updateAttendanceRecord(editing.id, { status, excuse_note: excuseNote })
      toast.success(`اتحفظ تعديل حضور ${editing.student?.name ?? 'الطالب'}: ${STATUS_LABEL[status] ?? status}`)
      setEditing(null)
      await load()
    } catch (err) {
      toast.error(err?.message || 'تعذر حفظ التعديل.')
      setSaveError(err?.message || 'تعذر حفظ التعديل.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="attendance-page">
      <PageTitle
        title="كشف الجلسة"
        subtitle={`${session.courseName || ''} · ${session.date} · ${fmtTime(session.from)} - ${fmtTime(session.to)}`}
      />

      <div className="attendance-toolbar flex-wrap">
        <span className="dyn3-stat-chip">إجمالي الطلاب: <b>{counters.total}</b></span>
        <span className="dyn3-stat-chip dyn3-chip-present">حاضر: <b>{counters.present}</b></span>
        <span className="dyn3-stat-chip dyn3-chip-late">متأخر: <b>{counters.late}</b></span>
        <span className="dyn3-stat-chip dyn3-chip-absent">غائب: <b>{counters.absent}</b></span>
        <span className="dyn3-stat-chip">نسبة الحضور: <b>{attendedPct}٪</b></span>
        <Button
          variant="outline"
          size="small"
          onClick={async () => {
            try {
              await exportSessionExcel(sid, session.date)
              toast.success('اتصدّر كشف الجلسة Excel')
            } catch (err) {
              toast.error(err?.message || 'تعذر تصدير ملف الإكسيل.')
            }
          }}
        >
          <i className="bi bi-file-earmark-excel ms-1" /> تصدير Excel
        </Button>
      </div>

      <div className="dyn-record-tools mt-3">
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
          {[['all', 'الكل'], ['present', 'حاضر'], ['late', 'متأخر'], ['absent', 'غائب'], ['pending', 'لم يُحسم']].map(([key, label]) => (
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
        <span className="dyn3-count">{shownRecords.length} من {records.length} طالب</span>
      </div>

      <section className="attendance-panel table-responsive">
        <table className="table align-middle">
          <thead>
            <tr>
              <th>الطالب</th>
              <th>الكود الجامعي</th>
              <th>الحالة</th>
              <th>وقت التسجيل</th>
              <th>ملاحظة / عذر</th>
              <th>تعديل يدوي</th>
            </tr>
          </thead>
          <tbody>
            {shownRecords.map((rec) => (
              <tr key={rec.id}>
                <td><span className="student-cell"><StudentPhoto photoUrl={rec.student?.photo_url} name={rec.student?.name} />{rec.student?.name ?? 'طالب غير معروف'}</span></td>
                <td dir="ltr" className="uni-code">{rec.student?.university_id ?? '—'}</td>
                <td><span className={`status-badge status-${rec.status}`}>{STATUS_LABEL[rec.status] ?? rec.status}</span></td>
                <td className="scan-time">{rec.scanned_at ? fmtTime(rec.scanned_at, { seconds: true }) : '—'}</td>
                <td>{rec.excuse_note ?? '—'}</td>
                <td>
                  <Button variant="outline" size="small" onClick={() => openEdit(rec)}>تعديل</Button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        {shownRecords.length === 0 && (
          <p className="text-muted text-center">
            {records.length === 0 ? 'لم يتم تسجيل بيانات حضور لهذه الجلسة.' : 'مفيش طلاب مطابقين للبحث أو التصفية دي.'}
          </p>
        )}
      </section>

      <div className="mt-3 d-flex gap-2">
        <Link to={`/session/${encodeURIComponent(sid)}`} className="btn-navy">فتح الجلسة</Link>
        <Link to="/sessions" className="btn-outline-navy">كل الكشوف</Link>
      </div>

      <Modal
        open={editing !== null}
        title={`تعديل حضور: ${editing?.student?.name ?? ''}`}
        onClose={() => setEditing(null)}
        footer={
          <>
            <Button variant="outline" onClick={() => setEditing(null)}>إلغاء</Button>
            <Button type="submit" form="edit-record-form" disabled={saving}>
              {saving ? 'جاري الحفظ...' : 'حفظ التعديل'}
            </Button>
          </>
        }
      >
        <form id="edit-record-form" onSubmit={saveEdit} className="d-grid gap-3">
          <label className="form-label">
            حالة الحضور
            <select
              className="form-select mt-1"
              value={status}
              onChange={(e) => {
                const next = e.target.value
                setStatus(next)
                if (next !== 'absent') setExcuseNote('')
              }}
            >
              <option value="present">حاضر</option>
              <option value="late">متأخر</option>
              <option value="absent">غائب</option>
            </select>
          </label>
          {status === 'absent' && (
            <label className="form-label">
              سبب الغياب / العذر الطبي (اختياري)
              <input
                className="form-control mt-1"
                value={excuseNote}
                onChange={(e) => setExcuseNote(e.target.value)}
                placeholder="مثال: عذر طبي معتمد"
              />
            </label>
          )}
          {saveError && <div className="alert alert-danger mb-0">{saveError}</div>}
        </form>
      </Modal>
    </div>
  )
}
