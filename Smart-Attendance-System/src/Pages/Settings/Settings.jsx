import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import Button from '../../Components/common/Button/Button'
import ConfirmDialog from '../../Components/common/ConfirmDialog/ConfirmDialog'
import Modal from '../../Components/common/Modal/Modal'
import PageHeader from '../../Components/common/PageHeader/PageHeader'
import { useSchedule } from '../../Context/useSchedule'
import { useStudents } from '../../Context/useStudents'
import { ScheduleImportModal, StudentsImportModal } from './ImportSheets'
import { useTerms } from '../../Context/useTerms'
import { useUser } from '../../Context/useUser'
import { exportBackupFile, importBackupFile } from '../../Services/backupService'
import { useToast } from '../../Components/Toast'
import { normalizeRole, roleLabels } from '../../Utils/roles'
import { defaultTerm, semesterLabel, termLabel } from '../../Utils/terms'
import './Settings.css'

const ROLES = [
  ['doctor', 'دكتور'],
  ['teaching_assistant', 'معيد'],
]
const ROLE_ICONS = { doctor: 'bi-mortarboard-fill', teaching_assistant: 'bi-people-fill' }
const SEMESTERS = Object.entries(semesterLabel)

function ProfileCard() {
  const { user, saveUser } = useUser()
  const toast = useToast()
  const [editing, setEditing] = useState(false)
  const [name, setName] = useState(user?.name ?? '')
  const [role, setRole] = useState(normalizeRole(user?.role))
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const clean = name.trim()

  function start() {
    setName(user?.name ?? '')
    setRole(normalizeRole(user?.role))
    setError('')
    setEditing(true)
  }

  async function save(e) {
    e.preventDefault()
    if (!clean || saving) return
    setSaving(true)
    setError('')
    try {
      await saveUser({ ...user, name: clean, role })
      setEditing(false)
      toast.success('اتحفظت بياناتك بنجاح.')
    } catch (err) {
      setError(err?.message || 'تعذر حفظ التعديلات.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <section className="set-card dyn4-card" id="set-profile" style={{ animationDelay: '.02s' }}>
      <div className="set-card__head">
        <h2><i className="bi bi-person-badge-fill dyn4-ico" aria-hidden="true" />بياناتي</h2>
        {!editing && (
          <Button variant="outline" size="small" onClick={start}>
            <i className="bi bi-pencil-square" aria-hidden="true" />تعديل
          </Button>
        )}
      </div>

      {editing ? (
        <form onSubmit={save} className="set-form">
          <label className="set-field">الاسم
            <input className="form-control" value={name} onChange={(e) => setName(e.target.value)} data-autofocus />
          </label>
          <div className="set-field">
            <span>أنا</span>
            <div className="set-roles" role="group" aria-label="أنا">
              {ROLES.map(([value, label]) => (
                <button
                  key={value}
                  type="button"
                  className={'set-role' + (role === value ? ' on' : '')}
                  aria-pressed={role === value}
                  onClick={() => setRole(value)}
                >
                  <i className={'bi ' + ROLE_ICONS[value]} aria-hidden="true" />
                  {label}
                  {role === value && <i className="bi bi-check-lg set-role__check" aria-hidden="true" />}
                </button>
              ))}
            </div>
          </div>
          {error && <div className="set-alert" role="alert">{error}</div>}
          <div className="set-actions">
            <Button type="submit" disabled={!clean || saving}>{saving ? 'جاري الحفظ...' : 'حفظ'}</Button>
            <Button variant="outline" onClick={() => setEditing(false)}>إلغاء</Button>
          </div>
        </form>
      ) : (
        <div className="set-pairs">
          <div><span>الاسم</span><strong>{user?.name ?? '—'}</strong></div>
          <div><span>أنا</span><strong>{roleLabels[normalizeRole(user?.role)] ?? '—'}</strong></div>
        </div>
      )}
    </section>
  )
}

function TermRow({ term, isCurrent, onEdit }) {
  return (
    <div className={'set-term' + (isCurrent ? ' set-term--now' : '')}>
      <div className="set-term__info">
        <strong>{termLabel(term)}</strong>
        <span className="set-term__dates" dir="ltr">{term.startDate} → {term.endDate}</span>
      </div>
      <span className={'set-badge' + (isCurrent ? ' set-badge--now' : '')}>{isCurrent ? 'الحالي' : 'سابق'}</span>
      <Button variant="outline" size="small" onClick={() => onEdit(term.id)} aria-label={`${isCurrent ? 'تعديل' : 'عرض'} ${termLabel(term)}`}>
        <i className={isCurrent ? 'bi bi-pencil-square' : 'bi bi-eye'} aria-hidden="true" />{isCurrent ? 'تعديل' : 'عرض'}
      </Button>
    </div>
  )
}

function TermCard() {
  const { terms, currentTerm, addTerm } = useTerms()
  const toast = useToast()
  const navigate = useNavigate()
  const [adding, setAdding] = useState(false)
  const [form, setForm] = useState(() => defaultTerm())
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value })

  const year = Number(form.year)
  const bad = !year || !form.startDate || !form.endDate || form.endDate < form.startDate
  const exists = terms.some((t) => Number(t.year) === year && t.semester === form.semester)
  const others = terms.filter((t) => t.id !== currentTerm?.id)

  function open() {
    setForm(defaultTerm())
    setError('')
    setAdding(true)
  }

  async function save() {
    if (bad || exists || saving) return
    setSaving(true)
    setError('')
    try {
      const id = await addTerm({ ...form, year })
      setAdding(false)
      toast.success('اتضاف الفصل الجديد واتفعّل.')
      if (id) navigate(`/settings/term/${id}`)
    } catch (err) {
      setError(err?.message || 'تعذر إنشاء الفصل الدراسي.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <section className="set-card dyn4-card" id="set-term" style={{ animationDelay: '.08s' }}>
      <div className="set-card__head">
        <h2><i className="bi bi-calendar3 dyn4-ico" aria-hidden="true" />الفصل</h2>
        <Button size="small" onClick={open}><i className="bi bi-plus-lg" aria-hidden="true" />فصل جديد</Button>
      </div>

      {currentTerm
        ? <TermRow term={currentTerm} isCurrent onEdit={(id) => navigate(`/settings/term/${id}`)} />
        : <p className="set-note">مفيش فصل حالي. ضيف فصل جديد عشان تبدأ.</p>}

      {others.length > 0 && (
        <>
          <h3 className="set-subtitle">الفصول الأخرى</h3>
          <div className="set-terms">
            {others.map((t) => (
              <TermRow key={t.id} term={t} onEdit={(id) => navigate(`/settings/term/${id}`)} />
            ))}
          </div>
        </>
      )}

      <Modal
        open={adding}
        title="فصل جديد"
        onClose={() => setAdding(false)}
        footer={
          <>
            <Button variant="outline" onClick={() => setAdding(false)}>إلغاء</Button>
            <Button onClick={save} disabled={bad || exists || saving}>
              {saving ? 'جاري الإضافة...' : 'إضافة وتفعيل'}
            </Button>
          </>
        }
      >
        <div className="set-form">
          <div className="set-grid">
            <label>العام الدراسي (سنة البداية)<input type="number" className="form-control" value={form.year} onChange={set('year')} data-autofocus /></label>
            <label>الفصل
              <select className="form-select" value={form.semester} onChange={set('semester')}>
                {SEMESTERS.map(([v, l]) => <option key={v} value={v}>{l.trim()}</option>)}
              </select>
            </label>
            <label>بداية الفصل<input type="date" className="form-control" value={form.startDate} onChange={set('startDate')} /></label>
            <label>نهاية الفصل<input type="date" className="form-control" value={form.endDate} onChange={set('endDate')} /></label>
          </div>
          {form.endDate && form.endDate < form.startDate && <div className="set-alert" role="alert">نهاية الفصل لازم تكون بعد البداية.</div>}
          {exists && <div className="set-alert" role="alert">الفصل ده موجود قبل كده.</div>}
          {error && <div className="set-alert" role="alert">{error}</div>}
          <p className="set-hint">الفصل الجديد بيبدأ بجدول فاضي، وتقدر تضيف جدوله من صفحة الفصل.</p>
        </div>
      </Modal>
    </section>
  )
}

function UploadCard() {
  const { currentTerm } = useTerms()
  const { importSchedule, clearSchedule } = useSchedule()
  const { importStudents } = useStudents()
  const [scheduleOpen, setScheduleOpen] = useState(false)
  const [studentsOpen, setStudentsOpen] = useState(false)

  return (
    <section className="set-card dyn4-card dyn4-upload" id="set-upload" style={{ animationDelay: '.14s' }}>
      <div className="set-card__head"><h2><i className="bi bi-cloud-arrow-up-fill dyn4-ico" aria-hidden="true" />رفع الشيتات</h2></div>
      {currentTerm ? (
        <>
          <p className="set-note">
            <i className="bi bi-file-earmark-spreadsheet-fill" aria-hidden="true" /> ارفع شيت الجدول أو شيت الطلاب للفصل الحالي ({termLabel(currentTerm)}) من هنا على طول، من غير إعادة إعداد.
          </p>
          <div className="set-upload-actions dyn4-upload-actions">
            <button type="button" className="dyn4-upload-tile dyn4-upload-tile--schedule" onClick={() => setScheduleOpen(true)}>
              <i className="bi bi-calendar-week dyn4-upload-ico" aria-hidden="true" />
              <span className="dyn4-upload-title">رفع شيت الجدول</span>
              <span className="dyn4-upload-sub">Excel / CSV — بيستبدل جدول الفصل الحالي</span>
            </button>
            <button type="button" className="dyn4-upload-tile dyn4-upload-tile--students" onClick={() => setStudentsOpen(true)}>
              <i className="bi bi-people-fill dyn4-upload-ico" aria-hidden="true" />
              <span className="dyn4-upload-title">رفع شيت الطلاب</span>
              <span className="dyn4-upload-sub">Excel / CSV — بيضيف الجداد ويحدّث الموجودين</span>
            </button>
          </div>
          <p className="set-hint">رفع شيت الجدول بيستبدل جدول الفصل الحالي كله باللي في الملف. رفع شيت الطلاب بيضيف الجداد ويحدّث الموجودين.</p>
          <ScheduleImportModal
            open={scheduleOpen}
            onClose={() => setScheduleOpen(false)}
            termId={currentTerm.id}
            onImport={importSchedule}
            onClear={clearSchedule}
          />
          <StudentsImportModal
            open={studentsOpen}
            onClose={() => setStudentsOpen(false)}
            onImport={importStudents}
          />
        </>
      ) : (
        <p className="set-note">مفيش فصل حالي. ضيف فصل جديد الأول عشان ترفع شيتاته.</p>
      )}
    </section>
  )
}

const LAST_BACKUP_KEY = 'attendance-last-backup-at'

function lastBackupLabel(iso) {
  if (!iso) return null
  const then = new Date(iso)
  if (Number.isNaN(then.getTime())) return null
  const days = Math.floor((Date.now() - then.getTime()) / 86400000)
  const when = days <= 0 ? 'النهارده' : days === 1 ? 'امبارح' : `من ${days} يوم`
  const stale = days >= 7
  return { when, stale, date: then.toLocaleDateString('ar-EG-u-nu-latn') }
}

function BackupCard() {
  const toast = useToast()
  const [pendingFile, setPendingFile] = useState(null)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const [lastBackup, setLastBackup] = useState(() => {
    try { return localStorage.getItem(LAST_BACKUP_KEY) } catch { return null }
  })
  const fileRef = useRef(null)
  const backupInfo = lastBackupLabel(lastBackup)

  async function handleExport() {
    if (busy) return
    setBusy(true)
    setError('')
    setMessage('')
    try {
      const name = await exportBackupFile()
      const now = new Date().toISOString()
      try { localStorage.setItem(LAST_BACKUP_KEY, now) } catch { /* التخزين المحلي مش متاح */ }
      setLastBackup(now)
      setMessage('')
      toast.success(`اتحمّلت النسخة الاحتياطية (${name}) بنجاح.`)
    } catch (err) {
      setError(err?.message || 'تعذر تصدير النسخة الاحتياطية.')
    } finally {
      setBusy(false)
    }
  }

  function pick(e) {
    const file = e.target.files?.[0]
    e.target.value = ''
    if (!file) return
    setError('')
    setMessage('')
    setPendingFile(file)
  }

  async function restore() {
    if (!pendingFile || busy) return
    setBusy(true)
    setError('')
    try {
      const res = await importBackupFile(pendingFile)
      setPendingFile(null)
      setMessage('')
      toast.success(res?.message || 'تم استرجاع النسخة الاحتياطية بنجاح.')
      setTimeout(() => window.location.reload(), 900)
    } catch (err) {
      setPendingFile(null)
      setError(err?.message || 'الملف مش قاعدة بيانات SQLite صالحة.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="set-card dyn4-card" id="set-backup" style={{ animationDelay: '.2s' }}>
      <div className="set-card__head">
        <h2><i className="bi bi-shield-check dyn4-ico" aria-hidden="true" />نسخة احتياطية (SQLite)</h2>
        <div className="set-head-actions">
          <Button size="small" disabled={busy} onClick={handleExport}>
            <i className="bi bi-download" aria-hidden="true" />تصدير نسخة
          </Button>
          <Button variant="outline" size="small" disabled={busy} onClick={() => fileRef.current?.click()}>
            <i className="bi bi-upload" aria-hidden="true" />استعادة نسخة
          </Button>
          <input ref={fileRef} type="file" accept=".sqlite,.db" hidden onChange={pick} />
        </div>
      </div>

      <p className="set-note"><i className="bi bi-hdd-fill" aria-hidden="true" /> كل بياناتك متخزنة على الجهاز ده في قاعدة بيانات SQLite محلية. اعمل نسخة احتياطية بشكل دوري.</p>
      <div className={'dyn4-backup-status' + (!backupInfo ? ' dyn4-backup-status--none' : backupInfo.stale ? ' dyn4-backup-status--stale' : ' dyn4-backup-status--ok')} role="status">
        <i className={'bi ' + (!backupInfo ? 'bi-exclamation-triangle-fill' : backupInfo.stale ? 'bi-clock-history' : 'bi-check-circle-fill')} aria-hidden="true" />
        {!backupInfo
          ? <span>لسه ما عملتش نسخة احتياطية من البرنامج ده. اعمل واحدة دلوقتي عشان بياناتك تبقى في أمان.</span>
          : backupInfo.stale
            ? <span>آخر نسخة احتياطية كانت {backupInfo.when} ({backupInfo.date}). يستحسن تعمل واحدة جديدة.</span>
            : <span>آخر نسخة احتياطية: {backupInfo.when} ({backupInfo.date}). تمام كده.</span>}
      </div>
      {message && <div className="alert alert-success mt-2 mb-0">{message}</div>}
      {error && <div className="set-alert" role="alert">{error}</div>}

      <ConfirmDialog
        open={pendingFile !== null}
        title="استعادة نسخة احتياطية"
        message={`قاعدة البيانات الحالية هتتبدل بملف "${pendingFile?.name ?? ''}" مع حفظ نسخة أمان تلقائية. متأكد؟`}
        confirmLabel="استعادة"
        onConfirm={restore}
        onCancel={() => setPendingFile(null)}
      />
    </section>
  )
}

function ResetCard() {
  const { clearSchedule } = useSchedule()
  const toast = useToast()
  const navigate = useNavigate()
  const [confirm, setConfirm] = useState(false)
  const [busy, setBusy] = useState(false)

  async function runClearSchedule() {
    if (busy) return
    setBusy(true)
    try {
      await clearSchedule()
      setConfirm(false)
      toast.success('اتمسح جدول الفصل الحالي.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="set-card dyn4-card" id="set-run" style={{ animationDelay: '.26s' }}>
      <div className="set-card__head"><h2><i className="bi bi-gear-fill dyn4-ico" aria-hidden="true" />إعدادات التشغيل</h2></div>
      <div className="set-row">
        <div><strong>إعادة الإعداد</strong><span>تفتح شاشة إعداد السيستم من الأول (الاسم والبيانات الأساسية) من غير ما تمسح أي بيانات. دي مش لرفع الشيتات، رفع شيت الجدول والطلاب من قسم «رفع الشيتات» فوق.</span></div>
        <Button variant="outline" size="small" onClick={() => navigate('/setup')}>إعادة الإعداد</Button>
      </div>
      <div className="set-row">
        <div><strong>مسح جدول الفصل الحالي</strong><span>بيمسح مواعيد الجدول الأسبوعي في الفصل الحالي عشان ترفع جدول جديد.</span></div>
        <Button variant="danger" size="small" onClick={() => setConfirm(true)}>مسح الجدول</Button>
      </div>

      <ConfirmDialog
        open={confirm}
        title="مسح جدول الفصل الحالي"
        message="مواعيد الجدول الأسبوعي للفصل الحالي هتتمسح. متأكد؟"
        confirmLabel="مسح الجدول"
        onConfirm={runClearSchedule}
        onCancel={() => setConfirm(false)}
      />
    </section>
  )
}

const SECTIONS = [
  { id: 'set-profile', label: 'بياناتي', icon: 'bi-person-badge-fill', keys: 'بياناتي الاسم الدكتور المعيد' },
  { id: 'set-term', label: 'الفصل', icon: 'bi-calendar3', keys: 'الفصل الترم فصل جديد' },
  { id: 'set-upload', label: 'رفع الشيتات', icon: 'bi-cloud-arrow-up-fill', keys: 'رفع الشيتات جدول طلاب اكسل استيراد' },
  { id: 'set-backup', label: 'النسخة الاحتياطية', icon: 'bi-shield-check', keys: 'نسخة احتياطية تصدير استعادة sqlite' },
  { id: 'set-run', label: 'إعدادات التشغيل', icon: 'bi-gear-fill', keys: 'إعادة الإعداد مسح الجدول تشغيل' },
]

const normalizeAr = (s) => String(s ?? '')
  .replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي')
  .replace(/[ً-ٰٟ]/g, '').trim().toLowerCase()

export default function Settings() {
  const [query, setQuery] = useState('')
  const [active, setActive] = useState(SECTIONS[0].id)
  const q = normalizeAr(query)
  const visible = SECTIONS.filter((s) => !q || normalizeAr(s.label + ' ' + s.keys).includes(q))

  useEffect(() => {
    const cards = SECTIONS.map((s) => document.getElementById(s.id)).filter(Boolean)
    if (!cards.length || typeof IntersectionObserver === 'undefined') return undefined
    const obs = new IntersectionObserver(
      (entries) => {
        const hit = entries.filter((e) => e.isIntersecting)
          .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)[0]
        if (hit) setActive(hit.target.id)
      },
      { rootMargin: '-15% 0px -70% 0px' },
    )
    cards.forEach((c) => obs.observe(c))
    return () => obs.disconnect()
  }, [q])

  function go(id) {
    setActive(id)
    document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }

  const show = (id) => visible.some((s) => s.id === id)

  return (
    <div className="settings">
      <PageHeader title="الإعدادات" description="بياناتك والفصل ورفع الشيتات والنسخة الاحتياطية" />
      <div className="dyn4-setnav dyn4-card" style={{ animationDelay: '0s' }}>
        <label className="dyn4-setsearch">
          <i className="bi bi-search" aria-hidden="true" />
          <input
            type="search"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="دوّر في الإعدادات… (مثال: نسخة، شيت، فصل)"
            aria-label="بحث في أقسام الإعدادات"
          />
          {query && (
            <button type="button" onClick={() => setQuery('')} aria-label="مسح البحث">
              <i className="bi bi-x-lg" aria-hidden="true" />
            </button>
          )}
        </label>
        <nav className="dyn4-setchips" aria-label="أقسام الإعدادات">
          {visible.map((s) => (
            <button
              key={s.id}
              type="button"
              className={'dyn4-setchip' + (active === s.id && !q ? ' on' : '')}
              onClick={() => go(s.id)}
            >
              <i className={'bi ' + s.icon} aria-hidden="true" />{s.label}
            </button>
          ))}
        </nav>
      </div>
      {visible.length === 0 && (
        <div className="dyn4-setempty" role="status">
          <i className="bi bi-search" aria-hidden="true" />
          مفيش قسم إعدادات بيطابق «{query}».
          <button type="button" onClick={() => setQuery('')}>عرض كل الأقسام</button>
        </div>
      )}
      {show('set-profile') && <ProfileCard />}
      {show('set-term') && <TermCard />}
      {show('set-upload') && <UploadCard />}
      {show('set-backup') && <BackupCard />}
      {show('set-run') && <ResetCard />}
    </div>
  )
}
