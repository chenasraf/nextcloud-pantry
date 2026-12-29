<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Db;

use OCA\Pantry\Service\ItemDefaults;
use OCP\AppFramework\Db\Entity;

/**
 * @method int getHouseId()
 * @method void setHouseId(int $houseId)
 * @method string getName()
 * @method void setName(string $name)
 * @method string|null getDescription()
 * @method void setDescription(?string $description)
 * @method string getIcon()
 * @method void setIcon(string $icon)
 * @method string|null getColor()
 * @method void setColor(?string $color)
 * @method int getSortOrder()
 * @method void setSortOrder(int $sortOrder)
 * @method string|null getItemDefaults()
 * @method void setItemDefaults(?string $itemDefaults)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method int|null getDeletedAt()
 * @method void setDeletedAt(?int $deletedAt)
 * @method int|null getArchivedAt()
 * @method void setArchivedAt(?int $archivedAt)
 * @method int|null getLastCompletedAt()
 * @method void setLastCompletedAt(?int $lastCompletedAt)
 * @method void setKind(?string $kind)
 * @method void setEveryList(?bool $everyList)
 * @method void setLearnItems(?bool $learnItems)
 * @method void setUpdateItems(?bool $updateItems)
 * @method void setUpdateSkipFields(?string $updateSkipFields)
 * @method void setFillFromDefaults(?bool $fillFromDefaults)
 * @method int|null getExpiryLeadDays()
 * @method void setExpiryLeadDays(?int $expiryLeadDays)
 * @method void setStockSummary(?bool $stockSummary)
 * @method int|null getSummarizedOn()
 * @method void setSummarizedOn(?int $summarizedOn)
 * @method int|null getRestockChecklistId()
 * @method void setRestockChecklistId(?int $restockChecklistId)
 * @method string|null getOwnerUid()
 * @method void setOwnerUid(?string $ownerUid)
 */
class Checklist extends Entity implements \JsonSerializable {
	public const KIND_CHECKLIST = 'checklist';
	public const KIND_TEMPLATE = 'template';
	public const KIND_INVENTORY = 'inventory';

	public const KINDS = [
		self::KIND_CHECKLIST,
		self::KIND_TEMPLATE,
		self::KIND_INVENTORY,
	];

	public const DEFAULT_EXPIRY_LEAD_DAYS = 2;

	public const RECURRENCE_MODE_REMEMBER = 'remember';
	public const RECURRENCE_KIND_NONE = 'none';
	public const RECURRENCE_KIND_ONCE = 'once';
	public const RECURRENCE_KIND_RECURRING = 'recurring';

	/** Policies an editor can pick for the list's default recurrence. */
	public const RECURRENCE_MODES = [
		self::RECURRENCE_MODE_REMEMBER,
		self::RECURRENCE_KIND_NONE,
		self::RECURRENCE_KIND_ONCE,
		self::RECURRENCE_KIND_RECURRING,
	];

	/** Recurrences a new item can start with. */
	public const RECURRENCE_KINDS = [
		self::RECURRENCE_KIND_NONE,
		self::RECURRENCE_KIND_ONCE,
		self::RECURRENCE_KIND_RECURRING,
	];

	protected int $houseId = 0;
	protected string $name = '';
	protected ?string $description = null;
	protected string $icon = 'clipboard-check';
	protected ?string $color = null;
	protected int $sortOrder = 0;
	/** JSON, see {@see ItemDefaults}. */
	protected ?string $itemDefaults = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;
	protected ?int $deletedAt = null;
	protected ?int $archivedAt = null;
	protected ?int $lastCompletedAt = null;
	protected ?string $kind = self::KIND_CHECKLIST;
	/** A template attached to every checklist and inventory in its house. */
	protected ?bool $everyList = false;
	/** A template that adds the new items typed on its attached lists to itself. */
	protected ?bool $learnItems = false;
	/** A template whose entries take the edits people make to same-name items on its attached lists. */
	protected ?bool $updateItems = false;
	/** JSON list of the item fields such a template leaves as they are; see {@see \OCA\Pantry\Service\TemplateUpdateService::FIELDS}. */
	protected ?string $updateSkipFields = null;
	/** Whether a template item drawn here fills its empty fields from the item defaults. */
	protected ?bool $fillFromDefaults = true;
	/** An inventory's expiry warning, in days before the date; empty reads as {@see DEFAULT_EXPIRY_LEAD_DAYS}. */
	protected ?int $expiryLeadDays = null;
	/** The checklist an inventory's low stock goes to; see {@see \OCA\Pantry\Service\StockLinkService::restockChecklist()}. */
	protected ?int $restockChecklistId = null;
	/** Whether an inventory sends members a daily summary of what newly needs restocking. */
	protected ?bool $stockSummary = true;
	/** Midnight of the day the inventory was last summarised. */
	protected ?int $summarizedOn = null;
	/** The account a private list belongs to; only it and the people it is shared with see the list. */
	protected ?string $ownerUid = null;

