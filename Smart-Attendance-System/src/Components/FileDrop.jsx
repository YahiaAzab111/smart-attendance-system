import { useRef, useState } from 'react'

export default function FileDrop({ title, hint, accept = '.xlsx,.csv', onFile, onTemplate }) {
  const input = useRef(null)
  const [over, setOver] = useState(false)
  const [templateMsg, setTemplateMsg] = useState('')
  const [templateErr, setTemplateErr] = useState('')

  async function handleTemplate() {
    if (!onTemplate) return
    setTemplateMsg('')
    setTemplateErr('')
    try {
      const savedName = await onTemplate()
      setTemplateMsg(`تم تجهيز القالب (${savedName || 'template.xlsx'}) — افتحه في Excel واملأ بياناتك ثم ارفعه هنا.`)
    } catch (err) {
      setTemplateErr(err?.message || 'تعذر تحميل ملف القالب.')
    }
  }

  return (
    <>
      <div
        className={'file-drop' + (over ? ' over' : '')}
        onDragOver={(e) => { e.preventDefault(); setOver(true) }}
        onDragLeave={() => setOver(false)}
        onDrop={(e) => {
          e.preventDefault()
          setOver(false)
          if (e.dataTransfer.files[0]) onFile(e.dataTransfer.files[0])
        }}
      >
        <i className="bi bi-cloud-arrow-up file-drop-icon" />
        <div className="fw-bold mb-2">{title}</div>
        <button type="button" className="btn-navy" onClick={() => input.current.click()}>
          <i className="bi bi-folder2-open ms-1" /> اختيار ملف
        </button>
        {hint && <div className="form-text mt-2">{hint}</div>}
        <input
          ref={input}
          type="file"
          accept={accept}
          hidden
          onChange={(e) => {
            if (e.target.files[0]) onFile(e.target.files[0])
            e.target.value = ''
          }}
        />
        {onTemplate && (
          <div className="mt-2">
            <button type="button" className="btn btn-link" onClick={handleTemplate}>
              <i className="bi bi-download ms-1" /> تحميل ملف القالب الجاهز (.xlsx) عشان تعبّي فيه البيانات
            </button>
          </div>
        )}
      </div>
      {templateMsg && <div className="alert alert-info mt-2 mb-0">{templateMsg}</div>}
      {templateErr && <div className="alert alert-danger mt-2 mb-0">{templateErr}</div>}
    </>
  )
}
