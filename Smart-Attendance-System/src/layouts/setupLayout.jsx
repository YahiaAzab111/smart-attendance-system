import { Outlet } from 'react-router-dom'
import Header from '../Components/Header'
import DataHealthBanner from '../Components/DataHealthBanner'
import { ToastProvider } from '../Components/Toast'
import EmptyState from '../Components/EmptyState'
import LoadingState from '../Components/common/LoadingState/LoadingState'
import { useUser } from '../Context/useUser'
import { useTerms } from '../Context/useTerms'

export default function SetupLayout() {
  const { user, loading: userLoading } = useUser()
  const { loading: termsLoading, error: termsError, refreshTerms } = useTerms()

  if (userLoading || termsLoading) {
    return <LoadingState />
  }

  // لو الترم ما اتحمّلش ما نبدأش المعالج على خطوة غلط، نعرض إعادة محاولة
  if (user && termsError) {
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

  return (
    <ToastProvider>
      <div className="layout">
        <Header user={user} />
        <main className="layout-content p-3 p-lg-4">
          <DataHealthBanner />
          <Outlet />
        </main>
      </div>
    </ToastProvider>
  )
}
