<?php

declare(strict_types=1);

namespace OCA\Pantry\Service;

use OCP\IL10N;

/**
 * Maps an item of the cross-app shopping-list contract (v1, see SHOPPING_LIST_PROVIDER.md)
 * onto the fields of a Pantry checklist item.
 *
 * - `name`, or `raw` when no name is given, becomes the item name.
 * - `quantity` and `unit` become Pantry's free-text quantity ("200 g").
 * - `note` and `source.label` go to the item description.
 *
 * `source` is caller-supplied and never trusted: only its label is kept, as
 * plain text. Its id and url are not stored.
 */
class ShoppingListItemAdapter {
	public const MAX_ITEMS = 200;
	/** Pantry's item name column. */
	public const MAX_NAME_LENGTH = 255;
	/** Pantry's item quantity column. */
	public const MAX_QUANTITY_LENGTH = 64;
	/** Bound on `raw`, `note` and `source.label`, which only land in a TEXT column. */
	public const MAX_TEXT_LENGTH = 1000;

	public function __construct(
		private IL10N $l,
	) {
	}

	/**
	 * Validate and map a whole `items` payload. Every item is checked before
	 * any is returned, so one bad item rejects the request.
	 *
	 * @return list<array{name: string, quantity: string|null, description: string|null}>
	 * @throws \InvalidArgumentException naming the offending field
	 */
	public function toPantryItems(mixed $items): array {
		if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > self::MAX_ITEMS) {
			throw new \InvalidArgumentException(sprintf('items must be a list of 1 to %d entries', self::MAX_ITEMS));
		}
		$mapped = [];
		foreach ($items as $index => $item) {
			$mapped[] = $this->toPantryItem($item, $index);
		}
		return $mapped;
	}

	/**
	 * @return array{name: string, quantity: string|null, description: string|null}
	 * @throws \InvalidArgumentException naming the offending field
	 */
	public function toPantryItem(mixed $item, int $index): array {
		$prefix = sprintf('items[%d]', $index);
		if (!is_array($item)) {
			throw new \InvalidArgumentException($prefix . ' must be an object');
		}

		$raw = $this->optionalString($item, 'raw', $prefix . '.raw', self::MAX_TEXT_LENGTH);
		if ($raw === null) {
			throw new \InvalidArgumentException($prefix . '.raw is required');
		}
		$name = $this->optionalString($item, 'name', $prefix . '.name', self::MAX_NAME_LENGTH) ?? $raw;
		if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
			throw new \InvalidArgumentException(sprintf('%s.raw is longer than %d characters and no shorter name was sent', $prefix, self::MAX_NAME_LENGTH));
		}

		$quantity = $this->quantity($item, $prefix);
		$note = $this->optionalString($item, 'note', $prefix . '.note', self::MAX_TEXT_LENGTH);
		$sourceLabel = $this->sourceLabel($item, $prefix);

		$description = [];
		if ($note !== null) {
			$description[] = $note;
		}
		if ($sourceLabel !== null) {
			$description[] = $this->l->t('From: %s', [$sourceLabel]);
		}

		return [
			'name' => $name,
			'quantity' => $quantity,
			'description' => $description !== [] ? implode("\n", $description) : null,
		];
	}

	/**
	 * `quantity` and `unit` joined into Pantry's free-text quantity.
	 */
	private function quantity(array $item, string $prefix): ?string {
		$amount = $item['quantity'] ?? null;
		if ($amount !== null && (!(is_int($amount) || is_float($amount)) || !is_finite((float)$amount) || $amount < 0)) {
			throw new \InvalidArgumentException($prefix . '.quantity must be a non-negative number');
		}
		$unit = $this->optionalString($item, 'unit', $prefix . '.unit', self::MAX_QUANTITY_LENGTH);

		$parts = [];
		if ($amount !== null) {
			$parts[] = self::formatNumber($amount);
		}
		if ($unit !== null) {
			$parts[] = $unit;
		}
		if ($parts === []) {
			return null;
		}
		$quantity = implode(' ', $parts);
		if (mb_strlen($quantity) > self::MAX_QUANTITY_LENGTH) {
			throw new \InvalidArgumentException(sprintf('%1$s.quantity and %1$s.unit together must fit in %2$d characters', $prefix, self::MAX_QUANTITY_LENGTH));
		}
		return $quantity;
	}

	private function sourceLabel(array $item, string $prefix): ?string {
		$source = $item['source'] ?? null;
		if ($source === null) {
			return null;
		}
		if (!is_array($source)) {
			throw new \InvalidArgumentException($prefix . '.source must be an object');
		}
		return $this->optionalString($source, 'label', $prefix . '.source.label', self::MAX_TEXT_LENGTH);
	}

	/**
	 * A trimmed string field, or null when it is absent, null or blank.
	 */
	private function optionalString(array $data, string $key, string $label, int $maxLength): ?string {
		$value = $data[$key] ?? null;
		if ($value === null) {
			return null;
		}
		if (!is_string($value)) {
			throw new \InvalidArgumentException($label . ' must be a string');
		}
		$value = trim($value);
		if ($value === '') {
			return null;
		}
		if (mb_strlen($value) > $maxLength) {
			throw new \InvalidArgumentException(sprintf('%s is longer than %d characters', $label, $maxLength));
		}
		return $value;
	}

	/** 200.0 → "200", 0.25 → "0.25", independent of the locale. */
	private static function formatNumber(int|float $value): string {
		if (is_int($value)) {
			return (string)$value;
		}
		if (floor($value) === $value && abs($value) < PHP_INT_MAX) {
			return (string)(int)$value;
		}
		return rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
	}
}
