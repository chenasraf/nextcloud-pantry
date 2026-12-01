<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service\Tasks;

use OCA\Pantry\Activity\ActivityPublisher;
use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\House;
use OCA\Pantry\Db\TaskLink;
use OCA\Pantry\Db\TaskLinkMapper;
use OCA\Pantry\Db\TaskSync;
use OCA\Pantry\Db\TaskSyncMapper;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\HouseService;
use OCA\Pantry\Service\NotificationService;
use OCA\Pantry\Service\RestockService;
use OCA\Pantry\Service\Tasks\TaskInboundService;
use OCA\Pantry\Service\Tasks\TaskSyncService;
use OCA\Pantry\Service\Tasks\TaskVTodo;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TaskInboundServiceTest extends TestCase {
	private TaskSyncService&MockObject $sync;
	private TaskLinkMapper&MockObject $links;
	private ChecklistService&MockObject $checklists;
	private RestockService&MockObject $restock;
	private ActivityPublisher&MockObject $activity;
	private NotificationService&MockObject $notifications;
	private TaskInboundService $service;
	private ChecklistItem $item;
	private TaskLink $link;

	protected function setUp(): void {
		$this->sync = $this->createMock(TaskSyncService::class);
		$this->sync->method('holding')->willReturnCallback(static function (TaskLink $link, callable $apply): void {
			$apply();
		});
		$this->links = $this->createMock(TaskLinkMapper::class);
		$syncs = $this->createMock(TaskSyncMapper::class);
		$this->checklists = $this->createMock(ChecklistService::class);
		$this->restock = $this->createMock(RestockService::class);
		$houses = $this->createMock(HouseService::class);
		$this->activity = $this->createMock(ActivityPublisher::class);
		$this->notifications = $this->createMock(NotificationService::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(5_000);

		$sync = new TaskSync();
		$sync->setId(9);
		$sync->setHouseId(1);
		$sync->setListId(3);
		$sync->setUserId('bob');
		$syncs->method('findByIds')->willReturn([9 => $sync]);

		$house = new House();
		$house->setName('Home');
		$houses->method('get')->willReturn($house);
		$list = new Checklist();
		$list->setName('Groceries');
		$this->checklists->method('getList')->willReturn($list);

		$this->item = new ChecklistItem();
		$this->item->setId(11);
		$this->item->setListId(3);
		$this->item->setName('Milk');
		$this->item->setQuantity('2 L');
		$this->checklists->method('getItem')->willReturn($this->item);
		$this->checklists->method('updateItem')->willReturnCallback(fn (): ChecklistItem => $this->item);

		$this->link = new TaskLink();
		$this->link->setId(77);
		$this->link->setSyncId(9);
		$this->link->setItemId(11);
		$this->link->setCalendarId(50);
		$this->link->setObjectUri('pantry-11-9.ics');
		$this->link->setSnapshotFields(TaskVTodo::fields($this->item, 'Dairy', false));

		$this->service = new TaskInboundService($this->sync, $this->links, $syncs, $this->checklists, $this->restock, $houses, $this->activity, $this->notifications, $time);
	}

	/**
	 * The task as a client saves it: Pantry's last write with some fields changed.
	 */
	private function edited(array $changes): string {
		$fields = array_replace($this->link->snapshotFields() ?? [], $changes);
		return TaskVTodo::render('pantry-11-9', 11, $fields, 0);
	}

	private function changed(string $ics): void {
		$this->service->taskChanged(50, 'pantry-11-9.ics', $ics, '"new-etag"');
	}

	public function testIgnoresPantrysOwnWrite(): void {
		$this->sync->method('isWriting')->willReturn(true);
		$this->links->expects($this->never())->method('findByObject');

		$this->changed($this->edited(['summary' => 'Oat milk (2 L)']));
	}

	public function testIgnoresTasksPantryDoesNotSync(): void {
		$this->links->method('findByObject')->willReturn(null);
		$this->checklists->expects($this->never())->method('updateItem');

		$this->changed($this->edited(['summary' => 'Oat milk (2 L)']));
	}

	public function testUnchangedTaskOnlyRecordsItsNewEtag(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->links->expects($this->once())->method('update');
		$this->checklists->expects($this->never())->method('updateItem');
		$this->restock->expects($this->never())->method('toggle');

		$this->changed($this->edited([]));

		$this->assertSame('"new-etag"', $this->link->getEtag());
	}

	public function testRenameDropsTheQuantityPantryWrote(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->checklists->expects($this->once())->method('updateItem')->with(11, ['name' => 'Oat milk']);
		$this->activity->expects($this->once())->method('publishItemUpdated');

		$this->changed($this->edited(['summary' => 'Oat milk (2 L)']));

		$this->assertSame('Oat milk (2 L)', $this->link->snapshotFields()['summary'] ?? null);
	}

	public function testQuantityEditChangesTheQuantity(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->checklists->expects($this->once())->method('updateItem')->with(11, ['quantity' => '3 L']);

		$this->changed($this->edited(['summary' => 'Milk (3 L)']));
	}

	public function testRemovingTheBracketsClearsTheQuantity(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->checklists->expects($this->once())->method('updateItem')->with(11, ['quantity' => null]);

		$this->changed($this->edited(['summary' => 'Milk']));
	}

	public function testNameAndQuantityChangeTogether(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->checklists->expects($this->once())->method('updateItem')->with(11, ['name' => 'Oat milk', 'quantity' => '1 L']);

		$this->changed($this->edited(['summary' => 'Oat milk (1 L)']));
	}

	public function testTickRunsTheSameTickAsPantry(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$completedAt = gmmktime(9, 0, 0, 12, 1, 2026);
		$ticked = clone $this->item;
		$ticked->setDone(true);
		$this->restock->expects($this->once())->method('toggle')
			->with(11, 'bob', true, $completedAt)
			->willReturn(['item' => $ticked, 'restocked' => [], 'undone' => [], 'events' => [], 'changed' => true]);
		$this->notifications->expects($this->once())->method('notifyItemDone')->with(1, 'bob', 'Milk', 'Groceries');
		$this->activity->expects($this->once())->method('publishItemDone');
		$this->checklists->expects($this->never())->method('updateItem');

		$this->changed($this->edited(['done' => true, 'completed' => '20261201T090000Z']));
	}

	public function testEditToOneFieldLeavesTheOthersAlone(): void {
		// Pantry last wrote the item as done; this copy has that, and only its
		// title changed. The tick must not be undone.
		$this->item->setDone(true);
		$this->link->setSnapshotFields(TaskVTodo::fields($this->item, 'Dairy', false));
		$this->links->method('findByObject')->willReturn($this->link);
		$this->restock->expects($this->never())->method('toggle');
		$this->checklists->expects($this->once())->method('updateItem')->with(11, ['name' => 'Oat milk']);

		$this->changed($this->edited(['summary' => 'Oat milk (2 L)']));
	}

	public function testDueDateIsIgnoredOnAnItemThatDoesNotRepeat(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->checklists->expects($this->never())->method('updateItem');

		$this->changed($this->edited(['due' => '20261205']));
	}

	public function testDueDateMovesARepeatingItem(): void {
		$this->item->setRrule('FREQ=WEEKLY');
		$this->links->method('findByObject')->willReturn($this->link);
		$this->checklists->expects($this->once())->method('updateItem')
			->with(11, ['nextDueAt' => TaskVTodo::dueTimestamp('20261205')]);

		$this->changed($this->edited(['due' => '20261205']));
	}

	public function testCategoryEditsAreNotTaken(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->checklists->expects($this->never())->method('updateItem');
		$this->restock->expects($this->never())->method('toggle');

		$this->changed($this->edited(['categories' => ['Snacks']]));
	}

	public function testARepeatRuleAddedInTasksIsWrittenOver(): void {
		$this->links->method('findByObject')->willReturn($this->link);
		$this->sync->expects($this->once())->method('holding');
		$this->checklists->expects($this->never())->method('updateItem');

		$this->changed(str_replace('END:VTODO', "RRULE:FREQ=DAILY\r\nEND:VTODO", $this->edited([])));

		$this->assertTrue($this->link->snapshotFields()['clientRepeats'] ?? false);
	}

	public function testChangedFields(): void {
		$base = TaskVTodo::fields($this->item, null, false);
		$this->assertSame([], TaskInboundService::changedFields($base, $base));
		$this->assertSame(['summary', 'done'], TaskInboundService::changedFields($base, ['summary' => 'x', 'done' => true] + $base));
		$this->assertSame([], TaskInboundService::changedFields($base, ['categories' => ['x'], 'completed' => 'y'] + $base));
	}
}
