<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Event;

use OCA\Pantry\Db\ChecklistItem;
use OCP\EventDispatcher\Event;

/**
 * An item row was inserted or updated, whichever code path wrote it.
 */
class ItemWrittenEvent extends Event {
	public function __construct(
		private ChecklistItem $item,
	) {
		parent::__construct();
	}

	public function getItem(): ChecklistItem {
		return $this->item;
	}
}
