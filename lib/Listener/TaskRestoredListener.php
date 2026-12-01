<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCA\Pantry\Service\Tasks\TaskSyncService;
use Psr\Log\LoggerInterface;

/**
 * A member restored a synced task from the calendar trash: the item syncs
 * for them again.
 */
class TaskRestoredListener extends TaskEventListener {
	public function __construct(
		private TaskSyncService $sync,
		LoggerInterface $logger,
	) {
		parent::__construct($logger);
	}

	protected function apply(int $calendarId, string $objectUri, array $object): void {
		$this->sync->taskRestored($calendarId, $objectUri);
	}
}
