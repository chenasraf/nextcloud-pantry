<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCA\Pantry\Event\HouseAccessChangedEvent;
use OCA\Pantry\Service\Tasks\TaskSyncService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Removes a member's synced tasks for lists they can no longer see. A failure
 * is logged rather than failing the membership or access change that caused it.
 *
 * @template-implements IEventListener<Event>
 */
class TaskAccessListener implements IEventListener {
	public function __construct(
		private TaskSyncService $sync,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof HouseAccessChangedEvent) {
			return;
		}
		try {
			$this->sync->dropLostAccess($event->getHouseId());
		} catch (\Throwable $e) {
			$this->logger->warning('Could not remove synced tasks after an access change: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
