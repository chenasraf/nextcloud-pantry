<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCA\Pantry\Service\ChecklistService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Deletes the private lists of a deleted account. Nobody else can open or
 * manage them, so they would otherwise stay behind for good.
 *
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private ChecklistService $lists,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		try {
			$this->lists->deleteOwnedBy($event->getUser()->getUID());
		} catch (\Throwable $e) {
			$this->logger->warning('Could not delete the private lists of a deleted account: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
