<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\FieldValueMapper;
use OCA\Pantry\Db\ItemLabelMapper;
use OCA\Pantry\Db\ItemPriceMapper;
use OCA\Pantry\Db\ItemStoreMapper;

/**
 * Keeps a template's entries up to date from the edits people make to
 * same-name items on its attached lists, for templates that ask for it.
 *
 * - Only what a person changed reaches the template, field by field: an edit
 *   carries the fields that differ from before it, a new item of a name the
 *   template already has carries the fields filled in. The rest of the
 *   template entry, and every other list, is left alone.
 * - An emptied value never reaches the template: clearing an item's
 *   description or stores on one list keeps the template's.
 * - The name, done state, stock on hand, expiry date and links never do, nor
 *   an inventory item's quantity, which is how much is on hand.
 * - An image is set only on an entry that has none, never replaced.
 * - Which entry takes the edit is {@see TemplateAttachmentService::updatingEntry()}.
 *
 * Only the item endpoints call in, the same way item memory learns: writes
 * the app makes on its own never reach the template.
 */
class TemplateUpdateService {
	/** The item fields a template can keep up to date, as a template's skip list names them. */
	public const FIELDS = [
		'quantity',
		'category',
		'description',
		'stores',
		'prices',
		'labels',
		'barcode',
		'image',
		'customFields',
		'recurrence',
		'stock',
	];

	public function __construct(
		private ChecklistService $lists,
		private TemplateAttachmentService $attachments,
		private ItemStoreMapper $itemStores,
		private ItemLabelMapper $itemLabels,
		private ItemPriceMapper $itemPrices,
		private FieldValueMapper $fieldValues,
		private ScopedTaxonomyService $taxonomy,
	) {
	}

	/**
	 * The item's values as an edit is about to change them, or null when no
	 * template in the house keeps its items up to date, so there is nothing
	 * to compare against.
	 *
	 * @return array<string, mixed>|null
	 */
	public function before(Checklist $list, ChecklistItem $item): ?array {
		if ($list->getKind() === Checklist::KIND_TEMPLATE || !$this->attachments->anyUpdatesItems((int)$list->getHouseId())) {
			return null;
		}
		return $this->values($list, $item);
	}

	/**
	 * Carry a person's edit to the template entry of the same name. An edit
	 * that renamed the item is left out: the entry it would reach is not the
	 * one the item came from.
	 *
	 * @param array<string, mixed> $before From {@see before()}.
	 * @param callable(Checklist $template): bool $canEdit
	 * @param callable(int $fileId, string $ownerUid): ?int $duplicateImage
	 */
	public function afterUpdate(Checklist $list, ChecklistItem $beforeItem, array $before, ChecklistItem $after, string $uid, callable $canEdit, callable $duplicateImage): void {
		if (ScopedTaxonomyService::nameKey($beforeItem->getName()) !== ScopedTaxonomyService::nameKey($after->getName())) {
			return;
		}
		$this->apply($list, $before, $after, $uid, $canEdit, $duplicateImage);
	}

	/**
	 * Carry what a person filled in on a new item to the template entry of the
	 * same name.
	 *
	 * @param callable(Checklist $template): bool $canEdit
	 * @param callable(int $fileId, string $ownerUid): ?int $duplicateImage
	 */
	public function afterCreate(Checklist $list, ChecklistItem $item, string $uid, callable $canEdit, callable $duplicateImage): void {
		if ($list->getKind() === Checklist::KIND_TEMPLATE || !$this->attachments->anyUpdatesItems((int)$list->getHouseId())) {
			return;
		}
		$this->apply($list, [], $item, $uid, $canEdit, $duplicateImage);
	}

	/**
	 * @param array<string, mixed> $before
	 * @param callable(Checklist $template): bool $canEdit
	 * @param callable(int $fileId, string $ownerUid): ?int $duplicateImage
	 */
	private function apply(Checklist $list, array $before, ChecklistItem $item, string $uid, callable $canEdit, callable $duplicateImage): void {
		$entry = $this->attachments->updatingEntry($list, $item->getName(), $canEdit);
		if ($entry === null) {
			return;
		}
		$template = $entry['template'];
		$target = $entry['item'];
		$after = $this->values($list, $item);
		$skip = array_flip($template->updateSkipFieldList());
		$houseId = (int)$list->getHouseId();
		$listId = (int)$list->getId();
		$templateId = (int)$template->getId();
		$now = time();

		$patch = [];
		foreach ($after as $field => $value) {
			if (isset($skip[$field]) || self::isEmpty($field, $value)) {
				continue;
			}
			$old = $before[$field] ?? null;
			switch ($field) {
				case 'customFields':
					$changed = self::changedFieldValues((array)$value, is_array($old) ? $old : []);
					if ($changed !== []) {
						$patch['customFields'] = $this->mergeFieldValues($target, $changed, $houseId, $listId, $templateId, $now);
					}
					break;
				case 'stock':
					/** @var array<string, mixed> $value */
					foreach ($value as $key => $sub) {
						if ($sub !== null && ($old[$key] ?? null) !== $sub) {
							$patch[$key] = $sub;
						}
					}
					break;
				case 'image':
					/** @var array{fileId: int, owner: string} $value */
					if ($old != $value && $target->getImageFileId() === null) {
						$fileId = $duplicateImage($value['fileId'], $value['owner']);
						if ($fileId !== null) {
							$patch['imageFileId'] = $fileId;
							$patch['imageUploadedBy'] = $uid;
						}
					}
					break;
				default:
					if ($old != $value) {
						$patch += $this->patchFor($field, $value, $houseId, $listId, $templateId, $now);
					}
			}
		}
		if ($patch !== []) {
			$this->lists->updateItem((int)$target->getId(), $patch);
		}
	}

