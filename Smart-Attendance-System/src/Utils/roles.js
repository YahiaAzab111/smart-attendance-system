export const roleLabels = {
  doctor: 'دكتور',
  teaching_assistant: 'معيد',
  assistant: 'معيد',
}

export function normalizeRole(role) {
  if (role === 'assistant') return 'teaching_assistant'
  return role === 'teaching_assistant' ? 'teaching_assistant' : 'doctor'
}
