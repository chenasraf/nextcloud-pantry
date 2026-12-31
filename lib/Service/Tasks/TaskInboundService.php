<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Tasks;

use OCA\Pantry\Activity\ActivityPublisher;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\TaskLink;
use OCA\Pantry\Db\TaskLinkMapper;
use OCA\Pantry\Db\TaskSync;
use OCA\Pantry\Db\TaskSyncMapper;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\HouseService;
use OCA\Pantry\Service\NotificationService;
use OCA\Pantry\Service\RestockService;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Applies edits a member makes to a synced task, in Tasks or any CalDAV
 * client, back to the Pantry item.
 *
 * Only the fields that differ from what Pantry last wrote to that task are
 * taken, so a copy that hasn't caught up with someone else's change can't undo
 * it, and two members changing different fields both get their way.
 *
 * @psalm-import-type TaskFieldSet from TaskVTodo
 */
class TaskInboundService {
	/** Fields an edit in Tasks may change on the item. Categories and repeat rules stay Pantry's. */
	private const MERGED = ['summary', 'description', 'due', 'done'];
	private const REPEATS = 'clientRepeats';

	public function __construct(
		private TaskSyncService $sync,
		private TaskLinkMapper $links,
		private TaskSyncMapper $syncs,
		private ChecklistService $checklists,
		private RestockService $restock,
		private HouseService $houses,
		private ActivityPublisher $activity,
		private NotificationService $notifications,
		private ITimeFactory $time,
	) {
	}

	/**
	 * A task changed in a calendar. Anything that isn't one of Pantry's synced
	 * tasks, or is Pantry's own write, is ignored.
	 */
	public function taskChanged(int $calendarId, string $objectUri, string $ics, ?string $etag): void {
		if ($this->sync->isWriting($calendarId, $objectUri)) {
			return;
		}
		$link = $this->links->findByObject($calendarId, $objectUri);
		if ($link === null || $link->isUnlinked()) {
			return;
		}
		$snapshot = $link->snapshotFields();
		$incoming = TaskVTodo::parse($ics);
		if ($snapshot === null || $incoming === null) {
			return;
		}

		$changed = self::changedFields($snapshot, $incoming);
		// Recorded in the snapshot because the task does hold it; Pantry never
		// writes the key, so the write-back after this edit always replaces the task.
		$repeats = TaskVTodo::repeats($ics);
		unset($snapshot[self::REPEATS]);
		if ($repeats) {
			$snapshot[self::REPEATS] = true;
		}
		if ($changed === []) {
			$this->pin($link, $snapshot, $etag);
			if ($repeats) {
				$this->sync->holding($link, static function (): void {
				});
			}
			return;
		}

		$sync = $this->syncs->findByIds([$link->getSyncId()])[$link->getSyncId()] ?? null;
		try {
			$item = $this->checklists->getItem($link->getItemId());
		} catch (NotFoundException) {
			return;
		}
		if ($sync === null) {
			return;
		}

		// Record what the task holds now before touching the item: the write-back
		// after the edit then only rewrites the task where Pantry's result differs.
		$next = $snapshot;
		foreach ($changed as $field) {
			$next[$field] = $incoming[$field];
		}
		if (in_array('done', $changed, true)) {
			$next['completed'] = $incoming['completed'];
		}
		$this->pin($link, $next, $etag);

		$this->sync->holding($link, function () use ($sync, $item, $changed, $incoming): void {
			$this->applyEdits($sync, $item, $changed, $incoming);
			if (in_array('done', $changed, true) && $incoming['done'] !== $item->getDone()) {
				$this->applyDone($sync, $item, $incoming);
			}
		});
	}

	/**
	 * @param array<string, mixed> $snapshot
	 * @param TaskFieldSet $incoming
	 * @return list<string>
	 */
	public static function changedFields(array $snapshot, array $incoming): array {
		$changed = [];
		foreach (self::MERGED as $field) {
			if (($snapshot[$field] ?? null) !== $incoming[$field]) {
				$changed[] = $field;
			}
		}
		return $changed;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function pin(TaskLink $link, array $fields, ?string $etag): void {
		$link->setSnapshotFields($fields);
		if ($etag !== null) {
			$link->setEtag($etag);
		}
		$link->setUpdatedAt($this->time->getTime());
		$this->links->update($link);
	}

	/**
	 * @param list<string> $changed
	 * @param TaskFieldSet $incoming
	 */
	private function applyEdits(TaskSync $sync, ChecklistItem $item, array $changed, array $incoming): void {
		$patch = [];
		if (in_array('summary', $changed, true)) {
			['name' => $name, 'quantity' => $quantity] = TaskVTodo::splitSummary($incoming['summary']);
			if ($name !== '' && $name !== $item->getName()) {
				$patch['name'] = $name;
			}
			$current = trim($item->getQuantity() ?? '');
			if (($quantity ?? '') !== $current) {
				$patch['quantity'] = $quantity;
			}
		}
		if (in_array('description', $changed, true)) {
			$patch['description'] = $incoming['description'];
		}
		// Only a repeating item has a due date in Pantry; one set on any other
		// task is overwritten the next time Pantry writes it.
		if (in_array('due', $changed, true) && $item->getRrule() !== null) {
			$patch['nextDueAt'] = TaskVTodo::dueTimestamp($incoming['due']);
		}
		if ($patch === []) {
			return;
		}

		$updated = $this->checklists->updateItem((int)$item->getId(), $patch);
		[$houseName, $listName] = $this->names($sync, $updated);
		$this->activity->publishItemUpdated(
			$sync->getHouseId(),
			$houseName,
			$sync->getUserId(),
			(int)$updated->getId(),
			$updated->getName(),
			$updated->getListId(),
			$listName,
		);
	}

	/**
	 * Ticking or reopening a task does what the member's tick in Pantry does:
	 * restock, recurrence, activity and the done notification.
	 *
	 * @param TaskFieldSet $incoming
	 */
	private function applyDone(TaskSync $sync, ChecklistItem $item, array $incoming): void {
		$uid = $sync->getUserId();
		$at = $incoming['done'] ? (TaskVTodo::dueTimestamp($incoming['completed']) ?? $this->time->getTime()) : $this->time->getTime();
		$result = $this->restock->toggle((int)$item->getId(), $uid, $incoming['done'], $at);
		if (!$result['changed']) {
			return;
		}
		$toggled = $result['item'];
		[$houseName, $listName] = $this->names($sync, $toggled);
		if ($incoming['done']) {
			$this->notifications->notifyItemDone($sync->getHouseId(), $uid, $toggled->getName(), $listName, $sync->getListId());
			$this->activity->publishItemDone(
				$sync->getHouseId(),
				$houseName,
				$uid,
				(int)$toggled->getId(),
				$toggled->getName(),
				$toggled->getListId(),
				$listName,
				$result['restocked'],
			);
		} else {
			$this->activity->publishItemReopened(
				$sync->getHouseId(),
				$houseName,
				$uid,
				(int)$toggled->getId(),
				$toggled->getName(),
				$toggled->getListId(),
				$listName,
			);
		}
	}

	/**
	 * @return array{0: string, 1: string} House name, list name.
	 */
	private function names(TaskSync $sync, ChecklistItem $item): array {
		return [
			$this->houses->get($sync->getHouseId())->getName(),
			$this->checklists->getList($item->getListId(), includeDeleted: true)->getName(),
		];
	}
}
