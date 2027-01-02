const MAX_DERIVED_TITLE_LENGTH = 80

// Block-level markdown markers a first line may start with: headings, quotes,
// list bullets, numbered items and task checkboxes.
const LEADING_MARKERS =
  /^(?:#{1,6}(?:\s+|$)|>\s*|[-*+](?:\s+|$)|\d+[.)](?:\s+|$)|\[[ xX]\](?:\s+|$))+/

/**
 * The server requires a title, so a note saved without one takes its first
 * line of content instead. Returns an empty string when there is no content
 * either — there is nothing worth saving.
 */
export function deriveNoteTitle(title: string, content: string): string {
  const trimmed = title.trim()
  if (trimmed) {
    return trimmed
  }
  for (const rawLine of content.split('\n')) {
    const line = rawLine.trim().replace(LEADING_MARKERS, '').trim()
    if (!line) {
      continue
    }
    if (line.length <= MAX_DERIVED_TITLE_LENGTH) {
      return line
    }
    return line.slice(0, MAX_DERIVED_TITLE_LENGTH).trimEnd() + '…'
  }
  return ''
}
