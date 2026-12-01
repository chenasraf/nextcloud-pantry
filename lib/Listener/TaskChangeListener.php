<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCA\Pantry\Service\Tasks\TaskInboundService;
use Psr\Log\LoggerInterface;

/**
 * Brings edits made to a synced task back to the Pantry item.
 */
class TaskChangeListener extends TaskEventListener {
	public function __construct(
		private TaskInboundService $inbound,
		LoggerInterface $logger,
	) {
		parent::__construct($logger);
	}

	protected function apply(int $calendarId, string $objectUri, array $object): void {
		$data = $object['calendardata'] ?? null;
		if (!is_string($data)) {
			return;
		}
		$etag = $object['etag'] ?? null;
		$this->inbound->taskChanged($calendarId, $objectUri, $data, is_string($etag) ? $etag : null);
	}
}
