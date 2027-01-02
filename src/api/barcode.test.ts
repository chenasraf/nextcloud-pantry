import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/axios', () => ({ ocs: { get, post } }))

import { lookupBarcode, lookupHouseBarcode, resolveExternally, saveBarcode } from './barcode'

describe('lookupBarcode', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset()
  })
  afterEach(() => vi.restoreAllMocks())

  it('returns the cached result on a hit', async () => {
    const result = {
      ean: '4001724819103',
      name: 'Cola',
      brand: 'Acme',
      category: 'Beverages',
      imageUrl: null,
      provider: 'openfoodfacts',
      names: null,
    }
    get.mockResolvedValueOnce({ data: result })

    expect(await lookupBarcode('4001724819103')).toEqual(result)
    expect(get).toHaveBeenCalledWith('/barcode/4001724819103')
  })

  it('returns null on a 404 cache miss', async () => {
    get.mockRejectedValueOnce({ response: { status: 404 } })
    expect(await lookupBarcode('4001724819103')).toBeNull()
  })

  it('rethrows non-404 errors', async () => {
    get.mockRejectedValueOnce({ response: { status: 500 } })
    await expect(lookupBarcode('4001724819103')).rejects.toEqual({ response: { status: 500 } })
  })
})

describe('saveBarcode', () => {
  beforeEach(() => post.mockReset())

  it('posts the write-back payload', async () => {
    const result = {
      ean: '4001724819103',
      name: 'Cola',
      brand: 'Acme',
      category: 'Beverages',
      imageUrl: 'https://img/x.jpg',
      provider: 'openfoodfacts',
      names: { productName: 'Cola', genericName: null, brands: ['Acme'] },
    }
    post.mockResolvedValueOnce({ data: result })

    await saveBarcode(result)
    expect(post).toHaveBeenCalledWith('/barcode', {
      ean: '4001724819103',
      name: 'Cola',
      brand: 'Acme',
      category: 'Beverages',
      imageUrl: 'https://img/x.jpg',
      provider: 'openfoodfacts',
      names: { productName: 'Cola', genericName: null, brands: ['Acme'] },
    })
  })
})

describe('lookupHouseBarcode', () => {
  beforeEach(() => get.mockReset())

  it("returns the house's name for the barcode", async () => {
    get.mockResolvedValueOnce({ data: { name: 'OxiClean', categoryId: 3 } })
    expect(await lookupHouseBarcode(5, '4001724819103')).toEqual({
      name: 'OxiClean',
      categoryId: 3,
    })
    expect(get).toHaveBeenCalledWith('/houses/5/barcode/4001724819103')
  })

  it('returns null when no item in the house carries it', async () => {
    get.mockRejectedValueOnce({ response: { status: 404 } })
    expect(await lookupHouseBarcode(5, '4001724819103')).toBeNull()
  })
})

describe('resolveExternally', () => {
  afterEach(() => vi.restoreAllMocks())

  function mockFetch(status: number, body: unknown) {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: status >= 200 && status < 300,
        json: () => Promise.resolve(body),
      }),
    )
  }

  it('maps Open Food Facts fields, keeping the primary brand/category', async () => {
    mockFetch(200, {
      status: 1,
      product: {
        product_name: 'Cola Zero',
        brands: 'Acme, SubBrand',
        categories: 'Beverages, Sodas',
        image_url: 'https://images/x.jpg',
      },
    })

    const result = await resolveExternally('4001724819103')
    expect(result).toEqual({
      ean: '4001724819103',
      name: 'Acme SubBrand Cola Zero',
      brand: 'Acme',
      category: 'Beverages',
      imageUrl: 'https://images/x.jpg',
      provider: 'openfoodfacts',
      names: { productName: 'Cola Zero', genericName: null, brands: ['Acme', 'SubBrand'] },
    })
  })

  it('keeps the generic name unbranded when there is no product name', async () => {
    mockFetch(200, { status: 1, product: { generic_name: 'Stain remover', brands: 'Resolve' } })
    expect((await resolveExternally('4001724819103'))?.name).toBe('Stain remover')
  })

  it('returns null when the product is not found', async () => {
    mockFetch(200, { status: 0 })
    expect(await resolveExternally('0000000000000')).toBeNull()
  })

  it('returns null when nothing names the product', async () => {
    mockFetch(200, { status: 1, product: { product_name: '', image_url: 'https://images/x.jpg' } })
    expect(await resolveExternally('4001724819103')).toBeNull()
  })

  it('uses the language-suffixed name when the plain one is empty', async () => {
    mockFetch(200, {
      status: 1,
      product: { lang: 'de', product_name: '', product_name_de: 'Eistee Pfirsich' },
    })
    expect((await resolveExternally('4063367386923'))?.name).toBe('Eistee Pfirsich')
  })

  it('falls back to the category when the product is unnamed', async () => {
    mockFetch(200, {
      status: 1,
      product: {
        lang: 'de',
        product_name: '',
        product_name_de: '',
        generic_name: '',
        brands: 'K-Classic, Kaufland',
        categories: 'Eistees, Gezuckerte Getränke',
      },
    })
    expect(await resolveExternally('4063367386923')).toMatchObject({
      name: 'Eistees',
      brand: 'K-Classic',
      category: 'Eistees',
    })
  })

  it('falls back to the brand when the product is unnamed and uncategorized', async () => {
    mockFetch(200, { status: 1, product: { brands: 'Acme' } })
    expect((await resolveExternally('4001724819103'))?.name).toBe('Acme')
  })

  it('returns null on a network error', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')))
    expect(await resolveExternally('4001724819103')).toBeNull()
  })
})
