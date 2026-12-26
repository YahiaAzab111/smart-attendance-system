import { useCallback, useEffect, useState } from 'react'
import { UserContext } from './userContext'
import { checkHealth, getMe, getSetupStatus, setupOwner, updateMe } from '../Services/setupService'
import { normalizeRole } from '../Utils/roles'

const SETUP_DONE_KEY = 'attendance.setup_done_user'

function readSetupDone(userId) {
  if (!userId) return false
  try {
    return localStorage.getItem(SETUP_DONE_KEY) === String(userId)
  } catch {
    return false
  }
}

export default function UserProvider({ children }) {
  const [user, setUser] = useState(null)
  const [loading, setLoading] = useState(true)
  const [backendError, setBackendError] = useState(null)
  const [setupCompleted, setSetupCompleted] = useState(false)

  const loadUserOnce = useCallback(async () => {
    await checkHealth()
    const status = await getSetupStatus()
    if (!status?.is_setup) return null
    const res = await getMe()
    const u = res?.user ?? null
    return u ? { ...u, role: normalizeRole(u.role) } : null
  }, [])

  // أول فتح على جهاز جديد: السيرفر المحلي ممكن يكون لسه بيقوم أو أول
  // طلب يقع لسبب مؤقت، فبنعيد المحاولة كذا مرة قبل ما نعرض «Server
  // Error» ونطلب من الدكتور يدوس «جرب تاني» بنفسه.
  const loadUser = useCallback(async () => {
    const delays = [600, 1500, 3000]
    let lastError = null
    for (let attempt = 0; attempt <= delays.length; attempt += 1) {
      try {
        return await loadUserOnce()
      } catch (err) {
        lastError = err
        const delay = delays[attempt]
        if (delay === undefined) break
        await new Promise((resolve) => { setTimeout(resolve, delay) })
      }
    }
    throw lastError
  }, [loadUserOnce])

  const applyLoadedUser = useCallback((u) => {
    setUser(u)
    if (!u) {
      setSetupCompleted(false)
      try { localStorage.removeItem(SETUP_DONE_KEY) } catch { /* ignore */ }
    } else {
      setSetupCompleted(readSetupDone(u.id))
    }
  }, [])

  const refreshUser = useCallback(async () => {
    // طول ما حالة الإعداد لسه مش معروفة (مفيش مستخدم محمّل) بنرجع
    // لحالة التحميل، وما بنمسحش الخطأ قبل ما إعادة التحميل تنجح فعلاً:
    // مسحه بدري كان بيخلي الجارد يشوف «مفيش مستخدم ومفيش خطأ» فيحوّل
    // لشاشة الإعداد فوراً حتى لو إعادة التحميل نجحت بعدها بثانية.
    if (!user) setLoading(true)
    try {
      const u = await loadUser()
      applyLoadedUser(u)
      setBackendError(null)
      setLoading(false)
    } catch (err) {
      setBackendError(err?.message || 'السيرفر المحلي مش متاح حالياً.')
      setLoading(false)
    }
  }, [user, loadUser, applyLoadedUser])

  useEffect(() => {
    let alive = true
    loadUser()
      .then((u) => {
        if (!alive) return
        // تطبيق المستخدم وإنهاء التحميل في نفس الدفعة، عشان ما تحصلش
        // لحظة وسيطة حالة الإعداد فيها مش مكتملة قدام الجارد.
        applyLoadedUser(u)
        setBackendError(null)
        setLoading(false)
      })
      .catch((err) => {
        if (!alive) return
        setBackendError(err?.message || 'السيرفر المحلي مش متاح حالياً.')
        setLoading(false)
      })
    return () => { alive = false }
  }, [loadUser, applyLoadedUser])

  const saveUser = useCallback(
    async (next) => {
      const payload = {
        name: String(next?.name ?? '').trim(),
        role: normalizeRole(next?.role),
      }
      const res = user ? await updateMe(payload) : await setupOwner(payload)
      const saved = res?.user ?? payload
      const normalized = { ...saved, role: normalizeRole(saved.role) }
      setUser(normalized)
      setBackendError(null)
      return normalized
    },
    [user],
  )

  const completeSetup = useCallback(
    (targetUser = user) => {
      const uid = targetUser?.id ?? user?.id
      if (uid) {
        try { localStorage.setItem(SETUP_DONE_KEY, String(uid)) } catch { /* ignore */ }
      }
      setSetupCompleted(true)
    },
    [user],
  )

  const clearUser = useCallback(() => {
    setUser(null)
    setSetupCompleted(false)
    try { localStorage.removeItem(SETUP_DONE_KEY) } catch { /* ignore */ }
  }, [])

  return (
    <UserContext.Provider
      value={{
        user,
        loading,
        backendError,
        setupCompleted,
        completeSetup,
        saveUser,
        clearUser,
        refreshUser,
      }}
    >
      {children}
    </UserContext.Provider>
  )
}
