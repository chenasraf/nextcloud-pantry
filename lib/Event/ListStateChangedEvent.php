<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Event;

use OCP\EventDispatcher\Event;

/**
 * A list moved into or out of the trash or the archive.
 */
class ListStateChangedEvent extends Event {
	public function __construct(
		private int $listId,
	) {
		parent::__construct();
	}

	public function getListId(): int {
		return $this->listId;
	}
}
