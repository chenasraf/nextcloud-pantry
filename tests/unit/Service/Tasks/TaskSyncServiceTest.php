<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service\Tasks;

use OCA\Pantry\Db\Category;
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
use OCA\Pantry\Service\Tasks\TaskCalendar;
use OCA\Pantry\Service\Tasks\TaskSyncService;
use OCA\Pantry\Service\Tasks\TaskVTodo;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

class TaskSyncServiceTest extends TestCase {
	private TaskSyncMapper&MockObject $syncs;
	private TaskLinkMapper&MockObject $links;
	private TaskCalendar&MockObject $calendar;
	private ChecklistItemMapper&MockObject $items;
	private CategoryMapper&MockObject $categories;
	private PermissionService&MockObject $permissions;
	private ChecklistMapper&MockObject $lists;
	/** The synced checklist as the list mapper returns it. */
	private Checklist $listRow;
	/** @var list<int> Task lists the member can write to. */
	private array $writableTaskLists = [50, 60];
	private NotificationService&MockObject $notifications;
	private TaskSyncService $service;

	/** @var list<array{0: int, 1: string, 2: string}> putTask calls: calendar id, object uri, ics. */
	private array $puts = [];
	/** @var list<array{0: int, 1: string}> deleteTask calls. */
	private array $deletes = [];
	/** @var list<TaskLink> */
	private array $insertedLinks = [];
	/** @var (\Closure(int, string): void)|null Runs inside deleteTask, as the calendar's own events do. */
	private ?\Closure $onDelete = null;

	protected function setUp(): void {
		$this->syncs = $this->createMock(TaskSyncMapper::class);
		$this->links = $this->createMock(TaskLinkMapper::class);
		$this->calendar = $this->createMock(TaskCalendar::class);
		$this->items = $this->createMock(ChecklistItemMapper::class);
		$this->categories = $this->createMock(CategoryMapper::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_000);

		$this->calendar->method('putTask')->willReturnCallback(function (int $cal, string $uri, string $ics): string {
			$this->puts[] = [$cal, $uri, $ics];
			return '"etag"';
		});
		$this->calendar->method('deleteTask')->willReturnCallback(function (int $cal, string $uri): void {
			$this->deletes[] = [$cal, $uri];
			if ($this->onDelete !== null) {
				($this->onDelete)($cal, $uri);
			}
		});
		$this->calendar->method('findWritable')->willReturnCallback(
			fn (string $uid, int $id): ?array => in_array($id, $this->writableTaskLists, true) ? ['id' => $id, 'name' => 'Personal', 'color' => null, 'shared' => false] : null,
		);
		$this->links->method('insert')->willReturnCallback(function (TaskLink $link): TaskLink {
			$link->setId(count($this->insertedLinks) + 1);
			$this->insertedLinks[] = $link;
			return $link;
		});
		$this->syncs->method('insert')->willReturnCallback(static function (TaskSync $sync): TaskSync {
			$sync->setId(9);
			return $sync;
		});
		$category = new Category();
		$category->setName('Dairy');
		$this->categories->method('findById')->willReturn($category);

		$recurrence = $this->createMock(RecurrenceService::class);
		$recurrence->method('isSubDaily')->willReturn(false);

		$this->permissions = $this->createMock(PermissionService::class);
		$this->lists = $this->createMock(ChecklistMapper::class);
		$this->lists->method('findById')->willReturnCallback(fn (): Checklist => $this->listRow);
		$this->listRow = $this->list();
		$this->notifications = $this->createMock(NotificationService::class);
		$this->service = new TaskSyncService($this->syncs, $this->links, $this->calendar, $this->items, $this->lists, $this->categories, $recurrence, $this->permissions, $this->notifications, $time);
	}

	private function list(string $kind = Checklist::KIND_CHECKLIST): Checklist {
		$list = new Checklist();
		$list->setId(3);
		$list->setHouseId(1);
		$list->setName('Groceries');
		if ($kind !== Checklist::KIND_CHECKLIST) {
			$list->setKind($kind);
		}
		return $list;
	}

