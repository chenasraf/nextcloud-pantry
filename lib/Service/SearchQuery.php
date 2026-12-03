<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

/**
 * A typed search: each word is looked for on its own and in any order,
 * ignoring case, accents and diacritics (Hebrew niqqud and Arabic tashkeel
 * included). There is no fuzzy matching, so a result always contains what was
 * typed.
 *
 * The mobile app matches searches by the same rules, so a search run on the
 * server finds what the same search finds on the device.
 */
final class SearchQuery {
	/** @var list<string> */
	private array $words;

	public function __construct(string $text) {
		$this->words = array_values(array_filter(
			preg_split('/\s+/u', self::fold($text)) ?: [],
			static fn (string $w): bool => $w !== '',
		));
	}

	public function isEmpty(): bool {
		return $this->words === [];
	}

	/**
	 * Whether every word turns up in at least one of the fields. One word may
	 * be in one field and the next word in another.
	 *
	 * @param iterable<?string> $fields
	 */
	public function matches(iterable $fields): bool {
		if ($this->words === []) {
			return true;
		}
		$folded = [];
		foreach ($fields as $field) {
			if ($field !== null && $field !== '') {
				$folded[] = self::fold($field);
			}
		}
		foreach ($this->words as $word) {
			$found = false;
			foreach ($folded as $field) {
				if (str_contains($field, $word)) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Text as search compares it: lowercased, with accents and other combining
	 * marks dropped.
	 */
	public static function fold(string $text): string {
		if (class_exists(\Normalizer::class)) {
			$normalized = \Normalizer::normalize($text, \Normalizer::FORM_D);
			if ($normalized !== false) {
				$text = $normalized;
			}
		}
		return mb_strtolower((string)preg_replace('/\p{Mn}/u', '', $text));
	}
}
