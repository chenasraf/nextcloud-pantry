<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Tasks;

use OCA\Pantry\Db\CategoryMapper;
use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\TaskLink;
use OCA\Pantry\Db\TaskLinkMapper;
use OCA\Pantry\Db\TaskSync;
use OCA\Pantry\Db\TaskSyncMapper;
use OCA\Pantry\Service\NotificationService;
use OCA\Pantry\Service\PermissionService;
use OCA\Pantry\Service\RecurrenceService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Keeps each opted-in member's task list in step with a checklist's items.
 *
 * @psalm-import-type TaskListInfo from TaskCalendar
 */
class TaskSyncService {
	/** @var array<int, list<TaskSync>> Syncs per list id, memoized for the request. */
	private array $syncsByList = [];
	/** @var array<int, string|null> Category names per id, memoized for the request. */
	private array $categoryNames = [];
	/** @var array<string, true> Tasks Pantry is writing right now, keyed "calendarId/objectUri". */
	private array $writing = [];
	/** @var array<string, true> Tasks not to write while an edit from them is applied, keyed like $writing. */
	private array $held = [];
	/** @var array<int, bool> Whether each list is out of the trash and the archive, memoized for the request. */
	private array $listLive = [];
	/** @var array<int, bool> Whether each sync's task list can still be written, memoized for the request. */
	private array $usable = [];
	/** @var array<int, true> Syncs turned off in this request because their task list is gone. */
	private array $stopped = [];

	public function __construct(
		private TaskSyncMapper $syncs,
		private TaskLinkMapper $links,
		private TaskCalendar $calendar,
		private ChecklistItemMapper $items,
		private ChecklistMapper $lists,
		private CategoryMapper $categories,
		private RecurrenceService $recurrence,
		private PermissionService $permissions,
		private NotificationService $notifications,
		private ITimeFactory $time,
	) {
	}

	/**
	 * @return list<TaskListInfo>
	 */
	public function taskLists(string $uid): array {
		return $this->calendar->writableTaskLists($uid);
	}

	public function find(int $listId, string $uid): ?TaskSync {
		return $this->syncs->findForListAndUser($listId, $uid);
	}

	/**
	 * @return TaskListInfo|null
	 */
	public function taskListOf(TaskSync $sync): ?array {
		return $this->calendar->findWritable($sync->getUserId(), $sync->getCalendarId());
	}

	/**
	 * Start syncing a checklist into one of the member's task lists, or change
	 * where and what an existing sync covers.
	 *
	 * @param int|null $taskListId An existing task list, or null to create one.
	 * @param string|null $newTaskListName Name for the created task list; defaults to the checklist's name.
	 * @throws \InvalidArgumentException
	 */
	public function enable(Checklist $list, string $uid, ?int $taskListId, ?string $newTaskListName, string $scope): TaskSync {
		if (!$list->isChecklist()) {
			throw new \InvalidArgumentException('Only checklists can sync with Tasks');
		}
		if (!in_array($scope, TaskSync::SCOPES, true)) {
			throw new \InvalidArgumentException('Unknown scope');
		}
		if ($taskListId !== null && $this->calendar->findWritable($uid, $taskListId) === null) {
			throw new \InvalidArgumentException('Task list not found');
		}

		$listId = (int)$list->getId();
		$existing = $this->syncs->findForListAndUser($listId, $uid);
		if ($existing !== null && $taskListId !== null && $existing->getCalendarId() === $taskListId) {
			$existing->setScope($scope);
			$this->syncs->update($existing);
			unset($this->syncsByList[$listId]);
			$this->syncAll($existing);
			return $existing;
		}
		if ($existing !== null) {
			$this->disable($listId, $uid);
		}

		$ownsCalendar = $taskListId === null;
		if ($taskListId === null) {
			$name = trim($newTaskListName ?? '');
			$taskListId = $this->calendar->createTaskList($uid, $name !== '' ? $name : $list->getName());
		}

		$sync = new TaskSync();
		$sync->setHouseId($list->getHouseId());
		$sync->setListId($listId);
		$sync->setUserId($uid);
		$sync->setCalendarId($taskListId);
		$sync->setOwnsCalendar($ownsCalendar);
		$sync->setScope($scope);
		$sync->setCreatedAt($this->time->getTime());
		$sync = $this->syncs->insert($sync);
		unset($this->syncsByList[$listId]);

		$this->syncAll($sync);
		return $sync;
	}

	/**
	 * Stop syncing a checklist for a member. Its tasks are removed, along with
	 * the task list itself when Pantry created it and it's now empty; or, with
	 * $keepTasks, they stay behind as the member's own tasks that Pantry no
	 * longer touches.
	 */
	public function disable(int $listId, string $uid, bool $keepTasks = false): void {
		$sync = $this->syncs->findForListAndUser($listId, $uid);
		if ($sync !== null) {
			$this->stop($sync, $keepTasks);
		}
	}

