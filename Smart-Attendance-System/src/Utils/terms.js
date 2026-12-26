export const semesterLabel = {
  first: 'الأول',
  second: 'الثاني',
}

export function inferSemester(termName) {
  const text = String(termName ?? '')
  if (/الثاني|ثاني|ربيع|spring|second/i.test(text)) return 'second'
  return 'first'
}

export function termNameFromSemester(year, semester) {
  return semester === 'second' ? `الفصل الثاني ${year}` : `الفصل الأول ${year}`
}

export function normalizeTerm(raw) {
  if (!raw) return null
  return {
    ...raw,
    startDate: raw.start_date ?? raw.startDate ?? '',
    endDate: raw.end_date ?? raw.endDate ?? '',
    isCurrent: Boolean(raw.is_current ?? raw.isCurrent),
    semester: raw.semester ?? inferSemester(raw.term_name),
  }
}

export function termLabel(t) {
  if (!t) return ''
  if (t.term_name) return String(t.term_name)
  const label = semesterLabel[t.semester]
  return label ? `الفصل ${label} من العام الدراسي ${t.year}` : String(t.year ?? '')
}

export function defaultTerm(date = new Date()) {
  const year = date.getFullYear()
  const month = date.getMonth()
  if (month >= 8) {
    return {
      year,
      semester: 'first',
      startDate: `${year}-09-20`,
      endDate: `${year + 1}-01-20`,
    }
  }
  if (month === 0) {
    return {
      year: year - 1,
      semester: 'first',
      startDate: `${year - 1}-09-20`,
      endDate: `${year}-01-20`,
    }
  }
  return {
    year: year - 1,
    semester: 'second',
    startDate: `${year}-02-07`,
    endDate: `${year}-06-20`,
  }
}

export function termDates(year, semester) {
  return semester === 'first'
    ? { startDate: `${year}-09-20`, endDate: `${year + 1}-01-20` }
    : { startDate: `${year + 1}-02-07`, endDate: `${year + 1}-06-20` }
}