	private function item(int $id, array $props = []): ChecklistItem {
		$item = new ChecklistItem();
		$item->setId($id);
		$item->setListId($props['listId'] ?? 3);
		$item->setName($props['name'] ?? 'Milk');
		$item->setQuantity($props['quantity'] ?? null);
		$item->setCategoryId($props['categoryId'] ?? null);
		$item->setRrule($props['rrule'] ?? null);
		$item->setDeletedAt($props['deletedAt'] ?? null);
		return $item;
	}

	private function sync(string $scope = TaskSync::SCOPE_ALL, bool $owns = false): TaskSync {
		$sync = new TaskSync();
		$sync->setId(9);
		$sync->setListId(3);
		$sync->setUserId('alice');
		$sync->setCalendarId(50);
		$sync->setScope($scope);
		$sync->setOwnsCalendar($owns);
		return $sync;
	}

	private function linkFor(ChecklistItem $item, TaskSync $sync, ?array $snapshot = null): TaskLink {
		$link = new TaskLink();
		$link->setId(77);
		$link->setSyncId((int)$sync->getId());
		$link->setItemId((int)$item->getId());
		$link->setCalendarId($sync->getCalendarId());
		$link->setObjectUri(sprintf('pantry-%d-%d.ics', (int)$item->getId(), (int)$sync->getId()));
		if ($snapshot !== null) {
			$link->setSnapshotFields($snapshot);
		}
		return $link;
	}

	public function testEnableIntoANewTaskListPushesEveryItem(): void {
		$this->syncs->method('findForListAndUser')->willReturn(null);
		$this->links->method('findBySync')->willReturn([]);
		$this->items->method('findByList')->willReturn([
			$this->item(11, ['quantity' => '2 L', 'categoryId' => 4]),
			$this->item(12, ['name' => 'Bread']),
		]);
		$this->calendar->expects($this->once())->method('createTaskList')->with('alice', 'Groceries')->willReturn(60);

		$sync = $this->service->enable($this->list(), 'alice', null, '  ', TaskSync::SCOPE_ALL);

		$this->assertSame(60, $sync->getCalendarId());
		$this->assertTrue($sync->ownsCalendar());
		$this->assertCount(2, $this->puts);
		[$calendarId, $uri, $ics] = $this->puts[0];
		$this->assertSame(60, $calendarId);
		$this->assertSame('pantry-11-9.ics', $uri);
		$todo = Reader::read($ics)->VTODO;
		$this->assertSame('Milk (2 L)', (string)$todo->SUMMARY);
		$this->assertSame('Dairy', (string)$todo->CATEGORIES);
		$this->assertCount(2, $this->insertedLinks);
		$this->assertSame('Milk (2 L)', $this->insertedLinks[0]->snapshotFields()['summary'] ?? null);
	}

	public function testEnableOnlyScheduledItems(): void {
		$this->syncs->method('findForListAndUser')->willReturn(null);
		$this->links->method('findBySync')->willReturn([]);
		$this->items->method('findByList')->willReturn([
			$this->item(11),
			$this->item(12, ['name' => 'Water filter', 'rrule' => 'FREQ=WEEKLY']),
		]);

		$this->service->enable($this->list(), 'alice', 50, null, TaskSync::SCOPE_SCHEDULED);

		$this->assertCount(1, $this->puts);
		$this->assertSame('pantry-12-9.ics', $this->puts[0][1]);
	}

	public function testEnableRejectsInventories(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->enable($this->list(Checklist::KIND_INVENTORY), 'alice', 50, null, TaskSync::SCOPE_ALL);
	}

	public function testEnableRejectsATaskListTheAccountCannotWriteTo(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->enable($this->list(), 'alice', 999, null, TaskSync::SCOPE_ALL);
	}

	public function testUnchangedItemIsNotRewritten(): void {
		$sync = $this->sync();
		$item = $this->item(11);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([
			$this->linkFor($item, $sync, TaskVTodo::fields($item, null, false)),
		]);

		$this->service->itemWritten($item);

		$this->assertSame([], $this->puts);
	}

