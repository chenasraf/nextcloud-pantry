/**
 * The name parts a product database gives for a barcode. Matches the backend
 * `PantryBarcodeNames` shape.
 */
export interface BarcodeNames {
  productName: string | null
  genericName: string | null
  /** Every listed brand, in the database's order. */
  brands: string[]
}

const MAX_BRANDS_IN_NAME = 2

/**
 * The name a scan fills in: brand and product name, else the generic name, the
 * category, or the first brand. Mirrors the server's `BarcodeNaming`;
 * tests/fixtures/barcode-name-cases.json holds the cases both run.
 */
export function barcodeDisplayName(names: BarcodeNames, category: string | null): string | null {
  return brandedName(names) ?? names.genericName ?? category ?? names.brands[0] ?? null
}

/**
 * The product name with up to two brands in front, in listed order. A brand
 * is skipped when the text already contains it, or when it contains a brand
 * already chosen ("Coca-Cola Company" after "Coca-Cola").
 */
export function brandedName(names: BarcodeNames): string | null {
  const product = names.productName
  if (!product) return null
  let haystack = fold(product)
  const chosen: string[] = []
  const chosenFolded: string[] = []
  for (const brand of names.brands) {
    if (chosen.length >= MAX_BRANDS_IN_NAME) break
    const folded = fold(brand)
    if (folded === '' || haystack.includes(folded)) continue
    if (chosenFolded.some((prior) => folded.includes(prior))) continue
    chosen.push(brand)
    chosenFolded.push(folded)
    haystack += ` ${folded}`
  }
  return [...chosen, product].join(' ')
}

/** Splits a comma-separated brand list, dropping blanks and repeats. */
export function parseBrands(csv: string | undefined): string[] {
  const out: string[] = []
  const seen = new Set<string>()
  for (const part of (csv ?? '').split(',')) {
    const brand = part.trim()
    const key = fold(brand)
    if (key === '' || seen.has(key)) continue
    seen.add(key)
    out.push(brand)
  }
  return out
}

/**
 * The distinct names worth offering for a scanned product, best first: the
 * house's own name, the branded name, then the plain product and generic
 * names. Repeats differing only in case or surrounding spaces are dropped.
 */
export function barcodeNameCandidates(
  houseName: string | null,
  displayName: string | null,
  names: BarcodeNames | null,
): string[] {
  const out: string[] = []
  const seen = new Set<string>()
  for (const raw of [houseName, displayName, names?.productName, names?.genericName]) {
    const name = (raw ?? '').trim()
    const key = name.toLocaleLowerCase()
    if (name === '' || seen.has(key)) continue
    seen.add(key)
    out.push(name)
  }
  return out
}

/**
 * Lowercase with everything but letters and digits removed, so "Coca-Cola"
 * matches "COCA COLA".
 */
function fold(text: string): string {
  return text.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '')
}
