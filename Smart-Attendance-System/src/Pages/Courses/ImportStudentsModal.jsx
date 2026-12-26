import { useState } from 'react'
import Button from '../../Components/common/Button/Button'
import Modal from '../../Components/common/Modal/Modal'
import FileDrop from './FileDrop'
import { downloadTemplate } from '../../Services/setupService'

function Summary({ label, value, tone }) {
  return (
    <div className={`subjects-page__summary subjects-page__summary--${tone}`}>
      <span>{label}</span>
      <strong>{value}</strong>
    </div>
  )
}

export default function ImportStudentsModal({ courseName, onCheck, onImport, onClose }) {
  const [file, setFile] = useState(null)
  const [result, setResult] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  function handleFile(picked) {
    setFile(picked)
    setResult(null)
    setError('')
  }

  async function handleCheck() {
    if (!file || busy) return
    setBusy(true)
    setError('')
    try {
      const res = await onCheck(file)
      setResult(res)
    } catch (err) {
      if (err?.payload && Array.isArray(err.payload.errors)) {
        setResult(err.payload)
      } else {
        setError(err?.message || 'مقدرناش نفحص الملف.')
      }
    } finally {
      setBusy(false)
    }
  }

  async function handleImport() {
    if (!file || busy) return
    setBusy(true)
    setError('')
    try {
      await onImport(file)
    } catch (err) {
      setError(err?.message || 'تعذر تنفيذ الاستيراد.')
    } finally {
      setBusy(false)
    }
  }

  const canImport = Boolean(result && !result.has_errors && (result.errors?.length ?? 0) === 0 && !busy)

  return (
    <Modal
      open
      size="large"
      title="استيراد شيت الطلاب"
      onClose={onClose}
      footer={
        <>
          {result?.errors?.length > 0 && (
            <p className="subjects-page__modal-hint">الاستيراد كله أو لا شيء: صلّح الأخطاء وارفع الملف تاني.</p>
          )}
          <Button variant="outline" onClick={onClose}>إلغاء</Button>
          <Button disabled={!canImport} onClick={handleImport}>
            <i className="bi bi-upload" aria-hidden="true" />{busy ? 'جاري الاستيراد...' : 'نفّذ الاستيراد'}
          </Button>
        </>
      }
    >
      <p>الطلاب هيتضافوا لمادة <strong>{courseName}</strong>.</p>

      <p className="td-note">البرنامج كله بيشتغل أوفلاين، بس خطوة رفع الشيت وتنزيل صور الطلاب محتاجة نت مرة واحدة وقت الرفع، وبعدها كل حاجة تشتغل من غير نت. ولو الصور جاية من فورم جوجل، افتح مجلد صور الفورم على Google Drive الأول واعمل مشاركة للمجلد: «أي شخص لديه الرابط» بصلاحية عارض، عشان البرنامج يقدر ينزل الصور، وبعد الرفع تقدر تقفل المشاركة تاني.</p>
      <FileDrop file={file} onFile={handleFile} onTemplate={() => downloadTemplate('students')} />

      <Button disabled={!file || busy} onClick={handleCheck}>
        <i className="bi bi-check-lg" aria-hidden="true" />{busy ? 'جاري الفحص...' : 'تحقّق بس'}
      </Button>

      {error && <div className="alert alert-danger mt-2 mb-0">{error}</div>}

      {result && (
        <div className="subjects-page__result" aria-live="polite">
          <div className="subjects-page__summaries">
            <Summary label="هيتضاف" value={result.new_students ?? 0} tone="added" />
            <Summary label="هيتحدّث" value={result.updated_students ?? 0} tone="updated" />
            <Summary label="إجمالي" value={result.total_rows ?? 0} tone="skipped" />
          </div>
          {result.warnings?.length > 0 && (
            <div className="alert alert-warning">
              <strong>تنبيهات (مش بتمنع الاستيراد):</strong>
              <ul className="mb-0">{result.warnings.map((w, idx) => <li key={idx}>{w}</li>)}</ul>
            </div>
          )}
          {result.errors?.length > 0 && (
            <div className="alert alert-danger">
              <strong>أخطاء لازم تتصلّح قبل الاستيراد ({result.errors.length}):</strong>
              <ul className="mb-0">{result.errors.map((err, idx) => <li key={idx}>{err}</li>)}</ul>
            </div>
          )}
        </div>
      )}
    </Modal>
  )
}
