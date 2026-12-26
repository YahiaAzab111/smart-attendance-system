import { useState } from 'react'
import PageTitle from '../../Components/PageTitle'
import { useUser } from '../../Context/useUser'
import { normalizeRole } from '../../Utils/roles'

const ROLES = [
  { value: 'doctor', label: 'دكتور', icon: 'bi-person-badge' },
  { value: 'teaching_assistant', label: 'معيد', icon: 'bi-person-workspace' },
]

function previewGreeting(name, role) {
  if (!name) {
    return role === 'teaching_assistant' ? 'م. ...' : 'د. ...'
  }
  if (/^(د\.|دكتور|أ\.د\.|أ\.د|أ\.|م\.|معيد|مهندس)\b/u.test(name)) {
    return name
  }
  return role === 'teaching_assistant' ? `م. ${name}` : `د. ${name}`
}

export default function StepUser({ onNext }) {
  const { user, saveUser } = useUser()
  const [name, setName] = useState(user?.name ?? '')
  const [role, setRole] = useState(normalizeRole(user?.role))
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const cleanName = name.trim()

  async function handleNext() {
    if (!cleanName || saving) return
    if (user && user.name === cleanName && normalizeRole(user.role) === role) {
      onNext()
      return
    }
    setSaving(true)
    setError('')
    try {
      await saveUser({ name: cleanName, role })
      onNext()
    } catch (err) {
      setError(err?.message || 'حصلت مشكلة أثناء حفظ بياناتك.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <>
      <PageTitle title="أهلاً بيك!" subtitle="الخطوة 1 من 3: عرّفنا بيك" />

      <label htmlFor="doctor-name" className="form-label fw-bold">اسمك</label>
      <input
        id="doctor-name"
        className="form-control"
        value={name}
        onChange={(e) => setName(e.target.value)}
        placeholder="اكتب اسمك مع اللقب"
      />

      <div className="form-label fw-bold">أنا</div>
      <div className="role-options">
        {ROLES.map((r) => (
          <button
            key={r.value}
            type="button"
            className={'role-option dyn4-role' + (role === r.value ? ' selected' : '')}
            aria-pressed={role === r.value}
            onClick={() => setRole(r.value)}
          >
            <i className={'bi ' + r.icon} />
            <span>{r.label}</span>
          </button>
        ))}
      </div>

      <div className="setup-preview dyn4-preview" aria-live="polite">
        <span className="dyn4-preview-ico"><i className={'bi ' + (role === 'teaching_assistant' ? 'bi-person-workspace' : 'bi-mortarboard-fill')} aria-hidden="true" /></span>
        <span className="dyn4-preview-body">
          <small>كده هيظهر اسمك في البرنامج</small>
          <strong key={previewGreeting(cleanName, role)}>أهلاً يا {previewGreeting(cleanName, role)}</strong>
        </span>
        <span className="dyn4-preview-role">{role === 'teaching_assistant' ? 'معيد' : 'دكتور'}</span>
      </div>

      {error && <div className="alert alert-danger mt-2 mb-0">{error}</div>}

      <button type="button" className="btn-navy" disabled={!cleanName || saving} onClick={handleNext}>
        {saving ? 'جاري الحفظ...' : 'التالي'} <i className="bi bi-chevron-left" />
      </button>
    </>
  )
}
