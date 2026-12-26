import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import Button from '../../Components/common/Button/Button'
import ConfirmDialog from '../../Components/common/ConfirmDialog/ConfirmDialog'
import DataTable from '../../Components/common/DataTable/DataTable'
import Modal from '../../Components/common/Modal/Modal'
import PageHeader from '../../Components/common/PageHeader/PageHeader'
import Pagination from '../../Components/common/Pagination/Pagination'
import SearchInput from '../../Components/common/SearchInput/SearchInput'
import StatusBadge from '../../Components/common/StatusBadge/StatusBadge'
import FilterChips from './FilterChips'
import StudentForm from './StudentForm'
import { YEAR_NAMES, YEARS, majorOptionsFor } from './studentOptions'
import { useStudents } from '../../Context/useStudents'
import StudentPhoto from '../../Components/common/StudentPhoto/StudentPhoto'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import './Students.css'

const PAGE_SIZE = 7

const COLUMNS = [
  { key: 'name', header: 'الطالب', render: (s) => (<span className="student-cell"><StudentPhoto photoUrl={s.photo_url} name={s.name} />{s.name}</span>) },
  { key: 'code', header: 'الكود الجامعي' },
  { key: 'year', header: 'الفرقة', render: (s) => YEAR_NAMES[s.year] ?? s.year },
  { key: 'major', header: 'التخصص' },
  { key: 'email', header: 'الإيميل' },
  { key: 'status', header: 'الحالة', render: (s) => <StatusBadge status={s.status} /> },
]

