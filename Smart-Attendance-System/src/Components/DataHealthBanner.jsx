import { useUser } from '../Context/useUser'

// رسالة تنبيه واضحة لو السيرفر المحلي مش متاح
export default function DataHealthBanner() {
  const { backendError, refreshUser } = useUser()
  if (!backendError) return null

  return (
    <div className="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="alert">
      <i className="bi bi-exclamation-triangle-fill" aria-hidden="true" />
      <span className="flex-grow-1">{backendError}</span>
      <button type="button" className="btn btn-sm btn-navy" onClick={refreshUser}>
        إعادة المحاولة
      </button>
    </div>
  )
}
