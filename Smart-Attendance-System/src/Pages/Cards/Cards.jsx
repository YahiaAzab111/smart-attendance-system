import { useEffect, useRef, useState } from 'react'
import Button from '../../Components/common/Button/Button'
import PageHeader from '../../Components/common/PageHeader/PageHeader'
import { Link } from 'react-router-dom'
import EmptyState from '../../Components/common/EmptyState/EmptyState'
import { useStudents } from '../../Context/useStudents'
import LoadingState from '../../Components/common/LoadingState/LoadingState'
import CardFace from './CardFace'
import FlipCard from './FlipCard'
import StudentPicker from './StudentPicker'
import CardEditor from './CardEditor'
import { BACKGROUND_BACK, BACKGROUND_FRONT, DEFAULT_CORNER_RADIUS, FIELDS, MAX_CORNER_RADIUS, PRINT_BACK } from './cardTemplate.jsx'
import { YEAR_NAMES } from '../Students/studentOptions'
import './Cards.css'

const DESIGN_STORAGE_KEY = 'card-design-v2'
const OLD_DESIGN_STORAGE_KEY = 'card-design-elements-v1'
// تعديلات الحقول وانحناء الزوايا بتتحفظ في مفتاح صغير لوحدها، منفصلة عن
// صور التصميم المرفوعة: لو صور المحرر ملأت localStorage وفشل حفظ التصميم،
// تعديل الاسم/مكان الحقل ما يضيعش ويرجع لما المحرر يتقفل أو البرنامج يعيد التحميل
const FIELD_STORAGE_KEY = 'card-field-adjustments-v1'

const emptySide = () => ({ background: null, elements: [] })

function normalizeSide(side) {
  if (Array.isArray(side)) return { background: null, elements: side }
  // خلفية محفوظة قديمة بمسار ملف (زي /cards/...) مكسورة في Electron، نرجع للافتراضية
  // الخلفية المرفوعة من المحرر بتتحفظ data URL بس، فأي حاجة غير كده تتلغي
  const bg = side?.background
  const background = typeof bg === 'string' && bg.startsWith('data:image/') ? bg : null
  return { background, elements: side?.elements ?? [] }
}

// انحناء الزوايا بالمليمتر، قيمة واحدة للوش والضهر وتتحفظ مع التصميم
function normalizeCornerRadius(value) {
  const radius = Number(value)
  if (!Number.isFinite(radius)) return DEFAULT_CORNER_RADIUS
  return Math.min(MAX_CORNER_RADIUS, Math.max(0, radius))
}

function loadDesign() {
  let base = { front: emptySide(), back: emptySide(), cornerRadius: DEFAULT_CORNER_RADIUS, fieldLayout: {}, fieldText: {} }
  try {
    const saved = JSON.parse(localStorage.getItem(DESIGN_STORAGE_KEY))
    const old = saved ? null : JSON.parse(localStorage.getItem(OLD_DESIGN_STORAGE_KEY))
    const source = saved ?? old
    if (source) {
      base = {
        front: normalizeSide(source.front),
        back: normalizeSide(source.back),
        cornerRadius: normalizeCornerRadius(source.cornerRadius),
        fieldLayout: source.fieldLayout ?? {},
        fieldText: source.fieldText ?? {},
      }
    }
    // مفتاح تعديلات الحقول هو الأحدث دايماً وبيكسب أي نسخة قديمة جوه التصميم
    const adjustments = JSON.parse(localStorage.getItem(FIELD_STORAGE_KEY))
    if (adjustments) {
      base = {
        ...base,
        cornerRadius: normalizeCornerRadius(adjustments.cornerRadius ?? base.cornerRadius),
        fieldLayout: adjustments.fieldLayout ?? base.fieldLayout,
        fieldText: adjustments.fieldText ?? base.fieldText,
      }
    }
  } catch {
    // تصميم فاضي لو التخزين المحلي مش متاح
  }
  return base
}

// مفتاح نص الحقل المعدل: الكود الجامعي ثابت حتى لو الطالب اتعاد استيراده
// واتغير الـid بتاعه، والـid احتياطي للي مالوش كود
function studentFieldKey(student) {
  return String(student?.university_id ?? student?.code ?? student?.id ?? '')
}
function fieldTextValue(fieldText, student, key) {
  if (!fieldText || !student) return undefined
  return fieldText[studentFieldKey(student)]?.[key] ?? fieldText[student.id]?.[key]
}

