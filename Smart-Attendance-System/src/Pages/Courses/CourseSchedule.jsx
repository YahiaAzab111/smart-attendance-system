import DataTable from '../../Components/common/DataTable/DataTable'
import { fmtTime } from '../../Utils/time12.jsx'

// نفس أعمدة ملف الجدول وبنفس ترتيبها
const COLUMNS = [
  { key: 'code', header: 'كود المادة' },
  { key: 'name', header: 'اسم المادة' },
  { key: 'type', header: 'النوع' },
  { key: 'instructor', header: 'الدكتور / المعيد' },
  { key: 'day', header: 'اليوم' },
  { key: 'from', header: 'من', render: (s) => fmtTime(s.from) },
  { key: 'to', header: 'إلى', render: (s) => fmtTime(s.to) },
  { key: 'room', header: 'القاعة' },
]

export default function CourseSchedule({ course }) {
  const rows = course.sessions.map((s) => ({ ...s, code: course.code, name: course.name }))
  return (
    <details className="subjects-page__schedule">
      <summary>مواعيد المادة ({rows.length})</summary>
      <DataTable caption="مواعيد المادة" columns={COLUMNS} data={rows} rowKey="type" />
    </details>
  )
}
