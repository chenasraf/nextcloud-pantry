<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCA\Pantry\Service\Tasks\TaskSyncService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * A calendar was deleted or its sharing changed: syncs into it whose member
 * can no longer write there are turned off. The DAV app's calendar events
 * all carry getCalendarId(), so the event is read by its shape.
 *
 * Runs inside the request that changed the calendar, so a failure is logged
 * and swallowed rather than failing that change.
 *
 * @template-implements IEventListener<Event>
 */
class TaskListChangeListener implements IEventListener {
	public function __construct(
		private TaskSyncService $sync,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!method_exists($event, 'getCalendarId')) {
			return;
		}
		$calendarId = $event->getCalendarId();
		if (!is_int($calendarId)) {
			return;
		}
		try {
			$this->sync->taskListChanged($calendarId);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not check a changed task list: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
