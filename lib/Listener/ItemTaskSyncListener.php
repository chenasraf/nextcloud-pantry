<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCA\Pantry\Event\ItemDeletedEvent;
use OCA\Pantry\Event\ItemWrittenEvent;
use OCA\Pantry\Event\ListDeletedEvent;
use OCA\Pantry\Event\ListStateChangedEvent;
use OCA\Pantry\Service\Tasks\TaskSyncService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Mirrors item and list changes into the task lists of members who sync the
 * checklist. A task that can't be written is logged and skipped: the change
 * itself has already landed and must not fail because of it.
 *
 * @template-implements IEventListener<ItemWrittenEvent|ItemDeletedEvent|ListStateChangedEvent|ListDeletedEvent>
 */
class ItemTaskSyncListener implements IEventListener {
	public function __construct(
		private TaskSyncService $tasks,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof ItemWrittenEvent) {
				$this->tasks->itemWritten($event->getItem());
			} elseif ($event instanceof ItemDeletedEvent) {
				$this->tasks->itemsDeleted($event->getItemIds());
			} elseif ($event instanceof ListStateChangedEvent) {
				$this->tasks->listStateChanged($event->getListId());
			} elseif ($event instanceof ListDeletedEvent) {
				$this->tasks->listDeleted($event->getListId());
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Could not sync an item to Tasks: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