	public function testChangedItemUpdatesItsTask(): void {
		$sync = $this->sync();
		$before = $this->item(11);
		$after = $this->item(11, ['name' => 'Oat milk']);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([
			$this->linkFor($before, $sync, TaskVTodo::fields($before, null, false)),
		]);
		$this->links->expects($this->once())->method('update')
			->with($this->callback(static fn (TaskLink $link): bool => ($link->snapshotFields()['summary'] ?? null) === 'Oat milk'));

		$this->service->itemWritten($after);

		$this->assertCount(1, $this->puts);
		$this->assertSame('pantry-11-9.ics', $this->puts[0][1]);
	}

	public function testReopenedRepeatingItemReopensItsTaskWithTheNextDueDate(): void {
		$sync = $this->sync();
		$done = $this->item(11, ['name' => 'Water filter', 'rrule' => 'FREQ=WEEKLY']);
		$done->setDone(true);
		$done->setDoneAt(gmmktime(9, 0, 0, 11, 30, 2026));
		$done->setNextDueAt(gmmktime(12, 0, 0, 12, 7, 2026));
		$reopened = $this->item(11, ['name' => 'Water filter', 'rrule' => 'FREQ=WEEKLY']);
		$reopened->setNextDueAt(gmmktime(12, 0, 0, 12, 14, 2026));
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([
			$this->linkFor($done, $sync, TaskVTodo::fields($done, null, false)),
		]);

		$this->service->itemWritten($reopened);

		$this->assertCount(1, $this->puts);
		$todo = Reader::read($this->puts[0][2])->VTODO;
		$this->assertSame('NEEDS-ACTION', (string)$todo->STATUS);
		$this->assertSame('20261214', (string)$todo->DUE);
		$this->assertNull($todo->COMPLETED);
		$this->assertNull($todo->{'PERCENT-COMPLETE'});
		$this->assertNull($todo->RRULE);
	}

	public function testTaskHoldingMoreThanPantryWroteIsRewritten(): void {
		$sync = $this->sync();
		$item = $this->item(11);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([
			$this->linkFor($item, $sync, TaskVTodo::fields($item, null, false) + ['clientRepeats' => true]),
		]);

		$this->service->itemWritten($item);

		$this->assertCount(1, $this->puts);
	}

	public function testDeletingATaskUnlinksTheItemForThatMemberOnly(): void {
		$sync = $this->sync();
		$item = $this->item(11);
		$link = $this->linkFor($item, $sync, TaskVTodo::fields($item, null, false));
		$this->links->method('findByObject')->with(50, 'pantry-11-9.ics')->willReturn($link);
		$this->links->expects($this->once())->method('update');

		$this->service->taskRemoved(50, 'pantry-11-9.ics');

		$this->assertTrue($link->isUnlinked());
		$this->assertSame([], $this->deletes);
	}

	public function testUnlinkedItemIsNotWrittenBack(): void {
		$sync = $this->sync();
		$item = $this->item(11, ['name' => 'Oat milk']);
		$link = $this->linkFor($item, $sync, TaskVTodo::fields($this->item(11), null, false));
		$link->setUnlinkedAt(500);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([$link]);

		$this->service->itemWritten($item);

		$this->assertSame([], $this->puts);
		$this->assertSame([], $this->insertedLinks);
	}

	public function testRestoringATaskRelinksAndRewritesIt(): void {
		$sync = $this->sync();
		$item = $this->item(11, ['name' => 'Oat milk']);
		$link = $this->linkFor($item, $sync, TaskVTodo::fields($item, null, false));
		$link->setUnlinkedAt(500);
		$this->links->method('findByObject')->willReturn($link);
		$this->links->method('findByItem')->willReturn([$link]);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->items->method('findById')->willReturn($item);

		$this->service->taskRestored(50, 'pantry-11-9.ics');

		$this->assertFalse($link->isUnlinked());
		$this->assertCount(1, $this->puts);
		$this->assertSame('Oat milk', (string)Reader::read($this->puts[0][2])->VTODO->SUMMARY);
	}

