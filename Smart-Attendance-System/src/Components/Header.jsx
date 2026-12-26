import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { fmtTime } from '../Utils/time12.jsx'
import { roleLabels } from '../Utils/roles'
import { termLabel } from '../Utils/terms'
import { useTerms } from '../Context/useTerms'


function LiveClock() {
  const [now, setNow] = useState(() => new Date())
  useEffect(() => {
    const id = setInterval(() => setNow(new Date()), 1000)
    return () => clearInterval(id)
  }, [])
  return (
    <span className="header-clock dyn5-clock" dir="ltr" title="الوقت دلوقتي">
      <i className="bi bi-clock" aria-hidden="true" />
      {fmtTime(now, { seconds: true })}
    </span>
  )
}

const ACCENTS = [
  { key: 'gold', label: 'ذهبي', color: '#c8962e' },
  { key: 'teal', label: 'فيروزي', color: '#0e9594' },
  { key: 'violet', label: 'بنفسجي', color: '#7c5cbf' },
  { key: 'rose', label: 'وردي', color: '#c2507a' },
]

function stored(key, fallback) {
  try { return localStorage.getItem(key) || fallback } catch { return fallback }
}

// الوضع الليلي واللون المميز: متغيرات CSS على <html> ومحفوظة محليًا
function ThemeControls() {
  const [theme, setTheme] = useState(() => stored('attendance-theme', 'light'))
  const [accent, setAccent] = useState(() => stored('attendance-accent', 'gold'))

  useEffect(() => {
    document.documentElement.dataset.theme = theme
    document.documentElement.dataset.accent = accent
    try {
      localStorage.setItem('attendance-theme', theme)
      localStorage.setItem('attendance-accent', accent)
    } catch { /* التخزين المحلي مش متاح: الثيم يفضل شغال للجلسة دي */ }
  }, [theme, accent])

  const dark = theme === 'dark'
  return (
    <span className="dyn2-theme-controls">
      <button
        type="button"
        className="dyn2-header-btn"
        onClick={() => setTheme(dark ? 'light' : 'dark')}
        title={dark ? 'الوضع النهاري' : 'الوضع الليلي'}
        aria-label={dark ? 'تفعيل الوضع النهاري' : 'تفعيل الوضع الليلي'}
        aria-pressed={dark}
      >
        <i className={`bi ${dark ? 'bi-sun-fill' : 'bi-moon-stars-fill'}`} aria-hidden="true" />
      </button>
      <span className="dropdown">
        <button
          type="button"
          className="dyn2-header-btn dropdown-toggle dyn2-accent-toggle"
          data-bs-toggle="dropdown"
          title="اللون المميز"
          aria-label="اختيار اللون المميز"
        >
          <i className="bi bi-palette-fill" aria-hidden="true" />
        </button>
        <ul className="dropdown-menu dyn2-accent-menu">
          {ACCENTS.map((a) => (
            <li key={a.key}>
              <button
                type="button"
                className={'dropdown-item dyn2-accent-item' + (accent === a.key ? ' active' : '')}
                onClick={() => setAccent(a.key)}
                aria-pressed={accent === a.key}
              >
                <span className="dyn2-accent-dot" style={{ background: a.color }} aria-hidden="true" />
                {a.label}
                {accent === a.key && <i className="bi bi-check-lg" aria-hidden="true" />}
              </button>
            </li>
          ))}
        </ul>
      </span>
    </span>
  )
}

export default function Header({ user = null, backTo = null, withMenu = false, onSearch = null }) {
  const { terms, currentTerm, selectTerm } = useTerms()

  return (
    <header className="app-header dyn5-header">
      <div className="brand">
        {withMenu && (
          <button type="button" className="menu-btn d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#sidebar" aria-label="القايمة">
            <i className="bi bi-list" />
          </button>
        )}
        <span className="brand-icon"><i className="bi bi-qr-code" /></span>
        <div className="brand-text">
          <div className="brand-title">نظام الحضور والغياب</div>
          <div className="brand-sub d-none d-md-block">جامعة الزقازيق - كلية العلوم</div>
        </div>
      </div>

      <div className="header-actions dyn5-actions">
        {/* مجموعة الأدوات: بحث + مظهر */}
        {(
          <div className="dyn5-group">
            {onSearch && (
              <button type="button" className="dyn2-search-btn dyn5-search" onClick={onSearch} title="بحث شامل (Ctrl+K)">
                <i className="bi bi-search" aria-hidden="true" />
                <span className="d-none d-xl-inline">بحث</span>
                <kbd className="d-none d-xl-inline">Ctrl K</kbd>
              </button>
            )}
            <ThemeControls />
          </div>
        )}

        <span className="dyn5-divider d-none d-lg-block" aria-hidden="true" />
        <span className="d-none d-lg-inline-flex"><LiveClock /></span>

        {user && currentTerm && (
          <>
            <span className="dyn5-divider d-none d-md-block" aria-hidden="true" />
            <div className="dropdown">
              <button className="semester-btn dyn5-term dropdown-toggle" type="button" data-bs-toggle="dropdown" title={termLabel(currentTerm)}>
                <i className="bi bi-calendar3" aria-hidden="true" />
                <span className="dyn5-term-label">{termLabel(currentTerm)}</span>
              </button>
              <ul className="dropdown-menu">
                {terms.map((t) => (
                  <li key={t.id}>
                    <button
                      type="button"
                      className={'dropdown-item' + (t.id === currentTerm.id ? ' active' : '')}
                      onClick={() => selectTerm(t.id)}
                    >
                      {termLabel(t)}
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          </>
        )}

        {user && (
          <>
            <span className="dyn5-divider" aria-hidden="true" />
            <div className="header-user dyn5-user" title={user.name}>
              <div className="dyn5-user-text d-none d-xl-block">
                <strong>{user.name}</strong>
                <small>{roleLabels[user.role]}</small>
              </div>
              <span className="avatar">{user.name.replace(/^(د\.|دكتور|أ\.د\.|أ\.د|أ\.|م\.|معيد)\s*/u, '').charAt(0) || user.name.charAt(0)}</span>
            </div>
          </>
        )}
        {backTo && (
          <Link to={backTo} className="back-link dyn5-back">
            <i className="bi bi-chevron-right" aria-hidden="true" />
            رجوع للرئيسية
          </Link>
        )}
      </div>
    </header>
  )
}