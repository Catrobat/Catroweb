const ENTITIES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }

/** Safe as HTML text and inside a quoted attribute. */
export function escapeHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, (char) => ENTITIES[char])
}

export const escapeAttr = escapeHtml
