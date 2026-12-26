import { useEffect, useState } from 'react'
import { NavLink, useLocation } from 'react-router-dom'
import { NAV_PAGES } from './CommandPalette'
import { useTerms } from '../Context/useTerms'
import { getTodaySessions } from '../Services/sessionService'

const main = NAV_PAGES.slice(0, 4)
const setup = NAV_PAGES.slice(4)

function Item({ to, label, icon, shortcut, live }) {
  const { pathname } = useLocation()

  useEffect(() => {
    const nav = document.getElementById('sidebar')
    if (nav?.classList.contains('show')) {
      nav.querySelector('.btn-close')?.click()
    }
  }, [pathname])

  return (
    <NavLink
      to={to}
      end={to === '/'}
      title={`${label} (Alt+${shortcut})`}
      className={({ isActive }) => 'sidebar-link dyn2-sidebar-link' + (isActive ? ' active' : '')}
    >
      <i className={'bi ' + icon} />
      <span className="dyn2-sidebar-label">{label}</span>
      {live && <span className="dyn2-live-dot" title="فيه جلسة مفتوحة دلوقتي" aria-label="جلسة مفتوحة الآن" />}
      <kbd className="dyn2-sidebar-kbd">{shortcut}</kbd>
    </NavLink>
  )
}

export default function Sidebar({ onHelp }) {
  const { currentTerm } = useTerms()
  const [hasOpenSession, setHasOpenSession] = useState(false)

  // نقطة نابضة على «أخد الحضور» لو فيه جلسة مفتوحة النهارده —
  // فحص هادي كل دقيقة من نفس بيانات الداشبورد، من غير أي إزعاج
  useEffect(() => {
    if (!currentTerm) return undefined
    let alive = true
    const check = () => {
      getTodaySessions(currentTerm)
        .then((d) => { if (alive) setHasOpenSession(Boolean(d?.openSession)) })
        .catch(() => {})
    }
    check()
    const id = setInterval(check, 60000)
    return () => { alive = false; clearInterval(id) }
  }, [currentTerm])

  return (
    <nav id="sidebar" className="app-sidebar offcanvas-lg offcanvas-start" tabIndex="-1" aria-labelledby="sidebar-title">
      <div className="offcanvas-header">
        <h5 className="offcanvas-title" id="sidebar-title">القايمة</h5>
        <button type="button" className="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#sidebar" aria-label="إغلاق" />
      </div>
      <div className="offcanvas-body flex-column p-0">
        {main.map((item, i) => (
          <Item key={item.to} {...item} shortcut={i + 1} live={item.to === '/attendance' && hasOpenSession} />
        ))}
        <div className="sidebar-section">الإعداد</div>
        {setup.map((item, i) => (
          <Item key={item.to} {...item} shortcut={i + 5} />
        ))}
        {onHelp && (
          <button type="button" className="dyn2-sidebar-help" onClick={onHelp}>
            <i className="bi bi-keyboard" aria-hidden="true" />
            <span>اختصارات الكيبورد</span>
            <kbd>؟</kbd>
          </button>
        )}
      </div>
    </nav>
  )
}
