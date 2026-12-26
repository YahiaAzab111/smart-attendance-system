const DEFAULT_API_BASE = 'http://127.0.0.1:8000/api'

let cachedBaseUrl = null
let cachedToken = null
let tokenPromise = null

export class ApiError extends Error {
  constructor(message, { status = 0, code = null, errors = null } = {}) {
    super(message || 'حصلت مشكلة في الاتصال بالسيرفر المحلي.')
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.errors = errors
  }
}

export async function getApiBaseUrl() {
  if (cachedBaseUrl) return cachedBaseUrl
  if (typeof window !== 'undefined' && window.electronAPI?.getApiBaseUrl) {
    try {
      const url = await window.electronAPI.getApiBaseUrl()
      if (url) {
        cachedBaseUrl = url
        return cachedBaseUrl
      }
    } catch {
      // fallback to default
    }
  }
  cachedBaseUrl = DEFAULT_API_BASE
  return cachedBaseUrl
}

export async function getDeviceToken() {
  if (cachedToken) return cachedToken
  if (!tokenPromise) {
    tokenPromise = (async () => {
      if (typeof window !== 'undefined' && window.electronAPI?.getDeviceToken) {
        const token = await window.electronAPI.getDeviceToken()
        if (token) {
          cachedToken = String(token).trim()
          return cachedToken
        }
      }
      if (import.meta.env.DEV && typeof window !== 'undefined') {
        const res = await fetch('/__dev_token')
        if (res.ok) {
          const data = await res.json()
          if (data?.apiBaseUrl) cachedBaseUrl = data.apiBaseUrl
          if (data?.token) {
            cachedToken = String(data.token).trim()
            return cachedToken
          }
        }
      }
      return ''
    })().finally(() => {
      tokenPromise = null
    })
  }
  return tokenPromise
}

export function resetApiClientCache() {
  cachedToken = null
}

// أخطاء 500 من Laravel في وضع الإنتاج بترجع "Server Error" بالإنجليزي؛
// ما تعرضهاش للدكتور خام، استبدلها برسالة عربية واضحة.
function friendlyServerMessage(message, status) {
  if (status >= 500 || message === 'Server Error') {
    return 'حصلت مشكلة في السيرفر المحلي. جرّب تاني، ولو فضلت موجودة اقفل البرنامج وافتحه.'
  }
  return message || `خطأ من السيرفر (${status})`
}

function firstValidationError(errors) {
  if (!errors || typeof errors !== 'object') return null
  for (const val of Object.values(errors)) {
    if (Array.isArray(val) && val.length) return val[0]
    if (typeof val === 'string' && val) return val
  }
  return null
}

// السيرفر المحلي (php -S) أحادي الخيط: كل طلب بيقف في طابور، فطلبين
// متطابقين في نفس اللحظة (داشبورد + سايدبار مثلاً) كانوا بيتنفذوا مرتين
// ورا بعض. بندمج الطلبات المتطابقة الجارية، وبنخزن نتائج الحاجات الثابتة
// ثواني قصيرة، وأي تعديل (POST/PATCH/DELETE/رفع) بيمسح الكاش كله فالبيانات
// الحية (جلسة مفتوحة/اسكان) ما تتأخرش أبدًا.
const inflightGets = new Map()
const getCache = new Map()
// جيل الكاش: أي تعديل بيزوّده، فطلب GET بدأ قبل التعديل ورجع بعده
// ما يخزّنش بيانات قديمة ولا يتلقط كأنه طلب جديد بعد الحفظ.
let cacheGeneration = 0
const CACHE_TTL_MS = [
  [/^\/(departments|schedule|holidays|terms)(\?|$)/, 60000],
  [/^\/(students|courses)(\?|$)/, 30000],
  [/^\/courses\/[^/]+\/report$/, 20000],
  [/^\/audit-logs(\?|$)/, 20000],
  [/^\/week(\?|$)/, 30000],
]
function cacheTtlFor(path) {
  for (const [pattern, ttl] of CACHE_TTL_MS) if (pattern.test(path)) return ttl
  return 0
}
export function clearApiCache() {
  getCache.clear()
  inflightGets.clear()
  cacheGeneration += 1
}