// ===== تصدير المطبعة: PDF فعلي بيتنزل مباشرة، من غير نافذة طباعة =====
// نافذة طباعة Electron بتتجاهل @page size وبتطبع على A4 بهوامش وخلفيات مقفولة،
// فالكارت بيطلع صغير في صفحة بيضا والضهر من غير خلفية. الحل: نرسم كل وش/ضهر
// على canvas بدقة عالية (2100×1200 = 600dpi على مقاس الكارنيه) ونكتب PDF بنفسنا،
// كل صفحة 252×144 نقطة = 88.9×50.8 مم بالظبط، والصورة JPEG جوه الصفحة.
const SHOP_W = 2100
const SHOP_H = 1200
const px = (pct) => (pct / 100) * SHOP_W
const py = (pct) => (pct / 100) * SHOP_H
const cqw = (v) => (v / 100) * SHOP_W

const shopMeasure = typeof document !== 'undefined' ? document.createElement('canvas') : null
function shopFitCqw(text, base, fieldWidthPct) {
  if (!shopMeasure) return base
  const ctx = shopMeasure.getContext('2d')
  ctx.font = '800 100px Cairo, sans-serif'
  const w = ctx.measureText(String(text)).width
  if (!w) return base
  return Math.max(0.5, Math.floor(Math.min(base, ((fieldWidthPct * 0.9) * 100) / w) * 100) / 100)
}

function loadImage(src) {
  return new Promise((resolve) => {
    if (!src) return resolve(null)
    const img = new Image()
    img.onload = () => resolve(img)
    img.onerror = () => resolve(null)
    img.src = src
  })
}

function svgToImage(svgEl) {
  if (!svgEl) return Promise.resolve(null)
  const clone = svgEl.cloneNode(true)
  clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg')
  // من غير أبعاد صريحة بعض المتصفحات/Electron بترسم الـSVG بحجم صفر
  clone.setAttribute('width', '1200')
  clone.setAttribute('height', '1200')
  const url = URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(clone)], { type: 'image/svg+xml;charset=utf-8' }))
  return loadImage(url).then((img) => { URL.revokeObjectURL(url); return img })
}

function roundRectPath(ctx, x, y, w, h, r) {
  ctx.beginPath()
  ctx.moveTo(x + r, y)
  ctx.arcTo(x + w, y, x + w, y + h, r)
  ctx.arcTo(x + w, y + h, x, y + h, r)
  ctx.arcTo(x, y + h, x, y, r)
  ctx.arcTo(x, y, x + w, y, r)
  ctx.closePath()
}

function drawCover(ctx, img, x, y, w, h, posX = 50, posY = 50, zoom = 1) {
  const scale = Math.max(w / img.naturalWidth, h / img.naturalHeight) * zoom
  const dw = img.naturalWidth * scale
  const dh = img.naturalHeight * scale
  ctx.drawImage(img, x + ((w - dw) * posX) / 100, y + ((h - dh) * posY) / 100, dw, dh)
}

async function drawDesignElements(ctx, elements, node) {
  const imgs = node ? [...node.querySelectorAll('.card-face__design-element img')] : []
  let imgIndex = 0
  for (const el of elements ?? []) {
    const height = el.height || (el.type === 'text' ? 14 : 30)
    const x = px(el.x), y = py(el.y), w = px(el.width), h = py(height)
    ctx.save()
    ctx.globalAlpha = el.opacity ?? 1
    ctx.translate(x + w / 2, y + h / 2)
    ctx.rotate(((el.rotation || 0) * Math.PI) / 180)
    ctx.translate(-w / 2, -h / 2)
    if (el.type === 'image') {
      const domImg = imgs[imgIndex++]
      const img = domImg ? await loadImage(domImg.currentSrc || domImg.src) : await loadImage(el.src)
      if (img) {
        ctx.save()
        roundRectPath(ctx, 0, 0, w, h, cqw(el.radius || 0))
        ctx.clip()
        if ((el.fit || 'cover') === 'cover') drawCover(ctx, img, 0, 0, w, h, el.posX ?? 50, el.posY ?? 50, el.zoom || 1)
        else if (el.fit === 'contain') {
          const scale = Math.min(w / img.naturalWidth, h / img.naturalHeight)
          const dw = img.naturalWidth * scale, dh = img.naturalHeight * scale
          ctx.drawImage(img, (w - dw) / 2, (h - dh) / 2, dw, dh)
        } else ctx.drawImage(img, 0, 0, w, h)
        ctx.restore()
      }
    } else if (el.text) {
      ctx.fillStyle = el.color || '#111111'
      ctx.font = `${el.italic ? 'italic ' : ''}${el.bold ? 800 : 400} ${cqw(el.size || 5)}px ${el.font || "'Cairo', sans-serif"}`
      ctx.textBaseline = 'top'
      if ('letterSpacing' in ctx) ctx.letterSpacing = `${cqw(el.letterSpacing || 0)}px`
      const align = el.align || 'right'
      ctx.textAlign = align
      const tx = align === 'right' ? w : align === 'center' ? w / 2 : 0
      // لف النص على عرض العنصر زي المعاينة (pre-wrap) بدل ما يطلع بره الكارنيه
      const lines = []
      for (const rawLine of String(el.text).split('\n')) {
        let line = ''
        for (const word of rawLine.split(/\s+/).filter(Boolean)) {
          const candidate = line ? `${line} ${word}` : word
          if (line && ctx.measureText(candidate).width > w) { lines.push(line); line = word }
          else line = candidate
        }
        lines.push(line)
      }
      lines.forEach((line, i) => {
        ctx.fillText(line, tx, i * cqw(el.size || 5) * (el.lineHeight || 1.2))
      })
    }
    ctx.restore()
  }
}