	/**
	 * Stop every sync in a house whose member can no longer see its list:
	 * they left or were removed, their roles or the list's access changed, or
	 * the house is gone. Their synced tasks are removed.
	 */
	public function dropLostAccess(int $houseId): void {
		foreach ($this->syncs->findByHouse($houseId) as $sync) {
			$uid = $sync->getUserId();
			if (!$this->permissions->can($houseId, $uid, 'canViewLists')
				|| !$this->permissions->canAccessList($houseId, $uid, $sync->getListId())) {
				$this->stop($sync, false);
			}
		}
	}

	private function stop(TaskSync $sync, bool $keepTasks): void {
		foreach ($this->links->findBySync((int)$sync->getId()) as $link) {
			if ($keepTasks) {
				if (!$link->isUnlinked()) {
					$this->whileWriting($link, fn () => $this->calendar->releaseTask($link->getCalendarId(), $link->getObjectUri()));
				}
			} else {
				$this->whileWriting($link, fn () => $this->calendar->deleteTask($link->getCalendarId(), $link->getObjectUri()));
			}
		}
		$this->links->deleteBySync((int)$sync->getId());
		$this->syncs->delete($sync);
		unset($this->syncsByList[$sync->getListId()]);

		if (!$keepTasks && $sync->ownsCalendar() && $this->syncs->countForCalendar($sync->getCalendarId()) === 0) {
			$this->calendar->deleteTaskListIfEmpty($sync->getCalendarId());
		}
	}

	/**
	 * Bring every task of one sync up to date with its checklist.
	 */
	private function syncAll(TaskSync $sync): void {
		$linksByItem = [];
		foreach ($this->links->findBySync((int)$sync->getId()) as $link) {
			$linksByItem[$link->getItemId()] = $link;
		}
		foreach ($this->items->findByList($sync->getListId()) as $item) {
			$id = (int)$item->getId();
			$this->push($sync, $item, $linksByItem[$id] ?? null);
			unset($linksByItem[$id]);
		}
		// Links left over point at items no longer on the list in a syncable
		// state. An unlink stays, so the item doesn't return to that member's
		// Tasks when it comes back.
		foreach ($linksByItem as $link) {
			if (!$link->isUnlinked()) {
				$this->removeLink($link);
			}
		}
	}

	/**
	 * A task list was deleted, or its sharing changed: stop every sync into it
	 * whose member can no longer write to it, and tell them why.
	 */
	public function taskListChanged(int $calendarId): void {
		foreach ($this->syncs->findByCalendar($calendarId) as $sync) {
			unset($this->usable[(int)$sync->getId()]);
			if (!$this->taskListUsable($sync)) {
				$this->taskListGone($sync);
			}
		}
	}

	private function taskListUsable(TaskSync $sync): bool {
		$id = (int)$sync->getId();
		return $this->usable[$id] ??= $this->calendar->findWritable($sync->getUserId(), $sync->getCalendarId()) !== null;
	}

	/**
	 * The member's task list is gone or no longer theirs to write, and the
	 * sync turns off. A deleted task list is left as it is in the trash; one
	 * that still exists for others (a share made read-only or taken away)
	 * loses the tasks Pantry made there for this member, so its owner isn't
	 * left with copies nobody updates.
	 */
	private function taskListGone(TaskSync $sync): void {
		$id = (int)$sync->getId();
		if (isset($this->stopped[$id])) {
			return;
		}
		$this->stopped[$id] = true;
		if ($this->calendar->exists($sync->getCalendarId())) {
			foreach ($this->links->findBySync($id) as $link) {
				$this->whileWriting($link, fn () => $this->calendar->deleteTask($link->getCalendarId(), $link->getObjectUri()));
			}
		}
		$this->links->deleteBySync($id);
		$this->syncs->delete($sync);
		unset($this->syncsByList[$sync->getListId()]);
		try {
			$listName = $this->lists->findById($sync->getListId(), true)->getName();
		} catch (DoesNotExistException) {
			return;
		}
		$this->notifications->notifyTaskSyncStopped($sync->getHouseId(), $sync->getUserId(), $sync->getListId(), $listName);
	}

	/**
	 * A list went into or came out of the trash or the archive: its tasks are
	 * removed or brought back for every member who syncs it.
	 */
	public function listStateChanged(int $listId): void {
		unset($this->listLive[$listId]);
		foreach ($this->syncsForList($listId) as $sync) {
			$this->syncAll($sync);
		}
	}

