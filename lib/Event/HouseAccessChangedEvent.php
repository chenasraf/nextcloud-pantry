<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Event;

use OCP\EventDispatcher\Event;

/**
 * Who can see what in a house may have changed: a member left or was removed,
 * roles or list access changed, a share was taken away, or the house is gone.
 */
class HouseAccessChangedEvent extends Event {
	public function __construct(
		private int $houseId,
	) {
		parent::__construct();
	}

	public function getHouseId(): int {
		return $this->houseId;
	}
}