async function renderCardJpeg({ side, student, design, node }) {
  const canvas = document.createElement('canvas')
  canvas.width = SHOP_W
  canvas.height = SHOP_H
  const ctx = canvas.getContext('2d')
  ctx.fillStyle = '#ffffff'
  ctx.fillRect(0, 0, SHOP_W, SHOP_H)
  const radiusMm = Math.min(MAX_CORNER_RADIUS, Math.max(0, Number(design.cornerRadius) || 0))
  ctx.save()
  roundRectPath(ctx, 0, 0, SHOP_W, SHOP_H, (radiusMm / 88.9) * SHOP_W)
  ctx.clip()

  const bgImg = node?.querySelector('.card-face__background')
  let bg = bgImg ? await loadImage(bgImg.currentSrc || bgImg.src) : null
  // لو الخلفية المحفوظة بايظة/ما لحقتش تحمل، نرسم الافتراضية بدل ضهر أبيض
  // فيه QR بس أو وش فاضي
  if (!bg) bg = await loadImage(side === 'back' ? BACKGROUND_BACK : BACKGROUND_FRONT)
  if (bg) ctx.drawImage(bg, 0, 0, SHOP_W, SHOP_H)

  const code = String(student?.university_id ?? student?.code ?? '').trim()
  if (side === 'back') {
    if (code) {
      const qrImg = await svgToImage(node?.querySelector('.card-face__qr svg'))
      if (qrImg) {
        const r = FIELDS.qr
        const size = px(r.width)
        ctx.drawImage(qrImg, px(r.x), py(r.y) + (py(r.height) - size) / 2, size, size)
      }
    }
  } else if (student) {
    const photoBox = FIELDS.photo
    const photoImgEl = node?.querySelector('.card-face__photo img')
    const photo = photoImgEl ? await loadImage(photoImgEl.currentSrc || photoImgEl.src) : null
    if (photo) {
      ctx.save()
      roundRectPath(ctx, px(photoBox.x), py(photoBox.y), px(photoBox.width), py(photoBox.height), cqw(2.2))
      ctx.clip()
      drawCover(ctx, photo, px(photoBox.x), py(photoBox.y), px(photoBox.width), py(photoBox.height))
      ctx.restore()
    }
    if (code) {
      const b = FIELDS.barcode
      ctx.save()
      roundRectPath(ctx, px(b.x), py(b.y), px(b.width), py(b.height), cqw(1.2))
      ctx.fillStyle = '#ffffff'
      ctx.fill()
      ctx.clip()
      const barImg = await svgToImage(node?.querySelector('.card-face__barcode svg'))
      if (barImg) ctx.drawImage(barImg, px(b.x) + cqw(1.2), py(b.y) + cqw(0.8), px(b.width) - cqw(2.4), py(b.height) - cqw(1.6))
      ctx.restore()
    }
    const yearLabel = YEAR_NAMES[student.year] ? 'الفرقة ' + YEAR_NAMES[student.year] : String(student.year ?? '')
    const rows = [['name', student.name], ['year', yearLabel], ['major', student.major], ['code', code]]
    ctx.fillStyle = '#0b2a5b'
    ctx.textAlign = 'right'
    ctx.textBaseline = 'middle'
    for (const [key, value] of rows) {
      const shown = fieldTextValue(design.fieldText, student, key) ?? value
      if (!shown) continue
      const f = FIELDS[key]
      const off = design.fieldLayout?.[key] ?? { dx: 0, dy: 0 }
      ctx.font = `800 ${cqw(shopFitCqw(shown, f.size, f.width))}px Cairo, sans-serif`
      ctx.fillText(String(shown), px(f.x + off.dx + f.width) - cqw(1.4), py(f.y + off.dy + f.height / 2))
    }
  }

  await drawDesignElements(ctx, side === 'front' ? design.front.elements : design.back.elements, node)
  ctx.restore()
  return new Promise((resolve) => canvas.toBlob((blob) => resolve(blob), 'image/jpeg', 0.9))
}

