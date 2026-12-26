import { useRef, useState } from 'react'
import CardFace from './CardFace'
import { DEFAULT_CORNER_RADIUS, MAX_CORNER_RADIUS } from './cardTemplate.jsx'

const newId = () => Date.now().toString(36) + Math.random().toString(36).slice(2, 8)

export const FONTS = [
  { label: 'Cairo (خط المشروع)', value: "'Cairo', sans-serif" },
  { label: 'Tahoma', value: "Tahoma, sans-serif" },
  { label: 'Segoe UI', value: "'Segoe UI', sans-serif" },
  { label: 'Arial', value: "Arial, sans-serif" },
  { label: 'Traditional Arabic', value: "'Traditional Arabic', serif" },
  { label: 'Amiri / Serif', value: "Amiri, 'Times New Roman', serif" },
  { label: 'Georgia', value: "Georgia, serif" },
  { label: 'Verdana', value: "Verdana, sans-serif" },
  { label: 'Courier New', value: "'Courier New', monospace" },
]

function readImage(file, maxSide, done, onError) {
  if (!file) return
  const objectUrl = URL.createObjectURL(file)
  const image = new Image()
  image.onload = () => {
    // تصغير وضغط قبل الحفظ عشان localStorage ما يفشلش مع الصور الكبيرة
    let side = maxSide
    let src = ''
    for (let attempt = 0; attempt < 4; attempt++) {
      const scale = Math.min(1, side / Math.max(image.width, image.height))
      const canvas = document.createElement('canvas')
      canvas.width = Math.max(1, Math.round(image.width * scale))
      canvas.height = Math.max(1, Math.round(image.height * scale))
      canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height)
      // PNG الشفاف يفضل PNG في أول محاولة، ولو الحجم كبير نتحول JPEG مضغوط
      src = attempt === 0 && file.type === 'image/png'
        ? canvas.toDataURL('image/png')
        : canvas.toDataURL('image/jpeg', 0.85)
      if (src.length < 1400000) break
      side = Math.round(side * 0.7)
    }
    URL.revokeObjectURL(objectUrl)
    done(src, image.width, image.height)
  }
  image.onerror = () => { URL.revokeObjectURL(objectUrl); onError?.() }
  image.src = objectUrl
}

