import { describe, expect, it } from 'vitest'

import cases from '../../tests/fixtures/barcode-name-cases.json'
import { barcodeDisplayName, barcodeNameCandidates, parseBrands } from './barcodeName'

describe('barcodeDisplayName', () => {
  it.each(cases)('$about', ({ names, category, name }) => {
    expect(barcodeDisplayName(names, category)).toBe(name)
  })
})

describe('parseBrands', () => {
  it('drops blanks and repeats', () => {
    expect(parseBrands(' Resolve, ,OxiClean, resolve ')).toEqual(['Resolve', 'OxiClean'])
  })

  it('reads a missing list as none', () => {
    expect(parseBrands(undefined)).toEqual([])
  })
})

describe('barcodeNameCandidates', () => {
  const names = { productName: 'Original', genericName: 'Stain remover', brands: ['Resolve'] }

  it('puts the house name first, then the branded, product and generic names', () => {
    expect(barcodeNameCandidates('OxiClean', 'Resolve Original', names)).toEqual([
      'OxiClean',
      'Resolve Original',
      'Original',
      'Stain remover',
    ])
  })

  it('drops repeats that differ only in case', () => {
    expect(barcodeNameCandidates('resolve original', 'Resolve Original', names)).toEqual([
      'resolve original',
      'Original',
      'Stain remover',
    ])
  })

  it('works without name parts', () => {
    expect(barcodeNameCandidates(null, 'Cola', null)).toEqual(['Cola'])
  })
})
