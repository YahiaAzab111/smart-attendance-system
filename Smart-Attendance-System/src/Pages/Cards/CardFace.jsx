import { useEffect, useMemo, useState } from 'react'
import { QRCodeSVG } from 'qrcode.react'
import StudentPhoto from '../../Components/common/StudentPhoto/StudentPhoto'
import { YEAR_NAMES } from '../Students/studentOptions'
import { BACKGROUND_BACK, BACKGROUND_FRONT, CARD_SIZE, DEFAULT_CORNER_RADIUS, FIELDS, MAX_CORNER_RADIUS } from './cardTemplate.jsx'

const clamp = (v, min, max) => Math.min(max, Math.max(min, v))
const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w']

function DesignElement({ element, editable, selected, onSelect, onChange, onGuide }) {
  const [cropping, setCropping] = useState(false)
  const [imageFailed, setImageFailed] = useState(false)
  const el = element
  const height = el.height || (el.type === 'text' ? 14 : 30)
  const style = {
    left: el.x + '%', top: el.y + '%', width: el.width + '%', height: height + '%',
    opacity: el.opacity ?? 1,
    transform: `rotate(${el.rotation || 0}deg)`,
    color: el.color || '#111111',
    fontFamily: el.font || "'Cairo', sans-serif",
    fontSize: (el.size || 5) + 'cqw',
    fontWeight: el.bold ? 800 : 400,
    fontStyle: el.italic ? 'italic' : 'normal',
    textAlign: el.align || 'right',
    lineHeight: el.lineHeight || 1.2,
    letterSpacing: (el.letterSpacing || 0) + 'cqw',
  }

  function startDrag(event, mode) {
    if (!editable) return
    event.preventDefault(); event.stopPropagation()
    onSelect?.(el.id)
    const card = event.currentTarget.closest('.card-face')
    const rect = card.getBoundingClientRect()
    const startX = event.clientX, startY = event.clientY
    const o = { x: el.x, y: el.y, width: el.width, height, size: el.size || 5, rotation: el.rotation || 0, posX: el.posX ?? 50, posY: el.posY ?? 50 }
    const cx = rect.left + ((o.x + o.width / 2) / 100) * rect.width
    const cy = rect.top + ((o.y + o.height / 2) / 100) * rect.height
    const startAngle = Math.atan2(startY - cy, startX - cx) * 180 / Math.PI

    function move(ev) {
      const dx = ((ev.clientX - startX) / rect.width) * 100
      const dy = ((ev.clientY - startY) / rect.height) * 100
      if (mode === 'crop') {
        onChange?.(el.id, { posX: clamp(o.posX - dx * 2, 0, 100), posY: clamp(o.posY - dy * 2, 0, 100) })
        return
      }
      if (mode === 'rotate') {
        const angle = Math.atan2(ev.clientY - cy, ev.clientX - cx) * 180 / Math.PI
        let rotation = o.rotation + angle - startAngle
        if (ev.shiftKey) rotation = Math.round(rotation / 15) * 15
        onChange?.(el.id, { rotation: Math.round(rotation * 10) / 10 })
        return
      }
      if (mode === 'move') {
        let x = o.x + dx, y = o.y + dy
        const guides = []
        // سناب للمنتصف والحواف
        const snapX = [[0, 'edge'], [50 - o.width / 2, 'center'], [100 - o.width, 'edge']]
        const snapY = [[0, 'edge'], [50 - o.height / 2, 'center'], [100 - o.height, 'edge']]
        for (const [target] of snapX) if (Math.abs(x - target) < 1.2) { x = target; guides.push({ axis: 'x', at: target === 0 ? 0 : target + o.width / 2 }) }
        for (const [target] of snapY) if (Math.abs(y - target) < 1.2) { y = target; guides.push({ axis: 'y', at: target === 0 ? 0 : target + o.height / 2 }) }
        onGuide?.(guides)
        onChange?.(el.id, { x: clamp(x, -30, 100), y: clamp(y, -30, 100) })
        return
      }
      // resize من أي مقبض
      const keepRatio = !ev.altKey && !el.freeResize
      const ratio = o.width / o.height
      let { x, y, width, height: h } = o
      if (mode.includes('e')) width = o.width + dx
      if (mode.includes('w')) { width = o.width - dx; x = o.x + dx }
      if (mode.includes('s')) h = o.height + dy
      if (mode.includes('n')) { h = o.height - dy; y = o.y + dy }
      if (keepRatio && mode.length === 2) {
        // زاوية: النسبة ثابتة، والعنصر نفسه بيكبر من بره
        if (Math.abs(dx) > Math.abs(dy)) h = width / ratio; else width = h * ratio
        if (mode.includes('w')) x = o.x + o.width - width
        if (mode.includes('n')) y = o.y + o.height - h
      }
      width = clamp(width, 2, 120); h = clamp(h, 2, 120)
      const patch = { x, y, width, height: h }
      if (el.type === 'text') patch.size = clamp(o.size * (width / o.width), 0.8, 30)
      onChange?.(el.id, patch)
    }
    function up() {
      onGuide?.([])
      window.removeEventListener('pointermove', move)
      window.removeEventListener('pointerup', up)
    }
    window.addEventListener('pointermove', move)
    window.addEventListener('pointerup', up)
  }

  return (
    <div
      className={'card-face__design-element' + (editable ? ' is-editable' : '') + (selected ? ' is-selected' : '') + (cropping ? ' is-cropping' : '')}
      style={style}
      onPointerDown={(e) => startDrag(e, cropping && el.type === 'image' ? 'crop' : 'move')}
      onDoubleClick={(e) => { if (editable && el.type === 'image') { e.stopPropagation(); setCropping(!cropping) } }}
    >
      {el.type === 'image' ? (imageFailed ? (
        <span className="card-face__design-text">الصورة دي ما اتحملتش، احذفها وارفعها تاني</span>
      ) : (
        <img src={el.src} alt="" draggable={false} onError={() => setImageFailed(true)} style={{
          width: '100%', height: '100%', display: 'block',
          objectFit: el.fit || 'cover',
          objectPosition: `${el.posX ?? 50}% ${el.posY ?? 50}%`,
          borderRadius: (el.radius || 0) + 'cqw',
          transform: `scale(${el.zoom || 1})`,
        }} />
      )) : (
        <span className="card-face__design-text">{el.text}</span>
      )}
      {editable && selected && !cropping && (
        <>
          <span className="card-face__rotate-handle" title="اسحب للتدوير" onPointerDown={(e) => startDrag(e, 'rotate')} />
          {HANDLES.map((h) => (
            <span key={h} className={`card-face__handle card-face__handle--${h}`} onPointerDown={(e) => startDrag(e, h)} />
          ))}
        </>
      )}
      {editable && selected && cropping && <span className="card-face__crop-label">وضع القص: اسحب الصورة، ودوس مرتين للخروج</span>}
    </div>
  )
}


