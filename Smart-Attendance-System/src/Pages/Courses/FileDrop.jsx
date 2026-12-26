import { useRef, useState } from 'react'
import Button from '../../Components/common/Button/Button'

export default function FileDrop({ file, accept = '.xlsx,.csv', onFile, onTemplate, title = 'اسحب شيت الطلاب (Excel أو CSV) هنا أو اختار ملف', hint = 'الأعمدة: الاسم · الكود الجامعي · الفرقة · التخصص · الإيميل (اختياري)' }) {
  const inputRef = useRef(null)
  const [dragging, setDragging] = useState(false)
  const [error, setError] = useState('')

  function pick(picked) {
    if (!picked) return
    const lower = picked.name.toLowerCase()
    const ok = lower.endsWith('.xlsx') || lower.endsWith('.csv')
    setError(ok ? '' : 'الملف لازم يكون Excel (.xlsx) أو CSV')
    onFile(ok ? picked : null)
  }

  function handleChange(e) {
    pick(e.target.files[0])
    e.target.value = ''
  }

  function handleDragOver(e) {
    e.preventDefault()
    setDragging(true)
  }

  function handleDrop(e) {
    e.preventDefault()
    setDragging(false)
    pick(e.dataTransfer.files[0])
  }

  return (
    <>
      <div
        className={`subjects-page__drop${dragging ? ' subjects-page__drop--over' : ''}`}
        onDragOver={handleDragOver}
        onDragLeave={() => setDragging(false)}
        onDrop={handleDrop}
      >
        <i className="bi bi-cloud-arrow-up-fill subjects-page__drop-icon" aria-hidden="true" />
        <p className="subjects-page__drop-title">{title}</p>
        <Button onClick={() => inputRef.current.click()}>
          <i className="bi bi-folder2-open" aria-hidden="true" />اختيار ملف
        </Button>
        <input ref={inputRef} type="file" accept={accept} hidden onChange={handleChange} />
        <p className="subjects-page__drop-hint">{hint}</p>
        <button type="button" className="btn btn-link subjects-page__drop-template" onClick={onTemplate}>
          <i className="bi bi-download ms-1" aria-hidden="true" />تحميل القالب
        </button>
      </div>

      {error && <div className="alert alert-danger py-2" role="alert">{error}</div>}
      {file && (
        <div className="subjects-page__file">
          <span><i className="bi bi-file-earmark-text-fill ms-2" aria-hidden="true" /><bdi>{file.name}</bdi></span>
          <i className="bi bi-check-circle-fill subjects-page__file-ok" aria-hidden="true" />
        </div>
      )}
    </>
  )
}
