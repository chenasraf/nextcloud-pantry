import { describe, expect, it } from 'vitest'
import { deriveNoteTitle } from './noteTitle'

describe('deriveNoteTitle', () => {
  it('keeps a given title, trimmed', () => {
    expect(deriveNoteTitle('  Groceries  ', 'milk')).toBe('Groceries')
  })

  it('uses the first line of content when the title is empty', () => {
    expect(deriveNoteTitle('', 'Call the plumber\nTuesday')).toBe('Call the plumber')
  })

  it('skips blank lines', () => {
    expect(deriveNoteTitle('   ', '\n\n  Remember keys  \nmore')).toBe('Remember keys')
  })

  it('strips leading markdown markers', () => {
    expect(deriveNoteTitle('', '## Weekend plans')).toBe('Weekend plans')
    expect(deriveNoteTitle('', '- [ ] Buy bread')).toBe('Buy bread')
    expect(deriveNoteTitle('', '> quoted')).toBe('quoted')
    expect(deriveNoteTitle('', '1. First step')).toBe('First step')
  })

  it('skips lines that are only markers', () => {
    expect(deriveNoteTitle('', '- \n# \nActual text')).toBe('Actual text')
  })

  it('shortens long first lines', () => {
    const long = 'a'.repeat(200)
    const result = deriveNoteTitle('', long)
    expect(result).toBe('a'.repeat(80) + '…')
  })

  it('returns an empty string when there is no title and no content', () => {
    expect(deriveNoteTitle('', '')).toBe('')
    expect(deriveNoteTitle(' ', ' \n - \n')).toBe('')
  })
})
