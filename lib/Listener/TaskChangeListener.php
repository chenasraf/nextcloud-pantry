<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCA\Pantry\Service\Tasks\TaskInboundService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Brings edits made to a synced task in Tasks (or any CalDAV client) back to
 * the Pantry item. Registered for one of the two event classes only: servers
 * that have the OCP one fire both for every change.
 *
 * Runs inside the client's own request, so a failure is logged and swallowed
 * rather than failing the client's save.
 *
 * @template-implements IEventListener<Event>
 */
class TaskChangeListener implements IEventListener {
	public function __construct(
		private TaskInboundService $inbound,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Both event classes carry the same getters, and only one of them exists on
	 * the oldest supported servers, so the event is read by its shape.
	 */
	public function handle(Event $event): void {
		if (!method_exists($event, 'getCalendarId') || !method_exists($event, 'getObjectData')) {
			return;
		}
		/** @var mixed $object */
		$object = $event->getObjectData();
		$calendarId = $event->getCalendarId();
		if (!is_array($object) || !is_int($calendarId)) {
			return;
		}
		$uri = $object['uri'] ?? null;
		$data = $object['calendardata'] ?? null;
		if (!is_string($uri) || !is_string($data)) {
			return;
		}
		$etag = $object['etag'] ?? null;
		try {
			$this->inbound->taskChanged($calendarId, $uri, $data, is_string($etag) ? $etag : null);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not apply a change from Tasks: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
