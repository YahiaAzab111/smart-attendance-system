import { useEffect, useState } from 'react'
import { Outlet, Navigate, useLocation, useNavigate } from 'react-router-dom'
import Header from '../Components/Header'
import Sidebar from '../Components/Sidebar'
import CommandPalette, { NAV_PAGES, ShortcutsHelp } from '../Components/CommandPalette'
import { ToastProvider } from '../Components/Toast'
import DataHealthBanner from '../Components/DataHealthBanner'
import EmptyState from '../Components/EmptyState'
import LoadingState from '../Components/common/LoadingState/LoadingState'
import { useUser } from '../Context/useUser'
import { useTerms } from '../Context/useTerms'

const isTyping = (target) =>
  Boolean(target?.closest?.('input, textarea, select, [contenteditable="true"]'))

export default function MainLayout() {
  const { user, loading: userLoading, backendError, refreshUser, setupCompleted } = useUser()
  const { currentTerm, loading: termsLoading, error: termsError, refreshTerms } = useTerms()
  const location = useLocation()
  const navigate = useNavigate()
  const [paletteOpen, setPaletteOpen] = useState(false)
  const [helpOpen, setHelpOpen] = useState(false)

  // اختصارات عامة: Ctrl+K للبحث، Alt+رقم للتنقل، ؟ للمساعدة.
  // الباليت هنا بس (مش في شاشة الجلسة) عشان ما تزعجش قارئ الكارنيهات.
  useEffect(() => {
    function onKeyDown(event) {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        setHelpOpen(false)
        setPaletteOpen((open) => !open)
        return
      }
      if (isTyping(event.target)) return
      if (event.altKey && /^[1-9]$/.test(event.key)) {
        const page = NAV_PAGES[Number(event.key) - 1]
        if (page) {
          event.preventDefault()
          setPaletteOpen(false)
          setHelpOpen(false)
          navigate(page.to)
        }
        return
      }
      if (event.key === '?' || event.key === '؟') {
        event.preventDefault()
        setPaletteOpen(false)
        setHelpOpen((open) => !open)
      }
    }
    document.addEventListener('keydown', onKeyDown)
    return () => document.removeEventListener('keydown', onKeyDown)
  }, [navigate])

  if (userLoading || termsLoading) {
    return <LoadingState />
  }

  if (backendError && !user) {
    return (
      <div className="layout">
        <Header />
        <main className="layout-content p-3 p-lg-4">
          <EmptyState
            tone="error"
            title="البرنامج مش قادر يكلم السيرفر المحلي"
            text={backendError}
            actionLabel="جرب تاني"
            onAction={refreshUser}
          />
        </main>
      </div>
    )
  }

  // تحميل الترم فشل: دي مش «مفيش ترم» فما نحوّلش للإعداد، نعرض إعادة محاولة
  if (user && termsError && !currentTerm) {
    return (
      <div className="layout">
        <Header user={user} />
        <main className="layout-content p-3 p-lg-4">
          <EmptyState
            tone="error"
            title="مش قادرين نحمّل بيانات الترم"
            text={termsError}
            actionLabel="جرب تاني"
            onAction={() => { refreshTerms().catch(() => {}) }}
          />
        </main>
      </div>
    )
  }

  if (!user || !currentTerm || !setupCompleted) return <Navigate to="/setup" replace />

  return (
    <ToastProvider>
    <div className="layout">
      <Header user={user} withMenu onSearch={() => setPaletteOpen(true)} />
      <div className="layout-body">
        <Sidebar onHelp={() => setHelpOpen(true)} />
        <main className="layout-content p-3 p-lg-4">
          <DataHealthBanner />
          <div key={location.pathname + location.search} className="dyn2-page">
            <Outlet />
          </div>
        </main>
      </div>
      {paletteOpen && <CommandPalette open onClose={() => setPaletteOpen(false)} />}
      <ShortcutsHelp open={helpOpen} onClose={() => setHelpOpen(false)} />
    </div>
    </ToastProvider>
  )
}