	public function testSyncToTasksClearsTheTrashedCopyAndWritesTheTask(): void {
		$sync = $this->sync();
		$item = $this->item(11);
		$link = $this->linkFor($item, $sync, TaskVTodo::fields($item, null, false));
		$link->setUnlinkedAt(500);
		$this->links->method('findForSyncAndItem')->with(9, 11)->willReturn($link);
		$this->links->method('findByItem')->willReturn([$link]);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->items->method('findById')->willReturn($item);
		$this->calendar->expects($this->once())->method('deleteTrashedTask')->with(50, 'pantry-11-9.ics');

		$this->service->relinkItem($sync, 11);

		$this->assertFalse($link->isUnlinked());
		$this->assertCount(1, $this->puts);
	}

	public function testSyncToTasksLeavesALinkedItemAlone(): void {
		$sync = $this->sync();
		$item = $this->item(11);
		$this->links->method('findForSyncAndItem')->willReturn($this->linkFor($item, $sync, TaskVTodo::fields($item, null, false)));
		$this->calendar->expects($this->never())->method('deleteTrashedTask');

		$this->service->relinkItem($sync, 11);

		$this->assertSame([], $this->puts);
	}

	public function testPantrysOwnDeleteDoesNotUnlink(): void {
		$sync = $this->sync();
		$item = $this->item(11, ['deletedAt' => 400]);
		$link = $this->linkFor($item, $sync, TaskVTodo::fields($item, null, false));
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([$link]);
		$this->links->method('findByObject')->willReturn($link);
		$this->onDelete = fn (int $cal, string $uri) => $this->service->taskRemoved($cal, $uri);
		$this->links->expects($this->never())->method('update');

		$this->service->itemWritten($item);

		$this->assertFalse($link->isUnlinked());
	}

	public function testArchivingTheListRemovesItsTasksButKeepsUnlinks(): void {
		$sync = $this->sync();
		$milk = $this->item(11);
		$bread = $this->item(12, ['name' => 'Bread']);
		$unlinked = $this->linkFor($bread, $sync, TaskVTodo::fields($bread, null, false));
		$unlinked->setUnlinkedAt(500);
		$this->listRow->setArchivedAt(900);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findBySync')->willReturn([$this->linkFor($milk, $sync, TaskVTodo::fields($milk, null, false)), $unlinked]);
		$this->items->method('findByList')->willReturn([$milk, $bread]);
		$this->links->expects($this->once())->method('delete');
		$this->syncs->expects($this->never())->method('delete');

		$this->service->listStateChanged(3);

		$this->assertSame([[50, 'pantry-11-9.ics']], $this->deletes);
		$this->assertSame([], $this->puts);
	}

	public function testRestoringTheListBringsTasksBackExceptUnlinkedOnes(): void {
		$sync = $this->sync();
		$bread = $this->item(12, ['name' => 'Bread']);
		$unlinked = $this->linkFor($bread, $sync, TaskVTodo::fields($bread, null, false));
		$unlinked->setUnlinkedAt(500);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findBySync')->willReturn([$unlinked]);
		$this->items->method('findByList')->willReturn([$this->item(11), $bread]);

		$this->service->listStateChanged(3);

		$this->assertCount(1, $this->puts);
		$this->assertSame('pantry-11-9.ics', $this->puts[0][1]);
	}

	public function testItemWrittenOnAListInTheTrashStaysOutOfTasks(): void {
		$sync = $this->sync();
		$this->listRow->setDeletedAt(900);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([]);

		$this->service->itemWritten($this->item(11));

		$this->assertSame([], $this->puts);
	}

	public function testTrashingAnUnlinkedItemKeepsItsUnlink(): void {
		$sync = $this->sync();
		$item = $this->item(11, ['deletedAt' => 900]);
		$link = $this->linkFor($item, $sync, TaskVTodo::fields($item, null, false));
		$link->setUnlinkedAt(500);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([$link]);
		$this->links->expects($this->never())->method('delete');

		$this->service->itemWritten($item);

		$this->assertSame([], $this->deletes);
	}

