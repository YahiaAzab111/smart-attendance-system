import { useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useStudents } from '../Context/useStudents'

// الصفحات الرئيسية واختصارات Alt+رقم — مصدر واحد للباليت والسايدبار والمساعدة
// eslint-disable-next-line react-refresh/only-export-components -- ثابت تنقّل مشترك مقصود في نفس الملف
export const NAV_PAGES = [
  { to: '/', label: 'الرئيسية', icon: 'bi-house-door-fill', hint: 'جلسات النهارده والجدول الأسبوعي', keywords: 'داشبورد home dashboard' },
  { to: '/attendance', label: 'أخد الحضور', icon: 'bi-check2-circle', hint: 'فتح جلسة ومسح كارنيهات الطلاب', keywords: 'حضور مسح اسكان qr جلسة' },
  { to: '/sessions', label: 'كشوف الجلسات', icon: 'bi-list-check', hint: 'كشوف الجلسات اللي فاتت وتعديلها', keywords: 'كشف جلسات سجل' },
  { to: '/my-reports', label: 'تقارير موادي', icon: 'bi-bar-chart-fill', hint: 'نسب الحضور والغياب لكل مادة', keywords: 'تقارير نسبة غياب احصائيات' },
  { to: '/courses', label: 'المواد وطلابها', icon: 'bi-book', hint: 'مواد الترم والطلاب المسجلين فيها', keywords: 'مواد مقررات courses' },
  { to: '/students', label: 'الطلاب', icon: 'bi-people-fill', hint: 'كل الطلاب وبياناتهم', keywords: 'طلاب طالب students' },
  { to: '/cards', label: 'الكارنيهات', icon: 'bi-person-vcard', hint: 'تصميم وطباعة كارنيهات الحضور', keywords: 'كارنيه كارت طباعة cards' },
  { to: '/schedule', label: 'الجدول والإجازات', icon: 'bi-calendar-week', hint: 'مواعيد المحاضرات والسكاشن والإجازات', keywords: 'جدول مواعيد اجازات schedule' },
  { to: '/settings', label: 'الإعدادات', icon: 'bi-gear-fill', hint: 'رفع الشيتات والنسخ الاحتياطي وإعدادات النظام', keywords: 'اعدادات شيت رفع نسخ احتياطي settings' },
]

// توحيد عربي بسيط عشان البحث يلاقي «احمد» في «أحمد» و«مدرسه» في «مدرسة»
function norm(value) {
  return String(value ?? '')
    .toLowerCase()
    .replace(/[ً-ٰٟ]/g, '')
    .replace(/[إأآا]/g, 'ا')
    .replace(/ة/g, 'ه')
    .replace(/ى/g, 'ي')
    .replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))
    .trim()
}

