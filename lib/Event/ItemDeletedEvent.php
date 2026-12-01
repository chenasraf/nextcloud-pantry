<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Event;

use OCP\EventDispatcher\Event;

/**
 * Item rows were removed from the database for good (not moved to the trash).
 */
class ItemDeletedEvent extends Event {
	/**
	 * @param list<int> $itemIds
	 */
	public function __construct(
		private array $itemIds,
	) {
		parent::__construct();
	}

	/**
	 * @return list<int>
	 */
	public function getItemIds(): array {
		return $this->itemIds;
	}
}
