// تنسيق الوقت 12 ساعة بالعربي (ص/م) بأرقام لاتينية — للعرض بس، الإدخال زي ما هو
export function fmtTime(value, { seconds = false } = {}) {
  if (!value) return '—'
  let h, m, s = 0
  if (value instanceof Date || (typeof value === 'string' && value.includes('T'))) {
    const d = value instanceof Date ? value : new Date(value)
    if (Number.isNaN(d.getTime())) return '—'
    h = d.getHours(); m = d.getMinutes(); s = d.getSeconds()
  } else {
    const parts = String(value).slice(0, 8).split(':').map(Number)
    if (parts.length < 2 || parts.some(Number.isNaN)) return String(value)
    ;[h, m, s = 0] = parts
  }
  const period = h < 12 ? 'ص' : 'م'
  const h12 = h % 12 === 0 ? 12 : h % 12
  const p = (n) => String(n).padStart(2, '0')
  return `${h12}:${p(m)}${seconds ? `:${p(s)}` : ''} ${period}`
}

export function fmtDateTime(value) {
  if (!value) return '—'
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return '—'
  const date = d.toLocaleDateString('ar-EG-u-nu-latn', { day: '2-digit', month: '2-digit', year: 'numeric' })
  return `${date} ${fmtTime(d, { seconds: true })}`
}