// كاتب PDF بسيط: كل صفحة صورة JPEG واحدة بمقاس الكارنيه بالظبط
async function buildShopPdf(jpegBlobs) {
  const enc = new TextEncoder()
  const chunks = []
  const offsets = []
  let length = 0
  const push = (data) => { chunks.push(data); length += data.length ?? data.byteLength }
  const pushText = (t) => push(enc.encode(t))
  pushText('%PDF-1.4\n')
  const pageCount = jpegBlobs.length
  // 1: catalog, 2: pages, وبعدها لكل صفحة: page + content + image
  const kids = jpegBlobs.map((_, i) => `${3 + i * 3} 0 R`).join(' ')
  const objects = []
  objects[1] = () => pushText('<< /Type /Catalog /Pages 2 0 R >>')
  objects[2] = () => pushText(`<< /Type /Pages /Kids [${kids}] /Count ${pageCount} >>`)
  for (let i = 0; i < pageCount; i++) {
    const pageId = 3 + i * 3
    const contentId = pageId + 1
    const imageId = pageId + 2
    const jpeg = new Uint8Array(await jpegBlobs[i].arrayBuffer())
    objects[pageId] = () => pushText(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 252 144] /Resources << /XObject << /Im${i} ${imageId} 0 R >> >> /Contents ${contentId} 0 R >>`)
    const content = `q 252 0 0 144 0 0 cm /Im${i} Do Q`
    objects[contentId] = () => { pushText(`<< /Length ${content.length} >>\nstream\n${content}\nendstream`) }
    objects[imageId] = () => {
      pushText(`<< /Type /XObject /Subtype /Image /Width ${SHOP_W} /Height ${SHOP_H} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${jpeg.length} >>\nstream\n`)
      push(jpeg)
      pushText('\nendstream')
    }
  }
  const total = 2 + pageCount * 3
  for (let id = 1; id <= total; id++) {
    offsets[id] = length
    pushText(`${id} 0 obj\n`)
    objects[id]()
    pushText('\nendobj\n')
  }
  const xrefAt = length
  pushText(`xref\n0 ${total + 1}\n0000000000 65535 f \n`)
  for (let id = 1; id <= total; id++) pushText(String(offsets[id]).padStart(10, '0') + ' 00000 n \n')
  pushText(`trailer\n<< /Size ${total + 1} /Root 1 0 R >>\nstartxref\n${xrefAt}\n%%EOF`)
  return new Blob(chunks, { type: 'application/pdf' })
}

export default function Cards() {
  const { students, courses, enrollments, loading: studentsLoading } = useStudents()
  const [selected, setSelected] = useState(() => new Set())
  const [focusId, setFocusId] = useState(null)
  const [flipped, setFlipped] = useState(false)
  const [previewZoom, setPreviewZoom] = useState(100)
  const [view, setView] = useState('preview') // preview | all
  const [printIds, setPrintIds] = useState(null)
  const [exporting, setExporting] = useState(false)
  const [exportProgress, setExportProgress] = useState(null)
  const exportJobRef = useRef(null)
  const [exportMsg, setExportMsg] = useState('')
  const [design, setDesign] = useState(loadDesign)
  const [editorOpen, setEditorOpen] = useState(false)
  const [selectedElementId, setSelectedElementId] = useState(null)
  const [selectedField, setSelectedField] = useState('name')
  const [history, setHistory] = useState({ past: [], future: [] })
  const [saveFailedFor, setSaveFailedFor] = useState(null)
  const saveError = saveFailedFor === design
  const designSide = flipped ? 'back' : 'front'

  // تعديلات الحقول تتحفظ الأول وفي مفتاح صغير لوحدها، فتفضل ثابتة حتى لو
  // صور التصميم المرفوعة ملأت مساحة التخزين وفشل حفظ التصميم نفسه
  useEffect(() => {
    try {
      localStorage.setItem(FIELD_STORAGE_KEY, JSON.stringify({
        cornerRadius: design.cornerRadius,
        fieldLayout: design.fieldLayout ?? {},
        fieldText: design.fieldText ?? {},
      }))
    } catch { /* مساحة التخزين مليانة خالص؛ رسالة التصميم تحت هتوضح */ }
  }, [design.cornerRadius, design.fieldLayout, design.fieldText])

  useEffect(() => {
    try {
      localStorage.setItem(DESIGN_STORAGE_KEY, JSON.stringify(design))
    } catch {
      // الصور أكبر من مساحة التخزين المحلي: نبلغ بدل ما الحفظ يفشل في صمت
      // eslint-disable-next-line react-hooks/set-state-in-effect -- إبلاغ عن فشل كتابة localStorage (نظام خارجي)
      setSaveFailedFor(design)
    }
  }, [design])

  function updateDesignSide(patch) {
    setHistory((h) => ({ past: [...h.past.slice(-49), design], future: [] }))
    setDesign((prev) => ({ ...prev, [designSide]: { ...prev[designSide], ...patch } }))
  }

  // الانحناء للكارنيه كله وش وضهر، من غير ما يدخل في تراجع العناصر كل حركة منزلق
  function updateCornerRadius(cornerRadius) {
    setDesign((prev) => ({ ...prev, cornerRadius: normalizeCornerRadius(cornerRadius) }))
  }

  // تحكم يدوي في حقول البيانات: مكان الحقل لكل الكارنيهات، ونص معدل للطالب ده بس
  function moveField(key, off) {
    setDesign((prev) => ({ ...prev, fieldLayout: { ...(prev.fieldLayout ?? {}), [key]: off } }))
  }
  function nudgeField(dx, dy) {
    const cur = design.fieldLayout?.[selectedField] ?? { dx: 0, dy: 0 }
    moveField(selectedField, { dx: Math.round((cur.dx + dx) * 10) / 10, dy: Math.round((cur.dy + dy) * 10) / 10 })
  }
  function setFieldText(text) {
    if (!previewStudent) return
    const key = studentFieldKey(previewStudent)
    setDesign((prev) => ({ ...prev, fieldText: { ...(prev.fieldText ?? {}), [key]: { ...(prev.fieldText?.[key] ?? prev.fieldText?.[previewStudent.id] ?? {}), [selectedField]: text } } }))
  }
  function resetField() {
    setDesign((prev) => {
      const fieldLayout = { ...(prev.fieldLayout ?? {}) }; delete fieldLayout[selectedField]
      const fieldText = { ...(prev.fieldText ?? {}) }
      if (previewStudent) {
        for (const key of [studentFieldKey(previewStudent), previewStudent.id]) {
          if (fieldText[key]) { fieldText[key] = { ...fieldText[key] }; delete fieldText[key][selectedField] }
        }
      }
      return { ...prev, fieldLayout, fieldText }
    })
  }

  function undoDesign() {
    setHistory((h) => {
      if (!h.past.length) return h
      const previous = h.past[h.past.length - 1]
      setDesign((cur) => ({ ...previous, cornerRadius: cur.cornerRadius, fieldLayout: cur.fieldLayout, fieldText: cur.fieldText }))
      return { past: h.past.slice(0, -1), future: [design, ...h.future] }
    })
  }

  function redoDesign() {
    setHistory((h) => {
      if (!h.future.length) return h
      const next = h.future[0]
      setDesign((cur) => ({ ...next, cornerRadius: cur.cornerRadius, fieldLayout: cur.fieldLayout, fieldText: cur.fieldText }))
      return { past: [...h.past, design], future: h.future.slice(1) }
    })
  }

  const chosen = students.filter((s) => selected.has(s.id))
  const previewStudent = students.find((s) => s.id === focusId && selected.has(s.id)) ?? chosen[0] ?? null
  const printing = printIds
    ? printIds.map((id) => students.find((s) => s.id === id) ?? { id })
    : []

  function step(dir) {
    if (chosen.length < 2) return
    const i = chosen.findIndex((s) => s.id === previewStudent?.id)
    setFocusId(chosen[(i + dir + chosen.length) % chosen.length].id)
  }

  function toggle(id) {
    setSelected((prev) => {
      const next = new Set(prev)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
    setFocusId(id)
  }

  function toggleMany(ids, on) {
    setSelected((prev) => {
      const next = new Set(prev)
      ids.forEach((id) => (on ? next.add(id) : next.delete(id)))
      return next
    })
  }

  // تصدير المطبعة: PDF جاهز بيتنزل مباشرة، على دفعات صغيرة عشان مئات
  // الكارنيهات ما ترسمش كلها في الـDOM مرة واحدة وتعلّق البرنامج.
  // ترتيب الصفحات: وش كل طالب وبعده ضهره على طول، فالمطبعة تطبع وش وضهر
  // كل كارنيه ورا بعض من غير ما تلخبط الطلاب
  const EXPORT_BATCH = 20
  function startExport(list) {
    if (!list.length || exporting) return
    exportJobRef.current = { list, offset: 0, jpegs: [], design, missingPhotos: 0 }
    setExporting(true)
    setExportMsg('')
    setExportProgress({ done: 0, total: list.length })
    setPrintIds(list.slice(0, EXPORT_BATCH).map((st) => st.id))
  }
  const exportOne = () => { if (previewStudent) startExport([previewStudent]) }
  // تصدير المطبعة لكل الطلاب دايماً، مش المحدد بس؛ التحديد للمعاينة فقط
  const exportPrintShop = () => startExport(students)

  useEffect(() => {
    const job = exportJobRef.current
    if (!printIds || !job) return undefined
    let cancelled = false
    ;(async () => {
      try {
        await document.fonts?.load('800 20px Cairo').catch(() => {})
        const batch = job.list.slice(job.offset, job.offset + EXPORT_BATCH)
        const nodes = [...document.querySelectorAll('.cards-print--shop .card-face')]
        // استنى الصور تحمل، وصورة الطالب الحقيقية توصل (blob) لو عنده صورة،
        // عشان ما نرسمش الصورة البديلة بالغلط مكان صورته
        const expectedPhotos = batch.filter((st) => st.photo_url).length
        const deadline = Date.now() + 8000
        let photosReady = 0
        while (Date.now() < deadline) {
          const imgs = nodes.flatMap((n) => [...n.querySelectorAll('img')])
          photosReady = nodes.filter((n) => (n.querySelector('.card-face__photo img')?.src ?? '').startsWith('blob:')).length
          if (imgs.every((img) => img.complete) && photosReady >= expectedPhotos) break
          await new Promise((r) => setTimeout(r, 100))
        }
        if (photosReady < expectedPhotos) job.missingPhotos += expectedPhotos - photosReady
        let nodeIndex = 0
        for (const student of batch) {
          job.jpegs.push(await renderCardJpeg({ side: 'front', student, design: job.design, node: nodes[nodeIndex++] }))
          if (PRINT_BACK) job.jpegs.push(await renderCardJpeg({ side: 'back', student, design: job.design, node: nodes[nodeIndex++] }))
        }
        if (cancelled) return
        job.offset += batch.length
        setExportProgress({ done: job.offset, total: job.list.length })
        if (job.offset < job.list.length) {
          setPrintIds(job.list.slice(job.offset, job.offset + EXPORT_BATCH).map((st) => st.id))
          return
        }
        const pdf = await buildShopPdf(job.jpegs.filter(Boolean))
        const url = URL.createObjectURL(pdf)
        const a = document.createElement('a')
        a.href = url
        // اسم الملف: كارنيه واحد باسم الطالب نفسه، والكل بعددهم وسياقهم
        const safeName = (job.list[0]?.name ?? '').replace(/[\\/:*?"<>|]/g, '').replace(/\s+/g, ' ').trim()
        a.download = job.list.length === 1 && safeName
          ? `${safeName}.pdf`
          : `كارنيهات-المطبعة-${job.list.length}-طالب.pdf`
        document.body.appendChild(a)
        a.click()
        a.remove()
        setTimeout(() => URL.revokeObjectURL(url), 10000)
        const missingNote = job.missingPhotos
          ? ` تنبيه: صورة ${job.missingPhotos} طالب ما لحقتش تحمل واتحطت البديلة، راجعهم قبل الطباعة.`
          : ''
        setExportMsg(`نزل ملف المطبعة: ${job.list.length} كارنيه، كل كارنيه صفحة وش وصفحة ضهر بمقاس 88.9×50.8 مم. ابعته للمطبعة زي ما هو.${missingNote}`)
        exportJobRef.current = null
        setExporting(false)
        setExportProgress(null)
        setPrintIds(null)
      } catch {
        if (!cancelled) {
          setExportMsg('حصلت مشكلة في توليد ملف المطبعة، جرب تاني.')
          exportJobRef.current = null
          setExporting(false)
          setExportProgress(null)
          setPrintIds(null)
        }
      }
    })()
    return () => { cancelled = true }
  }, [printIds])

  return (
    <div className="cards-page">
      <PageHeader title="الكارنيهات" description="تصميم ومعاينة وطباعة الكارنيهات" />

      {!students.length ? (
        studentsLoading
          ? <LoadingState message="بنجيب الطلاب والكارنيهات…" />
          : <EmptyState icon="bi-person-vcard" title="مفيش طلاب" description="ضيفي طلاب الأول من صفحة الطلاب" action={<Link to="/students" className="btn-navy">صفحة الطلاب</Link>} />
      ) : (
        <div className="cards-layout">
          <StudentPicker
            students={students}
            courses={courses}
            enrollments={enrollments}
            selected={selected}
            onToggle={toggle}
            onToggleMany={toggleMany}
            onFocus={setFocusId}
          />

          <section className="cards-panel" aria-label="معاينة">
            <div className="cards-panel__head">
              <h2 className="cards-panel__title">{view === 'preview' ? 'معاينة' : `كل الكارنيهات (${students.length})`}</h2>
              <div className="cards-toolbar">
                {view === 'preview' && (
                  <>
                <Button variant="outline" size="small" disabled={chosen.length < 2} onClick={() => step(-1)}>
                  <i className="bi bi-chevron-right" aria-hidden="true" /> السابق
                </Button>
                <Button variant="outline" size="small" disabled={chosen.length < 2} onClick={() => step(1)}>
                  التالي <i className="bi bi-chevron-left" aria-hidden="true" />
                </Button>
                  </>
                )}
                <Button variant="outline" size="small" onClick={() => { setEditorOpen(!editorOpen); setView('preview'); setSelectedElementId(null) }}>
                  <i className="bi bi-pencil-square" aria-hidden="true" /> {editorOpen ? 'قفل المحرر' : 'محرر التصميم'}
                </Button>
                <Button variant="outline" size="small" onClick={() => setView(view === 'preview' ? 'all' : 'preview')}>
                  <i className={'bi ' + (view === 'preview' ? 'bi-grid-3x3-gap' : 'bi-card-heading')} aria-hidden="true" />{' '}
                  {view === 'preview' ? 'عرض كل الكارنيهات' : 'رجوع للمعاينة'}
                </Button>
              </div>
            </div>

            <div className="dyn3-card-controls">
              <div className="cards-sides" role="group" aria-label="الأمام والخلف">
                <button type="button" aria-pressed={!flipped} onClick={() => { setFlipped(false); setSelectedElementId(null) }}>الأمام</button>
                <button type="button" aria-pressed={flipped} onClick={() => { setFlipped(true); setSelectedElementId(null) }}>الخلف</button>
              </div>
              {view === 'preview' && !editorOpen && (
                <>
                  <button
                    type="button"
                    className="dyn3-flip-btn"
                    onClick={() => { setFlipped((f) => !f); setSelectedElementId(null) }}
                  >
                    <i className="bi bi-arrow-repeat" aria-hidden="true" /> اقلب الكارنيه
                  </button>
                  <div className="dyn3-zoom" role="group" aria-label="زوم المعاينة">
                    <button
                      type="button"
                      onClick={() => setPreviewZoom((z) => Math.max(60, z - 10))}
                      disabled={previewZoom <= 60}
                      aria-label="تصغير المعاينة"
                    >
                      <i className="bi bi-dash-lg" aria-hidden="true" />
                    </button>
                    <input
                      type="range"
                      min="60"
                      max="150"
                      step="5"
                      value={previewZoom}
                      onChange={(e) => setPreviewZoom(Number(e.target.value))}
                      aria-label="حجم معاينة الكارنيه"
                    />
                    <button
                      type="button"
                      onClick={() => setPreviewZoom((z) => Math.min(150, z + 10))}
                      disabled={previewZoom >= 150}
                      aria-label="تكبير المعاينة"
                    >
                      <i className="bi bi-plus-lg" aria-hidden="true" />
                    </button>
                    <span className="dyn3-zoom-value">{previewZoom}٪</span>
                  </div>
                </>
              )}
            </div>
            {view === 'preview' && !editorOpen && (
              <p className="dyn3-zoom-note">الزوم للمعاينة بس، مقاس الطباعة والتصدير ثابت زي ما هو.</p>
            )}

            {view === 'preview' ? (
              <div className="cards-preview">
                {editorOpen ? (
                  <CardEditor
                    side={designSide}
                    background={design[designSide].background}
                    elements={design[designSide].elements}
                    selectedId={selectedElementId}
                    onSelect={setSelectedElementId}
                    onChange={(elements) => updateDesignSide({ elements })}
                    onBackgroundChange={(background) => updateDesignSide({ background })}
                    cornerRadius={design.cornerRadius}
                    onCornerRadiusChange={updateCornerRadius}
                    onUndo={undoDesign}
                    onRedo={redoDesign}
                    canUndo={history.past.length > 0}
                    canRedo={history.future.length > 0}
                    student={previewStudent}
                    fieldLayout={design.fieldLayout} fieldText={design.fieldText}
                    selectedField={selectedField} onSelectField={setSelectedField} onMoveField={moveField}
                  />
                ) : (
                  <div className="dyn3-zoom-wrap" style={{ '--dyn3-zoom': previewZoom / 100 }}>
                    <FlipCard flipped={flipped} design={design} student={previewStudent} selectedField={!flipped ? selectedField : null} onSelectField={setSelectedField} onMoveField={moveField} />
                  </div>
                )}
                {!previewStudent && <p className="cards-preview__hint">اختار طالب من القائمة للمعاينة، أو اعرض كل الكارنيهات واطبعها مرة واحدة</p>}
                {previewStudent && !flipped && (
                  <div className="cards-field-control" aria-label="تعديل حقل يدوياً">
                    <strong>تعديل حقل يدوياً</strong>
                    <label>الحقل
                      <select value={selectedField} onChange={(e) => setSelectedField(e.target.value)}>
                        <option value="name">الاسم</option>
                        <option value="year">الفرقة</option>
                        <option value="major">الشعبة</option>
                        <option value="code">الكود</option>
                      </select>
                    </label>
                    <label>النص
                      <input value={fieldTextValue(design.fieldText, previewStudent, selectedField) ?? ({ name: previewStudent.name, year: YEAR_NAMES[previewStudent.year] ? 'الفرقة ' + YEAR_NAMES[previewStudent.year] : previewStudent.year, major: previewStudent.major, code: previewStudent.university_id }[selectedField] ?? '')}
                        onChange={(e) => setFieldText(e.target.value)} />
                    </label>
                    <div className="cards-field-control__arrows" role="group" aria-label="تحريك الحقل">
                      <button type="button" title="يمين" onClick={() => nudgeField(0.3, 0)}>→</button>
                      <button type="button" title="شمال" onClick={() => nudgeField(-0.3, 0)}>←</button>
                      <button type="button" title="فوق" onClick={() => nudgeField(0, -0.3)}>↑</button>
                      <button type="button" title="تحت" onClick={() => nudgeField(0, 0.3)}>↓</button>
                    </div>
                    <Button variant="outline" size="small" onClick={resetField}>رجوع للتلقائي</Button>
                    <span className="cards-note">أو اسحب الحقل نفسه على الكارنيه. التعديل بيتحفظ وبيتطبق في المعاينة والطباعة.</span>
                  </div>
                )}
              </div>
            ) : (
              <div className="cards-grid">
                {students.map((s) => <FlipCard key={s.id} flipped={flipped} design={design} student={s} />)}
              </div>
            )}

            <div className="cards-actions">
              <Button disabled={exporting} onClick={exportPrintShop}>{exporting ? `بيجهز ملف المطبعة… ${exportProgress ? `${exportProgress.done}/${exportProgress.total}` : ''}` : `تصدير كل الكارنيهات للمطبعة (PDF) (${students.length})`}</Button>
              <Button variant="outline" disabled={exporting || !previewStudent} onClick={exportOne}>تصدير كارنيه واحد للمطبعة</Button>
            </div>
            {saveError && <p className="cards-note" role="alert">صور التصميم أكبر من مساحة الحفظ المحلي، فالعناصر والخلفيات المرفوعة ممكن ما تتحفظش بعد قفل البرنامج. تعديلات الحقول نفسها محفوظة لوحدها. صغّر الصور المرفوعة أو احذف عناصر زيادة.</p>}
            <p className="cards-note"><i className="bi bi-printer" aria-hidden="true" /> تصدير للمطبعة: دوس الزرار وهينزل ملف PDF جاهز على طول لكل الطلاب، كل كارنيه صفحة لوحده بمقاس 88.9×50.8 مم، الوش وبعده الضهر. ابعت الملف للمطبعة زي ما هو.</p>
            {exportMsg && <p className="cards-note" role="status">{exportMsg}</p>}
            <p className="cards-count"><i className="bi bi-people" aria-hidden="true" /> محدد {chosen.length} كارنيهاً</p>
          </section>
        </div>
      )}

      {printing.length > 0 && (
        <div className="cards-print cards-print--shop" aria-hidden="true">
          {printing.flatMap((st) => [
            <CardFace key={st.id} side="front" background={design.front.background} elements={design.front.elements} cornerRadius={design.cornerRadius} student={st} fieldLayout={design.fieldLayout} fieldText={design.fieldText} />,
            ...(PRINT_BACK ? [<CardFace key={'b' + st.id} side="back" background={design.back.background} elements={design.back.elements} cornerRadius={design.cornerRadius} student={st} />] : []),
          ])}
        </div>
      )}
    </div>
  )
}