	public function testDeletingTheListForGoodDropsItsSyncs(): void {
		$sync = $this->sync(owns: true);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findBySync')->willReturn([]);
		$this->syncs->expects($this->once())->method('delete')->with($sync);
		$this->syncs->method('countForCalendar')->willReturn(0);
		$this->calendar->expects($this->once())->method('deleteTaskListIfEmpty')->with(50);

		$this->service->listDeleted(3);
	}

	public function testDeletedTaskListStopsTheSyncAndTellsTheMember(): void {
		$sync = $this->sync();
		$sync->setHouseId(1);
		$this->writableTaskLists = [];
		$this->syncs->method('findByCalendar')->with(50)->willReturn([$sync]);
		$this->links->expects($this->once())->method('deleteBySync')->with(9);
		$this->syncs->expects($this->once())->method('delete')->with($sync);
		$this->notifications->expects($this->once())->method('notifyTaskSyncStopped')->with(1, 'alice', 3, 'Groceries');

		$this->service->taskListChanged(50);

		$this->assertSame([], $this->deletes);
		$this->assertSame([], $this->puts);
	}

	public function testLosingWriteAccessToASharedTaskListRemovesThatMembersTasks(): void {
		$sync = $this->sync();
		$sync->setHouseId(1);
		$this->writableTaskLists = [];
		$this->calendar->method('exists')->with(50)->willReturn(true);
		$this->syncs->method('findByCalendar')->willReturn([$sync]);
		$this->links->method('findBySync')->willReturn([$this->linkFor($this->item(11), $sync)]);
		$this->notifications->expects($this->once())->method('notifyTaskSyncStopped');

		$this->service->taskListChanged(50);

		$this->assertSame([[50, 'pantry-11-9.ics']], $this->deletes);
	}

	public function testSharingChangeLeavesSyncsThatCanStillWrite(): void {
		$this->syncs->method('findByCalendar')->willReturn([$this->sync()]);
		$this->syncs->expects($this->never())->method('delete');
		$this->notifications->expects($this->never())->method('notifyTaskSyncStopped');

		$this->service->taskListChanged(50);
	}

	public function testWritingIntoAGoneTaskListStopsTheSyncOnce(): void {
		$sync = $this->sync();
		$this->writableTaskLists = [];
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findBySync')->willReturn([]);
		$this->items->method('findByList')->willReturn([$this->item(11), $this->item(12, ['name' => 'Bread'])]);
		$this->syncs->expects($this->once())->method('delete')->with($sync);
		$this->notifications->expects($this->once())->method('notifyTaskSyncStopped');

		$this->service->listStateChanged(3);

		$this->assertSame([], $this->puts);
	}

	public function testItemOnAnUnsyncedListDoesNothing(): void {
		$this->syncs->method('findByList')->willReturn([]);
		$this->links->method('findByItem')->willReturn([]);

		$this->service->itemWritten($this->item(11));

		$this->assertSame([], $this->puts);
		$this->assertSame([], $this->deletes);
	}

	public function testTrashedItemLosesItsTask(): void {
		$sync = $this->sync();
		$item = $this->item(11, ['deletedAt' => 500]);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([$this->linkFor($item, $sync, [])]);
		$this->links->expects($this->once())->method('delete');

		$this->service->itemWritten($item);

		$this->assertSame([[50, 'pantry-11-9.ics']], $this->deletes);
		$this->assertSame([], $this->puts);
	}

	public function testItemMovedOffASyncedListLosesItsTask(): void {
		$sync = $this->sync();
		$item = $this->item(11, ['listId' => 4]);
		$this->syncs->method('findByList')->willReturn([]);
		$this->links->method('findByItem')->willReturn([$this->linkFor($item, $sync, [])]);

		$this->service->itemWritten($item);

		$this->assertSame([[50, 'pantry-11-9.ics']], $this->deletes);
	}

	public function testItemLosingItsScheduleLeavesAScheduledOnlySync(): void {
		$sync = $this->sync(TaskSync::SCOPE_SCHEDULED);
		$item = $this->item(11);
		$this->syncs->method('findByList')->willReturn([$sync]);
		$this->links->method('findByItem')->willReturn([$this->linkFor($item, $sync, [])]);

		$this->service->itemWritten($item);

		$this->assertSame([[50, 'pantry-11-9.ics']], $this->deletes);
	}

