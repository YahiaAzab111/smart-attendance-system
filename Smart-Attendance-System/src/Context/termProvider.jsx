import { useCallback, useEffect, useMemo, useState } from 'react'
import { TermContext } from './termContext'
import { useUser } from './useUser'
import { apiGet, apiPatch, apiPost } from '../Services/apiClient'
import { normalizeTerm, termNameFromSemester } from '../Utils/terms'
import { bumpStoreVersion } from '../Services/useStore'

// لو طلب الترم فشل أول ما البرنامج يفتح (السيرفر المحلي لسه بيقوم مثلاً)
// بنعيد المحاولة كذا مرة قبل ما نعتبر إن التحميل فشل فعلاً، عشان فشل
// مؤقت واحد ما يودّيش الدكتور لشاشة الإعداد وهو مخلّص إعداده أصلاً.
const RETRY_DELAYS_MS = [600, 1500, 3000]

export default function TermProvider({ children }) {
  const { user, loading: userLoading } = useUser()
  const [rawTerms, setRawTerms] = useState([])
  const [loadedUserId, setLoadedUserId] = useState(null)
  // خطأ تحميل الترم للمستخدم الحالي: «مش عارفين» غير «مفيش ترم»،
  // والفرق ده هو اللي بيمنع الريدايركت الغلط لشاشة الإعداد.
  const [loadError, setLoadError] = useState(null)

  const fetchTermsList = useCallback(async () => {
    if (!user) return []
    const res = await apiGet('/terms')
    return (res?.data ?? []).map(normalizeTerm)
  }, [user])

  const refreshTerms = useCallback(async () => {
    if (!user) {
      setRawTerms([])
      setLoadedUserId(null)
      setLoadError(null)
      return []
    }
    setLoadError(null)
    try {
      const list = await fetchTermsList()
      setRawTerms(list)
      setLoadedUserId(user.id)
      return list
    } catch (err) {
      setLoadError({
        userId: user.id,
        message: err?.message || 'تعذر تحميل بيانات الترم من السيرفر المحلي.',
      })
      throw err
    }
  }, [user, fetchTermsList])

  useEffect(() => {
    if (userLoading) return undefined
    let alive = true
    ;(async () => {
      if (!user) {
        setRawTerms([])
        setLoadedUserId(null)
        setLoadError(null)
        return
      }
      let lastError = null
      for (let attempt = 0; attempt <= RETRY_DELAYS_MS.length; attempt += 1) {
        try {
          const list = await fetchTermsList()
          if (!alive) return
          setRawTerms(list)
          setLoadedUserId(user.id)
          setLoadError(null)
          return
        } catch (err) {
          lastError = err
          if (!alive) return
          const delay = RETRY_DELAYS_MS[attempt]
          if (delay === undefined) break
          await new Promise((resolve) => { setTimeout(resolve, delay) })
          if (!alive) return
        }
      }
      // الفشل بعد كل المحاولات: ما نعلّمش إن الترم اتحمّل، عشان
      // currentTerm الفاضي هنا معناه «مش عارفين» مش «مفيش ترم».
      if (alive) {
        setLoadError({
          userId: user.id,
          message: lastError?.message || 'تعذر تحميل بيانات الترم من السيرفر المحلي.',
        })
      }
    })()
    return () => { alive = false }
  }, [userLoading, user, fetchTermsList])

  const addTerm = useCallback(
    async (term) => {
      const year = Number(term.year)
      const termName = term.term_name || termNameFromSemester(year, term.semester)
      const res = await apiPost('/terms', {
        year,
        term_name: termName,
        start_date: term.startDate ?? term.start_date,
        end_date: term.endDate ?? term.end_date,
      })
      const created = normalizeTerm(res?.data)
      if (created?.id && !created.isCurrent) {
        await apiPost(`/terms/${created.id}/make-current`)
      }
      await refreshTerms()
      bumpStoreVersion()
      return created?.id
    },
    [refreshTerms],
  )

  const selectTerm = useCallback(
    async (id) => {
      await apiPost(`/terms/${id}/make-current`)
      await refreshTerms()
      bumpStoreVersion()
    },
    [refreshTerms],
  )

  const updateTerm = useCallback(
    async (id, values) => {
      const payload = {}
      if (values.year !== undefined) payload.year = Number(values.year)
      if (values.term_name !== undefined) payload.term_name = values.term_name
      if (values.startDate !== undefined || values.start_date !== undefined) {
        payload.start_date = values.startDate ?? values.start_date
      }
      if (values.endDate !== undefined || values.end_date !== undefined) {
        payload.end_date = values.endDate ?? values.end_date
      }
      await apiPatch(`/terms/${id}`, payload)
      await refreshTerms()
      bumpStoreVersion()
    },
    [refreshTerms],
  )

  const terms = useMemo(
    () => [...rawTerms].sort((a, b) => String(b.startDate).localeCompare(String(a.startDate))),
    [rawTerms],
  )
  const currentTerm = useMemo(
    () => terms.find((t) => t.isCurrent) ?? terms[0] ?? null,
    [terms],
  )

  const error = loadError && user && loadError.userId === user.id ? loadError.message : null

  // يكون true فقط أثناء التحميل الأول لبيانات الفصول عند فتح التطبيق،
  // وبيفضل true طول ما حالة الترم لسه مش معروفة (لسه بيتحمّل أو بيتعاد).
  // لو التحميل فشل نهائياً بيبقى false بس error موجود، والجارد يعرض
  // خطأ وإعادة محاولة بدل ما يحوّل لشاشة الإعداد.
  const initialLoading = Boolean(user) && loadedUserId !== user.id && !error

  return (
    <TermContext.Provider
      value={{ terms, currentTerm, loading: initialLoading, error, addTerm, selectTerm, updateTerm, refreshTerms }}
    >
      {children}
    </TermContext.Provider>
  )
}
