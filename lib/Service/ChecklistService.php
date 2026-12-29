<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\CategoryMapper;
use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\House;
use OCA\Pantry\Db\HouseMapper;
use OCA\Pantry\Db\ItemLabelMapper;
use OCA\Pantry\Db\ItemPriceMapper;
use OCA\Pantry\Db\ItemStoreMapper;
use OCA\Pantry\Db\LabelMapper;
use OCA\Pantry\Exception\NotFoundException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

class ChecklistService {
	use TTransactional;

	/** Rule a list falls back to when it defaults to recurring items without naming one. */

	/**
	 * Per-list house lookups, memoized for the lifetime of the service so the
	 * recurring-item background job doesn't refetch the house for every item.
	 *
	 * @var array<int, House|null>
	 */
	private array $houseByList = [];

	public function __construct(
		private ChecklistMapper $listMapper,
		private ChecklistItemMapper $itemMapper,
		private RecurrenceService $recurrence,
		private \OCA\Pantry\Db\ListRoleMapper $listRoleMapper,
		private ItemStoreMapper $itemStoreMapper,
		private ItemPriceMapper $itemPriceMapper,
		private HouseMapper $houseMapper,
		private CategoryMapper $categoryMapper,
		private ItemLabelMapper $itemLabelMapper,
		private LabelMapper $labelMapper,
		private \OCA\Pantry\Db\FieldDefinitionMapper $fieldDefMapper,
		private \OCA\Pantry\Db\FieldOptionMapper $fieldOptionMapper,
		private \OCA\Pantry\Db\FieldValueMapper $fieldValueMapper,
		private CustomFieldReminderService $fieldReminders,
		private IDBConnection $db,
		private \OCA\Pantry\Db\ListTemplateMapper $listTemplateMapper,
		private ScopedTaxonomyService $taxonomy,
		private StockLinkService $stockLinks,
		private LinkedProductService $linkedProducts,
		private ItemMemoryService $memory,
	) {
	}

	// ----- Lists -----

	/**
	 * @return Checklist[]
	 */
	public function listForHouse(int $houseId, string $sortBy = 'custom', string $kind = Checklist::KIND_CHECKLIST): array {
		return $this->listMapper->findByHouse($houseId, $sortBy, $kind);
	}

	/**
	 * Active lists of every kind, in their shared sort order.
	 *
	 * @return Checklist[]
	 */
	public function listAllKindsForHouse(int $houseId): array {
		return $this->listMapper->findByHouse($houseId);
	}

	/**
	 * Batch reorder lists within a house.
	 *
	 * @param int $houseId House id.
	 * @param array<array{id: int, sortOrder: int}> $items Reorder entries.
	 * @param (\Closure(int): bool)|null $canAccess Skips the lists it rejects.
	 */
	public function reorderLists(int $houseId, array $items, ?\Closure $canAccess = null): void {
		foreach ($items as $entry) {
			$id = (int)($entry['id'] ?? 0);
			$sortOrder = (int)($entry['sortOrder'] ?? 0);
			if ($id <= 0) {
				continue;
			}
			try {
				$list = $this->listMapper->findById($id);
			} catch (DoesNotExistException) {
				continue;
			}
			if ($list->getHouseId() !== $houseId || ($canAccess !== null && !$canAccess($id))) {
				continue;
			}
			$list->setSortOrder($sortOrder);
			$list->setUpdatedAt(time());
			$this->listMapper->update($list);
		}
	}

	/**
	 * List soft-deleted lists of a kind in a house. Most recently deleted first.
	 *
	 * @return Checklist[]
	 */
	public function listDeletedForHouse(int $houseId, string $kind = Checklist::KIND_CHECKLIST): array {
		return $this->listMapper->findDeletedByHouse($houseId, $kind);
	}

	/**
	 * Load a list, optionally only when it is of `$kind`. A list of another
	 * kind is reported as missing, so each kind's resource only ever sees its
	 * own lists.
	 */
	public function getList(int $listId, bool $includeDeleted = false, ?string $kind = null): Checklist {
		try {
			$list = $this->listMapper->findById($listId, $includeDeleted);
		} catch (DoesNotExistException) {
			throw new NotFoundException('List not found');
		}
		if ($kind !== null && $list->getKind() !== $kind) {
			throw new NotFoundException('List not found');
		}
		return $list;
	}

	/**
	 * @param array<string, mixed> $recurrenceDefault Recurrence keys accepted by {@see self::applyRecurrenceDefault()}.
	 */
	public function createList(int $houseId, string $name, ?string $description, ?string $icon = null, ?string $color = null, array $recurrenceDefault = [], string $kind = Checklist::KIND_CHECKLIST, ?string $ownerUid = null): Checklist {
		$name = trim($name);
		if ($name === '') {
			throw new \InvalidArgumentException('List name cannot be empty');
		}
		if (!in_array($kind, Checklist::KINDS, true)) {
			throw new \InvalidArgumentException('Unknown list kind: ' . $kind);
		}
		$now = time();
		$list = new Checklist();
		$list->setHouseId($houseId);
		$list->setKind($kind);
		$list->setName($name);
		$list->setDescription($description !== null && $description !== '' ? $description : null);
		if ($icon !== null && $icon !== '') {
			$list->setIcon($icon);
		}
		$list->setColor($color !== null && $color !== '' ? $color : null);
		$list->setSortOrder(0);
		$list->setItemDefaults(ItemDefaults::encode(ItemDefaults::initial()));
		$this->applyRecurrenceDefault($list, $recurrenceDefault);
		$list->setCreatedAt($now);
		$list->setUpdatedAt($now);
		$list->setOwnerUid($ownerUid !== '' ? $ownerUid : null);
		$saved = $this->listMapper->insert($list);
		return $saved;
	}