	public function testDisableKeepingTasksReleasesThemAndKeepsTheTaskList(): void {
		$sync = $this->sync(owns: true);
		$unlinked = $this->linkFor($this->item(12), $sync);
		$unlinked->setUnlinkedAt(500);
		$this->syncs->method('findForListAndUser')->willReturn($sync);
		$this->links->method('findBySync')->willReturn([$this->linkFor($this->item(11), $sync), $unlinked]);
		$this->links->expects($this->once())->method('deleteBySync')->with(9);
		$this->calendar->expects($this->once())->method('releaseTask')->with(50, 'pantry-11-9.ics');
		$this->calendar->expects($this->never())->method('deleteTaskListIfEmpty');

		$this->service->disable(3, 'alice', true);

		$this->assertSame([], $this->deletes);
	}

	public function testLosingAccessRemovesOnlyThatMembersSync(): void {
		$kept = $this->sync();
		$lost = $this->sync();
		$lost->setId(10);
		$lost->setUserId('bob');
		$this->syncs->method('findByHouse')->with(1)->willReturn([$kept, $lost]);
		$this->permissions->method('can')->willReturnCallback(static fn (int $house, string $uid): bool => $uid === 'alice');
		$this->permissions->method('canAccessList')->willReturn(true);
		$this->links->method('findBySync')->willReturnCallback(fn (int $syncId): array => $syncId === 10 ? [$this->linkFor($this->item(11), $lost)] : []);
		$this->syncs->expects($this->once())->method('delete')->with($lost);

		$this->service->dropLostAccess(1);

		$this->assertSame([[50, 'pantry-11-10.ics']], $this->deletes);
	}

	public function testLosingAccessToTheListRemovesTheSync(): void {
		$sync = $this->sync();
		$this->syncs->method('findByHouse')->willReturn([$sync]);
		$this->permissions->method('can')->willReturn(true);
		$this->permissions->method('canAccessList')->with(1, 'alice', 3)->willReturn(false);
		$this->links->method('findBySync')->willReturn([]);
		$this->syncs->expects($this->once())->method('delete')->with($sync);

		$this->service->dropLostAccess(1);
	}

	public function testDisableRemovesTasksAndTheTaskListPantryCreated(): void {
		$sync = $this->sync(owns: true);
		$this->syncs->method('findForListAndUser')->willReturn($sync);
		$this->links->method('findBySync')->willReturn([$this->linkFor($this->item(11), $sync), $this->linkFor($this->item(12), $sync)]);
		$this->links->expects($this->once())->method('deleteBySync')->with(9);
		$this->syncs->expects($this->once())->method('delete')->with($sync);
		$this->syncs->method('countForCalendar')->willReturn(0);
		$this->calendar->expects($this->once())->method('deleteTaskListIfEmpty')->with(50);

		$this->service->disable(3, 'alice');

		$this->assertSame([[50, 'pantry-11-9.ics'], [50, 'pantry-12-9.ics']], $this->deletes);
	}

	public function testDisableKeepsATaskListAnotherSyncStillUses(): void {
		$sync = $this->sync(owns: true);
		$this->syncs->method('findForListAndUser')->willReturn($sync);
		$this->links->method('findBySync')->willReturn([]);
		$this->syncs->method('countForCalendar')->willReturn(1);
		$this->calendar->expects($this->never())->method('deleteTaskListIfEmpty');

		$this->service->disable(3, 'alice');
	}

	public function testDisableKeepsATaskListTheMemberPicked(): void {
		$sync = $this->sync(owns: false);
		$this->syncs->method('findForListAndUser')->willReturn($sync);
		$this->links->method('findBySync')->willReturn([]);
		$this->syncs->method('countForCalendar')->willReturn(0);
		$this->calendar->expects($this->never())->method('deleteTaskListIfEmpty');

		$this->service->disable(3, 'alice');
	}
}
