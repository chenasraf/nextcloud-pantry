<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service\Barcode;

use OCA\Pantry\Service\Barcode\BarcodeNaming;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BarcodeNamingTest extends TestCase {
	/**
	 * @return iterable<string, array{array{productName: string|null, genericName: string|null, brands: list<string>}, string|null, string|null}>
	 */
	public static function cases(): iterable {
		$json = file_get_contents(__DIR__ . '/../../../fixtures/barcode-name-cases.json');
		/** @var list<array{about: string, names: array{productName: string|null, genericName: string|null, brands: list<string>}, category: string|null, name: string|null}> $cases */
		$cases = json_decode((string)$json, true, flags: JSON_THROW_ON_ERROR);
		foreach ($cases as $case) {
			yield $case['about'] => [$case['names'], $case['category'], $case['name']];
		}
	}

	/**
	 * @param array{productName: string|null, genericName: string|null, brands: list<string>} $names
	 */
	#[DataProvider('cases')]
	public function testNamesLikeTheClients(array $names, ?string $category, ?string $expected): void {
		$this->assertSame($expected, BarcodeNaming::displayName($names, $category));
	}

	public function testParseBrandsDropsBlanksAndRepeats(): void {
		$this->assertSame(['Resolve', 'OxiClean'], BarcodeNaming::parseBrands(' Resolve, ,OxiClean, resolve '));
	}

	public function testSanitizeKeepsOnlyKnownStringParts(): void {
		$this->assertSame(
			['productName' => 'Original', 'genericName' => null, 'brands' => ['Resolve']],
			BarcodeNaming::sanitize([
				'productName' => '  Original ',
				'genericName' => 42,
				'brands' => ['Resolve', 7, '', null],
				'extra' => 'dropped',
			]),
		);
	}

	public function testSanitizeCapsLengthsAndBrandCount(): void {
		$long = str_repeat('a', 400);
		$brands = array_map(fn (int $i) => "Brand $i", range(1, 30));
		$out = BarcodeNaming::sanitize(['productName' => $long, 'brands' => $brands]);
		$this->assertNotNull($out);
		$this->assertSame(BarcodeNaming::MAX_LENGTH, mb_strlen((string)$out['productName']));
		$this->assertCount(BarcodeNaming::MAX_BRANDS, $out['brands']);
	}

	public function testSanitizeRejectsNonObjects(): void {
		$this->assertNull(BarcodeNaming::sanitize('Original'));
		$this->assertNull(BarcodeNaming::sanitize(null));
	}

	public function testSanitizeTreatsBadBrandsAsNone(): void {
		$this->assertSame(
			['productName' => 'Original', 'genericName' => null, 'brands' => []],
			BarcodeNaming::sanitize(['productName' => 'Original', 'brands' => 'Resolve']),
		);
	}
}