export default function Students() {
  const { students, departments, loading: studentsLoading, addStudent, updateStudent, removeStudent } = useStudents()
  const [params] = useSearchParams()
  const queryParam = params.get('q') ?? ''
  const [search, setSearch] = useState(queryParam)
  const [view, setView] = useState(() => {
    try { return localStorage.getItem('students-view') === 'cards' ? 'cards' : 'list' } catch { return 'list' }
  })
  const [sort, setSort] = useState('name')
  const [year, setYear] = useState('')
  const [major, setMajor] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState(null)
  const [deleting, setDeleting] = useState(null)
  const [saving, setSaving] = useState(false)
  const [saveError, setSaveError] = useState('')

  // البحث الجاي من الباليت الشاملة (?q=الكود) بيتهيأ من الـURL،
  // والصفحة بتتركّب من جديد لما الـquery يتغير (مفتاح اللياوت)
  useEffect(() => {
    try { localStorage.setItem('students-view', view) } catch { /* ignore */ }
  }, [view])

  const query = search.trim().toLowerCase()
  const filtered = students.filter((s) =>
    (!year || String(s.year) === year) &&
    (!major || s.major === major) &&
    (s.name.toLowerCase().includes(query) || String(s.code ?? '').toLowerCase().includes(query)))
  const visible = [...filtered].sort((a, b) => {
    if (sort === 'year') return (Number(a.year) || 0) - (Number(b.year) || 0) || a.name.localeCompare(b.name, 'ar')
    if (sort === 'code') return String(a.code ?? '').localeCompare(String(b.code ?? ''))
    return a.name.localeCompare(b.name, 'ar')
  })

  const totalPages = Math.max(1, Math.ceil(visible.length / PAGE_SIZE))
  const currentPage = Math.min(page, totalPages)
  const pageRows = visible.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE)

  const majors = majorOptionsFor(students, departments)

  const inMajor = students.filter((s) => !major || s.major === major)
  const inYear = students.filter((s) => !year || String(s.year) === year)
  const yearChips = [
    { value: '', label: 'الكل', count: inMajor.length },
    ...YEARS.map((y) => ({ ...y, count: inMajor.filter((s) => String(s.year) === y.value).length })),
  ]
  const majorChips = [
    { value: '', label: 'الكل' },
    ...majors.map((m) => ({ ...m, count: inYear.filter((s) => s.major === m.value).length })),
  ]

  function applyFilter(setValue, value) {
    setValue(value)
    setPage(1)
  }

  async function handleSave(values) {
    if (saving) return
    setSaving(true)
    setSaveError('')
    try {
      if (editing?.id) await updateStudent(editing.id, values)
      else await addStudent(values)
      setEditing(null)
    } catch (err) {
      setSaveError(err?.message || 'حصلت مشكلة أثناء حفظ الطالب.')
    } finally {
      setSaving(false)
    }
  }

  async function handleDelete() {
    if (!deleting || saving) return
    setSaving(true)
    try {
      await removeStudent(deleting.id)
      setDeleting(null)
    } finally {
      setSaving(false)
    }
  }

  if (studentsLoading && students.length === 0) return <LoadingState message="بنجيب الطلاب…" />

  return (
    <div className="students">
      <PageHeader
        title="الطلاب"
        description={`${students.length} طالب`}
        actions={
          <Button onClick={() => { setSaveError(''); setEditing({}) }}>
            <i className="bi bi-plus-lg" aria-hidden="true" />إضافة طالب
          </Button>
        }
      />

      <SearchInput
        value={search}
        onChange={(e) => applyFilter(setSearch, e.target.value)}
        onClear={() => applyFilter(setSearch, '')}
        placeholder="ابحث بالاسم أو الكود الجامعي"
      />
      <FilterChips label="الفرقة" options={yearChips} value={year} onChange={(v) => applyFilter(setYear, v)} />
      <FilterChips label="التخصص" options={majorChips} value={major} onChange={(v) => applyFilter(setMajor, v)} />

      <div className="dyn2-students-toolbar">
        <span className="dyn2-live-count" role="status">
          <b key={visible.length} className="dyn2-count-pop">{visible.length}</b>
          {' '}من {students.length} طالب
        </span>
        <label className="dyn2-sort">
          ترتيب
          <select className="form-select form-select-sm" value={sort} onChange={(e) => { setSort(e.target.value); setPage(1) }}>
            <option value="name">بالاسم</option>
            <option value="year">بالفرقة</option>
            <option value="code">بالكود الجامعي</option>
          </select>
        </label>
        <div className="dyn2-view-toggle" role="group" aria-label="طريقة العرض">
          <button
            type="button"
            className={view === 'list' ? 'is-on' : ''}
            aria-pressed={view === 'list'}
            onClick={() => setView('list')}
          >
            <i className="bi bi-list-ul" aria-hidden="true" /> قائمة
          </button>
          <button
            type="button"
            className={view === 'cards' ? 'is-on' : ''}
            aria-pressed={view === 'cards'}
            onClick={() => setView('cards')}
          >
            <i className="bi bi-grid-fill" aria-hidden="true" /> كروت
          </button>
        </div>
      </div>

      {view === 'cards' ? (
        pageRows.length === 0 ? (
          <p className="text-center text-muted py-4">مفيش طلاب مطابقين</p>
        ) : (
          <div className="dyn2-student-cards">
            {pageRows.map((s, i) => (
              <article key={s.id} className="dyn2-student-card" style={{ animationDelay: `${i * 60}ms` }}>
                <span className="dyn2-student-photo">
                  <StudentPhoto photoUrl={s.photo_url} name={s.name} fill />
                </span>
                <b className="dyn2-student-name">{s.name}</b>
                <span className="dyn2-student-code" dir="ltr">{s.code}</span>
                <span className="dyn2-student-meta">
                  <span className="chip">الفرقة {YEAR_NAMES[s.year] ?? s.year}</span>
                  <span className="chip">{s.major}</span>
                </span>
                <StatusBadge status={s.status} />
                <span className="dyn2-student-actions">
                  <Button variant="outline" size="small" onClick={() => { setSaveError(''); setEditing(s) }} aria-label={`تعديل ${s.name}`}>تعديل</Button>
                  <Button variant="danger" size="small" onClick={() => setDeleting(s)} aria-label={`حذف ${s.name}`}>حذف</Button>
                </span>
              </article>
            ))}
          </div>
        )
      ) : (
        <DataTable
          caption="قائمة الطلاب"
          columns={COLUMNS}
          data={pageRows}
          emptyMessage="مفيش طلاب مطابقين"
          rowActions={(s) => (
            <>
              <Button variant="outline" size="small" onClick={() => { setSaveError(''); setEditing(s) }} aria-label={`تعديل ${s.name}`}>تعديل</Button>
              <Button variant="danger" size="small" onClick={() => setDeleting(s)} aria-label={`حذف ${s.name}`}>حذف</Button>
            </>
          )}
        />
      )}

      <footer className="students__footer">
        <span className="students__count">{pageRows.length} من {visible.length} طالب</span>
        <Pagination page={currentPage} totalPages={totalPages} onChange={setPage} label="صفحات الطلاب" />
      </footer>

      <Modal
        open={editing !== null}
        title={editing?.id ? 'تعديل طالب' : 'إضافة طالب'}
        onClose={() => setEditing(null)}
        footer={
          <>
            <Button variant="outline" onClick={() => setEditing(null)}>إلغاء</Button>
            <Button type="submit" form="student-form" disabled={saving}>
              {saving ? 'جاري الحفظ...' : 'حفظ الطالب'}
            </Button>
          </>
        }
      >
        <StudentForm
          id="student-form"
          initial={editing?.id ? { ...editing, year: String(editing.year) } : null}
          takenCodes={students.filter((s) => s.id !== editing?.id).map((s) => s.code)}
          yearOptions={YEARS}
          majorOptions={majors}
          serverError={saveError}
          onSubmit={handleSave}
        />
      </Modal>

      <ConfirmDialog
        open={deleting !== null}
        title="حذف طالب"
        message={`متأكد إنك عايز تحذف ${deleting?.name ?? ''}؟`}
        confirmLabel="حذف"
        onConfirm={handleDelete}
        onCancel={() => setDeleting(null)}
      />
    </div>
  )
}