	public function __construct() {
		$this->addType('houseId', 'integer');
		$this->addType('sortOrder', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('deletedAt', 'integer');
		$this->addType('archivedAt', 'integer');
		$this->addType('lastCompletedAt', 'integer');
		$this->addType('everyList', 'boolean');
		$this->addType('learnItems', 'boolean');
		$this->addType('updateItems', 'boolean');
		$this->addType('fillFromDefaults', 'boolean');
		$this->addType('expiryLeadDays', 'integer');
		$this->addType('restockChecklistId', 'integer');
		$this->addType('stockSummary', 'boolean');
		$this->addType('summarizedOn', 'integer');
	}

	public function expiryLeadDays(): int {
		return $this->expiryLeadDays ?? self::DEFAULT_EXPIRY_LEAD_DAYS;
	}

	/** A row from before the column existed sends the summary, like a new inventory. */
	public function sendsStockSummary(): bool {
		return $this->stockSummary !== false;
	}

	public function isEveryList(): bool {
		return $this->getKind() === self::KIND_TEMPLATE && (bool)$this->everyList;
	}

	public function learnsItems(): bool {
		return $this->getKind() === self::KIND_TEMPLATE && (bool)$this->learnItems;
	}

	public function updatesItems(): bool {
		return $this->getKind() === self::KIND_TEMPLATE && (bool)$this->updateItems;
	}

	/**
	 * Stored as the fields left out rather than the ones kept, so a field
	 * added later starts out kept up to date.
	 *
	 * @return list<string>
	 */
	public function updateSkipFieldList(): array {
		$decoded = json_decode($this->updateSkipFields ?? '[]', true);
		return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
	}

	/** A row from before the column existed fills, like a new list. */
	public function fillsFromDefaults(): bool {
		return $this->fillFromDefaults !== false;
	}

	/**
	 * The column is nullable for the schema self-heal; a row without a kind is
	 * a checklist.
	 *
	 * @return 'checklist'|'template'|'inventory'
	 */
	public function getKind(): string {
		return match ($this->kind) {
			self::KIND_TEMPLATE => self::KIND_TEMPLATE,
			self::KIND_INVENTORY => self::KIND_INVENTORY,
			default => self::KIND_CHECKLIST,
		};
	}

	public function isPrivate(): bool {
		return $this->ownerUid !== null && $this->ownerUid !== '';
	}

	public function isOwnedBy(string $uid): bool {
		return $this->isPrivate() && $this->ownerUid === $uid;
	}

	public function isChecklist(): bool {
		return $this->getKind() === self::KIND_CHECKLIST;
	}

	/**
	 * Whether this kind's items carry recurrence and delete-on-done. Templates
	 * keep them so a drawn item can start with them, even though they never run.
	 */
	public function keepsRecurrence(): bool {
		return $this->getKind() !== self::KIND_INVENTORY;
	}

	public function jsonSerialize(): array {
		$defaults = ItemDefaults::decode($this->itemDefaults);
		$recurrence = ItemDefaults::legacyRecurrence($defaults);
		return [
			'id' => $this->id,
			'houseId' => $this->houseId,
			'kind' => $this->getKind(),
			'name' => $this->name,
			'description' => $this->description,
			'icon' => $this->icon,
			'color' => $this->color,
			'sortOrder' => $this->sortOrder,
			'itemDefaults' => ItemDefaults::complete($defaults),
			'fillFromDefaults' => $this->fillsFromDefaults(),
			'deleteOnDoneDefault' => $recurrence['kind'] === self::RECURRENCE_KIND_ONCE,
			'defaultRecurrenceMode' => $recurrence['mode'],
			'defaultRecurrenceKind' => $recurrence['kind'],
			'defaultRrule' => $recurrence['rrule'],
			'defaultRepeatFromCompletion' => $recurrence['repeatFromCompletion'],
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
			'deletedAt' => $this->deletedAt,
			'archivedAt' => $this->archivedAt,
			'lastCompletedAt' => $this->lastCompletedAt,
			'isPrivate' => $this->isPrivate(),
			'ownerUid' => $this->isPrivate() ? $this->ownerUid : null,
		];
	}
}
