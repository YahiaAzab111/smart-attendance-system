import { useState } from 'react'
import Button from '../../Components/common/Button/Button'
import Modal from '../../Components/common/Modal/Modal'
import { downloadTemplate } from '../../Services/setupService'
import FileDrop from '../Courses/FileDrop'
import '../Courses/Courses.css'
import './TermDetails.css'

// مودالات رفع الشيتات المشتركة: بتتستخدم من صفحة الإعدادات ومن تفاصيل الترم
// بنفس منطق المعاينة (dry-run) والتأكيد، من غير أي منطق باك إند جديد.

function useSheetImport(onImport) {
  const [file, setFile] = useState(null)
  const [preview, setPreview] = useState(null)
  const [errors, setErrors] = useState([])
  const [busy, setBusy] = useState(false)

  function reset() {
    setFile(null)
    setPreview(null)
    setErrors([])
  }

  async function handleFile(picked) {
    setFile(picked)
    setPreview(null)
    setErrors([])
    if (!picked) return
    setBusy(true)
    try {
      const res = await onImport(picked, true)
      setPreview(res)
    } catch (err) {
      if (err?.payload && Array.isArray(err.payload.errors)) {
        setErrors(err.payload.errors)
      } else {
        setErrors([err?.message || 'تعذر قراءة الملف.'])
      }
    } finally {
      setBusy(false)
    }
  }

  return { file, preview, errors, setErrors, busy, setBusy, reset, handleFile }
}

export function ScheduleImportModal({ open, onClose, termId, onImport, onClear }) {
  const { file, preview, errors, setErrors, busy, setBusy, reset, handleFile } = useSheetImport(onImport)

  function close() {
    reset()
    onClose()
  }

  async function apply() {
    if (!file || !preview || busy) return
    setBusy(true)
    try {
      await onClear(termId)
      await onImport(file, false)
      close()
    } catch (err) {
      setErrors([err?.message || 'تعذر حفظ الجدول.'])
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal
      open={open}
      title="رفع شيت الجدول (استبدال الجدول)"
      onClose={close}
      footer={
        <>
          <Button variant="outline" onClick={close}>إلغاء</Button>
          <Button onClick={apply} disabled={!preview || errors.length > 0 || busy}>
            {busy ? 'جاري التنفيذ...' : 'استبدال الجدول'}
          </Button>
        </>
      }
    >
      <div className="td-form">
        <p className="td-note">خد بالك: الجدول الحالي هيتشال كله ويتحط مكانه الجدول اللي في الملف (.xlsx أو .csv). اتأكد إن الملف فيه كل المواعيد قبل ما تنفذ.</p>
        <FileDrop
          file={file}
          onFile={handleFile}
          onTemplate={() => downloadTemplate('schedule')}
          title="اسحب شيت الجدول (Excel أو CSV) هنا أو اختار ملف"
          hint="الأعمدة: المادة · كود المادة · النوع · الفرقة · التخصص · اليوم · من · إلى · القاعة"
        />
        {preview && !preview.has_errors && (
          <div className="td-ok" role="status">
            <i className="bi bi-check-circle-fill" aria-hidden="true" /> الملف سليم: {preview.slots_count ?? preview.total_rows ?? 0} مواعيد.
          </div>
        )}
        {errors.length > 0 && (
          <ul className="td-errors" role="alert">
            {errors.map((e, i) => <li key={i}>{e}</li>)}
          </ul>
        )}
      </div>
    </Modal>
  )
}

export function StudentsImportModal({ open, onClose, onImport }) {
  const { file, preview, errors, setErrors, busy, setBusy, reset, handleFile } = useSheetImport(onImport)

  function close() {
    reset()
    onClose()
  }

  async function apply() {
    if (!file || !preview || busy) return
    setBusy(true)
    try {
      await onImport(file, false)
      close()
    } catch (err) {
      setErrors([err?.message || 'تعذر استيراد الطلاب.'])
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal
      open={open}
      title="رفع شيت الطلاب"
      onClose={close}
      footer={
        <>
          <Button variant="outline" onClick={close}>إلغاء</Button>
          <Button onClick={apply} disabled={!preview || errors.length > 0 || busy}>
            {busy ? 'جاري الاستيراد...' : 'تنفيذ الاستيراد'}
          </Button>
        </>
      }
    >
      <div className="td-form">
        <p className="td-note">البرنامج كله بيشتغل أوفلاين، بس خطوة رفع الشيت وتنزيل صور الطلاب محتاجة نت مرة واحدة وقت الرفع، وبعدها كل حاجة تشتغل من غير نت. ولو الصور جاية من فورم جوجل، افتح مجلد صور الفورم على Google Drive الأول واعمل مشاركة للمجلد: «أي شخص لديه الرابط» بصلاحية عارض، عشان البرنامج يقدر ينزل الصور، وبعد الرفع تقدر تقفل المشاركة تاني.</p>
        <FileDrop file={file} onFile={handleFile} onTemplate={() => downloadTemplate('students')} />
        {preview && !preview.has_errors && (
          <div className="td-ok" role="status">
            <i className="bi bi-check-circle-fill" aria-hidden="true" /> جاهز: {preview.new_students ?? 0} طالب جديد · {preview.updated_students ?? 0} تحديث.
          </div>
        )}
        {errors.length > 0 && (
          <ul className="td-errors" role="alert">
            {errors.slice(0, 6).map((e, i) => <li key={i}>{e}</li>)}
          </ul>
        )}
      </div>
    </Modal>
  )
}
