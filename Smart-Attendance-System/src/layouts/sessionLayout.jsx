import { Outlet, Navigate } from 'react-router-dom'
import Header from '../Components/Header'
import { ToastProvider } from '../Components/Toast'
import DataHealthBanner from '../Components/DataHealthBanner'
import EmptyState from '../Components/EmptyState'
import LoadingState from '../Components/common/LoadingState/LoadingState'
import { useUser } from '../Context/useUser'
import { useTerms } from '../Context/useTerms'

export default function SessionLayout() {
  const { user, loading: userLoading, backendError, refreshUser, setupCompleted } = useUser()
  const { currentTerm, loading: termsLoading, error: termsError, refreshTerms } = useTerms()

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
        <Header user={user} backTo="/" />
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
      <Header user={user} backTo="/" />
      <main className="layout-content p-3 p-lg-4">
        <DataHealthBanner />
        <Outlet />
      </main>
    </div>
    </ToastProvider>
  )
}