export async function apiRequest(path, { method = 'GET', body = undefined, headers = {}, skipToken = false } = {}) {
  if (method !== 'GET') {
    clearApiCache()
    try {
      return await apiRequestInner(path, { method, body, headers, skipToken })
    } finally {
      // مسح تاني بعد ما التعديل يخلص: أي GET اتلقط أثناء الحفظ
      // ما يفضلش مخزّن بنتيجة قبل التعديل
      clearApiCache()
    }
  }
  const ttl = cacheTtlFor(path)
  if (ttl > 0) {
    const hit = getCache.get(path)
    if (hit && Date.now() - hit.at < ttl) return hit.value
  }
  if (inflightGets.has(path)) return inflightGets.get(path)
  const generation = cacheGeneration
  const promise = apiRequestInner(path, { method, body, headers, skipToken })
    .then((value) => {
      if (ttl > 0 && generation === cacheGeneration) {
        getCache.set(path, { at: Date.now(), value })
      }
      return value
    })
    .finally(() => {
      if (inflightGets.get(path) === promise) inflightGets.delete(path)
    })
  inflightGets.set(path, promise)
  return promise
}

async function apiRequestInner(path, { method = 'GET', body = undefined, headers = {}, skipToken = false } = {}) {
  const base = await getApiBaseUrl()
  const reqHeaders = {
    Accept: 'application/json',
    ...headers,
  }

  if (!skipToken) {
    const token = await getDeviceToken()
    if (token) reqHeaders['X-Device-Token'] = token
  }

  let finalBody = body
  if (body !== undefined && !(body instanceof FormData)) {
    reqHeaders['Content-Type'] = 'application/json'
    finalBody = JSON.stringify(body)
  }

  let response
  try {
    response = await fetch(`${base}${path}`, {
      method,
      headers: reqHeaders,
      body: finalBody,
    })
  } catch {
    throw new ApiError('مش قادرين نوصل للسيرفر المحلي. اتأكد إن البرنامج شغال.', {
      status: 0,
      code: 'NETWORK_ERROR',
    })
  }

  const contentType = response.headers.get('content-type') || ''
  let payload
  if (contentType.includes('application/json')) {
    try {
      payload = await response.json()
    } catch {
      payload = null
    }
  } else {
    const text = await response.text()
    try {
      payload = text ? JSON.parse(text) : null
    } catch {
      payload = { message: text }
    }
  }

  if (!response.ok) {
    const msg = friendlyServerMessage(
      firstValidationError(payload?.errors) || payload?.message,
      response.status,
    )
    const err = new ApiError(msg, {
      status: response.status,
      code: payload?.code ?? null,
      errors: payload?.errors ?? null,
    })
    err.payload = payload
    throw err
  }

  return payload
}

export const apiGet = (path, opts) => apiRequest(path, { ...opts, method: 'GET' })
export const apiPost = (path, body, opts) => apiRequest(path, { ...opts, method: 'POST', body })
export const apiPatch = (path, body, opts) => apiRequest(path, { ...opts, method: 'PATCH', body })
export const apiDelete = (path, opts) => apiRequest(path, { ...opts, method: 'DELETE' })

export function apiUpload(path, file, extraFields = {}) {
  const form = new FormData()
  form.append('file', file)
  Object.entries(extraFields).forEach(([key, val]) => {
    if (val !== undefined && val !== null) form.append(key, String(val))
  })
  return apiRequest(path, { method: 'POST', body: form })
}

export async function apiBlobUrl(path) {
  const base = await getApiBaseUrl()
  const token = await getDeviceToken()
  const headers = {}
  if (token) headers['X-Device-Token'] = token
  const response = await fetch(`${base}${path}`, { method: 'GET', headers })
  if (!response.ok) throw new ApiError('تعذر تحميل الصورة', { status: response.status })
  const blob = await response.blob()
  return URL.createObjectURL(blob)
}

export async function apiDownload(path, fallbackFilename = 'download') {
  const base = await getApiBaseUrl()
  const token = await getDeviceToken()
  const headers = {}
  if (token) headers['X-Device-Token'] = token

  const response = await fetch(`${base}${path}`, { method: 'GET', headers })
  if (!response.ok) {
    let payload = null
    try {
      payload = await response.json()
    } catch {
      // ignore
    }
    throw new ApiError(friendlyServerMessage(payload?.message, response.status), {
      status: response.status,
      code: payload?.code ?? null,
    })
  }

  const blob = await response.blob()
  let fileName = fallbackFilename
  const disposition = response.headers.get('content-disposition') || ''
  const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i)
  const plainMatch = disposition.match(/filename="?([^";]+)"?/i)
  if (utf8Match?.[1]) {
    try {
      fileName = decodeURIComponent(utf8Match[1])
    } catch {
      fileName = utf8Match[1]
    }
  } else if (plainMatch?.[1]) {
    fileName = plainMatch[1]
  }

  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = fileName
  document.body.appendChild(link)
  link.click()
  link.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
  return fileName
}

