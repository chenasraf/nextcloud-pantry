<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One item synced for one member: the task Pantry keeps in their task list,
 * and the fields it last wrote there. Changes coming back from Tasks are
 * compared against that snapshot, field by field.
 *
 * @method int getSyncId()
 * @method void setSyncId(int $syncId)
 * @method int getItemId()
 * @method void setItemId(int $itemId)
 * @method int getCalendarId()
 * @method void setCalendarId(int $calendarId)
 * @method string getObjectUri()
 * @method void setObjectUri(string $objectUri)
 * @method string|null getEtag()
 * @method void setEtag(?string $etag)
 * @method string|null getSnapshot()
 * @method void setSnapshot(?string $snapshot)
 * @method int|null getUnlinkedAt()
 * @method void setUnlinkedAt(?int $unlinkedAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class TaskLink extends Entity {
	protected int $syncId = 0;
	protected int $itemId = 0;
	protected int $calendarId = 0;
	protected string $objectUri = '';
	protected ?string $etag = null;
	protected ?string $snapshot = null;
	protected ?int $unlinkedAt = null;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('syncId', 'integer');
		$this->addType('itemId', 'integer');
		$this->addType('calendarId', 'integer');
		$this->addType('unlinkedAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	/**
	 * The member deleted this task in Tasks: the item stays out of their task
	 * list until they bring it back.
	 */
	public function isUnlinked(): bool {
		return $this->unlinkedAt !== null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function snapshotFields(): ?array {
		if ($this->snapshot === null) {
			return null;
		}
		$decoded = json_decode($this->snapshot, true);
		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	public function setSnapshotFields(array $fields): void {
		$this->setSnapshot(json_encode($fields, JSON_THROW_ON_ERROR));
	}
}
