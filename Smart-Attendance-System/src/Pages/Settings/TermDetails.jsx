import { useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import Button from '../../Components/common/Button/Button'
import ConfirmDialog from '../../Components/common/ConfirmDialog/ConfirmDialog'
import DataTable from '../../Components/common/DataTable/DataTable'
import PageHeader from '../../Components/common/PageHeader/PageHeader'
import { useSchedule } from '../../Context/useSchedule'
import { useStudents } from '../../Context/useStudents'
import { useTerms } from '../../Context/useTerms'
import { WEEK_DAYS, fromISO, longDate, toMinutes } from '../../Utils/dates'
import { termLabel } from '../../Utils/terms'
import { fmtTime } from '../../Utils/time12.jsx'
import { ScheduleImportModal, StudentsImportModal } from './ImportSheets'
import '../Courses/Courses.css'
import { YEAR_NAMES } from '../Students/studentOptions'
import './TermDetails.css'

const SESSION_COLUMNS = [
  { key: 'name', header: 'المادة' },
  { key: 'type', header: 'النوع' },
  { key: 'instructor', header: 'الدكتور / المعيد' },
  { key: 'day', header: 'اليوم' },
  { key: 'time', header: 'الوقت', render: (s) => <span className="time-range">{fmtTime(s.from)}–{fmtTime(s.to)}</span> },
  { key: 'room', header: 'القاعة' },
  { key: 'group', header: 'الفرقة والتخصص', render: (s) => [s.year && `الفرقة ${YEAR_NAMES[s.year] ?? s.year}`, s.major].filter(Boolean).join(' • ') || 'الكل' },
]

function TermInfoEditor({ term, onSave, onClose }) {
  const [form, setForm] = useState({ startDate: term.startDate, endDate: term.endDate })
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const bad = !form.startDate || !form.endDate || form.endDate < form.startDate

  async function save() {
    if (bad || saving) return
    setSaving(true)
    setError('')
    try {
      await onSave(form)
      onClose()
    } catch (err) {
      setError(err?.message || 'تعذر تحديث التواريخ.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <section className="td-card">
      <div className="td-card__head">
        <h2>تعديل بيانات الفصل</h2>
        <div className="td-actions">
          <Button variant="outline" size="small" onClick={onClose}>إلغاء</Button>
          <Button size="small" onClick={save} disabled={bad || saving}>{saving ? 'جاري الحفظ...' : 'حفظ'}</Button>
        </div>
      </div>

      <div className="td-form">
        <div className="td-grid">
          <label>بداية الفصل<input type="date" className="form-control" value={form.startDate} onChange={(e) => setForm({ ...form, startDate: e.target.value })} data-autofocus /></label>
          <label>نهاية الفصل<input type="date" className="form-control" value={form.endDate} onChange={(e) => setForm({ ...form, endDate: e.target.value })} /></label>
        </div>
        {bad && <div className="td-alert" role="alert">نهاية الفصل لازم تكون بعد البداية.</div>}
        {error && <div className="td-alert" role="alert">{error}</div>}
      </div>
    </section>
  )
}

function ScheduleSection({ termId, sessions, isCurrent, onImport, onClear }) {
  const navigate = useNavigate()
  const [replacing, setReplacing] = useState(false)
  const [clearing, setClearing] = useState(false)
  const [day, setDay] = useState('')

  const rows = [...sessions].sort(
    (a, b) => WEEK_DAYS.indexOf(a.day) - WEEK_DAYS.indexOf(b.day) || toMinutes(a.from) - toMinutes(b.from),
  )
  const perDay = WEEK_DAYS.map((d) => ({ day: d, count: rows.filter((s) => s.day === d).length })).filter((d) => d.count)
  const shown = day ? rows.filter((s) => s.day === day) : rows

  function open() {
    setReplacing(true)
  }

  return (
    <section className="td-card">
      <div className="td-card__head">
        <h2>الجدول</h2>
        <div className="td-actions">
          {isCurrent && <Button variant="outline" size="small" onClick={() => navigate('/schedule')}>إضافة مواعيد من صفحة الجدول</Button>}
          {isCurrent && <Button variant="outline" size="small" onClick={open}><i className="bi bi-arrow-repeat" aria-hidden="true" />استبدال الجدول</Button>}
          {isCurrent && <Button variant="danger" size="small" onClick={() => setClearing(true)} disabled={!rows.length}><i className="bi bi-trash" aria-hidden="true" />حذف الجدول</Button>}
        </div>
      </div>

      {rows.length ? (
        <>
          <div className="td-chips">
            {perDay.map((d) => (
              <button
                key={d.day}
                type="button"
                className={'td-chip' + (day === d.day ? ' td-chip--on' : '')}
                aria-pressed={day === d.day}
                onClick={() => setDay(day === d.day ? '' : d.day)}
              >
                {d.day} <b>{d.count}</b>
              </button>
            ))}
            <button
              type="button"
              className={'td-chip td-chip--total' + (day === '' ? ' td-chip--on' : '')}
              aria-pressed={day === ''}
              onClick={() => setDay('')}
            >
              الإجمالي <b>{rows.length}</b>
            </button>
          </div>
          <div className="td-wide">
            <DataTable caption="جدول الترم" columns={SESSION_COLUMNS} data={shown} emptyMessage={day ? `مفيش مواعيد يوم ${day}` : 'مفيش مواعيد'} />
          </div>
        </>
      ) : (
        <div className="td-empty">
          <i className="bi bi-calendar-x" aria-hidden="true" />
          <p>مفيش جدول في الترم ده لسه. ارفع ملف جدول أو ضيف مواعيد من صفحة الجدول.</p>
        </div>
      )}

      <ScheduleImportModal
        open={replacing}
        onClose={() => setReplacing(false)}
        termId={termId}
        onImport={onImport}
        onClear={onClear}
      />

      <ConfirmDialog
        open={clearing}
        title="حذف الجدول"
        message="كل مواعيد الترم الحالي هتتشال. الطلاب مش هيتأثروا. متأكد؟"
        confirmLabel="حذف الجدول"
        onConfirm={async () => { await onClear(termId); setClearing(false) }}
        onCancel={() => setClearing(false)}
      />
    </section>
  )
}

function StudentsSection({ students, isCurrent, onImport }) {
  const navigate = useNavigate()
  const [importing, setImporting] = useState(false)
  const [openYear, setOpenYear] = useState('')

  const yearCards = Object.keys(YEAR_NAMES).map((y) => ({
    year: y,
    label: `الفرقة ${YEAR_NAMES[y]}`,
    count: students.filter((s) => String(s.year) === y).length,
  }))
  const yearStudents = openYear ? students.filter((s) => String(s.year) === openYear) : []
  const majorCards = [...new Set(yearStudents.map((s) => s.major || 'غير محدد'))].map((major) => ({
    major,
    count: yearStudents.filter((s) => (s.major || 'غير محدد') === major).length,
  }))

  return (
    <section className="td-card">
      <div className="td-card__head">
        <h2>الطلاب</h2>
        <div className="td-actions">
          {isCurrent && <Button variant="outline" size="small" onClick={() => navigate('/students')}>إدارة الطلاب</Button>}
          {isCurrent && (
            <Button variant="outline" size="small" onClick={() => setImporting(true)}>
              <i className="bi bi-upload" aria-hidden="true" />استيراد شيت طلاب
            </Button>
          )}
        </div>
      </div>

      {students.length ? (
        <>
          <div className="td-chips">
            {yearCards.map((c) => (
              <button
                key={c.year}
                type="button"
                className={'td-chip' + (openYear === c.year ? ' td-chip--on' : '')}
                aria-pressed={openYear === c.year}
                onClick={() => setOpenYear(openYear === c.year ? '' : c.year)}
              >
                {c.label} <b>{c.count}</b>
              </button>
            ))}
            <button
              type="button"
              className={'td-chip td-chip--total' + (openYear === '' ? ' td-chip--on' : '')}
              aria-pressed={openYear === ''}
              onClick={() => setOpenYear('')}
            >
              الإجمالي <b>{students.length}</b>
            </button>
          </div>

          {openYear && (
            majorCards.length ? (
              <div className="td-chips td-chips--sub">
                {majorCards.map((m) => (
                  <span key={m.major} className="td-chip td-chip--major">{m.major} <b>{m.count}</b></span>
                ))}
              </div>
            ) : (
              <p className="td-hint">مفيش طلاب في الفرقة دي.</p>
            )
          )}
        </>
      ) : (
        <div className="td-empty">
          <i className="bi bi-people" aria-hidden="true" />
          <p>مفيش طلاب مسجلين لسه. ارفع شيت الطلاب أو ضيف طالب من صفحة الطلاب.</p>
        </div>
      )}

      <StudentsImportModal
        open={importing}
        onClose={() => setImporting(false)}
        onImport={onImport}
      />
    </section>
  )
}

export default function TermDetails() {
  const { id } = useParams()
  const navigate = useNavigate()
  const [editingTerm, setEditingTerm] = useState(false)
  const { terms, currentTerm, updateTerm, selectTerm } = useTerms()
  const { scheduleOf, importSchedule, clearSchedule } = useSchedule()
  const { students, importStudents } = useStudents()

  const term = terms.find((t) => t.id === id)

  if (!term) {
    return (
      <div className="term-details">
        <PageHeader title="الترم مش موجود" description="يمكن اتمسح أو الرابط قديم" />
        <Button onClick={() => navigate('/settings')}>رجوع للإعدادات</Button>
      </div>
    )
  }

  const isCurrent = currentTerm?.id === term.id
  const sessions = scheduleOf(term.id).sessions

  return (
    <div className="term-details">
      <PageHeader
        title={termLabel(term)}
        description={`${longDate(fromISO(term.startDate))} ← ${longDate(fromISO(term.endDate))} • ${sessions.length} موعد • ${students.length} طالب${isCurrent ? ' • الفصل الحالي' : ' • للعرض فقط'}`}
        actions={
          <>
            {!isCurrent && <Button variant="outline" onClick={() => selectTerm(term.id)}>خليه الفصل الحالي</Button>}
            <Button variant="outline" onClick={() => setEditingTerm(true)}><i className="bi bi-pencil-square" aria-hidden="true" />تعديل البيانات</Button>
            <Button variant="outline" onClick={() => navigate('/settings')}><i className="bi bi-arrow-right" aria-hidden="true" />رجوع للإعدادات</Button>
          </>
        }
      />

      {editingTerm && (
        <TermInfoEditor
          term={term}
          onSave={(values) => updateTerm(term.id, values)}
          onClose={() => setEditingTerm(false)}
        />
      )}

      <ScheduleSection
        termId={term.id}
        sessions={sessions}
        isCurrent={isCurrent}
        onImport={importSchedule}
        onClear={clearSchedule}
      />

      <StudentsSection
        students={students}
        isCurrent={isCurrent}
        onImport={importStudents}
      />

      <p className="td-foot">
        <i className="bi bi-info-circle" aria-hidden="true" />
        التعديلات على الجدول والطلاب بتتزامن مباشرة مع قاعدة البيانات المحلية.
      </p>
    </div>
  )
}
