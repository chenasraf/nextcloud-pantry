<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Tasks;

use OCA\DAV\CalDAV\CalDavBackend;
use Psr\Container\ContainerInterface;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;

/**
 * A member's task lists (VTODO calendars) and the tasks Pantry keeps in them.
 *
 * Goes through the DAV app's CalDavBackend: the OCP calendar API can neither
 * create a calendar nor update or delete an object. Its methods used here are
 * unchanged across every supported server version.
 *
 * @psalm-type TaskListInfo = array{id: int, name: string, color: string|null, shared: bool}
 */
class TaskCalendar {
	private const PROP_COMPONENTS = '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set';
	private const PROP_READ_ONLY = '{http://owncloud.org/ns}read-only';
	private const PROP_OWNER = '{http://owncloud.org/ns}owner-principal';
	private const PROP_DELETED_AT = '{http://nextcloud.com/ns}deleted-at';
	private const PROP_NAME = '{DAV:}displayname';
	private const PROP_COLOR = '{http://apple.com/ns/ical/}calendar-color';

	private ?CalDavBackend $backend = null;

	public function __construct(
		private ContainerInterface $container,
	) {
	}

	private function backend(): CalDavBackend {
		if ($this->backend === null) {
			$backend = $this->container->get(CalDavBackend::class);
			if (!$backend instanceof CalDavBackend) {
				throw new \RuntimeException('The calendar backend is not available');
			}
			$this->backend = $backend;
		}
		return $this->backend;
	}

	private static function principal(string $uid): string {
		return 'principals/users/' . $uid;
	}

	/**
	 * Task lists the account can add tasks to, in the order Calendar lists them.
	 *
	 * @return list<TaskListInfo>
	 */
	public function writableTaskLists(string $uid): array {
		$lists = [];
		$principal = self::principal($uid);
		foreach ($this->backend()->getCalendarsForUser($principal) as $calendar) {
			if (!$this->isWritableTaskList($calendar)) {
				continue;
			}
			$lists[] = [
				'id' => (int)$calendar['id'],
				'name' => (string)($calendar[self::PROP_NAME] ?? $calendar['uri']),
				'color' => isset($calendar[self::PROP_COLOR]) ? (string)$calendar[self::PROP_COLOR] : null,
				'shared' => ($calendar[self::PROP_OWNER] ?? $principal) !== $principal,
			];
		}
		return $lists;
	}

	/**
	 * @return TaskListInfo|null The task list, if the account can still add tasks to it.
	 */
	public function findWritable(string $uid, int $calendarId): ?array {
		foreach ($this->writableTaskLists($uid) as $list) {
			if ($list['id'] === $calendarId) {
				return $list;
			}
		}
		return null;
	}

	/**
	 * Whether the calendar still exists outside the trash, whoever can write it.
	 */
	public function exists(int $calendarId): bool {
		$calendar = $this->backend()->getCalendarById($calendarId);
		return is_array($calendar) && empty($calendar[self::PROP_DELETED_AT]);
	}

	/**
	 * @param array<string, mixed> $calendar
	 */
	private function isWritableTaskList(array $calendar): bool {
		if (!empty($calendar[self::PROP_READ_ONLY]) || !empty($calendar[self::PROP_DELETED_AT])) {
			return false;
		}
		$components = $calendar[self::PROP_COMPONENTS] ?? null;
		return $components instanceof SupportedCalendarComponentSet
			&& in_array('VTODO', $components->getValue(), true);
	}

	/**
	 * @return int The new task list's id.
	 */
	public function createTaskList(string $uid, string $name): int {
		$uri = 'pantry-' . bin2hex(random_bytes(6));
		return (int)$this->backend()->createCalendar(self::principal($uid), $uri, [
			self::PROP_NAME => $name,
			self::PROP_COMPONENTS => new SupportedCalendarComponentSet(['VTODO']),
		]);
	}

	/**
	 * Move a task list to the calendar trash if nothing is left in it.
	 *
	 * @return bool Whether it was removed.
	 */
	public function deleteTaskListIfEmpty(int $calendarId): bool {
		$backend = $this->backend();
		if ($backend->getCalendarById($calendarId) === null || $backend->getCalendarObjects($calendarId) !== []) {
			return false;
		}
		$backend->deleteCalendar($calendarId);
		return true;
	}

	/**
	 * Create the task, or replace it when it already exists.
	 *
	 * @return string|null The task's new ETag.
	 */
	public function putTask(int $calendarId, string $objectUri, string $ics): ?string {
		$backend = $this->backend();
		$etag = $backend->getCalendarObject($calendarId, $objectUri) === null
			? $backend->createCalendarObject($calendarId, $objectUri, $ics)
			: $backend->updateCalendarObject($calendarId, $objectUri, $ics);
		return is_string($etag) ? $etag : null;
	}

	/**
	 * Remove the task for good, along with a copy of it the member moved to
	 * the calendar trash. Pantry recreates tasks from its items, so a removed
	 * task left in the trash would only restore stale data.
	 */
	public function deleteTask(int $calendarId, string $objectUri): void {
		$backend = $this->backend();
		foreach ([$objectUri, self::trashedUri($objectUri)] as $uri) {
			if ($backend->getCalendarObject($calendarId, $uri) !== null) {
				$backend->deleteCalendarObject($calendarId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
			}
		}
	}

	/**
	 * Leave the task with the member as one of their own: Pantry's marker is
	 * taken off, and Pantry has no record of it any more once its link is gone.
	 */
	public function releaseTask(int $calendarId, string $objectUri): void {
		$backend = $this->backend();
		$object = $backend->getCalendarObject($calendarId, $objectUri);
		$data = is_array($object) ? ($object['calendardata'] ?? null) : null;
		if (!is_string($data)) {
			return;
		}
		$released = TaskVTodo::withoutMarker($data);
		if ($released !== null) {
			$backend->updateCalendarObject($calendarId, $objectUri, $released);
		}
	}

	/**
	 * Remove only the copy of the task in the calendar trash, so a task
	 * written fresh under the same name can't be shadowed by restoring it.
	 */
	public function deleteTrashedTask(int $calendarId, string $objectUri): void {
		$backend = $this->backend();
		$uri = self::trashedUri($objectUri);
		if ($backend->getCalendarObject($calendarId, $uri) !== null) {
			$backend->deleteCalendarObject($calendarId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
		}
	}

	/**
	 * The calendar trash keeps a deleted object under this name, freeing its
	 * own name for a new object.
	 */
	public static function trashedUri(string $objectUri): string {
		return str_ends_with($objectUri, '.ics')
			? substr($objectUri, 0, -4) . '-deleted.ics'
			: $objectUri . '-deleted';
	}
}
