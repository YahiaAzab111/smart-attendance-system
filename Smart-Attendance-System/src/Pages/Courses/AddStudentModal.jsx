import { useState } from 'react'
import Button from '../../Components/common/Button/Button'
import Modal from '../../Components/common/Modal/Modal'
import SearchInput from '../../Components/common/SearchInput/SearchInput'
import Select from '../../Components/common/Select/Select'
import StudentForm from '../Students/StudentForm'
import { YEARS, majorOptionsFor } from '../Students/studentOptions'
import { toEnglishDigits } from './importStudents'

export default function AddStudentModal({ courseName, students, departments = [], enrolled, onAdd, onCreate, onClose }) {
  const [mode, setMode] = useState('existing')
  const [search, setSearch] = useState('')
  const [studentId, setStudentId] = useState('')
  const [error, setError] = useState('')
  const [saving, setSaving] = useState(false)

  const query = toEnglishDigits(search.trim()).toLowerCase()
  const found = (s) => String(s.name ?? '').toLowerCase().includes(query) || String(s.code ?? '').toLowerCase().includes(query)
  const enrolledIds = new Set(enrolled.map((s) => s.id))
  const candidates = students.filter((s) => !enrolledIds.has(s.id) && (s.status ?? 'active') === 'active')
  const matches = candidates.filter(found)
  const selected = matches.find((s) => String(s.id) === studentId)
  const alreadyIn = query ? enrolled.find(found) : undefined

  let hint = ''
  if (!matches.length) {
    if (alreadyIn) hint = `${alreadyIn.name} متسجل في المادة بالفعل`
    else if (query) hint = 'مفيش طالب بالاسم أو الكود ده. لو طالب جديد اختار "طالب جديد"'
    else hint = 'كل طلاب البرنامج متسجلين في المادة. لإضافة غيرهم اختار "طالب جديد"'
  }

  async function handleSubmit(e) {
    e.preventDefault()
    if (!selected) return setError('اختار طالب')
    if (saving) return
    setSaving(true)
    setError('')
    try {
      await onAdd(selected.id)
    } catch (err) {
      setError(err?.message || 'تعذر إضافة الطالب للمادة.')
    } finally {
      setSaving(false)
    }
  }

  async function handleCreate(values) {
    if (saving) return
    setSaving(true)
    setError('')
    try {
      await onCreate(values)
    } catch (err) {
      setError(err?.message || 'تعذر إضافة الطالب.')
    } finally {
      setSaving(false)
    }
  }

  const modeButton = (value, label) => (
    <Button variant={mode === value ? 'primary' : 'outline'} size="small" aria-pressed={mode === value} onClick={() => { setMode(value); setError('') }}>
      {label}
    </Button>
  )

  return (
    <Modal
      open
      title="إضافة طالب للمادة"
      onClose={onClose}
      footer={
        <>
          <Button variant="outline" onClick={onClose}>إلغاء</Button>
          <Button type="submit" disabled={saving} form={mode === 'new' ? 'new-course-student-form' : 'add-to-course-form'}>
            {saving ? 'جاري الحفظ...' : mode === 'new' ? 'حفظ وإضافة للمادة' : 'إضافة للمادة'}
          </Button>
        </>
      }
    >
      <p>الطالب هيتضاف لمادة <strong>{courseName}</strong>.</p>
      <div className="subjects-page__modes" role="group" aria-label="نوع الإضافة">
        {modeButton('existing', 'طالب مسجل')}
        {modeButton('new', 'طالب جديد')}
      </div>

      {mode === 'existing' ? (
        <form id="add-to-course-form" onSubmit={handleSubmit} noValidate>
          <SearchInput
            className="mb-3"
            value={search}
            onChange={(e) => { setSearch(e.target.value); setStudentId(''); setError('') }}
            onClear={() => { setSearch(''); setStudentId('') }}
            placeholder="دور على الطالب بالاسم أو الكود"
            data-autofocus
          />
          <Select
            label="الطالب"
            required
            disabled={!matches.length}
            placeholder={matches.length ? 'اختار الطالب' : 'مفيش طلاب متاحين'}
            options={matches.map((s) => ({ value: String(s.id), label: `${s.name} - ${s.code}` }))}
            value={selected ? studentId : ''}
            onChange={(e) => { setStudentId(e.target.value); setError('') }}
            error={error}
            helperText={hint}
          />
        </form>
      ) : (
        <StudentForm
          id="new-course-student-form"
          takenCodes={students.map((s) => s.code)}
          yearOptions={YEARS}
          majorOptions={majorOptionsFor(students, departments)}
          serverError={error}
          onSubmit={handleCreate}
        />
      )}
    </Modal>
  )
}
