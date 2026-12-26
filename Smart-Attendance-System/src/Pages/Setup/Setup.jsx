import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useUser } from '../../Context/useUser'
import { useTerms } from '../../Context/useTerms'
import Stepper from './Stepper'
import StepUser from './StepUser'
import StepSchedule from './StepSchedule'
import StepStudents from './StepStudents'
import { SetupFlowchart } from '../../Components/Charts'

export default function Setup() {
  const { user, setupCompleted, completeSetup } = useUser()
  const { currentTerm } = useTerms()
  const navigate = useNavigate()

  const [step, setStep] = useState(() => {
    if (!user) return 1
    if (!currentTerm) return 2
    if (!setupCompleted) return 3
    return 1
  })
  const [direction, setDirection] = useState(1)

  function goStep(next) {
    setDirection(next >= step ? 1 : -1)
    setStep(next)
  }

  function finishSetup() {
    completeSetup()
    navigate('/', { replace: true })
  }

  return (
    <div className="setup-card dyn4-setup-card p-3 p-sm-4">
      {setupCompleted && user && currentTerm && (
        <div className="setup-exit">
          <Link to="/" className="btn-outline-navy">
            <i className="bi bi-arrow-right ms-1" aria-hidden="true" />
            رجوع للبرنامج
          </Link>
        </div>
      )}
      <SetupFlowchart />
      <Stepper step={step} />
      <div key={step} className={'dyn4-step ' + (direction >= 0 ? 'dyn4-step--fwd' : 'dyn4-step--back')}>
        {step === 1 && <StepUser onNext={() => goStep(2)} />}
        {step === 2 && <StepSchedule onBack={() => goStep(1)} onNext={() => goStep(3)} />}
        {step === 3 && <StepStudents onBack={() => goStep(2)} onDone={finishSetup} />}
      </div>
    </div>
  )
}