export default function CardEditor({ side, background, elements, selectedId, onSelect, onChange, onBackgroundChange, onUndo, onRedo, canUndo, canRedo, cornerRadius = DEFAULT_CORNER_RADIUS, onCornerRadiusChange, student = null, fieldLayout = null, fieldText = null, selectedField = null, onSelectField = null, onMoveField = null }) {
  const [draftText, setDraftText] = useState('')
  const [uploadError, setUploadError] = useState('')
  const failUpload = () => setUploadError('الصورة دي ما اتحملتش، جرب صورة تانية بصيغة PNG أو JPG.')
  const okUpload = () => setUploadError('')
  const imageRef = useRef(null)
  const backgroundRef = useRef(null)
  const selected = elements.find((e) => e.id === selectedId) ?? null
  const sideLabel = side === 'front' ? 'الأمامي' : 'الخلفي'

  const updateSelected = (patch) => selected && onChange(elements.map((e) => (e.id === selected.id ? { ...e, ...patch } : e)))
  const changeElement = (id, patch) => onChange(elements.map((e) => (e.id === id ? { ...e, ...patch } : e)))

  function addText() {
    const text = draftText.trim()
    if (!text) return
    const element = { id: newId(), type: 'text', text, x: 27, y: 42, width: 46, height: 16, size: 5, color: '#111111', bold: true, italic: false, align: 'center', font: FONTS[0].value, lineHeight: 1.2, letterSpacing: 0, rotation: 0, opacity: 1 }
    onChange([...elements, element]); onSelect(element.id); setDraftText('')
  }

  function addImage(file) {
    readImage(file, 1400, (src, w, h) => {
      const ratio = w / h
      const width = 30
      const height = Math.min(80, width / ratio * (88.9 / 50.8))
      const element = { id: newId(), type: 'image', src, x: 35, y: 25, width, height, fit: 'cover', posX: 50, posY: 50, zoom: 1, radius: 0, rotation: 0, opacity: 1, freeResize: false }
      okUpload()
      onChange([...elements, element]); onSelect(element.id)
    }, failUpload)
  }

  function moveLayer(dir) {
    if (!selected) return
    const i = elements.findIndex((e) => e.id === selected.id)
    const t = i + dir
    if (t < 0 || t >= elements.length) return
    const next = [...elements]; [next[i], next[t]] = [next[t], next[i]]; onChange(next)
  }

  const slider = (label, value, min, max, step, patch) => (
    <label>{label}
      <input type="range" min={min} max={max} step={step} value={value}
        onChange={(e) => updateSelected({ [patch]: Number(e.target.value) })} />
    </label>
  )

  return (
    <div className="card-editor">
      <div className="card-editor__canvas">
        <CardFace side={side} background={background} elements={elements} editable cornerRadius={cornerRadius}
          selectedId={selectedId} onSelectElement={onSelect} onChangeElement={changeElement} student={student}
          fieldLayout={fieldLayout} fieldText={fieldText} selectedField={side === 'front' ? selectedField : null} onSelectField={onSelectField} onMoveField={side === 'front' ? onMoveField : null} />
      </div>

      <div className="card-editor__tools">
        {uploadError && <p className="card-editor__hint" role="alert">{uploadError}</p>}
        <div className="card-editor__row">
          <button type="button" className="card-editor__button" onClick={() => backgroundRef.current?.click()}>رفع خلفية {sideLabel}</button>
          {background && <button type="button" className="card-editor__button" onClick={() => onBackgroundChange(null)}>رجوع للخلفية الافتراضية</button>}
          <button type="button" className="card-editor__button" onClick={onUndo} disabled={!canUndo}>تراجع</button>
          <button type="button" className="card-editor__button" onClick={onRedo} disabled={!canRedo}>إعادة</button>
          <input ref={backgroundRef} type="file" accept="image/*" hidden
            onChange={(e) => { readImage(e.target.files?.[0], 1600, (src) => { okUpload(); onBackgroundChange(src) }, failUpload); e.target.value = '' }} />
        </div>

        <div className="card-editor__corner">
          <label htmlFor="card-corner-radius">انحناء زوايا الكارنيه (وش وضهر): {Number(cornerRadius).toFixed(1)} مم</label>
          <input id="card-corner-radius" type="range" min="0" max={MAX_CORNER_RADIUS} step="0.5" value={cornerRadius}
            onChange={(e) => onCornerRadiusChange?.(Number(e.target.value))} />
          <span>0 = زوايا حادة، والافتراضي {DEFAULT_CORNER_RADIUS} مم زي الكارنيه الحقيقي</span>
        </div>

        <div className="card-editor__row">
          <input className="card-editor__text-input" value={draftText}
            onChange={(e) => setDraftText(e.target.value)}
            onKeyDown={(e) => e.key === 'Enter' && addText()}
            placeholder="اكتب النص هنا" aria-label="النص الجديد" />
          <button type="button" className="card-editor__button" onClick={addText} disabled={!draftText.trim()}>إضافة نص</button>
          <button type="button" className="card-editor__button" onClick={() => imageRef.current?.click()}>رفع صورة / لوجو</button>
          <input ref={imageRef} type="file" accept="image/*" hidden
            onChange={(e) => { addImage(e.target.files?.[0]); e.target.value = '' }} />
        </div>

        {selected ? (
          <div className="card-editor__selected">
            {selected.type === 'text' && (
              <>
                <label>النص<input value={selected.text} onChange={(e) => updateSelected({ text: e.target.value })} /></label>
                <label>الخط
                  <select value={selected.font || FONTS[0].value} onChange={(e) => updateSelected({ font: e.target.value })}>
                    {FONTS.map((f) => <option key={f.value} value={f.value}>{f.label}</option>)}
                  </select>
                </label>
                <label>اللون<input type="color" value={selected.color || '#111111'} onChange={(e) => updateSelected({ color: e.target.value })} /></label>
                {slider('حجم الخط', selected.size || 5, 1, 24, 0.1, 'size')}
                {slider('تباعد الأسطر', selected.lineHeight || 1.2, 0.8, 2.4, 0.05, 'lineHeight')}
                {slider('تباعد الحروف', selected.letterSpacing || 0, -0.2, 1.5, 0.02, 'letterSpacing')}
                <label>المحاذاة
                  <select value={selected.align || 'center'} onChange={(e) => updateSelected({ align: e.target.value })}>
                    <option value="right">يمين</option><option value="center">وسط</option><option value="left">شمال</option>
                  </select>
                </label>
                <label className="card-editor__check"><input type="checkbox" checked={Boolean(selected.bold)} onChange={(e) => updateSelected({ bold: e.target.checked })} />عريض</label>
                <label className="card-editor__check"><input type="checkbox" checked={Boolean(selected.italic)} onChange={(e) => updateSelected({ italic: e.target.checked })} />مائل</label>
              </>
            )}
            {selected.type === 'image' && (
              <>
                <label>ملاءمة الصورة
                  <select value={selected.fit || 'cover'} onChange={(e) => updateSelected({ fit: e.target.value })}>
                    <option value="cover">قص وملء الإطار</option>
                    <option value="contain">الصورة كاملة</option>
                    <option value="fill">تمديد لملء الإطار</option>
                  </select>
                </label>
                {slider('زوم القص', selected.zoom || 1, 1, 3, 0.02, 'zoom')}
                {slider('تحريك القص أفقي', selected.posX ?? 50, 0, 100, 1, 'posX')}
                {slider('تحريك القص رأسي', selected.posY ?? 50, 0, 100, 1, 'posY')}
                {slider('استدارة الحواف', selected.radius || 0, 0, 12, 0.5, 'radius')}
                <label className="card-editor__check"><input type="checkbox" checked={Boolean(selected.freeResize)} onChange={(e) => updateSelected({ freeResize: e.target.checked })} />تصغير حر من غير نسبة</label>
                <p className="card-editor__hint">دوس مرتين على الصورة لوضع القص واسحبها جوه الإطار.</p>
              </>
            )}
            {slider('العرض', selected.width, 2, 110, 0.5, 'width')}
            {slider('الطول', selected.height || 16, 2, 110, 0.5, 'height')}
            {slider('التدوير', selected.rotation || 0, -180, 180, 1, 'rotation')}
            {slider('الشفافية', selected.opacity ?? 1, 0.1, 1, 0.05, 'opacity')}
            <div className="card-editor__row">
              <button type="button" className="card-editor__button" onClick={() => moveLayer(1)}>قدام</button>
              <button type="button" className="card-editor__button" onClick={() => moveLayer(-1)}>ورا</button>
              <button type="button" className="card-editor__button" onClick={() => { const copy = { ...selected, id: newId(), x: Math.min(90, selected.x + 3), y: Math.min(90, selected.y + 3) }; onChange([...elements, copy]); onSelect(copy.id) }}>تكرار</button>
              <button type="button" className="card-editor__button card-editor__button--danger" onClick={() => { onChange(elements.filter((e) => e.id !== selected.id)); onSelect(null) }}>حذف العنصر</button>
            </div>
          </div>
        ) : (
          <p className="card-editor__hint">دوس على أي عنصر لتحديده، اسحبه لتحريكه، واسحب مقابض الزوايا والجوانب للتصغير والتكبير، والمقبض اللي فوق للتدوير. Alt أثناء التصغير يلغي ثبات النسبة.</p>
        )}
      </div>
    </div>
  )
}