// بيانات الطالب بتتولد تلقائياً وتتحط في أماكنها المرسومة على التصميم
function fieldStyle(field) {
  return { left: field.x + '%', top: field.y + '%', width: field.width + '%', height: field.height + '%' }
}

// الخط بيتصغر بقياس فعلي لعرض النص (canvas measureText) لحد ما يدخل
// كبسولة الحقل بالكامل بهامش داخلي مريح، من غير قص ومن غير خروج بره.
// القياس بوحدات cqw النسبية بس، من غير الاعتماد على عرض العنصر في الشاشة:
// منطقة الطباعة مخفية (display:none) لحد لحظة الطباعة، فأي قياس بالبكسل
// وقت تركيبها بيرجع صفر وبيسيب الخط بالحجم الكامل فيتاكل الاسم في الـPDF.
const measureCanvas = typeof document !== 'undefined' ? document.createElement('canvas') : null
function measuredFitCqw(text, base, fieldWidthPct) {
  if (!measureCanvas) return base
  const ctx = measureCanvas.getContext('2d')
  ctx.font = '800 100px Cairo, sans-serif'
  const widthAt100 = ctx.measureText(String(text)).width
  if (!widthAt100) return base
  // عرض الحقل نفسه بالـcqw (1cqw = 1% من عرض الكارنيه)، بهامش أمان داخلي
  const availCqw = fieldWidthPct * 0.9
  const fit = (availCqw * 100) / widthAt100
  return Math.max(0.5, Math.floor(Math.min(base, fit) * 100) / 100)
}

