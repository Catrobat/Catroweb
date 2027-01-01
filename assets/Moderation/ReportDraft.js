/**
 * Reads the report draft the user typed earlier (category and note) from the session.
 * A missing, unreadable or malformed draft is treated as no draft: it must never stop
 * the report dialog from opening.
 */
export function readReportDraft(storage, key) {
  const empty = { category: '', note: '' }
  try {
    const draft = JSON.parse(storage.getItem(key) || '{}')
    if (draft === null || typeof draft !== 'object' || Array.isArray(draft)) {
      return empty
    }

    return {
      category: typeof draft.category === 'string' ? draft.category : '',
      note: typeof draft.note === 'string' ? draft.note : '',
    }
  } catch {
    return empty
  }
}
