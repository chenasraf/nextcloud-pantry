<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Service\SearchQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchQueryTest extends TestCase {
	public static function cases(): array {
		return [
			'single word' => ['milk', ['Whole Milk'], true],
			'words in any order' => ['milk whole', ['Whole Milk'], true],
			'words across fields' => ['costco milk', ['Costco', 'Milk'], true],
			'every word required' => ['costco eggs', ['Costco', 'Milk'], false],
			'accents ignored' => ['cafe', ['Café Hillel'], true],
			'accents in the query ignored' => ['CAFÉ', ['cafe'], true],
			'hebrew niqqud ignored' => ['שלום', ['שָׁלוֹם'], true],
			'arabic tashkeel ignored' => ['مرحبا', ['مَرْحَبًا'], true],
			'null and empty fields skipped' => ['milk', [null, '', 'milk'], true],
			'no fields' => ['milk', [], false],
		];
	}

	#[DataProvider('cases')]
	public function testMatches(string $query, array $fields, bool $expected): void {
		$this->assertSame($expected, (new SearchQuery($query))->matches($fields));
	}

	public function testBlankQueryIsEmptyAndMatchesAnything(): void {
		$query = new SearchQuery("  \n ");
		$this->assertTrue($query->isEmpty());
		$this->assertTrue($query->matches([]));
	}
}
