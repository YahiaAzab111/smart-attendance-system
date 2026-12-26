import { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react'

// نظام رسائل موحّد للبرنامج كله: نجاح / خطأ / معلومة.
// الاستخدام: const toast = useToast(); toast.success('اتحفظ') / toast.error('...') / toast.info('...')
const ToastContext = createContext(null)

const ICONS = {
  success: 'bi-check-circle-fill',
  error: 'bi-exclamation-octagon-fill',
  info: 'bi-info-circle-fill',
}

const AUTO_DISMISS_MS = 4500
const MAX_VISIBLE = 4

export function ToastProvider({ children }) {
  const [toasts, setToasts] = useState([])
  const nextId = useRef(1)
  const timers = useRef(new Map())

  const dismiss = useCallback((id) => {
    const timer = timers.current.get(id)
    if (timer) {
      clearTimeout(timer)
      timers.current.delete(id)
    }
    setToasts((prev) => prev.filter((t) => t.id !== id))
  }, [])

  const push = useCallback((type, message) => {
    const text = String(message ?? '').trim()
    if (!text) return
    const id = nextId.current++
    setToasts((prev) => [...prev.slice(-(MAX_VISIBLE - 1)), { id, type, text }])
    timers.current.set(id, setTimeout(() => dismiss(id), AUTO_DISMISS_MS))
  }, [dismiss])

  const api = useMemo(() => ({
    success: (message) => push('success', message),
    error: (message) => push('error', message),
    info: (message) => push('info', message),
  }), [push])

  return (
    <ToastContext.Provider value={api}>
      {children}
      <div className="dyn3-toasts" aria-live="polite">
        {toasts.map((toast) => (
          <div
            key={toast.id}
            className={`dyn3-toast dyn3-toast-${toast.type}`}
            role={toast.type === 'error' ? 'alert' : 'status'}
          >
            <i className={`bi ${ICONS[toast.type] ?? ICONS.info} dyn3-toast-icon`} aria-hidden="true" />
            <span className="dyn3-toast-text">{toast.text}</span>
            <button
              type="button"
              className="dyn3-toast-close"
              onClick={() => dismiss(toast.id)}
              aria-label="إغلاق الرسالة"
            >
              <i className="bi bi-x-lg" aria-hidden="true" />
            </button>
            <span className="dyn3-toast-bar" aria-hidden="true" />
          </div>
        ))}
      </div>
    </ToastContext.Provider>
  )
}

// eslint-disable-next-line react-refresh/only-export-components -- الـhook جزء من واجهة التوست
export function useToast() {
  const ctx = useContext(ToastContext)
  // لو صفحة اتعرضت بره اللياوت (مش المفروض يحصل) ما نكسّرش الأكشن نفسه
  return ctx ?? { success: () => {}, error: () => {}, info: () => {} }
}
