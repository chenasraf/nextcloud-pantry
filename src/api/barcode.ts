import { ocs } from '../axios'

/**
 * A resolved barcode, matching the backend `PantryBarcode` shape.
 */
export interface BarcodeResult {
  ean: string
  name: string
  brand: string | null
  /** Provider category hint, used for best-match against house categories. */
  category: string | null
  imageUrl: string | null
  provider: string
}

/**
 * Ask the backend whether a barcode is already in the shared cache.
 * Returns the cached result, or null on a cache miss (404).
 */
export async function lookupBarcode(ean: string): Promise<BarcodeResult | null> {
  try {
    const resp = await ocs.get<BarcodeResult>(`/barcode/${encodeURIComponent(ean)}`)
    return resp.data
  } catch (err: unknown) {
    if (isNotFound(err)) {
      return null
    }
    throw err
  }
}

/**
 * Write a client-resolved barcode back to the shared cache so it becomes an
 * instant hit for the whole house next time.
 */
export async function saveBarcode(result: BarcodeResult): Promise<BarcodeResult> {
  const resp = await ocs.post<BarcodeResult>('/barcode', {
    ean: result.ean,
    name: result.name,
    brand: result.brand ?? undefined,
    category: result.category ?? undefined,
    imageUrl: result.imageUrl ?? undefined,
    provider: result.provider,
  })
  return resp.data
}

/**
 * Resolve a barcode against the external provider from the user's own IP
 * (Open Food Facts, open CORS, no key). Uses native fetch — never the
 * Nextcloud axios instance — so no CSRF/session headers leak to a third party.
 *
 * v1 ships Open Food Facts only; a future provider swap lives here.
 */

// Add fallback sources for Open Beauty Facts and Open Products Facts, which share the same API but have different hostnames. This allows the app to resolve barcodes from these sources as well.
const OPEN_FACTS_SOURCES = [
  { id: 'openfoodfacts', host: ['world', 'openfoodfacts', 'org'].join('.') },
  { id: 'openbeautyfacts', host: ['world', 'openbeautyfacts', 'org'].join('.') },
  { id: 'openproductsfacts', host: ['world', 'openproductsfacts', 'org'].join('.') },
]

// Manage different UPC code from different countrys. Some UPC codes are 11 digits, some are 12 digits, and some are 13 digits. We need to generate candidates for each case to ensure we can resolve the barcode correctly.
function eanCandidates(ean: string): string[] {
  if (ean.length === 11) {
    return [`00${ean}`, `0${ean}`, ean]
  }
  if (ean.length === 12) {
    return [`0${ean}`, ean]
  }
  if (ean.length === 13 && ean.startsWith('0')) {
    return [ean, ean.slice(1)]
  }
  return [ean]
}


export async function resolveExternally(ean: string): Promise<BarcodeResult | null> {
  const candidates = eanCandidates(ean)
  const pathPrefix = '/api/v2/product/'

  for (const candidate of candidates) {
    for (const source of OPEN_FACTS_SOURCES) {
      const url = `https://${source.host}${pathPrefix}${encodeURIComponent(candidate)}.json`
      let body: OffResponse
      try {
        const resp = await fetch(url, { headers: { Accept: 'application/json' } })
        if (!resp.ok) {
          continue
        }
        body = (await resp.json()) as OffResponse
      } catch {
        continue
      }

      if (body.status !== 1 || !body.product) {
        continue
      }
      const p = body.product
      const brand = firstOf(p.brands)
      const category = firstOf(p.categories)
      const name = pickName(p) ?? category ?? brand
      if (!name) {
        continue
      }
      return {
        ean,
        name,
        brand,
        category,
        imageUrl: strOrNull(p.image_url),
        provider: source.id,
      }
    }
  }

  return null
}

interface OffProduct {
  lang?: string
  product_name?: string
  generic_name?: string
  abbreviated_product_name?: string
  brands?: string
  categories?: string
  image_url?: string
  [key: string]: unknown
}

interface OffResponse {
  status?: number
  product?: OffProduct
}

/**
 * Products often carry their name only under a language-suffixed key, and
 * some carry none at all — the caller falls back to the category or brand so
 * a known product never reads as "not found".
 */
function pickName(p: OffProduct): string | null {
  const lang = strOrNull(p.lang)
  const keys: string[] = []
  for (const base of ['product_name', 'generic_name']) {
    keys.push(base)
    if (lang) {
      keys.push(`${base}_${lang}`)
    }
    keys.push(`${base}_en`)
  }
  keys.push('abbreviated_product_name')
  return firstNonEmpty(
    ...keys.map((key) => (typeof p[key] === 'string' ? (p[key] as string) : undefined)),
  )
}

/** Open Food Facts returns comma-separated lists; keep the primary entry. */
function firstOf(csv: string | undefined): string | null {
  return firstNonEmpty((csv ?? '').split(',')[0])
}

function firstNonEmpty(...values: (string | undefined)[]): string | null {
  for (const value of values) {
    const trimmed = (value ?? '').trim()
    if (trimmed !== '') {
      return trimmed
    }
  }
  return null
}

function strOrNull(value: string | undefined): string | null {
  const trimmed = (value ?? '').trim()
  return trimmed === '' ? null : trimmed
}

function isNotFound(err: unknown): boolean {
  return (
    typeof err === 'object' &&
    err !== null &&
    'response' in err &&
    (err as { response?: { status?: number } }).response?.status === 404
  )
}
