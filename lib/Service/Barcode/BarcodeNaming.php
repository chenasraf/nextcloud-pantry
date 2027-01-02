<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Barcode;

/**
 * Turns the name parts a product database returns into the one name a scan
 * fills in.
 *
 * Product names are often vague on their own ("Original"), so the brand goes in
 * front unless the name already carries it. The web and the mobile app build
 * the same name from the same parts; tests/fixtures/barcode-name-cases.json
 * holds the cases all of them run.
 *
 * @psalm-type BarcodeNames = array{productName: string|null, genericName: string|null, brands: list<string>}
 */
final class BarcodeNaming {
	public const MAX_BRANDS_IN_NAME = 2;
	public const MAX_BRANDS = 20;
	public const MAX_LENGTH = 255;

	/**
	 * The name a scan fills in: brand and product name, else the generic name,
	 * the category, or the first brand.
	 *
	 * @param BarcodeNames $names
	 */
	public static function displayName(array $names, ?string $category): ?string {
		return self::brandedName($names)
			?? $names['genericName']
			?? $category
			?? ($names['brands'][0] ?? null);
	}

	/**
	 * The product name with up to two brands in front, in the order the
	 * database lists them. A brand is skipped when the text already contains
	 * it, or when it contains a brand already chosen ("Coca-Cola Company"
	 * after "Coca-Cola"). Null without a product name.
	 *
	 * @param BarcodeNames $names
	 */
	public static function brandedName(array $names): ?string {
		$product = $names['productName'];
		if ($product === null) {
			return null;
		}
		$haystack = self::fold($product);
		$chosen = [];
		$chosenFolded = [];
		foreach ($names['brands'] as $brand) {
			if (count($chosen) >= self::MAX_BRANDS_IN_NAME) {
				break;
			}
			$folded = self::fold($brand);
			if ($folded === '' || str_contains($haystack, $folded)) {
				continue;
			}
			foreach ($chosenFolded as $prior) {
				if (str_contains($folded, $prior)) {
					continue 2;
				}
			}
			$chosen[] = $brand;
			$chosenFolded[] = $folded;
			$haystack .= ' ' . $folded;
		}
		return implode(' ', [...$chosen, $product]);
	}

	/**
	 * Splits a comma-separated brand list, dropping blanks and repeats.
	 *
	 * @return list<string>
	 */
	public static function parseBrands(string $csv): array {
		return self::cleanBrands(explode(',', $csv));
	}

	/**
	 * Coerces untrusted input into name parts: strings only, trimmed and
	 * length-capped, unknown keys dropped. Null when it isn't an object.
	 *
	 * @return BarcodeNames|null
	 */
	public static function sanitize(mixed $value): ?array {
		if (!is_array($value)) {
			return null;
		}
		$brands = $value['brands'] ?? [];
		return [
			'productName' => self::cleanString($value['productName'] ?? null),
			'genericName' => self::cleanString($value['genericName'] ?? null),
			'brands' => is_array($brands) ? self::cleanBrands($brands) : [],
		];
	}

	/**
	 * @param array<array-key, mixed> $brands
	 * @return list<string>
	 */
	private static function cleanBrands(array $brands): array {
		$out = [];
		$seen = [];
		foreach ($brands as $brand) {
			$brand = self::cleanString($brand);
			if ($brand === null) {
				continue;
			}
			$key = self::fold($brand);
			if ($key === '' || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$out[] = $brand;
			if (count($out) >= self::MAX_BRANDS) {
				break;
			}
		}
		return $out;
	}

	private static function cleanString(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$value = trim(mb_substr(trim($value), 0, self::MAX_LENGTH));
		return $value === '' ? null : $value;
	}

	/**
	 * Lowercase with everything but letters and digits removed, so "Coca-Cola"
	 * matches "COCA COLA".
	 */
	private static function fold(string $text): string {
		return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
	}
}
