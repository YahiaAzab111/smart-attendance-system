import { useState } from 'react'
import PageTitle from '../../Components/PageTitle'
import FileDrop from '../../Components/FileDrop'
import ImportReport from '../../Components/ImportReport'
import StatBox from '../../Components/StatBox'
import { useStudents } from '../../Context/useStudents'
import { downloadTemplate } from '../../Services/setupService'
import { useToast } from '../../Components/Toast'

export default function StepStudents({ onBack, onDone }) {
  const toast = useToast()
  const { students, importStudents } = useStudents()
  const [file, setFile] = useState(null)
  const [result, setResult] = useState(null)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [savedNotice, setSavedNotice] = useState('')

  async function check(f) {
    setFile(f)
    setResult(null)
    setError('')
    setSavedNotice('')
    setSaving(true)
    try {
      const res = await importStudents(f, true)
      setResult(res)
    } catch (err) {
      if (err?.payload && Array.isArray(err.payload.errors)) {
        setResult(err.payload)
      } else {
        setError(err?.message || 'حصلت مشكلة أثناء فحص ملف الطلاب.')
      }
    } finally {
      setSaving(false)
    }
  }

  const hasValidFile = Boolean(file && result && !result.has_errors && (result.errors?.length ?? 0) === 0)
  const canFinish = !saving && (hasValidFile || students.length > 0)

  async function handleSaveOnly() {
    if (!hasValidFile || saving) return
    setSaving(true)
    setError('')
    try {
      const res = await importStudents(file, false)
      setSavedNotice('')
      toast.success(res?.message || 'تم استيراد الطلاب وتوزيعهم على المواد بنجاح.')
      setFile(null)
      setResult(null)
    } catch (err) {
      if (err?.payload && Array.isArray(err.payload.errors)) {
        setResult(err.payload)
      } else {
        setError(err?.message || 'حصلت مشكلة أثناء استيراد الطلاب.')
      }
    } finally {
      setSaving(false)
    }
  }

  async function handleFinish() {
    if (saving) return
    if (hasValidFile) {
      setSaving(true)
      setError('')
      try {
        await importStudents(file, false)
        onDone()
      } catch (err) {
        if (err?.payload && Array.isArray(err.payload.errors)) {
          setResult(err.payload)
        } else {
          setError(err?.message || 'حصلت مشكلة أثناء استيراد الطلاب.')
        }
      } finally {
        setSaving(false)
      }
      return
    }
    if (students.length > 0) {
      onDone()
    }
  }

  return (
    <>
      <PageTitle title="ارفع طلابك" subtitle="الخطوة 3 من 3: شيت الطلاب (Excel أو CSV)" />
      <div className="dyn4-net-note" role="note">
        <span className="dyn4-net-ico"><i className="bi bi-wifi" aria-hidden="true" /></span>
        <div>
          <strong>النت مطلوب مرة واحدة بس هنا</strong>
          <p>البرنامج كله بيشتغل أوفلاين، بس خطوة رفع الشيت وتنزيل صور الطلاب محتاجة نت وقت الرفع، وبعدها كل حاجة تشتغل من غير نت. ولو الصور جاية من فورم جوجل، افتح مجلد صور الفورم على Google Drive الأول واعمل مشاركة للمجلد: «أي شخص لديه الرابط» بصلاحية عارض، عشان البرنامج يقدر ينزل الصور، وبعد الرفع تقدر تقفل المشاركة تاني.</p>
        </div>
      </div>

      {savedNotice && (
        <div className="alert alert-success">
          <i className="bi bi-check-circle-fill ms-2" />
          {savedNotice}
        </div>
      )}

      {!savedNotice && students.length > 0 && (
        <div className="alert alert-info">
          <i className="bi bi-check-circle-fill ms-2" />
          فيه {students.length} طالب مسجلين في السيستم بالفعل. تقدر تبدأ استخدام البرنامج مباشرة أو ترفع شيت إضافي.
        </div>
      )}

      <FileDrop
        title="اسحب شيت الطلاب (Excel أو CSV) هنا أو اختار ملف"
        hint="الأعمدة المطلوبة: الاسم · الكود الجامعي · الفرقة · التخصص · المادة (اختياري) · الإيميل (اختياري)"
        accept=".xlsx,.csv"
        onFile={check}
        onTemplate={() => downloadTemplate('students')}
      />

      {error && <div className="alert alert-danger mt-2 mb-0">{error}</div>}

      <ImportReport
        fileName={file?.name}
        errors={result?.errors}
        warnings={result?.warnings}
        summary={
          result &&
          !result.has_errors && (
            <>
              <div className="alert alert-success mt-2">
                <i className="bi bi-check-circle-fill ms-2" />
                تمام! ملف الطلاب سليم وجاهز للاستيراد.
              </div>
              <div className="row g-2 mt-1">
                <div className="col-4"><StatBox value={result.new_students ?? 0} label="هيتضاف" tone="present" /></div>
                <div className="col-4"><StatBox value={result.updated_students ?? 0} label="هيتحدّث" tone="info" /></div>
                <div className="col-4"><StatBox value={result.level_changes_count ?? 0} label="تغيير فرقة" tone="pending" /></div>
              </div>
              <div className="alert alert-info mt-2 mb-0">الطلاب بيتضافوا للمواد تلقائي حسب الفرقة والتخصص.</div>
              <div className="mt-2">
                <button type="button" className="btn-navy" disabled={saving} onClick={handleSaveOnly}>
                  <i className="bi bi-check-lg ms-1" /> {saving ? 'جاري الاستيراد...' : 'تأكيد وإضافة الطلاب'}
                </button>
              </div>
            </>
          )
        }
      />

      <div className="d-flex flex-wrap gap-2 justify-content-between align-items-center mt-4">
        <button type="button" className="btn-navy" disabled={!canFinish} onClick={handleFinish}>
          <i className="bi bi-check-lg ms-1" /> {saving ? 'جاري الاستيراد...' : 'ابدأ استخدام البرنامج'}
        </button>
        <div className="d-flex gap-3 align-items-center">
          <button type="button" className="btn btn-link" disabled={saving} onClick={onDone}>
            هرفعهم بعدين
          </button>
          <button type="button" className="btn-outline-navy" disabled={saving} onClick={onBack}>
            رجوع
          </button>
        </div>
      </div>
    </>
  )
}