function FitField({ field, value, offset = null, selected = false, onSelect = null, onMove = null }) {
  // إعادة القياس مرة بعد تحميل خط Cairo لو القياس الأول حصل قبله
  const [fontTick, setFontTick] = useState(0)
  useEffect(() => {
    let cancelled = false
    document.fonts?.load('800 20px Cairo').then(() => { if (!cancelled) setFontTick((t) => t + 1) }).catch(() => {})
    return () => { cancelled = true }
  }, [])
  // الحجم محسوب تزامنياً مع كل رندر، فالمعاينة والطباعة بياخدوا نفس القيمة
  // بالظبط حتى لو عنصر الطباعة لسه مخفي وقت تركيبه
  const size = useMemo(
    () => measuredFitCqw(value, field.size, field.width),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [value, field.size, field.width, fontTick],
  )
  function startDrag(event) {
    if (!onMove) return
    event.preventDefault(); event.stopPropagation()
    onSelect?.()
    const card = event.currentTarget.closest('.card-face')
    const rect = card.getBoundingClientRect()
    const startX = event.clientX, startY = event.clientY
    const o = { dx: offset?.dx || 0, dy: offset?.dy || 0 }
    function move(ev) {
      onMove({
        dx: Math.round((o.dx + ((ev.clientX - startX) / rect.width) * 100) * 10) / 10,
        dy: Math.round((o.dy + ((ev.clientY - startY) / rect.height) * 100) * 10) / 10,
      })
    }
    function up() {
      window.removeEventListener('pointermove', move)
      window.removeEventListener('pointerup', up)
    }
    window.addEventListener('pointermove', move)
    window.addEventListener('pointerup', up)
  }
  return (
    <div className={'card-face__field' + (selected ? ' is-selected-field' : '') + (onMove ? ' is-movable' : '')}
      style={{ ...fieldStyle(field), left: field.x + (offset?.dx || 0) + '%', top: field.y + (offset?.dy || 0) + '%', fontSize: size + 'cqw' }}
      onPointerDown={startDrag} onClick={(e) => { e.stopPropagation(); onSelect?.() }}>
      <span>{value}</span>
    </div>
  )
}


// باركود Code 39 مرسوم SVG، محتواه الكود الجامعي، من غير مكتبة زيادة
const CODE39 = {
  '0': 'nnnwwnwnn', '1': 'wnnwnnnnw', '2': 'nnwwnnnnw', '3': 'wnwwnnnnn', '4': 'nnnwwnnnw',
  '5': 'wnnwwnnnn', '6': 'nnwwwnnnn', '7': 'nnnwnnwnw', '8': 'wnnwnnwnn', '9': 'nnwwnnwnn',
  '*': 'nwnnwnwnn',
}
function Barcode({ value }) {
  const text = '*' + String(value).replace(/[^0-9]/g, '') + '*'
  const bars = []
  let x = 0
  for (const ch of text) {
    const pattern = CODE39[ch]
    if (!pattern) continue
    ;[...pattern].forEach((w, i) => {
      const width = w === 'w' ? 3 : 1
      if (i % 2 === 0) bars.push(<rect key={bars.length} x={x} y={0} width={width} height={40} fill="#111" />)
      x += width
    })
    x += 1
  }
  return (
    <svg viewBox={`0 0 ${x} 40`} preserveAspectRatio="none" style={{ width: '100%', height: '100%', display: 'block' }} aria-label={'باركود ' + value}>
      {bars}
    </svg>
  )
}

