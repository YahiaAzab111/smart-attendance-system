export const YEAR_NAMES = {
  1: 'الأولى',
  2: 'الثانية',
  3: 'الثالثة',
  4: 'الرابعة',
}

export const YEARS = Object.entries(YEAR_NAMES).map(([value, label]) => ({ value, label }))

const BASE_MAJORS = ['حاسب', 'رياضيات', 'عام']

export const majorOptionsFor = (students = [], departments = []) => {
  const fromDepts = departments.map((d) => d?.name).filter(Boolean)
  const fromStudents = students.map((s) => s?.major).filter(Boolean)
  const list = [...new Set([...fromDepts, ...fromStudents, ...(fromDepts.length ? ['عام'] : BASE_MAJORS)])]
  return list.map((m) => ({ value: m, label: m }))
}
