<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Listener;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Base for the listeners that bring what a member does to a synced task in
 * Tasks (or any CalDAV client) back to Pantry. Each is registered for one of
 * the two classes of its event only: servers that have the OCP one fire both.
 *
 * Runs inside the client's own request, so a failure is logged and swallowed
 * rather than failing the client's save.
 *
 * @template-implements IEventListener<Event>
 */
abstract class TaskEventListener implements IEventListener {
	public function __construct(
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<array-key, mixed> $object The calendar object's row.
	 */
	abstract protected function apply(int $calendarId, string $objectUri, array $object): void;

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
		if (!is_string($uri)) {
			return;
		}
		try {
			$this->apply($calendarId, $uri, $object);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not apply a change from Tasks: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