	/**
	 * The item's values by field, in a shape that compares equal when nothing
	 * changed. Fields the list's kind does not carry are left out.
	 *
	 * @return array<string, mixed>
	 */
	private function values(Checklist $list, ChecklistItem $item): array {
		$itemId = (int)$item->getId();
		$isInventory = $list->getKind() === Checklist::KIND_INVENTORY;

		$stores = array_map('intval', $this->itemStores->findStoreIdsForItem($itemId));
		sort($stores);
		$labels = array_map('intval', $this->itemLabels->findLabelIdsForItem($itemId));
		sort($labels);
		$prices = $this->itemPrices->findForItem($itemId);
		usort($prices, static fn (array $a, array $b): int => ($a['storeId'] ?? 0) <=> ($b['storeId'] ?? 0));
		$fields = [];
		foreach ($this->fieldValues->findForItem($itemId) as $value) {
			$fields[(int)$value['fieldId']] = $value;
		}
		ksort($fields);

		$values = [
			'category' => $item->getCategoryId(),
			'description' => self::text($item->getDescription()),
			'stores' => $stores,
			'prices' => $prices,
			'labels' => $labels,
			'barcode' => self::text($item->getBarcode()),
			'image' => $item->getImageFileId() !== null && $item->getImageUploadedBy() !== null
				? ['fileId' => (int)$item->getImageFileId(), 'owner' => (string)$item->getImageUploadedBy()]
				: null,
			'customFields' => $fields,
		];
		if ($isInventory) {
			$values['stock'] = [
				'stockMode' => $item->getStockMode(),
				'target' => self::text($item->getTarget()),
				'reorderPoint' => self::text($item->getReorderPoint()),
				'shelfLifeDays' => $item->getShelfLifeDays(),
			];
		} else {
			$values['quantity'] = self::text($item->getQuantity());
			$values['recurrence'] = [
				'rrule' => $item->getRrule(),
				'repeatFromCompletion' => (bool)$item->getRepeatFromCompletion(),
				'deleteOnDone' => (bool)$item->getDeleteOnDone(),
			];
		}
		return $values;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function patchFor(string $field, mixed $value, int $houseId, int $listId, int $templateId, int $now): array {
		return match ($field) {
			'quantity' => ['quantity' => $value],
			'description' => ['description' => $value],
			'barcode' => ['barcode' => $value],
			'category' => ['categoryId' => $this->taxonomy->categoryIdFor((int)$value, $houseId, $listId, $templateId, $now)],
			'stores' => ['storeIds' => $value],
			'prices' => ['prices' => $value],
			'labels' => ['labelIds' => $this->taxonomy->labelIdsFor(array_map('intval', (array)$value), $houseId, $listId, $templateId, $now)],
			'recurrence' => (array)$value,
			default => [],
		};
	}

	/**
	 * The template entry's custom-field values with the changed ones put in,
	 * field by field, mapped onto fields the template can use.
	 *
	 * @param list<array<string, mixed>> $changed
	 * @return list<array<string, mixed>>
	 */
	private function mergeFieldValues(ChecklistItem $target, array $changed, int $houseId, int $listId, int $templateId, int $now): array {
		$merged = [];
		foreach ($this->fieldValues->findForItem((int)$target->getId()) as $value) {
			$merged[(int)$value['fieldId']] = $value;
		}
		foreach ($this->taxonomy->fieldValuesFor($changed, $houseId, $listId, $templateId, $now) as $value) {
			$merged[(int)$value['fieldId']] = $value;
		}
		return array_values($merged);
	}

	/**
	 * The custom-field values that are set and differ from before, field by
	 * field.
	 *
	 * @param array<array-key, mixed> $values Field id → value, after the edit.
	 * @param array<array-key, mixed> $before Field id → value, before it.
	 * @return list<array<string, mixed>>
	 */
	private static function changedFieldValues(array $values, array $before): array {
		$changed = [];
		foreach ($values as $fieldId => $value) {
			if (!is_array($value)) {
				continue;
			}
			/** @var array<string, mixed> $value */
			if (!self::isEmptyFieldValue($value) && ($before[$fieldId] ?? null) != $value) {
				$changed[] = $value;
			}
		}
		return $changed;
	}

	private static function isEmpty(string $field, mixed $value): bool {
		return match ($field) {
			'recurrence' => is_array($value) && $value['rrule'] === null && !$value['deleteOnDone'],
			'stock' => is_array($value) && array_filter($value, static fn ($v): bool => $v !== null) === [],
			default => $value === null || $value === [],
		};
	}

	/**
	 * @param array<string, mixed> $value
	 */
	private static function isEmptyFieldValue(array $value): bool {
		return self::text(isset($value['valueText']) ? (string)$value['valueText'] : null) === null
			&& ($value['valueNumber'] ?? null) === null
			&& !($value['valueBool'] ?? false)
			&& ($value['valueDate'] ?? null) === null
			&& ($value['valueOptionId'] ?? null) === null
			&& ($value['offsetDays'] ?? null) === null;
	}

	private static function text(?string $value): ?string {
		$value = $value !== null ? trim($value) : null;
		return $value === '' ? null : $value;
	}
}
