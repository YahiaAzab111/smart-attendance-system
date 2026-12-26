const STEPS = ['بياناتك', 'جدولك', 'طلابك']

export default function Stepper({ step }) {
  const pct = Math.round(((step - 1) / (STEPS.length - 1)) * 100)
  return (
    <div className="dyn4-stepper">
      <ol className="stepper">
        {STEPS.map((label, i) => {
          const n = i + 1
          const state = n < step ? 'done' : n === step ? 'current' : 'todo'
          return (
            <li key={label} className={'step step-' + state} aria-current={state === 'current' ? 'step' : undefined}>
              <span className="step-dot">{state === 'done' ? <i className="bi bi-check-lg" /> : n}</span>
              <span>{label}</span>
            </li>
          )
        })}
      </ol>
      <div className="dyn4-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow={pct} aria-label={`تقدم الإعداد ${pct}٪`}>
        <span style={{ width: pct + '%' }} />
      </div>
      <div className="dyn4-progress-label">الخطوة {step} من {STEPS.length} — {pct}٪</div>
    </div>
  )
}