export default function CommandPalette({ open, onClose }) {
  const navigate = useNavigate()
  const { students, courses } = useStudents()
  const [query, setQuery] = useState('')
  const [active, setActive] = useState(0)
  const inputRef = useRef(null)
  const listRef = useRef(null)

  const groups = useMemo(() => {
    const q = norm(query)
    const match = (text) => !q || norm(text).includes(q)

    const pages = NAV_PAGES
      .filter((p) => match(`${p.label} ${p.keywords}`))
      .map((p, i) => ({
        key: `page-${p.to}`,
        icon: p.icon,
        title: p.label,
        sub: p.hint,
        badge: `Alt+${NAV_PAGES.indexOf(p) + 1}`,
        action: () => navigate(p.to),
        order: i,
      }))

    const courseItems = (courses ?? [])
      .filter((c) => q && match(`${c.name} ${c.code ?? ''}`))
      .slice(0, 6)
      .map((c) => ({
        key: `course-${c.id}`,
        icon: 'bi-book',
        title: c.name,
        sub: `مادة · ${c.studentsCount ?? 0} طالب — افتح تقريرها`,
        action: () => navigate(`/my-reports?course=${encodeURIComponent(c.id)}`),
      }))

    const studentItems = (students ?? [])
      .filter((s) => q && match(`${s.name} ${s.code ?? ''}`))
      .slice(0, 8)
      .map((s) => ({
        key: `student-${s.id}`,
        icon: 'bi-person',
        title: s.name,
        sub: `طالب · الفرقة ${s.year ?? '—'} · ${s.major ?? ''} · الكود ${s.code ?? ''}`,
        action: () => navigate(`/students?q=${encodeURIComponent(s.code || s.name)}`),
      }))

    return [
      { label: 'الصفحات', items: pages },
      { label: 'المواد', items: courseItems },
      { label: 'الطلاب', items: studentItems },
    ].filter((g) => g.items.length > 0)
  }, [query, students, courses, navigate])

  const flat = useMemo(() => groups.flatMap((g) => g.items), [groups])

  // المكوّن بيتركّب من جديد كل مرة الباليت تفتح، فالبحث بيبدأ فاضي دايمًا
  useEffect(() => {
    if (!open) return undefined
    const t = setTimeout(() => inputRef.current?.focus(), 30)
    return () => clearTimeout(t)
  }, [open ])

  useEffect(() => {
    if (!open) return
    listRef.current
      ?.querySelector(`[data-palette-index="${active}"]`)
      ?.scrollIntoView({ block: 'nearest' })
  }, [active, open])

  if (!open) return null

  function choose(item) {
    if (!item) return
    onClose()
    item.action()
  }

  function onKeyDown(event) {
    if (event.key === 'Escape') {
      event.preventDefault()
      onClose()
    } else if (event.key === 'ArrowDown') {
      event.preventDefault()
      setActive((a) => (flat.length ? (a + 1) % flat.length : 0))
    } else if (event.key === 'ArrowUp') {
      event.preventDefault()
      setActive((a) => (flat.length ? (a - 1 + flat.length) % flat.length : 0))
    } else if (event.key === 'Enter') {
      event.preventDefault()
      choose(flat[active])
    }
  }

  let index = -1
  return (
    <div className="dyn2-palette-backdrop" onMouseDown={onClose} role="presentation">
      <div
        className="dyn2-palette"
        role="dialog"
        aria-modal="true"
        aria-label="البحث الشامل"
        onMouseDown={(e) => e.stopPropagation()}
      >
        <div className="dyn2-palette-search">
          <i className="bi bi-search" aria-hidden="true" />
          <input
            ref={inputRef}
            value={query}
            onChange={(e) => { setQuery(e.target.value); setActive(0) }}
            onKeyDown={onKeyDown}
            placeholder="دوّر على صفحة أو مادة أو طالب بالاسم أو الكود…"
            aria-label="بحث شامل"
          />
          <kbd>Esc</kbd>
        </div>

        <div className="dyn2-palette-list" ref={listRef} role="listbox" aria-label="نتائج البحث">
          {flat.length === 0 && (
            <div className="dyn2-palette-empty">
              <i className="bi bi-emoji-smile" aria-hidden="true" />
              <p>مفيش نتائج لـ«{query}»</p>
              <small>جرّب اسم طالب أو كوده الجامعي أو اسم مادة أو صفحة.</small>
            </div>
          )}
          {groups.map((group) => (
            <div key={group.label}>
              <div className="dyn2-palette-group">{group.label}</div>
              {group.items.map((item) => {
                index += 1
                const i = index
                return (
                  <button
                    key={item.key}
                    type="button"
                    role="option"
                    aria-selected={i === active}
                    data-palette-index={i}
                    className={'dyn2-palette-item' + (i === active ? ' is-active' : '')}
                    onMouseEnter={() => setActive(i)}
                    onClick={() => choose(item)}
                  >
                    <span className="dyn2-palette-icon"><i className={`bi ${item.icon}`} aria-hidden="true" /></span>
                    <span className="dyn2-palette-body">
                      <b>{item.title}</b>
                      <small>{item.sub}</small>
                    </span>
                    {item.badge && <kbd>{item.badge}</kbd>}
                  </button>
                )
              })}
            </div>
          ))}
        </div>

        <div className="dyn2-palette-foot">
          <span><kbd>↑</kbd><kbd>↓</kbd> تنقّل</span>
          <span><kbd>Enter</kbd> افتح</span>
          <span><kbd>Esc</kbd> اقفل</span>
          <span className="dyn2-palette-count">{flat.length} نتيجة</span>
        </div>
      </div>
    </div>
  )
}

export function ShortcutsHelp({ open, onClose }) {
  useEffect(() => {
    if (!open) return undefined
    const onKey = (e) => { if (e.key === 'Escape') onClose() }
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [open, onClose])

  if (!open) return null

  return (
    <div className="dyn2-palette-backdrop" onMouseDown={onClose} role="presentation">
      <div
        className="dyn2-palette dyn2-help"
        role="dialog"
        aria-modal="true"
        aria-label="اختصارات الكيبورد"
        onMouseDown={(e) => e.stopPropagation()}
      >
        <div className="dyn2-help-head">
          <h3><i className="bi bi-keyboard" aria-hidden="true" /> اختصارات الكيبورد</h3>
          <button type="button" className="dyn2-icon-btn" onClick={onClose} aria-label="إغلاق">
            <i className="bi bi-x-lg" aria-hidden="true" />
          </button>
        </div>
        <ul className="dyn2-help-list">
          <li><span>البحث الشامل (صفحة / مادة / طالب)</span><kbd>Ctrl + K</kbd></li>
          <li><span>عرض الاختصارات دي</span><kbd>؟</kbd></li>
          <li><span>إغلاق أي نافذة</span><kbd>Esc</kbd></li>
          {NAV_PAGES.map((p, i) => (
            <li key={p.to}>
              <span><i className={`bi ${p.icon}`} aria-hidden="true" /> {p.label}</span>
              <kbd>Alt + {i + 1}</kbd>
            </li>
          ))}
        </ul>
        <p className="dyn2-help-note">الاختصارات ما بتشتغلش وانت بتكتب جوه حقل، عشان ما تزعجكش.</p>
      </div>
    </div>
  )
}