	/**
	 * A list was deleted for good: every member's sync for it goes, with
	 * whatever tasks and task lists Pantry made for it.
	 */
	public function listDeleted(int $listId): void {
		unset($this->listLive[$listId]);
		foreach ($this->syncs->findByList($listId) as $sync) {
			$this->stop($sync, false);
		}
	}

	/**
	 * An item was created or changed: update its task in every task list that
	 * syncs its checklist, and drop tasks left behind on a list it moved off.
	 */
	public function itemWritten(ChecklistItem $item): void {
		$listId = $item->getListId();
		$syncs = $this->syncsForList($listId);
		$links = $this->links->findByItem((int)$item->getId());
		if ($syncs === [] && $links === []) {
			return;
		}

		$linksBySync = [];
		$syncIds = [];
		foreach ($syncs as $sync) {
			$syncIds[(int)$sync->getId()] = true;
		}
		foreach ($links as $link) {
			if (isset($syncIds[$link->getSyncId()])) {
				$linksBySync[$link->getSyncId()] = $link;
			} else {
				$this->removeLink($link);
			}
		}
		foreach ($syncs as $sync) {
			$this->push($sync, $item, $linksBySync[(int)$sync->getId()] ?? null);
		}
	}

	/**
	 * Items were deleted for good: remove their tasks.
	 *
	 * @param list<int> $itemIds
	 */
	public function itemsDeleted(array $itemIds): void {
		foreach ($itemIds as $itemId) {
			foreach ($this->links->findByItem($itemId) as $link) {
				$this->removeLink($link);
			}
		}
	}

	private function push(TaskSync $sync, ChecklistItem $item, ?TaskLink $link): void {
		if (!$this->inScope($sync, $item)) {
			if ($link !== null && !$link->isUnlinked()) {
				$this->removeLink($link);
			}
			return;
		}

		if ($link !== null && ($link->isUnlinked() || isset($this->held[self::objectKey($link->getCalendarId(), $link->getObjectUri())]))) {
			return;
		}
		$fields = TaskVTodo::fields($item, $this->categoryName($item->getCategoryId()), $this->dueHasTime($item));
		if ($link !== null && $link->snapshotFields() === $fields) {
			return;
		}
		if (isset($this->stopped[(int)$sync->getId()])) {
			return;
		}
		if (!$this->taskListUsable($sync)) {
			$this->taskListGone($sync);
			return;
		}

		$now = $this->time->getTime();
		$isNew = $link === null;
		if ($link === null) {
			$link = new TaskLink();
			$link->setSyncId((int)$sync->getId());
			$link->setItemId((int)$item->getId());
			$link->setCalendarId($sync->getCalendarId());
			$link->setObjectUri(self::objectUri($sync, $item));
		}
		$ics = TaskVTodo::render(self::taskUid($sync, $item), (int)$item->getId(), $fields, $now);
		$link->setEtag($this->whileWriting(
			$link,
			fn (): ?string => $this->calendar->putTask($link->getCalendarId(), $link->getObjectUri(), $ics),
		));
		$link->setSnapshotFields($fields);
		$link->setUpdatedAt($now);
		if ($isNew) {
			$this->links->insert($link);
		} else {
			$this->links->update($link);
		}
	}

	/**
	 * Items the member took out of their task list by deleting the task.
	 *
	 * @return list<int>
	 */
	public function unlinkedItemIds(TaskSync $sync): array {
		return $this->links->findUnlinkedItemIds((int)$sync->getId());
	}

	/**
	 * The member deleted the task: stop syncing that item for them, without
	 * touching the item or anyone else's task.
	 */
	public function taskRemoved(int $calendarId, string $objectUri): void {
		if ($this->isWriting($calendarId, $objectUri)) {
			return;
		}
		$link = $this->links->findByObject($calendarId, $objectUri);
		if ($link === null || $link->isUnlinked()) {
			return;
		}
		$link->setUnlinkedAt($this->time->getTime());
		$link->setEtag(null);
		$link->setUpdatedAt($this->time->getTime());
		$this->links->update($link);
	}

	/**
	 * The member restored the task from the calendar trash: sync the item
	 * again, bringing the restored task up to date with it.
	 */
	public function taskRestored(int $calendarId, string $objectUri): void {
		if ($this->isWriting($calendarId, $objectUri)) {
			return;
		}
		$link = $this->links->findByObject($calendarId, $objectUri);
		if ($link !== null) {
			$this->relink($link);
		}
	}

	/**
	 * Sync an item the member unlinked back into their task list.
	 */
	public function relinkItem(TaskSync $sync, int $itemId): void {
		$link = $this->links->findForSyncAndItem((int)$sync->getId(), $itemId);
		if ($link === null || !$link->isUnlinked()) {
			return;
		}
		$this->whileWriting($link, fn () => $this->calendar->deleteTrashedTask($link->getCalendarId(), $link->getObjectUri()));
		$this->relink($link);
	}

