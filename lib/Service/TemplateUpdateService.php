<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\CategoryMapper;
use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\FieldDefinitionMapper;
use OCA\Pantry\Db\FieldOptionMapper;
use OCA\Pantry\Db\FieldValueMapper;
use OCA\Pantry\Db\ItemLabelMapper;
use OCA\Pantry\Db\ItemPriceMapper;
use OCA\Pantry\Db\ItemStoreMapper;
use OCA\Pantry\Db\LabelMapper;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;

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
 *
 * People can also update a template's item from a list item by hand, picking
 * the template and the fields: see {@see preview()} and {@see updateFrom()}.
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
		private CategoryMapper $categoryMapper,
		private LabelMapper $labelMapper,
		private FieldDefinitionMapper $fieldDefMapper,
		private FieldOptionMapper $fieldOptionMapper,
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
					if (!self::sameValue($old, $value) && $target->getImageFileId() === null) {
						$fileId = $duplicateImage($value['fileId'], $value['owner']);
						if ($fileId !== null) {
							$patch['imageFileId'] = $fileId;
							$patch['imageUploadedBy'] = $uid;
						}
					}
					break;
				default:
					if (!self::sameValue($old, $value)) {
						$patch += $this->patchFor($field, $value, $houseId, $listId, $templateId, $now);
					}
			}
		}
		if ($patch !== []) {
			$this->lists->updateItem((int)$target->getId(), $patch);
		}
	}

	/**
	 * For each template attached to the item's list that has its name and
	 * that the caller can edit, the template's item and the fields where it
	 * differs from the list item: what an update from the list item would
	 * change.
	 *
	 * Categories, labels and custom fields compare by name, so a template's
	 * own copy of a list's category is not a difference. Images compare only
	 * by whether there is one, since each item holds its own copy of the file.
	 *
	 * @param callable(Checklist $template): bool $canEdit
	 * @return list<array{template: Checklist, item: ChecklistItem, fields: list<string>}>
	 */
	public function preview(Checklist $list, ChecklistItem $item, callable $canEdit): array {
		$comparable = $this->comparer((int)$list->getHouseId());
		$values = $this->values($list, $item);
		$out = [];
		foreach ($this->attachments->templateEntries($list, $item->getName()) as $entry) {
			if (!$canEdit($entry['template'])) {
				continue;
			}
			$templateValues = $this->values($entry['template'], $entry['item']);
			$fields = [];
			foreach ($values as $field => $value) {
				if (!self::sameValue($comparable($field, $value), $comparable($field, $templateValues[$field] ?? null))) {
					$fields[] = $field;
				}
			}
			$out[] = ['template' => $entry['template'], 'item' => $entry['item'], 'fields' => $fields];
		}
		return $out;
	}

	/**
	 * Write the chosen fields of a list item onto a template's item of the same
	 * name, as the person chose them: unlike automatic updates, this replaces
	 * an image and clears a value the list item has empty, whatever the
	 * template's update settings.
	 *
	 * @param list<string> $fields
	 * @param callable(Checklist $template): bool $canEdit
	 * @param callable(int $fileId, string $ownerUid): ?int $duplicateImage
	 * @throws NotFoundException When no template attached to the list has the name.
	 * @throws ForbiddenException When the caller cannot edit the template.
	 */
	public function updateFrom(Checklist $list, ChecklistItem $item, int $templateId, array $fields, string $uid, callable $canEdit, callable $duplicateImage): ChecklistItem {
		$entry = null;
		foreach ($this->attachments->templateEntries($list, $item->getName()) as $candidate) {
			if ((int)$candidate['template']->getId() === $templateId) {
				$entry = $candidate;
			}
		}
		if ($entry === null) {
			throw new NotFoundException('No attached template has an item of this name');
		}
		if (!$canEdit($entry['template'])) {
			throw new ForbiddenException('No permission to edit this template');
		}
		$values = $this->values($list, $item);
		$unknown = array_diff($fields, array_keys($values));
		if ($unknown !== []) {
			throw new \InvalidArgumentException('Not a field this item can update: ' . implode(', ', $unknown));
		}

		$target = $entry['item'];
		$houseId = (int)$list->getHouseId();
		$listId = (int)$list->getId();
		$now = time();
		$patch = [];
		foreach (array_unique($fields) as $field) {
			$value = $values[$field];
			switch ($field) {
				case 'customFields':
					$patch['customFields'] = $this->taxonomy->fieldValuesFor(
						self::fieldValueList($value),
						$houseId,
						$listId,
						$templateId,
						$now,
					);
					break;
				case 'stock':
					$patch += (array)$value;
					break;
				case 'image':
					if (!is_array($value)) {
						$patch += ['imageFileId' => null, 'imageUploadedBy' => null];
						break;
					}
					$fileId = $duplicateImage((int)$value['fileId'], (string)$value['owner']);
					if ($fileId !== null) {
						$patch += ['imageFileId' => $fileId, 'imageUploadedBy' => $uid];
					}
					break;
				default:
					$patch += $this->patchFor($field, $value, $houseId, $listId, $templateId, $now);
			}
		}
		return $patch === [] ? $target : $this->lists->updateItem((int)$target->getId(), $patch);
	}

	/**
	 * The item's values by field, in a shape that compares equal when nothing
	 * changed. Fields the list's kind does not carry are left out; a template
	 * carries them all.
	 *
	 * @return array<string, mixed>
	 */
	private function values(Checklist $list, ChecklistItem $item): array {
		$itemId = (int)$item->getId();
		$isInventory = $list->getKind() === Checklist::KIND_INVENTORY;
		$isTemplate = $list->getKind() === Checklist::KIND_TEMPLATE;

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
		if ($isInventory || $isTemplate) {
			$values['stock'] = [
				'stockMode' => $item->getStockMode(),
				'target' => self::text($item->getTarget()),
				'reorderPoint' => self::text($item->getReorderPoint()),
				'shelfLifeDays' => $item->getShelfLifeDays(),
			];
		}
		if (!$isInventory) {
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
			'category' => ['categoryId' => $this->taxonomy->categoryIdFor($value === null ? null : (int)$value, $houseId, $listId, $templateId, $now)],
			'stores' => ['storeIds' => $value],
			'prices' => ['prices' => $value],
			'labels' => ['labelIds' => $this->taxonomy->labelIdsFor(array_map('intval', (array)$value), $houseId, $listId, $templateId, $now)],
			'recurrence' => (array)$value,
			default => [],
		};
	}

	/**
	 * Turns a field's value into one that compares equal across lists: the
	 * category, labels and custom fields by name, since a template uses its
	 * own copies of a list's scoped ones, and the image by whether there is one.
	 *
	 * @return \Closure(string $field, mixed $value): mixed
	 */
	private function comparer(int $houseId): \Closure {
		$categories = null;
		$labels = null;
		$fieldDefs = null;
		$options = [];
		/** @return array<int, string> */
		$categoryNames = function () use (&$categories, $houseId): array {
			if ($categories === null) {
				$categories = [];
				foreach ($this->categoryMapper->findByHouse($houseId) as $category) {
					$categories[(int)$category->getId()] = ScopedTaxonomyService::nameKey($category->getName());
				}
			}
			return $categories;
		};
		/** @return array<int, string> */
		$labelNames = function () use (&$labels, $houseId): array {
			if ($labels === null) {
				$labels = [];
				foreach ($this->labelMapper->findByHouse($houseId) as $label) {
					$labels[(int)$label->getId()] = ScopedTaxonomyService::nameKey($label->getName());
				}
			}
			return $labels;
		};
		/** @return array<int, string> */
		$fieldKeys = function () use (&$fieldDefs, $houseId): array {
			if ($fieldDefs === null) {
				$fieldDefs = [];
				foreach ($this->fieldDefMapper->findByHouse($houseId) as $def) {
					$fieldDefs[(int)$def->getId()] = ScopedTaxonomyService::nameKey($def->getName()) . "\0" . $def->getType();
				}
			}
			return $fieldDefs;
		};
		$optionLabel = function (int $fieldId, int $optionId) use (&$options): ?string {
			if (!isset($options[$fieldId])) {
				$options[$fieldId] = [];
				foreach ($this->fieldOptionMapper->findByField($fieldId) as $option) {
					$options[$fieldId][(int)$option->getId()] = ScopedTaxonomyService::nameKey($option->getLabel());
				}
			}
			return $options[$fieldId][$optionId] ?? null;
		};

		return static function (string $field, mixed $value) use ($categoryNames, $labelNames, $fieldKeys, $optionLabel): mixed {
			switch ($field) {
				case 'category':
					return $value === null ? null : ($categoryNames()[(int)$value] ?? null);
				case 'labels':
					$names = array_map(static fn ($id): ?string => $labelNames()[(int)$id] ?? null, (array)$value);
					sort($names);
					return $names;
				case 'image':
					return $value !== null;
				case 'customFields':
					$out = [];
					foreach (self::fieldValueList($value) as $v) {
						if (self::isEmptyFieldValue($v)) {
							continue;
						}
						$fieldId = (int)($v['fieldId'] ?? 0);
						$optionId = $v['valueOptionId'] ?? null;
						$out[$fieldKeys()[$fieldId] ?? (string)$fieldId] = [
							self::text(isset($v['valueText']) ? (string)$v['valueText'] : null),
							$v['valueNumber'] ?? null,
							(bool)($v['valueBool'] ?? false),
							$v['valueDate'] ?? null,
							$v['offsetDays'] ?? null,
							$optionId === null ? null : $optionLabel($fieldId, (int)$optionId),
						];
					}
					ksort($out);
					return $out;
				default:
					return $value;
			}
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
			if (!self::isEmptyFieldValue($value) && !self::sameValue($before[$fieldId] ?? null, $value)) {
				$changed[] = $value;
			}
		}
		return $changed;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function fieldValueList(mixed $value): array {
		$out = [];
		foreach ((array)$value as $v) {
			if (is_array($v)) {
				/** @var array<string, mixed> $v */
				$out[] = $v;
			}
		}
		return $out;
	}

	private static function isEmpty(string $field, mixed $value): bool {
		return match ($field) {
			'recurrence' => is_array($value) && $value['rrule'] === null && !$value['deleteOnDone'],
			'stock' => is_array($value) && array_filter($value, static fn ($v): bool => $v !== null) === [],
			default => $value === null || $value === [],
		};
	}

	/**
	 * Compares loosely on purpose: the values are rows read from the database,
	 * where the same number arrives as an int, a float or a string depending on
	 * the driver, and arrays hold the same entries in a different key order.
	 * A strict comparison would report those as changes.
	 *
	 * @psalm-suppress LooseEqualityComparison
	 */
	private static function sameValue(mixed $a, mixed $b): bool {
		return $a == $b;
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
