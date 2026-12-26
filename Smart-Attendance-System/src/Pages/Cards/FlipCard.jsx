import CardFace from './CardFace'

// كارنيه بيتقلب بين الوجه والضهر، وبيانات الطالب بتتولد تلقائياً على التصميم
export default function FlipCard({ flipped, design, student = null, selectedField = null, onSelectField = null, onMoveField = null }) {
  return (
    <div className="flip-card dyn3-flip-card">
      <div className={'flip-card__inner' + (flipped ? ' is-flipped' : '')}>
        <div className="flip-card__side">
          <CardFace side="front" background={design?.front?.background} elements={design?.front?.elements ?? []} cornerRadius={design?.cornerRadius} student={student} fieldLayout={design?.fieldLayout} fieldText={design?.fieldText} selectedField={selectedField} onSelectField={onSelectField} onMoveField={onMoveField} />
        </div>
        <div className="flip-card__side flip-card__side--back">
          <CardFace side="back" background={design?.back?.background} elements={design?.back?.elements ?? []} cornerRadius={design?.cornerRadius} student={student} />
        </div>
      </div>
    </div>
  )
}