	private function relink(TaskLink $link): void {
		// Without a snapshot the next push rewrites the task whatever it holds.
		$link->setUnlinkedAt(null);
		$link->setSnapshot(null);
		$link->setUpdatedAt($this->time->getTime());
		$this->links->update($link);
		try {
			$item = $this->items->findById($link->getItemId(), true);
		} catch (DoesNotExistException) {
			return;
		}
		$this->itemWritten($item);
	}

	private function removeLink(TaskLink $link): void {
		$this->whileWriting($link, fn () => $this->calendar->deleteTask($link->getCalendarId(), $link->getObjectUri()));
		$this->links->delete($link);
	}

	/**
	 * Calendar writes fire the same events as a member's edit in Tasks.
	 * Marking the task while Pantry writes it lets those events be told apart.
	 *
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 */
	private function whileWriting(TaskLink $link, callable $write): mixed {
		$key = self::objectKey($link->getCalendarId(), $link->getObjectUri());
		$this->writing[$key] = true;
		try {
			return $write();
		} finally {
			unset($this->writing[$key]);
		}
	}

	/**
	 * Apply an edit that came from a task without writing that task midway:
	 * one edit can take several item writes (a rename, then a tick), and the
	 * task would briefly be overwritten with the half-applied state. The task
	 * is brought up to date once, after the edit lands.
	 *
	 * @param callable(): void $apply
	 */
	public function holding(TaskLink $link, callable $apply): void {
		$key = self::objectKey($link->getCalendarId(), $link->getObjectUri());
		$this->held[$key] = true;
		try {
			$apply();
		} finally {
			unset($this->held[$key]);
		}
		try {
			$item = $this->items->findById($link->getItemId(), true);
		} catch (DoesNotExistException) {
			return;
		}
		$this->itemWritten($item);
	}

	/**
	 * Whether a calendar event for this task comes from Pantry's own write.
	 */
	public function isWriting(int $calendarId, string $objectUri): bool {
		return isset($this->writing[self::objectKey($calendarId, $objectUri)]);
	}

	private static function objectKey(int $calendarId, string $objectUri): string {
		return $calendarId . '/' . $objectUri;
	}

	private function inScope(TaskSync $sync, ChecklistItem $item): bool {
		if ($item->getListId() !== $sync->getListId() || $item->getDeletedAt() !== null || $item->getArchivedAt() !== null) {
			return false;
		}
		if ($sync->getScope() === TaskSync::SCOPE_SCHEDULED && $item->getRrule() === null) {
			return false;
		}
		return $this->listIsLive($sync->getListId());
	}

	/**
	 * Whether a list is neither in the trash nor archived. A list in either
	 * keeps its syncs, but its items stay out of Tasks until it's back.
	 */
	private function listIsLive(int $listId): bool {
		if (!array_key_exists($listId, $this->listLive)) {
			try {
				$list = $this->lists->findById($listId, true);
				$this->listLive[$listId] = $list->getDeletedAt() === null && $list->getArchivedAt() === null;
			} catch (DoesNotExistException) {
				$this->listLive[$listId] = false;
			}
		}
		return $this->listLive[$listId];
	}

	/**
	 * The UID carries the sync id as well as the item id: two members syncing
	 * the same checklist into one shared task list each get their own task, and
	 * a calendar rejects two objects with the same UID.
	 */
	private static function taskUid(TaskSync $sync, ChecklistItem $item): string {
		return sprintf('pantry-%d-%d', (int)$item->getId(), (int)$sync->getId());
	}

	private static function objectUri(TaskSync $sync, ChecklistItem $item): string {
		return self::taskUid($sync, $item) . '.ics';
	}

	private function dueHasTime(ChecklistItem $item): bool {
		$rrule = $item->getRrule();
		return $rrule !== null && $this->recurrence->isSubDaily($rrule);
	}

	private function categoryName(?int $categoryId): ?string {
		if ($categoryId === null) {
			return null;
		}
		if (!array_key_exists($categoryId, $this->categoryNames)) {
			try {
				$this->categoryNames[$categoryId] = $this->categories->findById($categoryId)->getName();
			} catch (DoesNotExistException) {
				$this->categoryNames[$categoryId] = null;
			}
		}
		return $this->categoryNames[$categoryId];
	}

	/**
	 * @return list<TaskSync>
	 */
	private function syncsForList(int $listId): array {
		return $this->syncsByList[$listId] ??= array_values($this->syncs->findByList($listId));
	}
}