function StudentOverlay({ side, student, fieldLayout = null, fieldText = null, selectedField = null, onSelectField = null, onMoveField = null }) {
  if (!student) return null
  const code = String(student.university_id ?? student.code ?? '').trim()
  if (side === 'back') {
    if (!code) return null
    return (
      <div className="card-face__qr" style={fieldStyle(FIELDS.qr)}>
        <QRCodeSVG value={code} marginSize={1} style={{ width: '100%', height: '100%', display: 'block' }} />
      </div>
    )
  }
  const yearLabel = YEAR_NAMES[student.year] ? 'الفرقة ' + YEAR_NAMES[student.year] : String(student.year ?? '')
  const rows = [
    ['name', student.name],
    ['year', yearLabel],
    ['major', student.major],
    ['code', code],
  ]
  return (
    <>
      <div className="card-face__photo" style={fieldStyle(FIELDS.photo)}>
        {/* photo_url بس: الـ API بيرجعها null للي مالوش صورة، وطلب /photo وقتها 404 مضمون */}
        <StudentPhoto fill photoUrl={student.photo_url ?? null} name={student.name} />
      </div>
      {code && (
        <div className="card-face__barcode" style={fieldStyle(FIELDS.barcode)}>
          <Barcode value={code} />
        </div>
      )}
      {rows.map(([key, value]) => {
        const shown = fieldText?.[student.university_id ?? student.code]?.[key] ?? fieldText?.[student.id]?.[key] ?? value
        return shown ? (
          <FitField key={key} field={FIELDS[key]} value={shown} offset={fieldLayout?.[key]}
            selected={selectedField === key}
            onSelect={onSelectField ? () => onSelectField(key) : null}
            onMove={onMoveField ? (off) => onMoveField(key, off) : null} />
        ) : null
      })}
    </>
  )
}

// وش الكارنيه: خلفية التصميم + بيانات الطالب التلقائية + عناصر المحرر: خلفية تملأ الكارنيه بالظبط + عناصر المحرر، من غير بيانات طالب
export default function CardFace({ side = 'front', background = null, elements = [], editable = false, selectedId = null, onSelectElement, onChangeElement, cornerRadius = DEFAULT_CORNER_RADIUS, student = null, fieldLayout = null, fieldText = null, selectedField = null, onSelectField = null, onMoveField = null }) {
  const [guides, setGuides] = useState([])
  const [failedBackground, setFailedBackground] = useState(null)
  const fallback = side === 'front' ? BACKGROUND_FRONT : BACKGROUND_BACK
  // لو الخلفية المحفوظة فشلت في التحميل نرجع للافتراضية بدل أيقونة صورة مكسورة
  const image = background && background !== failedBackground ? background : fallback
  const showImage = image && image !== failedBackground
  // الانحناء بالمليمتر على مقاس الكارنيه الحقيقي، ويتحول لنسبة من العرض (cqw)
  // عشان يفضل ثابت الشكل في المعاينة والتحرير والطباعة مهما كان حجم العرض
  const radiusMm = clamp(Number(cornerRadius) || 0, 0, MAX_CORNER_RADIUS)
  const radius = (radiusMm / CARD_SIZE.width) * 100 + 'cqw'
  return (
    <div className="card-face" style={{ borderRadius: radius }} onPointerDown={editable ? () => onSelectElement?.(null) : undefined}>
      {showImage && <img className="card-face__background" src={image} alt="" draggable={false} onError={() => setFailedBackground(image)} />}
      {!showImage && editable && <span className="card-face__crop-label">الخلفية ما اتحملتش، ارفع خلفية من المحرر</span>}
      <StudentOverlay side={side} student={student} fieldLayout={fieldLayout} fieldText={fieldText} selectedField={selectedField} onSelectField={onSelectField} onMoveField={onMoveField} />
      {elements.map((element) => (
        <DesignElement key={element.id} element={element} editable={editable}
          selected={editable && element.id === selectedId}
          onSelect={onSelectElement} onChange={onChangeElement} onGuide={setGuides} />
      ))}
      {editable && guides.map((g, i) => (
        <span key={i} className={`card-face__guide card-face__guide--${g.axis}`}
          style={g.axis === 'x' ? { left: g.at + '%' } : { top: g.at + '%' }} />
      ))}
    </div>
  )
}