	/**
	 * Make a list private to an account, or a house list again with a null
	 * owner. A private list ignores allowed roles, so they are cleared, and
	 * restock links to lists that no longer share its owner are dropped.
	 */
	public function setOwner(Checklist $list, ?string $ownerUid): Checklist {
		$ownerUid = $ownerUid !== '' ? $ownerUid : null;
		$listId = (int)$list->getId();
		$this->db->beginTransaction();
		try {
			$list->setOwnerUid($ownerUid);
			$list->setUpdatedAt(time());
			$restockId = $list->getRestockChecklistId();
			if ($list->getKind() === Checklist::KIND_INVENTORY && $restockId !== null) {
				try {
					$target = $this->listMapper->findById($restockId, true);
					if (!StockLinkService::sameOwner($list, $target)) {
						$list->setRestockChecklistId(null);
					}
				} catch (DoesNotExistException) {
					$list->setRestockChecklistId(null);
				}
			}
			$this->listMapper->update($list);
			if ($ownerUid !== null) {
				$this->listRoleMapper->deleteByList($listId);
			}
			if ($list->isChecklist()) {
				foreach ($this->listMapper->findRestockingInto($listId) as $inventory) {
					if (!StockLinkService::sameOwner($list, $inventory)) {
						$inventory->setRestockChecklistId(null);
						$inventory->setUpdatedAt(time());
						$this->listMapper->update($inventory);
					}
				}
			}
			$this->stockLinks->onOwnerChanged($list);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $list;
	}

	/**
	 * @param array<string, mixed> $patch
	 */
	public function updateList(int $listId, array $patch): Checklist {
		$list = $this->getList($listId);
		if (isset($patch['name'])) {
			$name = trim((string)$patch['name']);
			if ($name === '') {
				throw new \InvalidArgumentException('List name cannot be empty');
			}
			$list->setName($name);
		}
		if (array_key_exists('description', $patch)) {
			$desc = $patch['description'];
			$list->setDescription(is_string($desc) && $desc !== '' ? $desc : null);
		}
		if (isset($patch['icon'])) {
			$icon = trim((string)$patch['icon']);
			if ($icon !== '') {
				$list->setIcon($icon);
			}
		}
		if (array_key_exists('color', $patch)) {
			$color = $patch['color'];
			$list->setColor(is_string($color) && $color !== '' ? $color : null);
		}
		if (isset($patch['sortOrder'])) {
			$list->setSortOrder((int)$patch['sortOrder']);
		}
		if (array_key_exists('expiryLeadDays', $patch) && $list->getKind() === Checklist::KIND_INVENTORY) {
			$lead = $this->intOrNull($patch['expiryLeadDays']);
			if ($lead !== null && ($lead < 0 || $lead > StockRules::MAX_EXPIRY_LEAD_DAYS)) {
				throw new \InvalidArgumentException(sprintf('Expiry warning must be between 0 and %d days', StockRules::MAX_EXPIRY_LEAD_DAYS));
			}
			$list->setExpiryLeadDays($lead);
		}
		if (array_key_exists('stockSummary', $patch) && $patch['stockSummary'] !== null && $list->getKind() === Checklist::KIND_INVENTORY) {
			$list->setStockSummary((bool)$patch['stockSummary']);
		}
		$restockChanged = false;
		if (array_key_exists('restockChecklistId', $patch) && $list->getKind() === Checklist::KIND_INVENTORY) {
			$restockId = $this->intOrNull($patch['restockChecklistId']);
			$restockId = $restockId !== null && $restockId > 0 ? $restockId : null;
			if ($restockId !== null) {
				$this->stockLinks->assertRestockChecklist($list, $restockId);
			}
			$restockChanged = $restockId !== $list->getRestockChecklistId();
			$list->setRestockChecklistId($restockId);
		}
		$this->applyRecurrenceDefault($list, $patch);
		$list->setUpdatedAt(time());
		$this->listMapper->update($list);
		if ($restockChanged) {
			$this->stockLinks->matchInventory($list);
		}
		return $list;
	}

	/**
	 * Coerce a raw request value into the id list the pivot mappers expect.
	 * Clients are not consistent about sending ids as numbers or strings.
	 *
	 * @return list<int>
	 */
	private function toIntList(mixed $value): array {
		if (!is_array($value)) {
			return [];
		}
		return array_values(array_map(static fn (mixed $v): int => (int)$v, $value));
	}

	/**
	 * Store a list's item defaults, already merged and validated by
	 * {@see ItemDefaultsService::merge()}.
	 *
	 * @param array<string, mixed> $defaults
	 * @param bool|null $fillFromDefaults Whether drawn template items fill from them; null leaves it.
	 */
	public function setItemDefaults(Checklist $list, array $defaults, ?bool $fillFromDefaults = null): Checklist {
		$list->setItemDefaults(ItemDefaults::encode($defaults));
		if ($fillFromDefaults !== null) {
			$list->setFillFromDefaults($fillFromDefaults);
		}
		$list->setUpdatedAt(time());
		$this->listMapper->update($list);
		return $list;
	}

	/**
	 * Apply the per-column recurrence default that clients predating item
	 * defaults send, onto the item defaults' recurrence entry.
	 *
	 * `defaultRecurrenceMode` is what an editor picks; the other keys are the
	 * recurrence new items actually start with, which the add-item form keeps
	 * rewriting while the mode is "remember".
	 *
	 * @param array<string, mixed> $patch
	 */
	private function applyRecurrenceDefault(Checklist $list, array $patch): void {
		$keys = ['defaultRecurrenceMode', 'defaultRecurrenceKind', 'deleteOnDoneDefault', 'defaultRrule', 'defaultRepeatFromCompletion'];
		if (array_intersect($keys, array_keys($patch)) === []) {
			return;
		}
		$defaults = ItemDefaults::decode($list->getItemDefaults());
		$legacy = ItemDefaults::legacyRecurrence($defaults);
		$mode = $legacy['mode'];
		$value = ['kind' => $legacy['kind'], 'rrule' => $legacy['rrule'], 'repeatFromCompletion' => $legacy['repeatFromCompletion']];

		if (array_key_exists('defaultRecurrenceMode', $patch)) {
			$mode = (string)$patch['defaultRecurrenceMode'];
			if (!in_array($mode, Checklist::RECURRENCE_MODES, true)) {
				throw new \InvalidArgumentException('Unknown recurrence default: ' . $mode);
			}
			if ($mode !== Checklist::RECURRENCE_MODE_REMEMBER) {
				$value['kind'] = $mode;
			}
		}

		if (array_key_exists('defaultRecurrenceKind', $patch)) {
			$value['kind'] = (string)$patch['defaultRecurrenceKind'];
			if (!in_array($value['kind'], Checklist::RECURRENCE_KINDS, true)) {
				throw new \InvalidArgumentException('Unknown recurrence: ' . $value['kind']);
			}
		} elseif (array_key_exists('deleteOnDoneDefault', $patch)) {
			// Clients predating the recurrence default write back only the
			// "Once" choice, which lands on the same effective default.
			$value['kind'] = (bool)$patch['deleteOnDoneDefault'] ? Checklist::RECURRENCE_KIND_ONCE : Checklist::RECURRENCE_KIND_NONE;
		}
		if (array_key_exists('defaultRrule', $patch)) {
			$value['rrule'] = is_string($patch['defaultRrule']) ? $patch['defaultRrule'] : null;
		}
		if (array_key_exists('defaultRepeatFromCompletion', $patch)) {
			$value['repeatFromCompletion'] = (bool)$patch['defaultRepeatFromCompletion'];
		}

		$entry = ItemDefaults::recurrenceFromLegacy($mode, $value, $this->recurrence);
		if ($entry['mode'] === ItemDefaults::MODE_NONE) {
			unset($defaults[ItemDefaults::KEY_RECURRENCE]);
		} else {
			$defaults[ItemDefaults::KEY_RECURRENCE] = $entry;
		}
		$list->setItemDefaults(ItemDefaults::encode($defaults));
	}

	/**
	 * Soft-delete a checklist. Items remain on the list (their own deleted_at
	 * state is untouched) so the list can be restored intact.
	 */
	public function deleteList(int $listId): void {
		$list = $this->getList($listId);
		$now = time();
		$list->setDeletedAt($now);
		$list->setUpdatedAt($now);
		$this->listMapper->update($list);
	}

	/**
	 * Restore a soft-deleted checklist by clearing its deleted_at marker.
	 */
	public function restoreList(int $listId): Checklist {
		$list = $this->getList($listId, includeDeleted: true);
		$list->setDeletedAt(null);
		$list->setUpdatedAt(time());
		$this->listMapper->update($list);
		return $list;
	}

	/**
	 * Permanently remove every private list an account owns, in every house.
	 */
	public function deleteOwnedBy(string $uid): void {
		foreach ($this->listMapper->findOwnedBy($uid) as $list) {
			$this->permanentlyDeleteList((int)$list->getId());
		}
	}

	/**
	 * Permanently remove a checklist and every item that belongs to it,
	 * regardless of whether it is currently in trash.
	 */
	public function permanentlyDeleteList(int $listId): void {
		$list = $this->getList($listId, includeDeleted: true);
		$this->itemMapper->deleteByList((int)$list->getId());
		$this->listRoleMapper->deleteByList((int)$list->getId());
		$this->listTemplateMapper->deleteByList((int)$list->getId());
		$this->memory->forgetList((int)$list->getId(), $this->categoryMapper->findIdsByList((int)$list->getId()));
		$this->categoryMapper->deleteByList((int)$list->getId());
		$this->labelMapper->deleteByList((int)$list->getId());
		$this->fieldOptionMapper->deleteByList((int)$list->getId());
		$this->fieldDefMapper->deleteByList((int)$list->getId());
		$this->listMapper->delete($list);
	}

	/**
	 * Hard-delete every soft-deleted list of a kind in the house, along with
	 * any items those lists contained.
	 *
	 * @param (\Closure(Checklist): bool)|null $include Leaves the lists it rejects in the trash.
	 */
	public function emptyListsTrash(int $houseId, string $kind = Checklist::KIND_CHECKLIST, ?\Closure $include = null): void {
		$removed = $this->listMapper->emptyTrashForHouse($houseId, $kind, $include);
		foreach ($removed as $list) {
			$this->itemMapper->deleteByList((int)$list->getId());
			$this->listTemplateMapper->deleteByList((int)$list->getId());
			$this->memory->forgetList((int)$list->getId(), $this->categoryMapper->findIdsByList((int)$list->getId()));
			$this->categoryMapper->deleteByList((int)$list->getId());
			$this->labelMapper->deleteByList((int)$list->getId());
			$this->fieldOptionMapper->deleteByList((int)$list->getId());
			$this->fieldDefMapper->deleteByList((int)$list->getId());
		}
	}

	/**
	 * List archived lists of a kind in a house. Most recently archived first.
	 *
	 * @return Checklist[]
	 */
	public function listArchivedForHouse(int $houseId, string $kind = Checklist::KIND_CHECKLIST): array {
		return $this->listMapper->findArchivedByHouse($houseId, $kind);
	}

	/**
	 * Archive a checklist by stamping its archived_at marker. Archived lists are
	 * hidden from the active index but, unlike trash, are never auto-purged and
	 * cannot be emptied in bulk.
	 */
	public function archiveList(int $listId): Checklist {
		$list = $this->getList($listId);
		$now = time();
		$list->setArchivedAt($now);
		$list->setUpdatedAt($now);
		$this->listMapper->update($list);
		return $list;
	}

	/**
	 * Unarchive a checklist by clearing its archived_at marker.
	 */
	public function unarchiveList(int $listId): Checklist {
		$list = $this->getList($listId, includeDeleted: true);
		$list->setArchivedAt(null);
		$list->setUpdatedAt(time());
		$this->listMapper->update($list);
		return $list;
	}

	/**
	 * Create a copy of a list under a new name, carrying over its live items.
	 *
	 * Items in the trash or the archive are left behind — the copy starts from
	 * the list as it currently reads. `$resetDone` makes every copied item
	 * unchecked, which is what turns a finished run into a fresh one.
	 *
	 * Categories, labels and custom-field definitions scoped to the source list
	 * are duplicated into the copy and the copied items point at the new ones.
	 * Sharing the originals would leave the copy dependent on a list that, when
	 * deleted, takes its own scoped taxonomy with it. House-wide ones are shared
	 * as they are.
	 *
	 * An item's image lives in an account's storage, so duplicating the file is
	 * the caller's business: `$duplicateImage` is handed the source file id and
	 * its owner, and returns the new file id (or null when it could not copy it).
	 *
	 * `$kind` duplicates the list as another kind; the items cross by the rule in
	 * {@see crossItemInto()}, and `$resetDone` only matters checklist to checklist.
	 *
	 * @param callable(int $fileId, string $ownerUid): ?int $duplicateImage
	 * @param 'checklist'|'template'|'inventory'|null $kind The copy's kind; null keeps the source's.
	 */
	public function duplicateList(
		int $listId,
		string $name,
		bool $resetDone,
		?string $addedBy,
		callable $duplicateImage,
		?string $kind = null,
	): Checklist {
		$source = $this->getList($listId);
		$name = trim($name);
		if ($name === '') {
			throw new \InvalidArgumentException('List name cannot be empty');
		}
		$kind ??= $source->getKind();
		if (!in_array($kind, Checklist::KINDS, true)) {
			throw new \InvalidArgumentException('Unknown list kind: ' . $kind);
		}

		$now = time();
		$houseId = (int)$source->getHouseId();
		$sourceId = (int)$source->getId();

		$copy = new Checklist();
		$copy->setHouseId($houseId);
		$copy->setKind($kind);
		$copy->setName($name);
		$copy->setDescription($source->getDescription());
		$copy->setIcon($source->getIcon());
		$copy->setColor($source->getColor());
		$copy->setSortOrder($source->getSortOrder());
		$copy->setFillFromDefaults($source->fillsFromDefaults());
		// A copy of a private list stays private, to whoever made the copy.
		if ($source->isPrivate()) {
			$copy->setOwnerUid($addedBy);
		}
		// The source's restock checklist shares the source's owner, so it only
		// carries over to a copy owned by the same person.
		if ($kind === Checklist::KIND_INVENTORY && $source->getKind() === Checklist::KIND_INVENTORY
			&& StockLinkService::sameOwner($copy, $source)) {
			$copy->setRestockChecklistId($source->getRestockChecklistId());
		}
		$copy->setCreatedAt($now);
		$copy->setUpdatedAt($now);
		$copy = $this->listMapper->insert($copy);
		$copyId = (int)$copy->getId();

		// Without this the copy would be reachable by every role while the source
		// is restricted — a duplicate must not widen who can see the content.
		if (!$copy->isPrivate()) {
			$this->listRoleMapper->setRolesForList($copyId, $this->listRoleMapper->findRoleIdsForList($sourceId));
		}

		$categoryMap = $this->duplicateListCategories($houseId, $sourceId, $copyId, $now);
		$labelMap = $this->duplicateListLabels($houseId, $sourceId, $copyId, $now);
		[$fieldMap, $optionMap] = $this->duplicateListFields($houseId, $sourceId, $copyId, $now);
		$maps = [
			'categories' => $categoryMap,
			'labels' => $labelMap,
			'fields' => $fieldMap,
			'options' => $optionMap,
		];

		$sourceDefaults = ItemDefaults::decode($source->getItemDefaults());
		if (!$copy->keepsRecurrence()) {
			unset($sourceDefaults[ItemDefaults::KEY_RECURRENCE]);
		}
		if ($kind !== Checklist::KIND_INVENTORY) {
			foreach (ItemDefaults::STOCK_KEYS as $key) {
				unset($sourceDefaults[$key]);
			}
		}
		if ($sourceDefaults !== []) {
			$copy->setItemDefaults(ItemDefaults::encode(ItemDefaults::remap($sourceDefaults, $maps)));
			$this->listMapper->update($copy);
		}

		foreach ($this->itemMapper->findByList($sourceId) as $item) {
			$this->duplicateItemInto($item, $source, $copy, !$resetDone, $addedBy, $now, $duplicateImage, $maps);
		}
		$this->stockLinks->matchInventory($copy);

		return $copy;
	}

	/**
	 * Copy the categories scoped to the source list onto the copy.
	 *
	 * @return array<int, int> Source category id → the copy's category id.
	 */
	private function duplicateListCategories(int $houseId, int $sourceId, int $copyId, int $now): array {
		$map = [];
		foreach ($this->categoryMapper->findByHouse($houseId) as $category) {
			if ((int)$category->getListId() === $sourceId) {
				$map[(int)$category->getId()] = (int)$this->taxonomy->copyCategory($category, $copyId, $now)->getId();
			}
		}
		return $map;
	}

	/**
	 * Copy the labels scoped to the source list onto the copy.
	 *
	 * @return array<int, int> Source label id → the copy's label id.
	 */
	private function duplicateListLabels(int $houseId, int $sourceId, int $copyId, int $now): array {
		$map = [];
		foreach ($this->labelMapper->findByHouse($houseId) as $label) {
			if ((int)$label->getListId() === $sourceId) {
				$map[(int)$label->getId()] = (int)$this->taxonomy->copyLabel($label, $copyId, $now)->getId();
			}
		}
		return $map;
	}

	/**
	 * Copy the custom-field definitions scoped to the source list onto the copy,
	 * along with each definition's select options.
	 *
	 * @return array{0: array<int, int>, 1: array<int, int>} Source field id → the
	 *                                                       copy's field id, and source option id → the copy's option id.
	 */
	private function duplicateListFields(int $houseId, int $sourceId, int $copyId, int $now): array {
		$fieldMap = [];
		$optionMap = [];
		foreach ($this->fieldDefMapper->findByHouse($houseId) as $definition) {
			if ((int)$definition->getListId() !== $sourceId || $definition->getDeletedAt() !== null) {
				continue;
			}
			[$copy, $options] = $this->taxonomy->copyField($definition, $copyId, $now);
			$fieldMap[(int)$definition->getId()] = (int)$copy->getId();
			$optionMap += $options;
		}
		return [$fieldMap, $optionMap];
	}

	/**
	 * Copy one item onto the duplicated list, rewriting every reference that the
	 * duplication remapped.
	 *
	 * @param callable(int $fileId, string $ownerUid): ?int $duplicateImage
	 * @param array{categories: array<int, int>, labels: array<int, int>, fields: array<int, int>, options: array<int, int>} $maps
	 */
	private function duplicateItemInto(
		ChecklistItem $source,
		Checklist $sourceList,
		Checklist $target,
		bool $keepDone,
		?string $addedBy,
		int $now,
		callable $duplicateImage,
		array $maps,
	): void {
		$copy = new ChecklistItem();
		$copy->setListId((int)$target->getId());
		$copy->setName($source->getName());
		$copy->setDescription($source->getDescription());
		$sourceCategoryId = $source->getCategoryId();
		$copy->setCategoryId(
			$sourceCategoryId !== null ? ($maps['categories'][$sourceCategoryId] ?? $sourceCategoryId) : null,
		);
		$copy->setQuantity($source->getQuantity());
		$copy->setBarcode($source->getBarcode());
		$copy->setSortOrder($source->getSortOrder());
		$copy->setAddedBy($addedBy);
		$copy->setCreatedAt($now);
		$copy->setUpdatedAt($now);
		$this->crossItemInto($copy, $source, $sourceList, $target, $keepDone, $now);

		$sourceImageFileId = $source->getImageFileId();
		$sourceImageOwner = $source->getImageUploadedBy();
		if ($sourceImageFileId !== null && $sourceImageOwner !== null) {
			$newFileId = $duplicateImage($sourceImageFileId, $sourceImageOwner);
			$copy->setImageFileId($newFileId);
			$copy->setImageUploadedBy($newFileId !== null ? $addedBy : null);
		}

		$saved = $this->itemMapper->insert($copy);
		$savedId = (int)$saved->getId();
		$sourceId = (int)$source->getId();

		$this->itemStoreMapper->setStoresForItem($savedId, $this->itemStoreMapper->findStoreIdsForItem($sourceId));
		$this->itemLabelMapper->setLabelsForItem($savedId, array_map(
			static fn (int $labelId): int => $maps['labels'][$labelId] ?? $labelId,
			$this->itemLabelMapper->findLabelIdsForItem($sourceId),
		));
		$this->itemPriceMapper->setPricesForItem($savedId, $this->itemPriceMapper->findForItem($sourceId));

		$values = [];
		foreach ($this->fieldValueMapper->findForItem($sourceId) as $value) {
			$fieldId = (int)$value['fieldId'];
			$value['fieldId'] = $maps['fields'][$fieldId] ?? $fieldId;
			$optionId = $value['valueOptionId'] ?? null;
			if ($optionId !== null) {
				$value['valueOptionId'] = $maps['options'][(int)$optionId] ?? $optionId;
			}
			$values[] = $value;
		}
		if ($values !== []) {
			$rearmed = $this->fieldValueMapper->setValuesForItem($savedId, $values);
			$this->fieldReminders->onValuesRearmed($savedId, $rearmed);
		}
	}

	// ----- Items -----

	/**
	 * List items for a list, auto-unchecking any recurring items whose next_due_at has passed.
	 *
	 * @return ChecklistItem[]
	 */
	public function listItems(int $listId, string $sortBy = 'custom', string $categorySort = 'name_asc', ?int $now = null): array {
		// Eagerly reopen any due recurring items in this list before returning.
		$this->reopenDueItems($now);
		return $this->itemMapper->findByList($listId, $sortBy, $categorySort);
	}

	/**
	 * List non-deleted items from every non-deleted list of a kind in the
	 * house. Used by the meta "All checklists" and "All inventories" views —
	 * sort_order is per-list, so "custom" is not a supported sort here.
	 *
	 * @param 'checklist'|'template'|'inventory' $kind
	 * @return ChecklistItem[]
	 */
	public function listItemsForHouse(int $houseId, string $sortBy = 'newest', string $categorySort = 'name_asc', ?int $now = null, string $kind = Checklist::KIND_CHECKLIST): array {
		$this->reopenDueItems($now);
		return $this->itemMapper->findByHouse($houseId, $sortBy, $categorySort, $kind);
	}

	/**
	 * List soft-deleted items for a list. Most recently deleted first.
	 *
	 * @return ChecklistItem[]
	 */
	public function listDeletedItems(int $listId): array {
		return $this->itemMapper->findDeletedByList($listId);
	}

	/**
	 * How many live items on each inventory need restocking: low, out,
	 * expiring or expired. Inventories with none are left out.
	 *
	 * @param Checklist[] $inventories
	 * @return array<int, int>
	 */
	public function countNeedsRestock(array $inventories): array {
		$leadDays = [];
		foreach ($inventories as $inventory) {
			$leadDays[(int)$inventory->getId()] = $inventory->expiryLeadDays();
		}
		$today = StockRules::today();
		$counts = [];
		foreach ($this->itemMapper->findStockByLists(array_keys($leadDays)) as $listId => $items) {
			$lead = $leadDays[$listId] ?? Checklist::DEFAULT_EXPIRY_LEAD_DAYS;
			$count = count(array_filter($items, static fn (array $item): bool => StockRules::needsRestock($item)
				|| StockRules::expiryNeedsRestock(StockRules::expiryStatus($item, $lead, $today))));
			if ($count > 0) {
				$counts[$listId] = $count;
			}
		}
		return $counts;
	}

	public function getItem(int $itemId, bool $includeDeleted = false): ChecklistItem {
		try {
			return $this->itemMapper->findById($itemId, $includeDeleted);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Item not found');
		}
	}

	public function addItem(int $listId, array $data, ?string $addedBy = null): ChecklistItem {
		$list = $this->getList($listId);

		$name = trim((string)($data['name'] ?? ''));
		if ($name === '') {
			throw new \InvalidArgumentException('Item name cannot be empty');
		}

		$rrule = isset($data['rrule']) && is_string($data['rrule']) && trim($data['rrule']) !== ''
			? trim($data['rrule'])
			: null;
		if ($rrule !== null) {
			$this->recurrence->validate($rrule);
		}

		$now = time();
		$item = new ChecklistItem();
		$item->setListId($listId);
		$item->setName($name);
		$item->setDescription($this->strOrNull($data['description'] ?? null));
		$item->setCategoryId($this->intOrNull($data['categoryId'] ?? null));
		$item->setQuantity($this->strOrNull($data['quantity'] ?? null));
		$item->setDone(false);
		$item->setDoneAt(null);
		$item->setDoneBy(null);
		$item->setRrule($rrule);
		$repeatFromCompletion = !empty($data['repeatFromCompletion']);
		$item->setRepeatFromCompletion($repeatFromCompletion);
		$item->setDeleteOnDone(!empty($data['deleteOnDone']));
		// For fixed-schedule items, compute the first due time immediately. Only
		// checklists run recurrence; other kinds keep the rule without a schedule.
		if ($list->isChecklist() && $rrule !== null && !$repeatFromCompletion) {
			$item->setNextDueAt($this->computeNextDueAt($item, $now)?->getTimestamp());
		} else {
			$item->setNextDueAt(null);
		}
		$item->setImageFileId($this->intOrNull($data['imageFileId'] ?? null));
		$item->setImageUploadedBy($this->strOrNull($data['imageUploadedBy'] ?? null));
		$item->setAddedBy($addedBy);
		$item->setBarcode($this->strOrNull($data['barcode'] ?? null));
		if ($list->getKind() === Checklist::KIND_INVENTORY) {
			$this->applyStock($item, [
				'stockMode' => $data['stockMode'] ?? StockRules::MODE_COUNT,
				'stockLevel' => $data['stockLevel'] ?? null,
				'target' => $data['target'] ?? null,
				'reorderPoint' => $data['reorderPoint'] ?? null,
			]);
			if ($item->getStockMode() === StockRules::MODE_COUNT) {
				$item->setQuantity(StockRules::startingOnHand($item->getQuantity(), $item->getTarget()));
				$item->setTarget(StockRules::startingTarget($item->getQuantity(), $item->getTarget()));
			}
			$this->applyExpiry($item, array_filter(
				array_intersect_key($data, array_flip(['expiresAt', 'shelfLifeDays'])),
				static fn (mixed $v): bool => $v !== null,
			));
		} elseif ($list->getKind() === Checklist::KIND_TEMPLATE) {
			$this->applyTemplateStock($item, array_intersect_key($data, array_flip(['stockMode', 'target', 'reorderPoint', 'shelfLifeDays'])));
		}
		if (isset($data['sortOrder'])) {
			$item->setSortOrder((int)$data['sortOrder']);
		} else {
			// Append at the bottom of the list's custom order rather than colliding
			// on 0, so a new item lands predictably last even after a manual reorder.
			$max = $this->itemMapper->maxSortOrder($listId);
			$item->setSortOrder($max === null ? 0 : $max + 1);
		}
		$item->setCreatedAt($now);
		$item->setUpdatedAt($now);
		$saved = $this->itemMapper->insert($item);
		if (array_key_exists('storeIds', $data)) {
			$this->itemStoreMapper->setStoresForItem((int)$saved->getId(), $this->toIntList($data['storeIds']));
		}
		if (array_key_exists('labelIds', $data)) {
			$this->itemLabelMapper->setLabelsForItem((int)$saved->getId(), $this->toIntList($data['labelIds']));
		}
		if (array_key_exists('prices', $data)) {
			$this->itemPriceMapper->setPricesForItem((int)$saved->getId(), $this->normalizePrices($data['prices']));
		}
		if (array_key_exists('customFields', $data)) {
			$rearmed = $this->fieldValueMapper->setValuesForItem((int)$saved->getId(), (array)$data['customFields']);
			$this->fieldReminders->onValuesRearmed((int)$saved->getId(), $rearmed);
		}
		$this->onItemSaved($saved, $list);
		return $saved;
	}

	/**
	 * Let the item pair with same-name items by stock link, after it is
	 * created or renamed.
	 */
	private function onItemSaved(ChecklistItem $item, Checklist $list): void {
		if ($list->getKind() === Checklist::KIND_INVENTORY) {
			$this->stockLinks->onInventoryItemSaved($item, $list);
		} elseif ($list->isChecklist()) {
			$this->stockLinks->onChecklistRowSaved($item, $list);
		}
	}

	public function updateItem(int $itemId, array $patch): ChecklistItem {
		$item = $this->getItem($itemId);
		$sourceListId = $item->getListId();
		$renamed = false;
		$wasEmpty = StockRules::isEmpty(self::stockOf($item));

		if (isset($patch['name'])) {
			$name = trim((string)$patch['name']);
			if ($name === '') {
				throw new \InvalidArgumentException('Item name cannot be empty');
			}
			$renamed = $name !== $item->getName();
			$item->setName($name);
		}
		if (array_key_exists('description', $patch)) {
			$item->setDescription($this->strOrNull($patch['description']));
		}
		if (array_key_exists('categoryId', $patch)) {
			$item->setCategoryId($this->intOrNull($patch['categoryId']));
		}
		$quantityChanged = false;
		if (array_key_exists('quantity', $patch)) {
			$quantity = $this->strOrNull($patch['quantity']);
			$quantityChanged = $quantity !== $item->getQuantity();
			$item->setQuantity($quantity);
		}
		if (array_key_exists('rrule', $patch)) {
			$rrule = $patch['rrule'];
			if ($rrule === null || (is_string($rrule) && trim($rrule) === '')) {
				$item->setRrule(null);
				// Clearing recurrence also clears any scheduled re-open.
				if ($item->getDone()) {
					$item->setNextDueAt(null);
				}
			} else {
				$rrule = trim((string)$rrule);
				$this->recurrence->validate($rrule);
				$item->setRrule($rrule);
			}
		}
		if (array_key_exists('repeatFromCompletion', $patch)) {
			$item->setRepeatFromCompletion((bool)$patch['repeatFromCompletion']);
		}
		if (array_key_exists('deleteOnDone', $patch)) {
			$item->setDeleteOnDone((bool)$patch['deleteOnDone']);
		}
		if (array_key_exists('imageFileId', $patch)) {
			$item->setImageFileId($this->intOrNull($patch['imageFileId']));
		}
		if (array_key_exists('barcode', $patch)) {
			$item->setBarcode($this->strOrNull($patch['barcode']));
		}
		if (array_key_exists('imageUploadedBy', $patch)) {
			$v = $patch['imageUploadedBy'];
			$item->setImageUploadedBy(is_string($v) && $v !== '' ? $v : null);
		}
		$stock = array_intersect_key($patch, array_flip(['stockMode', 'stockLevel', 'target', 'reorderPoint', 'expiresAt', 'shelfLifeDays']));
		if ($stock !== []) {
			if ($this->getList($item->getListId(), includeDeleted: true)->getKind() === Checklist::KIND_TEMPLATE) {
				unset($stock['stockLevel'], $stock['expiresAt']);
				$this->applyTemplateStock($item, $stock);
			} else {
				$expiry = array_intersect_key($stock, array_flip(['expiresAt', 'shelfLifeDays']));
				$stock = array_diff_key($stock, $expiry);
				if ($stock !== []) {
					$this->applyStock($item, $stock, array_key_exists('quantity', $patch));
				}
				$this->applyExpiry($item, $expiry);
			}
		}
		// If already done and rrule or mode changed, recompute next due.
		if ($item->getDone() && $item->getRrule() !== null
			&& (array_key_exists('rrule', $patch) || array_key_exists('repeatFromCompletion', $patch))) {
			$item->setNextDueAt($this->computeNextDueAt($item, time())?->getTimestamp());
		}
		// Only a repeating item has a due date to move.
		if (array_key_exists('nextDueAt', $patch) && $item->getRrule() !== null) {
			$item->setNextDueAt($this->intOrNull($patch['nextDueAt']));
		}
		if (isset($patch['listId'])) {
			$targetListId = (int)$patch['listId'];
			$this->assertSameKind($item->getListId(), $targetListId);
			if ($targetListId !== $sourceListId) {
				$this->carryScopedTaxonomy($item, $sourceListId, $this->getList($targetListId), time());
			}
			$item->setListId($targetListId);
		}
		$moved = $item->getListId() !== $sourceListId;
		if (isset($patch['sortOrder'])) {
			$item->setSortOrder((int)$patch['sortOrder']);
		}
		$autoLinkOn = false;
		if (array_key_exists('autoLink', $patch) && $patch['autoLink'] !== null) {
			$autoLinkOn = (bool)$patch['autoLink'] && !$item->autoLinks();
			$item->setAutoLink((bool)$patch['autoLink']);
		}
		if ($item->getListId() === $sourceListId && $this->getList($sourceListId, includeDeleted: true)->isChecklist()) {
			if ($quantityChanged && $this->itemMapper->findLinkedTo([(int)$item->getId()]) !== []) {
				$item->setQuantityPinned(true);
			}
			if (array_key_exists('quantityPinned', $patch) && $patch['quantityPinned'] !== null) {
				$item->setQuantityPinned((bool)$patch['quantityPinned']);
			}
		}

		// Stock raised by hand from empty is new stock, so it gets a fresh date.
		// A raise onto stock already there may be a recount, so the date is
		// left for the member to renew.
		if ($wasEmpty && $item->getListId() === $sourceListId
			&& !array_key_exists('expiresAt', $patch) && !array_key_exists('shelfLifeDays', $patch)
			&& $this->getList($sourceListId, includeDeleted: true)->getKind() === Checklist::KIND_INVENTORY
			&& !StockRules::isEmpty(self::stockOf($item))) {
			$item->setExpiresAt(StockRules::renewedExpiry($item->getShelfLifeDays(), StockRules::today()));
		}

		$item->setUpdatedAt(time());
		$this->itemMapper->update($item);
		$list = $this->getList($item->getListId(), includeDeleted: true);
		if ($item->getListId() !== $sourceListId) {
			$this->stockLinks->onItemMoved($item, $this->getList($sourceListId, includeDeleted: true), $list);
		}
		if ($renamed || $autoLinkOn) {
			$this->onItemSaved($item, $list);
		}
		if (array_key_exists('storeIds', $patch)) {
			$this->itemStoreMapper->setStoresForItem((int)$item->getId(), $this->toIntList($patch['storeIds']));
		}
		// Labels and values sent along with a move may still name the old list's own.
		$houseId = (int)$list->getHouseId();
		$listId = (int)$list->getId();
		if (array_key_exists('labelIds', $patch)) {
			$labelIds = $this->toIntList($patch['labelIds']);
			if ($moved) {
				$labelIds = $this->taxonomy->labelIdsFor($labelIds, $houseId, $sourceListId, $listId, time());
			}
			$this->itemLabelMapper->setLabelsForItem((int)$item->getId(), $labelIds);
		}
		// The whole price set is replaced when 'prices' is present in the patch.
		if (array_key_exists('prices', $patch)) {
			$this->itemPriceMapper->setPricesForItem((int)$item->getId(), $this->normalizePrices($patch['prices']));
		}
		// Likewise, the whole custom-field value set is replaced when present.
		if (array_key_exists('customFields', $patch)) {
			/** @var list<array<string, mixed>> $values */
			$values = array_values(array_filter((array)$patch['customFields'], 'is_array'));
			if ($moved) {
				$values = $this->taxonomy->fieldValuesFor($values, $houseId, $sourceListId, $listId, time());
			}
			$rearmed = $this->fieldValueMapper->setValuesForItem((int)$item->getId(), $values);
			$this->fieldReminders->onValuesRearmed((int)$item->getId(), $rearmed);
		}
		// A linked inventory item and its checklist item are one product.
		$productFields = array_values(array_filter(
			LinkedProductService::FIELDS,
			static fn (string $field): bool => array_key_exists($field, $patch) && ($field !== 'name' || $renamed),
		));
		$this->linkedProducts->afterChange($item, $productFields);
		return $item;
	}

	/**
	 * Make a newly linked inventory item and checklist item agree on what
	 * either leaves empty. See {@see LinkedProductService::align()}.
	 */
	public function alignLinkedProduct(ChecklistItem $item, ChecklistItem $row): void {
		$this->linkedProducts->align($item, $row);
	}

	/**
	 * Batch reorder items within a list.
	 *
	 * @param int $listId List id.
	 * @param array<array{id: int, sortOrder: int}> $items Reorder entries.
	 */
	public function reorderItems(int $listId, array $items): void {
		// A reseed rewrites every row's sort_order, so run the per-row updates in
		// one transaction rather than issuing each UPDATE unguarded.
		$this->atomic(function () use ($listId, $items): void {
			foreach ($items as $entry) {
				$id = (int)($entry['id'] ?? 0);
				$sortOrder = (int)($entry['sortOrder'] ?? 0);
				if ($id <= 0) {
					continue;
				}
				try {
					$item = $this->itemMapper->findById($id);
				} catch (DoesNotExistException) {
					continue;
				}
				if ($item->getListId() !== $listId) {
					continue;
				}
				$item->setSortOrder($sortOrder);
				$item->setUpdatedAt(time());
				$this->itemMapper->update($item);
			}
		}, $this->db);
	}

	/**
	 * Move a batch of items to a target list of any kind. Missing items are
	 * skipped. Items crossing kinds follow {@see crossItemInto()}; within a kind
	 * only the list changes. Returns the updated items in the same order as
	 * the input ids (skipping any that no longer exist).
	 *
	 * @param list<int> $itemIds
	 * @return ChecklistItem[]
	 */
	public function moveItems(array $itemIds, int $targetListId): array {
		$target = $this->getList($targetListId);
		$now = time();
		return $this->atomic(function () use ($itemIds, $target, $targetListId, $now): array {
			$updated = [];
			$sourceLists = [];
			foreach ($itemIds as $itemId) {
				try {
					$item = $this->getItem((int)$itemId);
				} catch (NotFoundException) {
					continue;
				}
				$wasDone = $item->getDone();
				$sourceList = $sourceLists[$item->getListId()] ??= $this->getList($item->getListId(), includeDeleted: true);
				if ($sourceList->getKind() !== $target->getKind()) {
					$this->crossItemInto($item, $item, $sourceList, $target, keepDone: true, now: $now);
				}
				$this->carryScopedTaxonomy($item, (int)$sourceList->getId(), $target, $now);
				$item->setListId($targetListId);
				$item->setUpdatedAt($now);
				$this->itemMapper->update($item);
				if ($wasDone && !$item->getDone()) {
					$this->fieldReminders->onItemDoneChanged((int)$item->getId(), false);
				}
				if ($sourceList->getId() !== $target->getId()) {
					$this->stockLinks->onItemMoved($item, $sourceList, $target);
				}
				$updated[] = $item;
			}
			return $updated;
		}, $this->db);
	}

	/**
	 * Point the category, labels and custom-field values of an item moving off
	 * `$fromListId` at ones `$target` can use
	 * ({@see ScopedTaxonomyService::categoryIdFor()}). The category is set on
	 * `$item` for the caller to save; labels and values are written here.
	 */
	private function carryScopedTaxonomy(ChecklistItem $item, int $fromListId, Checklist $target, int $now): void {
		$houseId = (int)$target->getHouseId();
		$targetId = (int)$target->getId();
		$itemId = (int)$item->getId();
		$item->setCategoryId($this->taxonomy->categoryIdFor($item->getCategoryId(), $houseId, $fromListId, $targetId, $now));

		$labelIds = array_values(array_map('intval', $this->itemLabelMapper->findLabelIdsForItem($itemId)));
		$carriedLabels = $this->taxonomy->labelIdsFor($labelIds, $houseId, $fromListId, $targetId, $now);
		if ($carriedLabels !== $labelIds) {
			$this->itemLabelMapper->setLabelsForItem($itemId, $carriedLabels);
		}

		$values = $this->fieldValueMapper->findForItem($itemId);
		$carriedValues = $this->taxonomy->fieldValuesFor($values, $houseId, $fromListId, $targetId, $now);
		if ($carriedValues !== $values) {
			$rearmed = $this->fieldValueMapper->setValuesForItem($itemId, $carriedValues);
			$this->fieldReminders->onValuesRearmed($itemId, $rearmed);
		}
	}

	/**
	 * Assign (or clear, when $categoryId is null) a category on a batch of
	 * items. Missing items are skipped. Returns the updated items.
	 *
	 * @param list<int> $itemIds
	 * @return ChecklistItem[]
	 */
	public function setItemsCategory(array $itemIds, ?int $categoryId): array {
		$updated = [];
		foreach ($itemIds as $itemId) {
			try {
				$updated[] = $this->updateItem((int)$itemId, ['categoryId' => $categoryId]);
			} catch (NotFoundException) {
				continue;
			}
		}
		return $updated;
	}

	/**
	 * Replace the set of stores attached to a batch of items. Missing items are
	 * skipped. Returns the updated items.
	 *
	 * @param list<int> $itemIds
	 * @param int[] $storeIds
	 * @return ChecklistItem[]
	 */
	public function setItemsStore(array $itemIds, array $storeIds): array {
		$updated = [];
		foreach ($itemIds as $itemId) {
			try {
				$updated[] = $this->updateItem((int)$itemId, ['storeIds' => $storeIds]);
			} catch (NotFoundException) {
				continue;
			}
		}
		return $updated;
	}

	/**
	 * Replace the set of labels attached to a batch of items. Missing items are
	 * skipped. Returns the updated items.
	 *
	 * @param list<int> $itemIds
	 * @param int[] $labelIds
	 * @return ChecklistItem[]
	 */
	public function setItemsLabels(array $itemIds, array $labelIds): array {
		$updated = [];
		foreach ($itemIds as $itemId) {
			try {
				$updated[] = $this->updateItem((int)$itemId, ['labelIds' => $labelIds]);
			} catch (NotFoundException) {
				continue;
			}
		}
		return $updated;
	}

	/**
	 * Soft-delete a batch of items. Missing items are skipped.
	 *
	 * @param list<int> $itemIds
	 */
	public function deleteItems(array $itemIds): void {
		foreach ($itemIds as $itemId) {
			try {
				$this->deleteItem((int)$itemId);
			} catch (NotFoundException) {
				continue;
			}
		}
	}

	/**
	 * Permanently delete a batch of items, bypassing the trash. Missing items
	 * are skipped.
	 *
	 * @param list<int> $itemIds
	 */
	public function permanentlyDeleteItems(array $itemIds): void {
		foreach ($itemIds as $itemId) {
			try {
				$this->permanentlyDeleteItem((int)$itemId);
			} catch (NotFoundException) {
				continue;
			}
		}
	}

	public function toggleItem(int $itemId, string $uid, ?int $now = null): ChecklistItem {
		$item = $this->getItem($itemId);
		$list = $this->getList($item->getListId(), includeDeleted: true);
		if (!$list->isChecklist()) {
			throw new \InvalidArgumentException('Only checklist items can be checked off');
		}
		$now ??= time();

		if (!$item->getDone()) {
			// Linking first, while the row still reads as open, so a tick that
			// pairs an unlinked row counts as that item's purchase.
			$this->stockLinks->onChecklistRowSaved($item, $list);
			return $this->markDone($item, $uid, $now);
		}
		$this->markUndone($item, $now);
		$item->setMemberReopened(true);
		$this->itemMapper->update($item);
		$this->fieldReminders->onItemDoneChanged((int)$item->getId(), false);
		return $item;
	}

	/**
	 * Mark a checklist item done because nothing linked to it needs restocking
	 * any more. It goes through the same path as a member's tick ("Once" items
	 * go to the trash, recurring ones schedule their reopen), but nobody is
	 * credited with it.
	 */
	public function systemDone(ChecklistItem $item, ?int $now = null): ChecklistItem {
		return $this->markDone($item, null, $now ?? time());
	}

	/**
	 * Put a checklist item back in play for a restock sync: out of the archive
	 * and unchecked. Unlike a member's uncheck, stock recovering can still tick
	 * it off again.
	 */
	public function reviveForRestock(ChecklistItem $item, ?int $now = null): ChecklistItem {
		$now ??= time();
		$wasDone = $item->getDone();
		$item->setArchivedAt(null);
		if ($wasDone) {
			$this->markUndone($item, $now);
		}
		$item->setUpdatedAt($now);
		$this->itemMapper->update($item);
		if ($wasDone) {
			$this->fieldReminders->onItemDoneChanged((int)$item->getId(), false);
		}
		return $item;
	}

	/**
	 * `$uid` is who ticked it, or null when nobody did. Being done ends a
	 * quantity pinned by hand and a member's reopen. A tick that restocks
	 * records it afterwards, replacing any earlier record.
	 */
	private function markDone(ChecklistItem $item, ?string $uid, int $now): ChecklistItem {
		$item->setDone(true);
		$item->setDoneAt($now);
		$item->setDoneBy($uid);
		$item->setQuantityPinned(false);
		$item->setMemberReopened(false);
		$item->setRestock(null);
		$item->setUpdatedAt($now);
		// "Once" items are soft-deleted from the list when marked done. The
		// row stays in the DB (deleted_at set) so it can be surfaced in a
		// trash view, while default queries hide it.
		if ($item->getDeleteOnDone()) {
			$item->setDeletedAt($now);
			$this->itemMapper->update($item);
			$this->fieldReminders->onItemDeleted((int)$item->getId());
			$this->stampListCompletion((int)$item->getListId(), $now);
			return $item;
		}
		if ($item->getRrule() !== null) {
			$item->setNextDueAt($this->computeNextDueAt($item, $now)?->getTimestamp());
		}
		$this->itemMapper->update($item);
		$this->fieldReminders->onItemDoneChanged((int)$item->getId(), true);
		$this->stampListCompletion((int)$item->getListId(), $now);
		return $item;
	}

	/**
	 * Unchecking drops what the tick restocked. Only a member's uncheck takes
	 * it back out of stock ({@see RestockService}), and it reads the record
	 * before calling here.
	 */
	private function markUndone(ChecklistItem $item, int $now): void {
		$item->setDone(false);
		$item->setDoneAt(null);
		$item->setDoneBy(null);
		$item->setNextDueAt(null);
		$item->setRestock(null);
		$item->setUpdatedAt($now);
	}

	/**
	 * Record that the list reached a fully-checked state, if it just did.
	 *
	 * Called after the item write lands, so the item that triggered it is already
	 * out of the open count. The stamp is a record of completion, not a state
	 * flag: reopening an item or adding a new one leaves it standing, so a list
	 * that was signed off still shows when that happened.
	 */
	private function stampListCompletion(int $listId, int $now): void {
		if ($this->itemMapper->countOpenByList($listId) > 0) {
			return;
		}
		try {
			$list = $this->listMapper->findById($listId);
		} catch (DoesNotExistException) {
			return;
		}
		$list->setLastCompletedAt($now);
		$list->setUpdatedAt($now);
		$this->listMapper->update($list);
	}

	/**
	 * Clear the done-state on a batch of items (bulk "uncheck all"). Mirrors the
	 * uncheck branch of {@see toggleItem} per item: done → not done, clearing
	 * done_at / done_by / next_due_at. Items that are already unchecked are left
	 * untouched (idempotent). "Once" items were soft-deleted on completion so they
	 * are not among a list's checked items and are never resurrected here. Runs in
	 * one transaction; returns only the items that actually changed.
	 *
	 * @param int[] $itemIds
	 * @return ChecklistItem[]
	 */
	public function uncheckItems(array $itemIds, ?int $now = null): array {
		$now ??= time();
		return $this->atomic(function () use ($itemIds, $now): array {
			$changed = [];
			foreach ($itemIds as $rawId) {
				try {
					$item = $this->getItem((int)$rawId);
				} catch (NotFoundException) {
					continue;
				}
				if (!$item->getDone()) {
					continue;
				}
				$this->markUndone($item, $now);
				$item->setMemberReopened(true);
				$this->itemMapper->update($item);
				$this->fieldReminders->onItemDoneChanged((int)$item->getId(), false);
				$changed[] = $item;
			}
			return $changed;
		}, $this->db);
	}

	/**
	 * Compute the next due time for an item that was just marked done, reopened,
	 * or copied.
	 *
	 * The stored next_due_at is the raw RRULE occurrence — the house reopen time
	 * of day is NOT baked in here. The background job applies the reopen time
	 * live (see isDueToReopen), so a change to the setting takes effect on the
	 * next run instead of after a full recurrence cycle.
	 *
	 * - "from completion" mode: interval counts from now.
	 * - "fixed schedule", sub-daily rule (hourly/minutely): next occurrence
	 *   strictly after now.
	 * - "fixed schedule", day-granular rule: next occurrence strictly after the
	 *   end of today, so an early reopen at the reopen time does not re-fire the
	 *   same day.
	 */
	private function computeNextDueAt(ChecklistItem $item, int $now): ?\DateTimeImmutable {
		$rrule = $item->getRrule();
		if ($rrule === null) {
			return null;
		}
		if ($item->getRepeatFromCompletion()) {
			$nowDt = (new \DateTimeImmutable())->setTimestamp($now);
			return $this->recurrence->computeNextOccurrence($rrule, $nowDt);
		}
		$anchor = (new \DateTimeImmutable())->setTimestamp($item->getCreatedAt() ?: $now);
		if ($this->recurrence->isSubDaily($rrule)) {
			$after = (new \DateTimeImmutable())->setTimestamp($now);
			return $this->recurrence->nextOccurrenceAfter($rrule, $anchor, $after);
		}
		$endOfToday = $this->startOfDay($now, $this->zoneForItem($item))->modify('+1 day')->modify('-1 second');
		return $this->recurrence->nextOccurrenceAfter($rrule, $anchor, $endOfToday);
	}

	/**
	 * Whether a due-candidate item should reopen (or re-nudge) at $now.
	 *
	 * Sub-daily rules fire at their exact next_due_at. Day-granular rules fire
	 * once their occurrence day has arrived AND $now is past the house's
	 * configured reopen time — applied live here, never baked into next_due_at,
	 * so changing the setting takes effect immediately.
	 */
	private function isDueToReopen(ChecklistItem $item, int $now): bool {
		$nextDue = $item->getNextDueAt();
		$rrule = $item->getRrule();
		if ($nextDue === null || $rrule === null) {
			return false;
		}
		if ($this->recurrence->isSubDaily($rrule)) {
			return $nextDue <= $now;
		}
		$startOfToday = $this->startOfDay($now, $this->zoneForItem($item));
		$startOfTomorrow = $startOfToday->modify('+1 day')->getTimestamp();
		if ($nextDue >= $startOfTomorrow) {
			// The occurrence day has not arrived yet.
			return false;
		}
		$minutes = $this->reopenTimeMinutes($item);
		return $now >= HouseTimeZone::atMinutes($startOfToday, $minutes)->getTimestamp();
	}

	/**
	 * The house reopen time (minutes since midnight) for an item's list, falling
	 * back to the default when the house cannot be resolved.
	 */
	private function reopenTimeMinutes(ChecklistItem $item): int {
		$house = $this->houseForItem($item);
		return $house !== null ? $house->getRecurrenceTime() : House::DEFAULT_RECURRENCE_TIME;
	}

	private function zoneForItem(ChecklistItem $item): \DateTimeZone {
		return HouseTimeZone::of($this->houseForItem($item));
	}

	private function startOfDay(int $timestamp, \DateTimeZone $zone): \DateTimeImmutable {
		return HouseTimeZone::startOfDay($timestamp, $zone);
	}

	/**
	 * Tomorrow starts within 25 hours (a daylight-saving day included) in every
	 * timezone, so this bound covers each house's today; isDueToReopen() then
	 * checks the item's own house day.
	 */
	private function candidateThreshold(int $now): int {
		return $now + 25 * 3600;
	}

	/**
	 * Resolve the house owning an item's list, memoized per list. Returns null
	 * when the list or house no longer exists.
	 */
	private function houseForItem(ChecklistItem $item): ?House {
		$listId = $item->getListId();
		if (array_key_exists($listId, $this->houseByList)) {
			return $this->houseByList[$listId];
		}
		try {
			$list = $this->listMapper->findById($listId, true);
			$house = $this->houseMapper->findById($list->getHouseId());
		} catch (\Throwable) {
			$house = null;
		}
		$this->houseByList[$listId] = $house;
		return $house;
	}

	/**
	 * Reopen recurring items that are due today, once $now is past each house's
	 * reopen time.
	 *
	 * Candidates are fetched broadly (occurrence day today or earlier); the
	 * reopen time is applied live per house in isDueToReopen, so a setting change
	 * takes effect on the next run without waiting for a full cycle.
	 *
	 * Called both lazily from listItems() and periodically by the background job.
	 *
	 * @return ChecklistItem[] The items that were reopened.
	 */
	public function reopenDueItems(?int $now = null): array {
		$now ??= time();
		$candidates = $this->itemMapper->findDueRecurring($this->candidateThreshold($now));
		$reopened = [];
		foreach ($candidates as $item) {
			if (!$this->isDueToReopen($item, $now)) {
				continue;
			}
			$item->setDone(false);
			$item->setDoneAt(null);
			$item->setDoneBy(null);
			$item->setMemberReopened(true);
			$item->setRestock(null);
			if ($item->getRepeatFromCompletion()) {
				// Completion-based: next interval starts when the user checks
				// the item off again, so clear the schedule for now.
				$item->setNextDueAt(null);
			} else {
				// Fixed schedule: advance to the next occurrence so the item
				// keeps cycling even if the user never interacts with it.
				$item->setNextDueAt($this->computeNextDueAt($item, $now)?->getTimestamp());
			}
			$item->setUpdatedAt($now);
			$this->itemMapper->update($item);
			$this->fieldReminders->onItemDoneChanged((int)$item->getId(), false);
			$reopened[] = $item;
		}
		return $reopened;
	}

	/**
	 * Advance fixed-schedule undone items whose occurrence day has arrived and
	 * are past their house reopen time.
	 *
	 * Unlike reopenDueItems(), these items are already undone — nothing to
	 * reopen. We just bump next_due_at to the next occurrence so the background
	 * job can re-notify on the next cycle. Gated by the same live reopen-time
	 * check as reopenDueItems().
	 *
	 * @return ChecklistItem[] The items whose schedule was advanced.
	 */
	public function advanceDueReminders(?int $now = null): array {
		$now ??= time();
		$candidates = $this->itemMapper->findDueFixedScheduleUndone($this->candidateThreshold($now));
		$advanced = [];
		foreach ($candidates as $item) {
			if (!$this->isDueToReopen($item, $now)) {
				continue;
			}
			$item->setNextDueAt($this->computeNextDueAt($item, $now)?->getTimestamp());
			$item->setUpdatedAt($now);
			$this->itemMapper->update($item);
			$advanced[] = $item;
		}
		return $advanced;
	}

	/**
	 * Create a fresh copy of an item on a target list. The copy carries over
	 * name, description, category, labels, custom fields, quantity, barcode,
	 * recurrence, delete-on-done and image references, but starts undone with
	 * no completion metadata. Categories, labels and fields scoped to the
	 * source list are matched or copied onto the target
	 * ({@see ScopedTaxonomyService::categoryIdFor()}). The caller is
	 * responsible for duplicating the image file (if any) and passing the new
	 * file id/owner.
	 */
	public function copyItem(
		int $itemId,
		int $targetListId,
		?string $addedBy,
		?int $imageFileId,
		?string $imageUploadedBy,
	): ChecklistItem {
		$source = $this->getItem($itemId);
		$target = $this->getList($targetListId);

		$now = time();
		$houseId = (int)$target->getHouseId();
		$sourceListId = (int)$source->getListId();
		$copy = new ChecklistItem();
		$copy->setListId($targetListId);
		$copy->setName($source->getName());
		$copy->setDescription($source->getDescription());
		$copy->setCategoryId($this->taxonomy->categoryIdFor($source->getCategoryId(), $houseId, $sourceListId, $targetListId, $now));
		$copy->setQuantity($source->getQuantity());
		$copy->setBarcode($source->getBarcode());
		$copy->setImageFileId($imageFileId);
		$copy->setImageUploadedBy($imageUploadedBy);
		$copy->setAddedBy($addedBy);
		$copy->setSortOrder(0);
		$copy->setCreatedAt($now);
		$copy->setUpdatedAt($now);
		$sourceList = $this->getList($sourceListId, includeDeleted: true);
		$this->crossItemInto($copy, $source, $sourceList, $target, keepDone: false, now: $now);
		$saved = $this->itemMapper->insert($copy);
		$this->itemStoreMapper->setStoresForItem(
			(int)$saved->getId(),
			$this->itemStoreMapper->findStoreIdsForItem((int)$source->getId()),
		);
		$this->itemLabelMapper->setLabelsForItem(
			(int)$saved->getId(),
			$this->taxonomy->labelIdsFor($this->itemLabelMapper->findLabelIdsForItem((int)$source->getId()), $houseId, $sourceListId, $targetListId, $now),
		);
		$this->itemPriceMapper->setPricesForItem(
			(int)$saved->getId(),
			$this->itemPriceMapper->findForItem((int)$source->getId()),
		);
		$this->fieldValueMapper->setValuesForItem(
			(int)$saved->getId(),
			$this->taxonomy->fieldValuesFor($this->fieldValueMapper->findForItem((int)$source->getId()), $houseId, $sourceListId, $targetListId, $now),
		);
		$this->onItemSaved($saved, $target);
		return $saved;
	}

	/**
	 * Set the fields that differ by kind on an item landing on `$target`, from
	 * the item it comes from. Crossing kinds keeps what fits, drops what does
	 * not, and defaults what is new:
	 *
	 * - Done state survives only checklist to checklist, and only when
	 *   `$keepDone`; anything else lands unchecked.
	 * - Recurrence and delete-on-done carry into checklists and templates, and
	 *   drop into inventories. Only a checklist schedules the next occurrence.
	 * - Stock follows {@see crossStockInto()}.
	 *
	 * `$item` may be `$source` itself (a move). Its created time must be set,
	 * since a fixed schedule counts from it.
	 */
	private function crossItemInto(ChecklistItem $item, ChecklistItem $source, Checklist $sourceList, Checklist $target, bool $keepDone, int $now): void {
		$done = $keepDone && $source->getDone() && $sourceList->isChecklist() && $target->isChecklist();

		$this->crossStockInto($item, $source, $sourceList, $target);

		if ($target->keepsRecurrence()) {
			$item->setRrule($source->getRrule());
			$item->setRepeatFromCompletion($source->getRepeatFromCompletion());
			$item->setDeleteOnDone($source->getDeleteOnDone());
		} else {
			$item->setRrule(null);
			$item->setRepeatFromCompletion(false);
			$item->setDeleteOnDone(false);
		}

		if ($done) {
			// Same rule and same completion time as the source, so its scheduled
			// reopen carries over unchanged.
			$item->setDone(true);
			$item->setDoneAt($source->getDoneAt());
			$item->setDoneBy($source->getDoneBy());
			$item->setNextDueAt($source->getNextDueAt());
			return;
		}
		$item->setDone(false);
		$item->setDoneAt(null);
		$item->setDoneBy(null);
		// An unchecked item on a fixed schedule gets its next occurrence now,
		// the same way a newly added one does.
		$item->setNextDueAt(
			$target->isChecklist() && $item->getRrule() !== null && !$item->getRepeatFromCompletion()
				? $this->computeNextDueAt($item, $now)?->getTimestamp()
				: null,
		);
	}

	/**
	 * Set an item's quantity and stock fields for the kind it lands on:
	 *
	 * - Onto an inventory from another kind, it starts full
	 *   ({@see StockRules::startFull()}), in the template item's stock mode or
	 *   else the inventory's default one.
	 * - Off an inventory onto a checklist, the quantity is what the checklist
	 *   row should ask for ({@see StockRules::checklistQuantity()}).
	 * - Off an inventory onto a template, the quantity is the full amount, and
	 *   the template keeps the mode, target and reorder point.
	 * - A template keeps its stock fields onto a template; a checklist has none.
	 * - The shelf life carries onto templates and inventories. The date stays
	 *   only inventory to inventory; arriving from a template, the item expires
	 *   a shelf life from today.
	 *
	 * `$item` may be `$source` itself, so the source is read before writing.
	 */
	private function crossStockInto(ChecklistItem $item, ChecklistItem $source, Checklist $sourceList, Checklist $target): void {
		$from = $sourceList->getKind();
		$to = $target->getKind();
		$shelfLife = $from !== Checklist::KIND_CHECKLIST && $to !== Checklist::KIND_CHECKLIST ? $source->getShelfLifeDays() : null;
		$expiresAt = null;
		if ($to === Checklist::KIND_INVENTORY) {
			$expiresAt = $from === Checklist::KIND_INVENTORY
				? $source->getExpiresAt()
				: ($shelfLife !== null ? StockRules::addDays(StockRules::today(), $shelfLife) : null);
		}
		$stock = [
			'stockMode' => $source->getStockMode(),
			'stockLevel' => $source->getStockLevel(),
			'quantity' => $source->getQuantity(),
			'target' => $source->getTarget(),
			'reorderPoint' => $source->getReorderPoint(),
		];
		if ($from === Checklist::KIND_INVENTORY) {
			$stock['stockMode'] = $stock['stockMode'] === StockRules::MODE_LEVEL ? StockRules::MODE_LEVEL : StockRules::MODE_COUNT;
		}

		if ($to === Checklist::KIND_INVENTORY) {
			if ($from !== Checklist::KIND_INVENTORY) {
				$isTemplate = $from === Checklist::KIND_TEMPLATE;
				$stock = StockRules::startFull(
					($isTemplate ? $stock['stockMode'] : null) ?? $this->defaultStockMode($target),
					$stock['quantity'],
					$isTemplate ? $stock['target'] : null,
					$isTemplate ? $stock['reorderPoint'] : null,
				);
			}
		} elseif ($to === Checklist::KIND_TEMPLATE) {
			if ($from === Checklist::KIND_INVENTORY) {
				$stock['quantity'] = StockRules::fullAmount($stock);
			} elseif ($from !== Checklist::KIND_TEMPLATE) {
				$stock['stockMode'] = $stock['target'] = $stock['reorderPoint'] = null;
			}
			$stock['stockLevel'] = null;
		} else {
			if ($from === Checklist::KIND_INVENTORY) {
				$stock['quantity'] = StockRules::checklistQuantity($stock);
			}
			$stock['stockMode'] = $stock['stockLevel'] = $stock['target'] = $stock['reorderPoint'] = null;
		}

		$item->setQuantity($stock['quantity']);
		$item->setStockMode($stock['stockMode']);
		$item->setStockLevel($stock['stockLevel']);
		$item->setTarget($stock['target']);
		$item->setReorderPoint($stock['reorderPoint']);
		$item->setShelfLifeDays($shelfLife);
		$item->setExpiresAt($expiresAt);
	}

	/**
	 * The stock mode the inventory's item defaults start new items in; count
	 * when it has none.
	 *
	 * @return 'count'|'level'
	 */
	public function defaultStockMode(Checklist $inventory): string {
		$entry = ItemDefaults::decode($inventory->getItemDefaults())[ItemDefaults::KEY_STOCK_MODE] ?? null;
		$mode = $entry !== null && $entry['mode'] !== ItemDefaults::MODE_NONE ? ($entry['value'] ?? null) : null;
		return $mode === StockRules::MODE_LEVEL ? StockRules::MODE_LEVEL : StockRules::MODE_COUNT;
	}

	/**
	 * A single item's list changes only within its kind, since each kind's
	 * resource only ever serves its own items. Crossing kinds goes through
	 * {@see moveItems()}.
	 */
	private function assertSameKind(int $sourceListId, int $targetListId): void {
		$target = $this->getList($targetListId);
		$source = $this->getList($sourceListId, includeDeleted: true);
		if ($source->getKind() !== $target->getKind()) {
			throw new \InvalidArgumentException('Items can only move or copy to a list of the same kind');
		}
	}

	public function deleteItem(int $itemId): void {
		$item = $this->getItem($itemId);
		$now = time();
		$item->setDeletedAt($now);
		$item->setUpdatedAt($now);
		$this->itemMapper->update($item);
		$this->fieldReminders->onItemDeleted((int)$item->getId());
	}

	/**
	 * Permanently remove an item, regardless of whether it is currently in
	 * trash. Bypasses the soft-delete row and erases it from the table.
	 */
	public function permanentlyDeleteItem(int $itemId): void {
		$item = $this->getItem($itemId, includeDeleted: true);
		$this->itemStoreMapper->deleteByItem((int)$item->getId());
		$this->itemLabelMapper->deleteByItem((int)$item->getId());
		$this->itemPriceMapper->deleteByItem((int)$item->getId());
		$this->fieldValueMapper->deleteByItem((int)$item->getId());
		$this->itemMapper->delete($item);
	}

	/**
	 * Restore a soft-deleted item by clearing its deleted_at marker.
	 */
	public function restoreItem(int $itemId): ChecklistItem {
		$item = $this->getItem($itemId, includeDeleted: true);
		$item->setDeletedAt(null);
		$item->setUpdatedAt(time());
		$this->itemMapper->update($item);
		return $item;
	}

	/**
	 * Hard-delete every soft-deleted item in the list.
	 */
	public function emptyTrash(int $listId): void {
		$this->itemMapper->emptyTrashForList($listId);
	}

	/**
	 * List archived items for a list. Most recently archived first.
	 *
	 * @return ChecklistItem[]
	 */
	public function listArchivedItems(int $listId): array {
		return $this->itemMapper->findArchivedByList($listId);
	}

	/**
	 * Archive an item by stamping its archived_at marker. Archived items are
	 * hidden from the active view but, unlike trash, are never auto-purged.
	 */
	public function archiveItem(int $itemId): ChecklistItem {
		$item = $this->getItem($itemId);
		$now = time();
		$item->setArchivedAt($now);
		$item->setUpdatedAt($now);
		$this->itemMapper->update($item);
		return $item;
	}

	/**
	 * Unarchive an item by clearing its archived_at marker.
	 */
	public function unarchiveItem(int $itemId): ChecklistItem {
		$item = $this->getItem($itemId);
		$item->setArchivedAt(null);
		$item->setUpdatedAt(time());
		$this->itemMapper->update($item);
		return $item;
	}

	/**
	 * Archive a batch of items. Missing items are skipped.
	 *
	 * @param list<int> $itemIds
	 */
	public function archiveItems(array $itemIds): void {
		foreach ($itemIds as $itemId) {
			try {
				$this->archiveItem((int)$itemId);
			} catch (NotFoundException) {
				continue;
			}
		}
	}

	/**
	 * Unarchive a batch of items. Missing items are skipped.
	 *
	 * @param list<int> $itemIds
	 */
	public function unarchiveItems(array $itemIds): void {
		foreach ($itemIds as $itemId) {
			try {
				$this->unarchiveItem((int)$itemId);
			} catch (NotFoundException) {
				continue;
			}
		}
	}

	/**
	 * Write the stock fields present in `$stock` onto an inventory item. On an
	 * existing item a change of stock mode first converts its values, and the
	 * fields sent alongside it win over the conversion; so does a quantity
	 * sent in the same update (`$keepQuantity`).
	 *
	 * @param array<array-key, mixed> $stock
	 */
	/**
	 * @return array{stockMode: ?string, stockLevel: ?string, quantity: ?string}
	 */
	private static function stockOf(ChecklistItem $item): array {
		return [
			'stockMode' => $item->getStockMode(),
			'stockLevel' => $item->getStockLevel(),
			'quantity' => $item->getQuantity(),
		];
	}

	private function applyStock(ChecklistItem $item, array $stock, bool $keepQuantity = false): void {
		$isNew = $item->getId() === null;
		if (array_key_exists('stockMode', $stock)) {
			$mode = $stock['stockMode'];
			if (!is_string($mode) || !in_array($mode, StockRules::MODES, true)) {
				throw new \InvalidArgumentException('Stock mode must be count or level');
			}
			$current = $item->getStockMode() === StockRules::MODE_LEVEL ? StockRules::MODE_LEVEL : StockRules::MODE_COUNT;
			if (!$isNew && $mode !== $current) {
				$converted = StockRules::convert([
					'stockMode' => $current,
					'stockLevel' => $item->getStockLevel(),
					'quantity' => $item->getQuantity(),
					'target' => $item->getTarget(),
					'reorderPoint' => $item->getReorderPoint(),
				], $mode);
				$item->setStockLevel($converted['stockLevel']);
				$item->setTarget($converted['target']);
				if (!$keepQuantity) {
					$item->setQuantity($converted['quantity']);
				}
			}
			$item->setStockMode($mode);
		}
		if (array_key_exists('stockLevel', $stock)) {
			$level = $stock['stockLevel'];
			if ($level !== null && (!is_string($level) || !in_array($level, StockRules::LEVELS, true))) {
				throw new \InvalidArgumentException('Stock level must be full, low or out');
			}
			$item->setStockLevel($level);
		}
		$this->applyStockTexts($item, $stock);
		if ($item->getStockMode() === StockRules::MODE_LEVEL && $item->getStockLevel() === null) {
			$item->setStockLevel(StockRules::LEVEL_FULL);
		}
	}

	/**
	 * A template keeps how its items are stocked, never how much is on hand, so
	 * a mode switch converts nothing. An empty mode leaves the choice to the
	 * inventory the item is drawn into.
	 *
	 * @param array<array-key, mixed> $stock
	 */
	private function applyTemplateStock(ChecklistItem $item, array $stock): void {
		if (array_key_exists('stockMode', $stock)) {
			$mode = $this->strOrNull($stock['stockMode']);
			if ($mode !== null && !in_array($mode, StockRules::MODES, true)) {
				throw new \InvalidArgumentException('Stock mode must be count or level');
			}
			$item->setStockMode($mode);
		}
		$this->applyStockTexts($item, $stock);
		if (array_key_exists('shelfLifeDays', $stock)) {
			$item->setShelfLifeDays($this->shelfLife($stock['shelfLifeDays']));
		}
	}

	/**
	 * Write the expiry fields present in `$expiry` onto an inventory item.
	 *
	 * - A shelf life of N days sets it and the date to today + N.
	 * - A date sets it; a date after today also sets the shelf life to match,
	 *   so the next restock or copy reuses it.
	 * - Sent together, each is taken as sent.
	 * - 0 or null clears either one.
	 *
	 * @param array<array-key, mixed> $expiry
	 */
	private function applyExpiry(ChecklistItem $item, array $expiry): void {
		$hasShelfLife = array_key_exists('shelfLifeDays', $expiry);
		$hasDate = array_key_exists('expiresAt', $expiry);
		$days = $hasShelfLife ? $this->shelfLife($expiry['shelfLifeDays']) : null;
		$date = $hasDate ? $this->intOrNull($expiry['expiresAt']) : null;
		$date = $date !== null && $date > 0 ? $date : null;
		$today = StockRules::today();

		if ($hasShelfLife) {
			$item->setShelfLifeDays($days);
			if (!$hasDate && $days !== null) {
				$item->setExpiresAt(StockRules::addDays($today, $days));
			}
		}
		if ($hasDate) {
			$item->setExpiresAt($date);
			$daysLeft = $date !== null ? StockRules::daysUntil($date, $today) : 0;
			if (!$hasShelfLife && $daysLeft > 0) {
				$item->setShelfLifeDays(min($daysLeft, StockRules::MAX_SHELF_LIFE_DAYS));
			}
		}
	}

	private function shelfLife(mixed $value): ?int {
		$days = $this->intOrNull($value);
		if ($days === null || $days <= 0) {
			return null;
		}
		if ($days > StockRules::MAX_SHELF_LIFE_DAYS) {
			throw new \InvalidArgumentException(sprintf('Shelf life cannot be longer than %d days', StockRules::MAX_SHELF_LIFE_DAYS));
		}
		return $days;
	}

	/**
	 * @param array<array-key, mixed> $stock
	 */
	private function applyStockTexts(ChecklistItem $item, array $stock): void {
		foreach (['target' => 'setTarget', 'reorderPoint' => 'setReorderPoint'] as $field => $setter) {
			if (!array_key_exists($field, $stock)) {
				continue;
			}
			$value = $this->strOrNull($stock[$field]);
			if ($value !== null && mb_strlen($value) > 64) {
				throw new \InvalidArgumentException('Stock values cannot be longer than 64 characters');
			}
			$item->$setter($value);
		}
	}

	private function strOrNull(mixed $v): ?string {
		if (!is_string($v)) {
			return null;
		}
		$t = trim($v);
		return $t === '' ? null : $t;
	}

	private function intOrNull(mixed $v): ?int {
		if ($v === null || $v === '' || $v === false) {
			return null;
		}
		if (is_int($v)) {
			return $v;
		}
		if (is_string($v) && ctype_digit($v)) {
			return (int)$v;
		}
		if (is_numeric($v)) {
			return (int)$v;
		}
		return null;
	}

	private function floatOrNull(mixed $v): ?float {
		if ($v === null || $v === '' || $v === false) {
			return null;
		}
		if (is_numeric($v)) {
			$f = (float)$v;
			return $f < 0 ? null : $f;
		}
		return null;
	}

	/**
	 * Normalize a list of raw price entries into their stored form.
	 *
	 * Each entry is normalized individually (see {@see normalizePriceEntry}); an
	 * entry that collapses to "no price" is dropped. Entries are keyed by store id
	 * so at most one price survives per store, and at most one store-less price
	 * (null store id).
	 *
	 * @param mixed $input a list of raw price entries
	 * @return list<array{storeId: ?int, priceType: ?string, priceMin: ?float, priceMax: ?float, priceCurrency: ?string}>
	 */
	private function normalizePrices(mixed $input): array {
		if (!is_array($input)) {
			return [];
		}
		$byStore = [];
		foreach ($input as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$price = $this->normalizePriceEntry($entry);
			if ($price['priceType'] === null) {
				continue;
			}
			$storeId = isset($entry['storeId']) && $entry['storeId'] !== null ? (int)$entry['storeId'] : null;
			$byStore[$storeId === null ? 'none' : $storeId] = ['storeId' => $storeId] + $price;
		}
		return array_values($byStore);
	}

	/**
	 * Normalize a single price entry into its stored form.
	 *
	 * A missing/blank amount collapses the price to "none" (all null). 'set' keeps
	 * only the min; 'range' keeps both, and falls back to 'set' if no max is given.
	 * The currency is retained only when a price actually exists.
	 *
	 * @param array<array-key, mixed> $data
	 * @return array{priceType: ?string, priceMin: ?float, priceMax: ?float, priceCurrency: ?string}
	 */
	private function normalizePriceEntry(array $data): array {
		$none = ['priceType' => null, 'priceMin' => null, 'priceMax' => null, 'priceCurrency' => null];

		$type = is_string($data['priceType'] ?? null) ? $data['priceType'] : null;
		if ($type !== 'set' && $type !== 'range') {
			return $none;
		}
		$min = $this->floatOrNull($data['priceMin'] ?? null);
		if ($min === null) {
			return $none;
		}
		$currency = $this->strOrNull($data['priceCurrency'] ?? null);
		$currency = $currency !== null ? strtoupper($currency) : null;

		if ($type === 'range') {
			$max = $this->floatOrNull($data['priceMax'] ?? null);
			if ($max === null) {
				// Range without an upper bound is just a single price.
				return ['priceType' => 'set', 'priceMin' => $min, 'priceMax' => null, 'priceCurrency' => $currency];
			}
			// Keep min <= max regardless of the order they came in.
			if ($max < $min) {
				[$min, $max] = [$max, $min];
			}
			return ['priceType' => 'range', 'priceMin' => $min, 'priceMax' => $max, 'priceCurrency' => $currency];
		}

		return ['priceType' => 'set', 'priceMin' => $min, 'priceMax' => null, 'priceCurrency' => $currency];
	}
}
