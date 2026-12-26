import { useEffect, useState } from 'react'
import { getApiBaseUrl, getDeviceToken } from '../../../Services/apiClient'
import './StudentPhoto.css'
import placeholderPhoto from '../../../assets/student-placeholder.webp'

async function apiBlobUrl(path) {
  const base = await getApiBaseUrl()
  const token = await getDeviceToken()
  const headers = {}
  if (token) headers['X-Device-Token'] = token
  const response = await fetch(`${base}${path}`, { method: 'GET', headers })
  if (!response.ok) throw new Error('photo not available')
  const blob = await response.blob()
  // صورة فاضية أو رد مش صورة (HTML/JSON) لازم يقع للبلاسيهولدر،
  // مش يظهر مكان فاضي أو أيقونة صورة بايظة
  if (!blob.size || (blob.type && !blob.type.startsWith('image/'))) {
    throw new Error('photo not an image')
  }
  const blobUrl = URL.createObjectURL(blob)
  // اتأكد إن الصورة قابلة للعرض فعلاً قبل ما نعرضها
  await new Promise((resolve, reject) => {
    const img = new Image()
    img.onload = resolve
    img.onerror = reject
    img.src = blobUrl
  }).catch((err) => {
    URL.revokeObjectURL(blobUrl)
    throw err
  })
  return blobUrl
}

const cache = new Map()
const inflight = new Map()
// حد تزامن لطلبات الصور: كشف جلسة فيه عشرات الصور، ولو طلعت كلها مرة
// واحدة هتزاحم طلب الاسكان نفسه في طابور السيرفر أحادي الخيط
let photoSlots = 3
const photoQueue = []
function acquirePhotoSlot() {
  if (photoSlots > 0) { photoSlots -= 1; return Promise.resolve() }
  return new Promise((resolve) => photoQueue.push(resolve))
}
function releasePhotoSlot() {
  const next = photoQueue.shift()
  if (next) next()
  else photoSlots += 1
}
async function fetchPhoto(url) {
  if (cache.has(url)) return cache.get(url)
  if (inflight.has(url)) return inflight.get(url)
  const promise = (async () => {
    await acquirePhotoSlot()
    try {
      const blobUrl = await apiBlobUrl(url)
      cache.set(url, blobUrl)
      return blobUrl
    } finally {
      releasePhotoSlot()
      inflight.delete(url)
    }
  })()
  inflight.set(url, promise)
  return promise
}

// آخر خط دفاع لو ملف البلاسيهولدر نفسه ما اتحملش في النسخة المثبتة
const FALLBACK_PLACEHOLDER = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
  '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#16283f"/><path d="M50 28 88 44 50 60 12 44Z" fill="#c9a227"/><path d="M30 52v14c0 7 40 7 40 0V52L50 60Z" fill="#e8e2d4"/><path d="M82 47v20" stroke="#c9a227" stroke-width="5" stroke-linecap="round"/></svg>',
)}`

function normalizePhotoUrl(photoUrl) {
  if (typeof photoUrl !== 'string') return null
  const trimmed = photoUrl.trim()
  if (!trimmed || trimmed === 'null' || trimmed === 'undefined') return null
  return trimmed
}

export default function StudentPhoto({ photoUrl, name, size = 36, fill = false }) {
  const url = normalizePhotoUrl(photoUrl)
  const boxStyle = fill ? { width: '100%', height: '100%', objectFit: 'cover', objectPosition: 'center', display: 'block', borderRadius: 'inherit' } : { width: size, height: size }
  const [src, setSrc] = useState(() => (url ? cache.get(url) ?? null : null))
  const [placeholderSrc, setPlaceholderSrc] = useState(placeholderPhoto)

  useEffect(() => {
    let cancelled = false
    if (!url) {
      setSrc(null)
      return undefined
    }
    if (cache.has(url)) {
      setSrc(cache.get(url))
      return undefined
    }
    // صفحة الطلاب ممكن تطلب الصورة قبل ما التوكن/السيرفر يجهز على طول
    // بعد الفتح أو الرفع، فطلب واحد فاشل كان بيخلي البلاسيهولدر ثابتة
    // رغم إن الصورة موجودة وبتظهر بعدها في الكارنيهات. إعادة المحاولة
    // بتخليها تظهر لوحدها أول ما السيرفر يرد.
    let timer = null
    const attempt = (triesLeft) => {
      fetchPhoto(url)
        .then((blobUrl) => {
          if (!cancelled) setSrc(blobUrl)
        })
        .catch(() => {
          if (cancelled) return
          setSrc(null)
          if (triesLeft > 0) {
            timer = setTimeout(() => attempt(triesLeft - 1), 700 * (4 - triesLeft))
          }
        })
    }
    attempt(3)
    return () => {
      cancelled = true
      if (timer) clearTimeout(timer)
    }
  }, [url])

  if (!src) {
    return (
      <img
        className="student-photo student-photo--placeholder"
        src={placeholderSrc}
        alt=""
        aria-hidden="true"
        style={boxStyle}
        loading="lazy"
        onError={() => {
          if (placeholderSrc !== FALLBACK_PLACEHOLDER) setPlaceholderSrc(FALLBACK_PLACEHOLDER)
        }}
      />
    )
  }

  return (
    <img
      className="student-photo"
      src={src}
      alt={name ? `صورة ${name}` : 'صورة الطالب'}
      style={boxStyle}
      loading="lazy"
      onError={() => {
        // ملف صورة موجود بس بايظ/مش قابل للعرض: بلاسيهولدر بدل الفراغ
        if (url) cache.delete(url)
        setSrc(null)
      }}
    />
  )
}
