import { useState } from 'react'
import PageTitle from '../../Components/PageTitle'
import ConfirmDialog from '../../Components/common/ConfirmDialog/ConfirmDialog'
import FileDrop from '../../Components/FileDrop'
import ImportReport from '../../Components/ImportReport'
import { useSchedule } from '../../Context/useSchedule'
import { useTerms } from '../../Context/useTerms'
import { defaultTerm, termDates, termNameFromSemester } from '../../Utils/terms'
import { downloadTemplate } from '../../Services/setupService'
import { useToast } from '../../Components/Toast'

export default function StepSchedule({ onBack, onNext }) {
  const toast = useToast()
  const { currentTerm, addTerm, updateTerm } = useTerms()
  const { data, importSchedule, clearSchedule } = useSchedule()
  const base = currentTerm ?? defaultTerm()

  const [year, setYear] = useState(base.year)
  const [semester, setSemester] = useState(base.semester)
  const [startDate, setStartDate] = useState(base.startDate)
  const [endDate, setEndDate] = useState(base.endDate)
  const [file, setFile] = useState(null)
  const [result, setResult] = useState(null)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [savedNotice, setSavedNotice] = useState('')
  const [confirming, setConfirming] = useState(false)
  const [advanceAfterConfirm, setAdvanceAfterConfirm] = useState(false)

  const existing = data.sessions.length
  const termOk = year >= 2000 && startDate && endDate && startDate < endDate

  function changeTerm(nextYear, nextSemester) {
    setYear(nextYear)
    setSemester(nextSemester)
    const d = termDates(nextYear, nextSemester)
    setStartDate(d.startDate)
    setEndDate(d.endDate)
  }

  async function ensureTermSaved() {
    const termName =
      currentTerm?.term_name && currentTerm.year === year && currentTerm.semester === semester
        ? currentTerm.term_name
        : termNameFromSemester(year, semester)

    if (currentTerm) {
      await updateTerm(currentTerm.id, { year, term_name: termName, startDate, endDate })
      return currentTerm.id
    }
    return await addTerm({ year, semester, term_name: termName, startDate, endDate })
  }

  async function check(f) {
    setFile(f)
    setResult(null)
    setError('')
    setSavedNotice('')
    setSaving(true)
    try {
      const res = await importSchedule(f, true)
      setResult(res)
    } catch (err) {
      if (err?.payload && Array.isArray(err.payload.errors)) {
        setResult(err.payload)
      } else {
        setError(err?.message || 'حصلت مشكلة أثناء فحص ملف الجدول.')
      }
    } finally {
      setSaving(false)
    }
  }

  const hasValidFile = Boolean(file && result && !result.has_errors && (result.errors?.length ?? 0) === 0)
  const canNext = termOk && !saving && (hasValidFile || existing > 0)

  async function commitSchedule({ replace = false, advance = false } = {}) {
    setSaving(true)
    setError('')
    try {
      await ensureTermSaved()
      if (file && hasValidFile) {
        if (replace && existing > 0) {
          await clearSchedule()
        }
        const imported = await importSchedule(file, false)
        const count = imported?.slots_count ?? imported?.total_rows ?? result?.slots_count ?? 0
        setSavedNotice('')
        toast.success(`اتحفظ الفصل واتضاف الجدول بنجاح (${count} مواعيد).`)
        setFile(null)
        setResult(null)
      }
      if (advance) onNext()
    } catch (err) {
      if (err?.payload && Array.isArray(err.payload.errors)) {
        setResult(err.payload)
      } else {
        setError(err?.message || 'حصلت مشكلة أثناء حفظ الجدول.')
      }
    } finally {
      setSaving(false)
    }
  }

  async function handleConfirmOnly() {
    if (!termOk || !hasValidFile || saving) return
    if (existing > 0) {
      setAdvanceAfterConfirm(false)
      setConfirming(true)
      return
    }
    await commitSchedule({ replace: false, advance: false })
  }

  async function handleNext() {
    if (!termOk || saving) return
    if (!file && existing > 0) {
      setSaving(true)
      setError('')
      try {
        await ensureTermSaved()
        onNext()
      } catch (err) {
        setError(err?.message || 'حصلت مشكلة أثناء حفظ بيانات الفصل.')
      } finally {
        setSaving(false)
      }
      return
    }
    if (existing > 0 && hasValidFile) {
      setAdvanceAfterConfirm(true)
      setConfirming(true)
      return
    }
    await commitSchedule({ replace: false, advance: true })
  }

  async function skipForNow() {
    if (!termOk || saving) return
    setSaving(true)
    setError('')
    try {
      await ensureTermSaved()
      onNext()
    } catch (err) {
      setError(err?.message || 'حصلت مشكلة أثناء حفظ الفصل.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <>
      <PageTitle title="ارفع جدولك" subtitle="الخطوة 2 من 3: بيانات الفصل الدراسي وجدول المحاضرات" />

      <div className="fw-bold mb-2">الترم</div>
      <div className="row g-3 mb-3">
        <div className="col-6 col-md-3">
          <label className="form-label">السنة</label>
          <input
            type="number"
            className="form-control"
            value={year}
            onChange={(e) => changeTerm(Number(e.target.value), semester)}
          />
        </div>
        <div className="col-6 col-md-3">
          <label className="form-label">الفصل</label>
          <select className="form-select" value={semester} onChange={(e) => changeTerm(year, e.target.value)}>
            <option value="first">الأول</option>
            <option value="second">الثاني</option>
          </select>
        </div>
        <div className="col-6 col-md-3">
          <label className="form-label">بداية الترم</label>
          <input type="date" className="form-control" value={startDate} onChange={(e) => setStartDate(e.target.value)} />
        </div>
        <div className="col-6 col-md-3">
          <label className="form-label">نهاية الترم</label>
          <input type="date" className="form-control" value={endDate} onChange={(e) => setEndDate(e.target.value)} />
        </div>
      </div>

      {!termOk && (
        <div className="alert alert-danger mb-3">
          اتأكد إن السنة صحيحة وإن تاريخ نهاية الترم بعد تاريخ البداية.
        </div>
      )}

      {savedNotice && (
        <div className="alert alert-success">
          <i className="bi bi-check-circle-fill ms-2" />
          {savedNotice}
        </div>
      )}

      {!savedNotice && existing > 0 && (
        <div className="alert alert-info">
          <i className="bi bi-check-circle-fill ms-2" />
          جدول الفصل محفوظ بالفعل ({existing} موعد). تقدر تضغط "التالي" للانتقال لرفع الطلاب أو ترفع ملف جديد لاستبداله.
        </div>
      )}

      <FileDrop
        title="اسحب ملف الجدول (Excel أو CSV) هنا أو اختار ملف"
        hint="الأعمدة المطلوبة: المادة · كود المادة · النوع (محاضرة/سكشن/معمل) · الفرقة · التخصص · اليوم · من · إلى · القاعة"
        accept=".xlsx,.csv"
        onFile={check}
        onTemplate={() => downloadTemplate('schedule')}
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
              <div className="alert alert-success mt-2 mb-0">
                <i className="bi bi-check-circle-fill ms-2" />
                تمام! ملف الجدول سليم وصالح للاستيراد ({result.slots_count ?? result.total_rows ?? 0} مواعيد).
              </div>
              <div className="mt-2 d-flex gap-2 flex-wrap">
                <button type="button" className="btn-navy" disabled={!termOk || saving} onClick={handleConfirmOnly}>
                  <i className="bi bi-check-lg ms-1" />
                  {saving ? 'جاري الحفظ...' : 'تأكيد وحفظ الجدول'}
                </button>
              </div>
              {existing > 0 && (
                <div className="alert alert-warning mt-2 mb-0">
                  الملف ده هيستبدل جدول الفصل الحالي ({existing} موعد).
                </div>
              )}
            </>
          )
        }
      />

      <div className="d-flex flex-wrap gap-2 justify-content-between align-items-center mt-4">
        <button type="button" className="btn-navy" disabled={!canNext} onClick={handleNext}>
          {saving ? 'جاري الحفظ...' : hasValidFile ? 'حفظ والانتقال للطلاب' : 'التالي'}{' '}
          <i className="bi bi-chevron-left" />
        </button>
        <div className="d-flex gap-3 align-items-center">
          <button type="button" className="btn btn-link" disabled={!termOk || saving} onClick={skipForNow}>
            هضيف الجدول بعدين
          </button>
          <button type="button" className="btn-outline-navy" disabled={saving} onClick={onBack}>
            رجوع
          </button>
        </div>
      </div>

      <ConfirmDialog
        open={confirming}
        title="استبدال جدول الفصل"
        message={`جدول الفصل الحالي (${existing} موعد) هيتشال ويتحط مكانه اللي في الملف. متأكد؟`}
        confirmLabel="استبدال"
        onConfirm={() => {
          setConfirming(false)
          commitSchedule({ replace: true, advance: advanceAfterConfirm })
        }}
        onCancel={() => setConfirming(false)}
      />
    </>
  )
}
