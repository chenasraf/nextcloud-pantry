<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Db\Category;
use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\FieldDefinition;
use OCA\Pantry\Db\FieldOption;
use OCA\Pantry\Db\House;
use OCA\Pantry\Db\HouseMapper;
use OCA\Pantry\Db\Label;
use OCA\Pantry\Db\ListRoleMapper;
use OCA\Pantry\Migration\Version39Date20261009000000;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\ItemDefaults;
use OCA\Pantry\Service\RecurrenceService;
use OCA\Pantry\Service\StockRules;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ChecklistServiceTest extends TestCase {
	/** @var ChecklistMapper&MockObject */
	private ChecklistMapper $listMapper;
	/** @var ChecklistItemMapper&MockObject */
	private ChecklistItemMapper $itemMapper;
	/** @var \OCA\Pantry\Db\ItemStoreMapper&MockObject */
	private \OCA\Pantry\Db\ItemStoreMapper $itemStoreMapper;
	/** @var \OCA\Pantry\Db\ItemPriceMapper&MockObject */
	private \OCA\Pantry\Db\ItemPriceMapper $itemPriceMapper;
	/** @var \OCP\IDBConnection&MockObject */
	private \OCP\IDBConnection $db;
	/** @var \OCA\Pantry\Db\ListRoleMapper&MockObject */
	private \OCA\Pantry\Db\ListRoleMapper $listRoleMapper;
	/** @var \OCA\Pantry\Db\CategoryMapper&MockObject */
	private \OCA\Pantry\Db\CategoryMapper $categoryMapper;
	/** @var \OCA\Pantry\Db\LabelMapper&MockObject */
	private \OCA\Pantry\Db\LabelMapper $labelMapper;
	/** @var \OCA\Pantry\Db\ItemLabelMapper&MockObject */
	private \OCA\Pantry\Db\ItemLabelMapper $itemLabelMapper;
	/** @var \OCA\Pantry\Db\FieldDefinitionMapper&MockObject */
	private \OCA\Pantry\Db\FieldDefinitionMapper $fieldDefMapper;
	/** @var \OCA\Pantry\Db\FieldOptionMapper&MockObject */
	private \OCA\Pantry\Db\FieldOptionMapper $fieldOptionMapper;
	/** @var \OCA\Pantry\Db\FieldValueMapper&MockObject */
	private \OCA\Pantry\Db\FieldValueMapper $fieldValueMapper;
	/** @var \OCA\Pantry\Db\ListTemplateMapper&MockObject */
	private \OCA\Pantry\Db\ListTemplateMapper $listTemplateMapper;
	/** @var \OCA\Pantry\Service\StockLinkService&MockObject */
	private \OCA\Pantry\Service\StockLinkService $stockLinks;
	/** @var \OCA\Pantry\Service\ItemMemoryService&MockObject */
	private \OCA\Pantry\Service\ItemMemoryService $memory;
	private ChecklistService $svc;
	private House $house;

	protected function setUp(): void {
		$this->listMapper = $this->createMock(ChecklistMapper::class);
		$this->itemMapper = $this->createMock(ChecklistItemMapper::class);
		$this->itemStoreMapper = $this->createMock(\OCA\Pantry\Db\ItemStoreMapper::class);
		$this->itemPriceMapper = $this->createMock(\OCA\Pantry\Db\ItemPriceMapper::class);
		$this->listRoleMapper = $this->createMock(ListRoleMapper::class);
		$this->categoryMapper = $this->createMock(\OCA\Pantry\Db\CategoryMapper::class);
		$this->labelMapper = $this->createMock(\OCA\Pantry\Db\LabelMapper::class);
		$this->itemLabelMapper = $this->createMock(\OCA\Pantry\Db\ItemLabelMapper::class);
		$this->fieldDefMapper = $this->createMock(\OCA\Pantry\Db\FieldDefinitionMapper::class);
		$this->fieldOptionMapper = $this->createMock(\OCA\Pantry\Db\FieldOptionMapper::class);
		$this->fieldValueMapper = $this->createMock(\OCA\Pantry\Db\FieldValueMapper::class);
		$this->listTemplateMapper = $this->createMock(\OCA\Pantry\Db\ListTemplateMapper::class);
		$this->stockLinks = $this->createMock(\OCA\Pantry\Service\StockLinkService::class);
		// Houses reopen recurring items at 08:00 (the default) by which
		// computeNextDueAt snaps the time of day of every non-sub-daily occurrence.
		$this->house = new House();
		$this->house->setRecurrenceTime(House::DEFAULT_RECURRENCE_TIME);
		$houseMapper = $this->createMock(HouseMapper::class);
		$houseMapper->method('findById')->willReturn($this->house);
		$this->db = $this->createMock(\OCP\IDBConnection::class);
		$this->svc = new ChecklistService(
			$this->listMapper,
			$this->itemMapper,
			new RecurrenceService(),
			$this->listRoleMapper,
			$this->itemStoreMapper,
			$this->itemPriceMapper,
			$houseMapper,
			$this->categoryMapper,
			$this->itemLabelMapper,
			$this->labelMapper,
			$this->fieldDefMapper,
			$this->fieldOptionMapper,
			$this->fieldValueMapper,
			$this->createMock(\OCA\Pantry\Service\CustomFieldReminderService::class),
			$this->db,
			$this->listTemplateMapper,
			new \OCA\Pantry\Service\ScopedTaxonomyService(
				$this->categoryMapper,
				$this->labelMapper,
				$this->fieldDefMapper,
				$this->fieldOptionMapper,
			),
			$this->stockLinks,
			$this->createMock(\OCA\Pantry\Service\LinkedProductService::class),
			$this->memory = $this->createMock(\OCA\Pantry\Service\ItemMemoryService::class),
		);
	}

	private function makeItem(array $overrides = []): ChecklistItem {
		$item = new ChecklistItem();
		$item->setListId($overrides['listId'] ?? 1);
		$item->setName($overrides['name'] ?? 'Milk');
		$item->setCategoryId($overrides['categoryId'] ?? null);
		$item->setQuantity($overrides['quantity'] ?? null);
		$item->setDone($overrides['done'] ?? false);
		$item->setDoneAt($overrides['doneAt'] ?? null);
		$item->setDoneBy($overrides['doneBy'] ?? null);
		$item->setRrule($overrides['rrule'] ?? null);
		$item->setRepeatFromCompletion($overrides['repeatFromCompletion'] ?? false);
		$item->setDeleteOnDone($overrides['deleteOnDone'] ?? false);
		$item->setNextDueAt($overrides['nextDueAt'] ?? null);
		$item->setSortOrder($overrides['sortOrder'] ?? 0);
		$item->setCreatedAt($overrides['createdAt'] ?? 0);
		$item->setUpdatedAt($overrides['updatedAt'] ?? 0);
		$item->setArchivedAt($overrides['archivedAt'] ?? null);
		return $item;
	}

	public function testListItemsAutoUnchecksDueRecurring(): void {
		$now = strtotime('2033-05-18 12:00:00 UTC'); // past the 08:00 reopen time
		$dueItem = $this->makeItem([
			'done' => true,
			'doneAt' => $now - 86400 * 8,
			'doneBy' => 'alice',
			'rrule' => 'FREQ=WEEKLY',
			'repeatFromCompletion' => true,
			'nextDueAt' => $now - 10,
		]);
		$freshItem = $this->makeItem([
			'done' => true,
			'doneAt' => $now - 3600,
			'doneBy' => 'alice',
			'rrule' => 'FREQ=WEEKLY',
			'nextDueAt' => $now + 86400 * 3,
		]);

		$this->itemMapper->method('findByList')->willReturn([$dueItem, $freshItem]);
		$this->itemMapper->method('findDueRecurring')->willReturn([$dueItem]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (ChecklistItem $i) {
				return $i->getDone() === false
					&& $i->getDoneAt() === null
					&& $i->getDoneBy() === null
					&& $i->getNextDueAt() === null;
			}));

		$result = $this->svc->listItems(1, 'custom', 'name_asc', $now);
		$this->assertCount(2, $result);
		$this->assertFalse($result[0]->getDone(), 'Due item should be reopened');
		$this->assertTrue($result[1]->getDone(), 'Fresh item should stay done');
	}

	public function testToggleItemOnNonRecurringDoesNotSetNextDue(): void {
		$item = $this->makeItem();
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);

		$toggled = $this->svc->toggleItem(42, 'alice', 1_000_000_000);
		$this->assertTrue($toggled->getDone());
		$this->assertSame('alice', $toggled->getDoneBy());
		$this->assertSame(1_000_000_000, $toggled->getDoneAt());
		$this->assertNull($toggled->getNextDueAt());
	}

	public function testToggleItemFromCompletionModeComputesNextDueFromNow(): void {
		$now = 1_700_000_000; // 2023-11-14 22:13:20 UTC
		$item = $this->makeItem([
			'rrule' => 'FREQ=WEEKLY',
			'repeatFromCompletion' => true,
			'createdAt' => $now - 86400 * 30, // irrelevant in this mode
		]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);

		$toggled = $this->svc->toggleItem(42, 'alice', $now);
		$this->assertTrue($toggled->getDone());
		// Raw next occurrence, one week on. The reopen time is applied later, by
		// the background job, not baked into next_due_at.
		$this->assertSame($now + 7 * 86400, $toggled->getNextDueAt());
	}

	public function testToggleItemFixedScheduleModeComputesFromCreatedAtAnchor(): void {
		// createdAt is a Monday at 00:00 UTC, and we tick off on the following Wednesday.
		$anchor = strtotime('2026-04-06 00:00:00 UTC'); // Monday
		$now = strtotime('2026-04-08 10:00:00 UTC');    // Wednesday
		$expected = strtotime('2026-04-13 00:00:00 UTC'); // next Monday, raw (reopen time applied by the job)

		$item = $this->makeItem([
			'rrule' => 'FREQ=WEEKLY',
			'repeatFromCompletion' => false,
			'createdAt' => $anchor,
		]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);

		$toggled = $this->svc->toggleItem(42, 'alice', $now);
		$this->assertTrue($toggled->getDone());
		$this->assertSame($expected, $toggled->getNextDueAt());
	}

	public function testToggleItemSubDailyComputesNextFromNow(): void {
		// Hourly schedules are day-time agnostic: next_due_at is one hour on.
		$now = 1_700_000_000;
		$item = $this->makeItem([
			'rrule' => 'FREQ=HOURLY',
			'repeatFromCompletion' => true,
		]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);

		$toggled = $this->svc->toggleItem(42, 'alice', $now);
		$this->assertSame($now + 3600, $toggled->getNextDueAt());
	}

	public function testToggleItemFixedDailyAdvancesPastToday(): void {
		// Fixed daily schedule anchored at 11:30, ticked off today at 10:00.
		// next_due_at must be tomorrow's occurrence, not today's — otherwise an
		// early reopen at the house reopen time would re-fire it the same day.
		$anchor = strtotime('2026-04-06 11:30:00 UTC');
		$now = strtotime('2026-04-08 10:00:00 UTC');
		$expected = strtotime('2026-04-09 11:30:00 UTC');

		$item = $this->makeItem([
			'rrule' => 'FREQ=DAILY',
			'repeatFromCompletion' => false,
			'createdAt' => $anchor,
		]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);

		$toggled = $this->svc->toggleItem(42, 'alice', $now);
		$this->assertSame($expected, $toggled->getNextDueAt());
	}

	public function testUncheckItemsClearsDoneStateAndFields(): void {
		$done = $this->makeItem(['done' => true, 'doneAt' => 123, 'doneBy' => 'bob', 'nextDueAt' => 999]);
		$done->setId(42);
		$this->itemMapper->method('findById')->willReturn($done);
		$this->itemMapper->expects($this->once())->method('update')->willReturn($done);

		$changed = $this->svc->uncheckItems([42], 1_000);
		$this->assertCount(1, $changed);
		$this->assertFalse($done->getDone());
		$this->assertNull($done->getDoneAt());
		$this->assertNull($done->getDoneBy());
		$this->assertNull($done->getNextDueAt());
		$this->assertSame(1_000, $done->getUpdatedAt());
	}

	public function testUncheckItemsLeavesAlreadyUncheckedItemsUntouched(): void {
		$undone = $this->makeItem(['done' => false]);
		$undone->setId(7);
		$this->itemMapper->method('findById')->willReturn($undone);
		$this->itemMapper->expects($this->never())->method('update');

		$this->assertSame([], $this->svc->uncheckItems([7]));
	}

	public function testUncheckItemsSkipsMissingItems(): void {
		$this->itemMapper->method('findById')
			->willThrowException(new DoesNotExistException('gone'));
		$this->itemMapper->expects($this->never())->method('update');

		$this->assertSame([], $this->svc->uncheckItems([999]));
	}

	public function testUncheckItemsRunsInASingleTransaction(): void {
		$a = $this->makeItem(['done' => true]);
		$a->setId(1);
		$b = $this->makeItem(['done' => true]);
		$b->setId(2);
		$this->itemMapper->method('findById')->willReturnMap([
			[1, false, $a],
			[2, false, $b],
		]);

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');
		$this->itemMapper->expects($this->exactly(2))->method('update');

		$changed = $this->svc->uncheckItems([1, 2]);
		$this->assertCount(2, $changed);
	}

	public function testReopenDueItemsWaitsUntilReopenTime(): void {
		// Item due today at 13:00 (raw). House reopen time is 08:00. Before 08:00
		// the job must not reopen it yet.
		$item = $this->makeItem([
			'rrule' => 'FREQ=DAILY',
			'repeatFromCompletion' => false,
			'createdAt' => strtotime('2026-04-06 13:00:00 UTC'),
			'done' => true,
			'nextDueAt' => strtotime('2026-04-08 13:00:00 UTC'),
		]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findDueRecurring')->willReturn([$item]);
		$this->itemMapper->expects($this->never())->method('update');

		$reopened = $this->svc->reopenDueItems(strtotime('2026-04-08 07:00:00 UTC'));
		$this->assertCount(0, $reopened);
	}

	public function testReopenDueItemsReopensEarlyOnceReopenTimePassed(): void {
		// Same item, now 09:00 — past the 08:00 reopen time but before the raw
		// 13:00 occurrence. It reopens now, and next_due_at advances to tomorrow.
		$item = $this->makeItem([
			'rrule' => 'FREQ=DAILY',
			'repeatFromCompletion' => false,
			'createdAt' => strtotime('2026-04-06 13:00:00 UTC'),
			'done' => true,
			'nextDueAt' => strtotime('2026-04-08 13:00:00 UTC'),
		]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findDueRecurring')->willReturn([$item]);
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);

		$reopened = $this->svc->reopenDueItems(strtotime('2026-04-08 09:00:00 UTC'));
		$this->assertCount(1, $reopened);
		$this->assertFalse($reopened[0]->getDone());
		$this->assertSame(strtotime('2026-04-09 13:00:00 UTC'), $reopened[0]->getNextDueAt());
	}

	public function testReopenTimeIsReadInTheHouseTimezone(): void {
		// 06:00 in Toronto (UTC-4 in April) is 10:00 UTC.
		$this->house->setRecurrenceTime(360);
		$this->house->setTimezone('America/Toronto');
		$item = $this->makeItem([
			'rrule' => 'FREQ=DAILY',
			'repeatFromCompletion' => false,
			'createdAt' => strtotime('2026-04-06 13:00:00 UTC'),
			'done' => true,
			'nextDueAt' => strtotime('2026-04-08 13:00:00 UTC'),
		]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findDueRecurring')->willReturn([$item]);
		$this->itemMapper->method('update')->willReturn($item);

		$this->assertCount(0, $this->svc->reopenDueItems(strtotime('2026-04-08 09:59:00 UTC')));
		$this->assertCount(1, $this->svc->reopenDueItems(strtotime('2026-04-08 10:00:00 UTC')));
	}

	public function testToggleItemCheckingOffClearsEverything(): void {
		$item = $this->makeItem([
			'done' => true,
			'doneAt' => 123,
			'doneBy' => 'alice',
			'rrule' => 'FREQ=WEEKLY',
			'nextDueAt' => 456,
		]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);

		$toggled = $this->svc->toggleItem(42, 'alice', 999);
		$this->assertFalse($toggled->getDone());
		$this->assertNull($toggled->getDoneAt());
		$this->assertNull($toggled->getDoneBy());
		$this->assertNull($toggled->getNextDueAt());
	}

	public function testAddItemRejectsEmptyName(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->addItem(1, ['name' => '  ']);
	}

	public function testAddItemRejectsBadRrule(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->addItem(1, ['name' => 'Eggs', 'rrule' => 'not valid']);
	}

	public function testToggleItemSoftDeletesOnceItemWhenMarkingDone(): void {
		$now = 1_700_000_000;
		$item = $this->makeItem([
			'deleteOnDone' => true,
		]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		// Once items are soft-deleted (deleted_at set) rather than removed.
		$this->itemMapper->expects($this->never())->method('delete');
		$this->itemMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (ChecklistItem $i) use ($now) {
				return $i->getDone() === true
					&& $i->getDeletedAt() === $now;
			}));

		$toggled = $this->svc->toggleItem(42, 'alice', $now);
		$this->assertTrue($toggled->getDone());
		$this->assertSame($now, $toggled->getDoneAt());
		$this->assertSame('alice', $toggled->getDoneBy());
		$this->assertSame($now, $toggled->getDeletedAt());
	}

	private function makeList(string $kind, int $houseId = 1): Checklist {
		$list = new Checklist();
		$list->setHouseId($houseId);
		$list->setKind($kind);
		return $list;
	}

	public function testListWithoutAKindReadsAsAChecklist(): void {
		$list = new Checklist();
		$list->setKind(null);
		$this->assertSame(Checklist::KIND_CHECKLIST, $list->getKind());
		$this->assertTrue($list->isChecklist());
	}

	public function testGetListOfAnotherKindIsNotFound(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));
		$this->expectException(\OCA\Pantry\Exception\NotFoundException::class);
		$this->svc->getList(7, kind: Checklist::KIND_CHECKLIST);
	}

	public function testGetListOfTheSameKindIsReturned(): void {
		$template = $this->makeList(Checklist::KIND_TEMPLATE);
		$this->listMapper->method('findById')->willReturn($template);
		$this->assertSame($template, $this->svc->getList(7, kind: Checklist::KIND_TEMPLATE));
	}

	public function testCreateListStoresItsKind(): void {
		$this->listMapper->method('insert')->willReturnArgument(0);
		$list = $this->svc->createList(1, 'Weekly staples', null, kind: Checklist::KIND_TEMPLATE);
		$this->assertSame(Checklist::KIND_TEMPLATE, $list->getKind());
	}

	public function testCreateListRejectsAnUnknownKind(): void {
		$this->listMapper->expects($this->never())->method('insert');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->createList(1, 'Odd', null, kind: 'shelf');
	}

	public function testCreateListStoresTheInventoryKind(): void {
		$this->listMapper->method('insert')->willReturnArgument(0);
		$list = $this->svc->createList(1, 'Pantry shelf', null, kind: Checklist::KIND_INVENTORY);
		$this->assertSame(Checklist::KIND_INVENTORY, $list->getKind());
		$this->assertFalse($list->isChecklist());
	}

	public function testToggleItemRefusesInventoryItems(): void {
		$this->itemMapper->method('findById')->willReturn($this->makeItem());
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->expects($this->never())->method('update');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->toggleItem(42, 'alice');
	}

	public function testToggleItemRefusesTemplateItems(): void {
		$this->itemMapper->method('findById')->willReturn($this->makeItem());
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));
		$this->itemMapper->expects($this->never())->method('update');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->toggleItem(42, 'alice');
	}

	public function testAddItemToATemplateKeepsTheRuleWithoutASchedule(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Bread', 'rrule' => 'FREQ=WEEKLY']);

		$this->assertSame('FREQ=WEEKLY', $item->getRrule());
		$this->assertNull($item->getNextDueAt(), 'recurrence never runs on a template');
	}

	public function testAnInventoryCountItemStartsFull(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Eggs', 'target' => ' 12 eggs ', 'reorderPoint' => '4']);

		$this->assertSame(StockRules::MODE_COUNT, $item->getStockMode());
		$this->assertSame('12 eggs', $item->getTarget());
		$this->assertSame('4', $item->getReorderPoint());
		$this->assertSame('12 eggs', $item->getQuantity());
	}

	public function testAnInventoryItemKeepsTheOnHandItWasGiven(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Eggs', 'quantity' => '3', 'target' => '12 eggs']);

		$this->assertSame('3', $item->getQuantity());
	}

	public function testAnInventoryCountItemWithOnlyAnAmountTargetsThatAmount(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Milk', 'quantity' => '1 bottle']);

		$this->assertSame('1 bottle', $item->getQuantity());
		$this->assertSame('1 bottle', $item->getTarget());
	}

	public function testAnInventoryLevelItemStartsFull(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Flour', 'quantity' => '1 kg bag', 'stockMode' => 'level', 'target' => '12']);

		$this->assertSame(StockRules::LEVEL_FULL, $item->getStockLevel());
		$this->assertSame('1 kg bag', $item->getQuantity(), 'the restock amount is never filled from the target');
	}

	public function testAChecklistItemHasNoStock(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_CHECKLIST));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Eggs', 'stockMode' => 'level', 'target' => '12']);

		$this->assertNull($item->getStockMode());
		$this->assertNull($item->getTarget());
		$this->assertNull($item->getQuantity());
	}

	public function testAddItemRejectsAnUnknownStockMode(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->expects($this->never())->method('insert');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->addItem(1, ['name' => 'Eggs', 'stockMode' => 'weight']);
	}

	public function testUpdateItemRejectsAnUnknownStockLevel(): void {
		$this->itemMapper->method('findById')->willReturn($this->withId($this->makeItem(), 9));
		$this->itemMapper->expects($this->never())->method('update');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->updateItem(9, ['stockLevel' => 'half']);
	}

	public function testSwitchingToLevelConvertsTheCount(): void {
		$item = $this->withId($this->makeItem(['quantity' => '4']), 9);
		$item->setStockMode(StockRules::MODE_COUNT);
		$item->setTarget('12 eggs');
		$this->itemMapper->method('findById')->willReturn($item);

		$this->svc->updateItem(9, ['stockMode' => 'level']);

		$this->assertSame(StockRules::MODE_LEVEL, $item->getStockMode());
		$this->assertSame(StockRules::LEVEL_LOW, $item->getStockLevel());
		$this->assertSame('8 eggs', $item->getQuantity());
		$this->assertSame('12 eggs', $item->getTarget(), 'the target stays stored');
	}

	public function testValuesSentWithAModeSwitchWinOverTheConversion(): void {
		$item = $this->withId($this->makeItem(['quantity' => '1 kg bag']), 9);
		$item->setStockMode(StockRules::MODE_LEVEL);
		$item->setStockLevel(StockRules::LEVEL_LOW);
		$this->itemMapper->method('findById')->willReturn($item);

		$this->svc->updateItem(9, ['stockMode' => 'count', 'quantity' => '2 kg', 'target' => '3 kg']);

		$this->assertSame(StockRules::MODE_COUNT, $item->getStockMode());
		$this->assertSame('2 kg', $item->getQuantity());
		$this->assertSame('3 kg', $item->getTarget());
	}

	public function testUpdateItemClearsATargetWithAnEmptyString(): void {
		$item = $this->withId($this->makeItem(), 9);
		$item->setTarget('12');
		$this->itemMapper->method('findById')->willReturn($item);

		$this->svc->updateItem(9, ['target' => '']);

		$this->assertNull($item->getTarget());
	}

	/**
	 * Copy item 42 from a list of `$fromKind` onto list 20 of `$toKind`.
	 */
	private function copyAcross(string $fromKind, string $toKind, ChecklistItem $source, ?string $targetDefaults = null): ChecklistItem {
		$source->setListId(10);
		$source->setId(42);
		$this->itemMapper->method('findById')->willReturn($source);
		$this->listMapper->method('findById')->willReturnCallback(function (int $id) use ($fromKind, $toKind, $targetDefaults): Checklist {
			$list = $this->makeList($id === 20 ? $toKind : $fromKind);
			if ($id === 20) {
				$list->setItemDefaults($targetDefaults);
			}
			return $list;
		});
		$this->itemMapper->method('insert')->willReturnArgument(0);
		return $this->svc->copyItem(42, 20, 'bob', null, null);
	}

	private function stockItem(string $mode, ?string $level, ?string $quantity, ?string $target, ?string $reorderPoint = null): ChecklistItem {
		$item = $this->makeItem(['quantity' => $quantity]);
		$item->setStockMode($mode);
		$item->setStockLevel($level);
		$item->setTarget($target);
		$item->setReorderPoint($reorderPoint);
		return $item;
	}

	public function testAnItemCopiedBetweenInventoriesKeepsItsStock(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_INVENTORY, $this->stockItem('level', 'low', '1 kg', '12', '4'));

		$this->assertSame(StockRules::MODE_LEVEL, $copy->getStockMode());
		$this->assertSame(StockRules::LEVEL_LOW, $copy->getStockLevel());
		$this->assertSame('1 kg', $copy->getQuantity());
		$this->assertSame('12', $copy->getTarget());
		$this->assertSame('4', $copy->getReorderPoint());
	}

	public function testAChecklistItemLandsOnAnInventoryFull(): void {
		$copy = $this->copyAcross(Checklist::KIND_CHECKLIST, Checklist::KIND_INVENTORY, $this->makeItem(['quantity' => '6 eggs']));

		$this->assertSame(StockRules::MODE_COUNT, $copy->getStockMode());
		$this->assertSame('6 eggs', $copy->getTarget());
		$this->assertSame('6 eggs', $copy->getQuantity(), 'on hand starts at the target');
		$this->assertNull($copy->getReorderPoint());
	}

	public function testAChecklistItemLandsInTheInventorysDefaultStockMode(): void {
		$defaults = ItemDefaults::encode(['stockMode' => ['mode' => 'fixed', 'value' => 'level']]);
		$copy = $this->copyAcross(Checklist::KIND_CHECKLIST, Checklist::KIND_INVENTORY, $this->makeItem(['quantity' => '1 kg bag']), $defaults);

		$this->assertSame(StockRules::MODE_LEVEL, $copy->getStockMode());
		$this->assertSame(StockRules::LEVEL_FULL, $copy->getStockLevel());
		$this->assertSame('1 kg bag', $copy->getQuantity(), 'the quantity is the restock amount');
	}

	public function testATemplateItemLandsOnAnInventoryFullInItsOwnMode(): void {
		$defaults = ItemDefaults::encode(['stockMode' => ['mode' => 'fixed', 'value' => 'level']]);
		$copy = $this->copyAcross(Checklist::KIND_TEMPLATE, Checklist::KIND_INVENTORY, $this->stockItem('count', null, '6', '12 eggs', '4'), $defaults);

		$this->assertSame(StockRules::MODE_COUNT, $copy->getStockMode(), "the template's mode wins over the inventory default");
		$this->assertSame('12 eggs', $copy->getTarget(), 'the target wins over the quantity');
		$this->assertSame('12 eggs', $copy->getQuantity());
		$this->assertSame('4', $copy->getReorderPoint());
	}

	public function testATemplateLevelItemRestocksItsQuantity(): void {
		$copy = $this->copyAcross(Checklist::KIND_TEMPLATE, Checklist::KIND_INVENTORY, $this->stockItem('level', null, '1 kg bag', '2'));

		$this->assertSame(StockRules::LEVEL_FULL, $copy->getStockLevel());
		$this->assertSame('1 kg bag', $copy->getQuantity());
		$this->assertSame('2', $copy->getTarget(), 'the target stays stored for a switch to count');
	}

	public function testALowInventoryItemAsksAChecklistForTheShortfall(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_CHECKLIST, $this->stockItem('count', null, '4', '12 eggs'));

		$this->assertSame('8 eggs', $copy->getQuantity());
		$this->assertNull($copy->getStockMode());
		$this->assertNull($copy->getTarget());
	}

	public function testAStockedInventoryItemAsksAChecklistForTheTarget(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_CHECKLIST, $this->stockItem('count', null, '12', '12 eggs', '4'));

		$this->assertSame('12 eggs', $copy->getQuantity());
		$this->assertNull($copy->getReorderPoint());
	}

	public function testALevelInventoryItemAsksAChecklistForTheRestockAmount(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_CHECKLIST, $this->stockItem('level', 'full', '1 kg bag', null));

		$this->assertSame('1 kg bag', $copy->getQuantity());
		$this->assertNull($copy->getStockLevel());
	}

	public function testAnInventoryItemKeepsHowItIsStockedOnATemplate(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_TEMPLATE, $this->stockItem('count', null, '4', '12 eggs', '3'));

		$this->assertSame(StockRules::MODE_COUNT, $copy->getStockMode());
		$this->assertSame('12 eggs', $copy->getTarget());
		$this->assertSame('3', $copy->getReorderPoint());
		$this->assertSame('12 eggs', $copy->getQuantity(), 'a template holds the full amount, not what was on hand');
		$this->assertNull($copy->getStockLevel(), 'a template never holds a level');
	}

	public function testATemplateItemKeepsItsStockOnATemplate(): void {
		$copy = $this->copyAcross(Checklist::KIND_TEMPLATE, Checklist::KIND_TEMPLATE, $this->stockItem('level', null, '2', '12'));

		$this->assertSame(StockRules::MODE_LEVEL, $copy->getStockMode());
		$this->assertSame('12', $copy->getTarget());
		$this->assertSame('2', $copy->getQuantity());
	}

	public function testATemplateItemLeavesItsStockOffAChecklist(): void {
		$copy = $this->copyAcross(Checklist::KIND_TEMPLATE, Checklist::KIND_CHECKLIST, $this->stockItem('count', null, '6', '12'));

		$this->assertSame('6', $copy->getQuantity());
		$this->assertNull($copy->getStockMode());
		$this->assertNull($copy->getTarget());
	}

	public function testMovingALowInventoryItemToAChecklistAsksForTheShortfall(): void {
		$item = $this->stockItem('level', 'out', '2 blocks', null);
		$item->setListId(10);
		$item->setId(42);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturnCallback(
			fn (int $id): Checklist => $this->makeList($id === 20 ? Checklist::KIND_CHECKLIST : Checklist::KIND_INVENTORY),
		);

		$this->svc->moveItems([42], 20);

		$this->assertSame('2 blocks', $item->getQuantity());
		$this->assertNull($item->getStockMode());
		$this->assertNull($item->getStockLevel());
	}

	public function testATemplateItemStoresHowItIsStockedButNoLevel(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Eggs', 'quantity' => '6', 'stockMode' => 'count', 'stockLevel' => 'low', 'target' => '12', 'reorderPoint' => '4']);

		$this->assertSame(StockRules::MODE_COUNT, $item->getStockMode());
		$this->assertNull($item->getStockLevel());
		$this->assertSame('12', $item->getTarget());
		$this->assertSame('4', $item->getReorderPoint());
		$this->assertSame('6', $item->getQuantity(), 'a template item is never filled to its target');
	}

	private function inDays(int $days): int {
		return StockRules::addDays(StockRules::today(), $days);
	}

	public function testKeepsNDaysSetsTheShelfLifeAndTheDate(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Milk', 'shelfLifeDays' => 7, 'expiresAt' => null]);

		$this->assertSame(7, $item->getShelfLifeDays());
		$this->assertSame($this->inDays(7), $item->getExpiresAt());
	}

	public function testATypedFutureDateSetsTheShelfLifeToMatch(): void {
		$item = $this->withId($this->makeItem(), 9);
		$item->setShelfLifeDays(30);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));

		$this->svc->updateItem(9, ['expiresAt' => $this->inDays(10)]);

		$this->assertSame($this->inDays(10), $item->getExpiresAt());
		$this->assertSame(10, $item->getShelfLifeDays());
	}

	/** An inventory count item with `$onHand` of 12, a shelf life of 7 days and a date 3 days out. */
	private function stockedItem(?string $onHand, string $mode = StockRules::MODE_COUNT, ?string $level = null): ChecklistItem {
		$item = $this->withId($this->makeItem(['quantity' => $onHand]), 9);
		$item->setStockMode($mode);
		$item->setStockLevel($level);
		$item->setTarget('12');
		$item->setShelfLifeDays(7);
		$item->setExpiresAt($this->inDays(3));
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		return $item;
	}

	public function testRaisingStockFromEmptyRenewsTheDate(): void {
		$item = $this->stockedItem('0');

		$this->svc->updateItem(9, ['quantity' => '1']);

		$this->assertSame($this->inDays(7), $item->getExpiresAt());
	}

	public function testRaisingStockFromBlankRenewsTheDate(): void {
		$item = $this->stockedItem(null);

		$this->svc->updateItem(9, ['quantity' => '6']);

		$this->assertSame($this->inDays(7), $item->getExpiresAt());
	}

	public function testRaisingStockAlreadyOnHandLeavesTheDate(): void {
		$item = $this->stockedItem('4');

		$this->svc->updateItem(9, ['quantity' => '5']);

		$this->assertSame($this->inDays(3), $item->getExpiresAt());
	}

	public function testRaisingALevelFromOutRenewsTheDate(): void {
		$item = $this->stockedItem(null, StockRules::MODE_LEVEL, StockRules::LEVEL_OUT);

		$this->svc->updateItem(9, ['stockLevel' => StockRules::LEVEL_LOW]);

		$this->assertSame($this->inDays(7), $item->getExpiresAt());
	}

	public function testRaisingALevelFromLowLeavesTheDate(): void {
		$item = $this->stockedItem(null, StockRules::MODE_LEVEL, StockRules::LEVEL_LOW);

		$this->svc->updateItem(9, ['stockLevel' => StockRules::LEVEL_FULL]);

		$this->assertSame($this->inDays(3), $item->getExpiresAt());
	}

	public function testRaisingFromEmptyWithoutAShelfLifeClearsTheDate(): void {
		$item = $this->stockedItem('0');
		$item->setShelfLifeDays(null);

		$this->svc->updateItem(9, ['quantity' => '1']);

		$this->assertNull($item->getExpiresAt());
	}

	public function testADateGivenWithTheRaiseIsKept(): void {
		$item = $this->stockedItem('0');

		$this->svc->updateItem(9, ['quantity' => '1', 'expiresAt' => $this->inDays(20)]);

		$this->assertSame($this->inDays(20), $item->getExpiresAt());
	}

	public function testADateOfTodayOrEarlierLeavesTheShelfLife(): void {
		$item = $this->withId($this->makeItem(), 9);
		$item->setShelfLifeDays(30);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));

		$this->svc->updateItem(9, ['expiresAt' => $this->inDays(-2)]);

		$this->assertSame($this->inDays(-2), $item->getExpiresAt());
		$this->assertSame(30, $item->getShelfLifeDays());
	}

	public function testTheShelfLifeClearsOnItsOwn(): void {
		$item = $this->withId($this->makeItem(), 9);
		$item->setShelfLifeDays(7);
		$item->setExpiresAt($this->inDays(3));
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));

		$this->svc->updateItem(9, ['shelfLifeDays' => 0]);

		$this->assertNull($item->getShelfLifeDays());
		$this->assertSame($this->inDays(3), $item->getExpiresAt());
	}

	public function testClearingBothRemovesTheExpiry(): void {
		$item = $this->withId($this->makeItem(), 9);
		$item->setShelfLifeDays(7);
		$item->setExpiresAt($this->inDays(3));
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));

		$this->svc->updateItem(9, ['shelfLifeDays' => 0, 'expiresAt' => 0]);

		$this->assertNull($item->getShelfLifeDays());
		$this->assertNull($item->getExpiresAt());
	}

	public function testAShelfLifeAndDateSentTogetherAreTakenAsSent(): void {
		$item = $this->withId($this->makeItem(), 9);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));

		$this->svc->updateItem(9, ['shelfLifeDays' => 7, 'expiresAt' => $this->inDays(2)]);

		$this->assertSame(7, $item->getShelfLifeDays());
		$this->assertSame($this->inDays(2), $item->getExpiresAt());
	}

	public function testAShelfLifeTooLongIsRejected(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->expects($this->never())->method('insert');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->addItem(1, ['name' => 'Salt', 'shelfLifeDays' => StockRules::MAX_SHELF_LIFE_DAYS + 1]);
	}

	public function testATemplateItemKeepsAShelfLifeButNoDate(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Milk', 'shelfLifeDays' => 7, 'expiresAt' => $this->inDays(3)]);

		$this->assertSame(7, $item->getShelfLifeDays());
		$this->assertNull($item->getExpiresAt());
	}

	public function testUpdatingATemplateItemIgnoresADate(): void {
		$item = $this->withId($this->makeItem(), 9);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));

		$this->svc->updateItem(9, ['shelfLifeDays' => 5, 'expiresAt' => $this->inDays(3)]);

		$this->assertSame(5, $item->getShelfLifeDays());
		$this->assertNull($item->getExpiresAt());
	}

	public function testAChecklistItemHasNoExpiry(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_CHECKLIST));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$item = $this->svc->addItem(1, ['name' => 'Milk', 'shelfLifeDays' => 7]);

		$this->assertNull($item->getShelfLifeDays());
		$this->assertNull($item->getExpiresAt());
	}

	private function expiringItem(string $mode = 'count'): ChecklistItem {
		$item = $this->stockItem($mode, $mode === 'level' ? 'full' : null, '6', '12');
		$item->setShelfLifeDays(7);
		$item->setExpiresAt($this->inDays(3));
		return $item;
	}

	public function testAnItemCopiedBetweenInventoriesKeepsItsDate(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_INVENTORY, $this->expiringItem());

		$this->assertSame(7, $copy->getShelfLifeDays());
		$this->assertSame($this->inDays(3), $copy->getExpiresAt());
	}

	public function testAnInventoryItemKeepsOnlyItsShelfLifeOnATemplate(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_TEMPLATE, $this->expiringItem());

		$this->assertSame(7, $copy->getShelfLifeDays());
		$this->assertNull($copy->getExpiresAt());
	}

	public function testATemplateItemExpiresItsShelfLifeFromToday(): void {
		$source = $this->stockItem('count', null, '6', '12');
		$source->setShelfLifeDays(7);
		$copy = $this->copyAcross(Checklist::KIND_TEMPLATE, Checklist::KIND_INVENTORY, $source);

		$this->assertSame(7, $copy->getShelfLifeDays());
		$this->assertSame($this->inDays(7), $copy->getExpiresAt());
	}

	public function testATemplateItemWithoutAShelfLifeLandsWithoutADate(): void {
		$copy = $this->copyAcross(Checklist::KIND_TEMPLATE, Checklist::KIND_INVENTORY, $this->stockItem('count', null, '6', '12'));

		$this->assertNull($copy->getExpiresAt());
	}

	public function testAnInventoryItemLeavesItsExpiryOffAChecklist(): void {
		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_CHECKLIST, $this->expiringItem());

		$this->assertNull($copy->getShelfLifeDays());
		$this->assertNull($copy->getExpiresAt());
	}

	public function testUpdateListSetsTheExpiryWarningOfAnInventory(): void {
		$list = $this->makeList(Checklist::KIND_INVENTORY);
		$this->listMapper->method('findById')->willReturn($list);

		$this->svc->updateList(1, ['expiryLeadDays' => 0]);

		$this->assertSame(0, $list->expiryLeadDays());
	}

	public function testAnInventoryWithoutAnExpiryWarningWarnsTwoDaysAhead(): void {
		$this->assertSame(2, $this->makeList(Checklist::KIND_INVENTORY)->expiryLeadDays());
	}

	public function testUpdateListRejectsANegativeExpiryWarning(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->listMapper->expects($this->never())->method('update');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->updateList(1, ['expiryLeadDays' => -1]);
	}

	public function testSwitchingATemplateItemsModeConvertsNothing(): void {
		$item = $this->withId($this->makeItem(['quantity' => '6']), 9);
		$item->setStockMode(StockRules::MODE_COUNT);
		$item->setTarget('12');
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));

		$this->svc->updateItem(9, ['stockMode' => 'level', 'stockLevel' => 'low']);

		$this->assertSame(StockRules::MODE_LEVEL, $item->getStockMode());
		$this->assertNull($item->getStockLevel());
		$this->assertSame('6', $item->getQuantity());
		$this->assertSame('12', $item->getTarget());
	}

	public function testATemplateItemsModeClearsWithAnEmptyString(): void {
		$item = $this->withId($this->makeItem(), 9);
		$item->setStockMode(StockRules::MODE_LEVEL);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));

		$this->svc->updateItem(9, ['stockMode' => '']);

		$this->assertNull($item->getStockMode());
	}

	public function testCountNeedsRestockCountsLowOutExpiringAndExpiredItemsPerList(): void {
		$item = fn (?string $mode, ?string $level, ?string $quantity, ?string $target, ?int $expiresInDays = null): array => [
			'stockMode' => $mode, 'stockLevel' => $level, 'quantity' => $quantity, 'target' => $target, 'reorderPoint' => null,
			'expiresAt' => $expiresInDays !== null ? $this->inDays($expiresInDays) : null, 'shelfLifeDays' => null,
		];
		$lists = array_map(function (int $id): Checklist {
			$list = $this->makeList(Checklist::KIND_INVENTORY);
			$list->setId($id);
			return $list;
		}, [3, 4, 5]);
		$lists[1]->setExpiryLeadDays(5);
		$this->itemMapper->method('findStockByLists')->with([3, 4, 5])->willReturn([
			3 => [
				$item('count', null, '2', '12'),
				$item('count', null, '0', '12'),
				$item('count', null, '12', '12'),
				$item('count', null, 'some', '12'),
				$item('level', 'low', null, null),
				$item('count', null, '12', '12', -1),
				$item('count', null, '12', '12', 3),
			],
			4 => [$item('level', 'full', null, null), $item('count', null, '12', '12', 3)],
		]);

		$this->assertSame([3 => 4, 4 => 1], $this->svc->countNeedsRestock($lists));
	}

	public function testCopyItemBetweenTemplatesKeepsTheRuleWithoutASchedule(): void {
		$source = $this->makeItem(['listId' => 10, 'rrule' => 'FREQ=WEEKLY']);
		$this->itemMapper->method('findById')->willReturn($source);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);

		$this->assertSame('FREQ=WEEKLY', $copy->getRrule());
		$this->assertNull($copy->getNextDueAt());
	}

	/**
	 * Every ordered pair of kinds, so each crossing is covered.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function kindPairs(): array {
		$pairs = [];
		foreach (Checklist::KINDS as $from) {
			foreach (Checklist::KINDS as $to) {
				$pairs["$from to $to"] = [$from, $to];
			}
		}
		return $pairs;
	}

	/**
	 * A checked-off, recurring, delete-on-done item on list 10, with lists 10
	 * and 20 of the given kinds.
	 */
	private function crossingItem(string $fromKind, string $toKind): ChecklistItem {
		$item = $this->makeItem([
			'listId' => 10,
			'done' => true,
			'doneAt' => 500,
			'doneBy' => 'alice',
			'rrule' => 'FREQ=WEEKLY',
			'deleteOnDone' => true,
			'nextDueAt' => 900,
			'createdAt' => 100,
		]);
		$item->setId(42);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturnCallback(
			fn (int $id): Checklist => $this->makeList($id === 20 ? $toKind : $fromKind),
		);
		return $item;
	}

	private function assertCrossedRecurrence(ChecklistItem $item, string $toKind): void {
		if ($toKind === Checklist::KIND_INVENTORY) {
			$this->assertNull($item->getRrule(), 'inventories drop recurrence');
			$this->assertFalse($item->getDeleteOnDone(), 'inventories drop delete-on-done');
		} else {
			$this->assertSame('FREQ=WEEKLY', $item->getRrule());
			$this->assertTrue($item->getDeleteOnDone());
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('kindPairs')]
	public function testCopyItemAcrossKindsKeepsWhatFitsAndStartsUnchecked(string $fromKind, string $toKind): void {
		$this->crossingItem($fromKind, $toKind);
		$this->itemMapper->method('insert')->willReturnArgument(0);

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);

		$this->assertSame(20, $copy->getListId());
		$this->assertFalse($copy->getDone(), 'a copy always starts unchecked');
		$this->assertNull($copy->getDoneAt());
		$this->assertNull($copy->getDoneBy());
		$this->assertCrossedRecurrence($copy, $toKind);
		if ($toKind === Checklist::KIND_CHECKLIST) {
			$this->assertNotNull($copy->getNextDueAt(), 'a checklist schedules the copied rule');
		} else {
			$this->assertNull($copy->getNextDueAt(), 'only checklists run recurrence');
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('kindPairs')]
	public function testMoveItemsAcrossKindsKeepsWhatFits(string $fromKind, string $toKind): void {
		$item = $this->crossingItem($fromKind, $toKind);

		[$moved] = $this->svc->moveItems([42], 20);

		$this->assertSame($item, $moved);
		$this->assertSame(20, $item->getListId());
		if ($fromKind === $toKind) {
			$this->assertTrue($item->getDone(), 'a move within a kind only changes the list');
			$this->assertSame(500, $item->getDoneAt());
			$this->assertSame(900, $item->getNextDueAt());
			return;
		}
		$this->assertCrossedRecurrence($item, $toKind);
		$this->assertFalse($item->getDone(), 'done state does not leave checklists');
		$this->assertNull($item->getDoneAt());
		$this->assertNull($item->getDoneBy());
		if ($toKind === Checklist::KIND_CHECKLIST) {
			$this->assertNotNull($item->getNextDueAt(), 'a checklist schedules the moved rule');
		} else {
			$this->assertNull($item->getNextDueAt(), 'only checklists run recurrence');
		}
	}

	public function testMoveItemsRunsInASingleTransaction(): void {
		$this->crossingItem(Checklist::KIND_CHECKLIST, Checklist::KIND_TEMPLATE);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');

		$this->svc->moveItems([42], 20);
	}

	public function testMoveItemRefusesAListOfAnotherKind(): void {
		$this->itemMapper->method('findById')->willReturn($this->makeItem(['listId' => 10]));
		$this->listMapper->method('findById')->willReturnCallback(
			fn (int $id): Checklist => $this->makeList($id === 20 ? Checklist::KIND_TEMPLATE : Checklist::KIND_CHECKLIST),
		);
		$this->itemMapper->expects($this->never())->method('update');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->updateItem(42, ['listId' => 20]);
	}

	public function testCopyItemClonesFieldsAndStartsUndone(): void {
		$source = $this->makeItem([
			'listId' => 10,
			'name' => 'Milk',
			'categoryId' => 5,
			'quantity' => '1L',
			'done' => true,
			'doneAt' => 999,
			'doneBy' => 'alice',
			'deleteOnDone' => true,
		]);
		$source->setDescription('whole');

		$this->itemMapper->method('findById')->willReturn($source);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$captured = null;
		$this->itemMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);

		$this->assertNotNull($captured);
		$this->assertSame(20, $captured->getListId(), 'copy lives on the target list');
		$this->assertSame('Milk', $captured->getName());
		$this->assertSame('whole', $captured->getDescription());
		$this->assertSame(5, $captured->getCategoryId());
		$this->assertSame('1L', $captured->getQuantity());
		$this->assertTrue($captured->getDeleteOnDone());
		$this->assertFalse($captured->getDone(), 'copy is not yet done even if source was');
		$this->assertNull($captured->getDoneAt());
		$this->assertNull($captured->getDoneBy());
		$this->assertSame('bob', $captured->getAddedBy());
		$this->assertSame(0, $captured->getSortOrder());
		$this->assertSame($copy, $captured);
	}

	public function testCopyItemPropagatesNewImageFileIdAndOwner(): void {
		$source = $this->makeItem(['listId' => 10]);
		$source->setImageFileId(111);
		$source->setImageUploadedBy('alice');

		$this->itemMapper->method('findById')->willReturn($source);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$this->svc->copyItem(42, 20, 'bob', 222, 'bob');

		$this->assertSame(222, $captured->getImageFileId(), 'image fileId is the freshly duplicated one');
		$this->assertSame('bob', $captured->getImageUploadedBy(), 'image owner is the copier');
	}

	public function testCopyItemRecomputesNextDueForFixedScheduleRecurrence(): void {
		$now = strtotime('2026-04-08 10:00:00 UTC');
		$source = $this->makeItem([
			'listId' => 10,
			'rrule' => 'FREQ=WEEKLY',
			'repeatFromCompletion' => false,
			// Anchor irrelevant: copy uses its own createdAt = now.
		]);

		$this->itemMapper->method('findById')->willReturn($source);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		// Freeze time so the test is deterministic. We can't override time() in
		// the service directly, so we just assert a non-null next_due_at in the
		// future for fixed-schedule items.
		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);
		$this->assertNotNull($copy->getNextDueAt(), 'fixed-schedule copy gets a scheduled next due');
		$this->assertGreaterThanOrEqual(time(), $copy->getNextDueAt());
	}

	public function testCopyItemLeavesNextDueNullForRepeatFromCompletion(): void {
		$source = $this->makeItem([
			'listId' => 10,
			'rrule' => 'FREQ=WEEKLY',
			'repeatFromCompletion' => true,
		]);

		$this->itemMapper->method('findById')->willReturn($source);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$this->itemMapper->method('insert')->willReturnArgument(0);

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);
		$this->assertNull(
			$copy->getNextDueAt(),
			'from-completion items only get a next_due once the user marks them done',
		);
	}

	public function testDeleteItemSoftDeletes(): void {
		$item = $this->makeItem();
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->expects($this->never())->method('delete');
		$this->itemMapper->expects($this->once())
			->method('update')
			->with($this->callback(function (ChecklistItem $i) {
				return $i->getDeletedAt() !== null;
			}));

		$this->svc->deleteItem(42);
		$this->assertNotNull($item->getDeletedAt());
	}

	public function testToggleItemOnceItemIgnoresFlagWhenUnchecking(): void {
		// An already-done once item can still be unchecked (e.g., via an
		// already-cached client) — the flag only triggers on the done transition.
		$item = $this->makeItem([
			'done' => true,
			'doneAt' => 123,
			'doneBy' => 'alice',
			'deleteOnDone' => true,
		]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->once())->method('update')->willReturn($item);
		$this->itemMapper->expects($this->never())->method('delete');

		$toggled = $this->svc->toggleItem(42, 'alice', 999);
		$this->assertFalse($toggled->getDone());
		$this->assertNull($toggled->getDoneAt());
		$this->assertNull($toggled->getDoneBy());
	}

	public function testAddItemStoresDeleteOnDoneFlag(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$this->svc->addItem(1, ['name' => 'Lightbulb', 'deleteOnDone' => true]);
		$this->assertNotNull($captured);
		$this->assertTrue($captured->getDeleteOnDone());
	}

	public function testAddItemAppendsAtMaxSortOrderPlusOne(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('maxSortOrder')->with(1)->willReturn(4);
		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$this->svc->addItem(1, ['name' => 'Bread']);
		$this->assertNotNull($captured);
		$this->assertSame(5, $captured->getSortOrder());
	}

	public function testAddItemUsesZeroSortOrderForEmptyList(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('maxSortOrder')->with(1)->willReturn(null);
		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$this->svc->addItem(1, ['name' => 'Bread']);
		$this->assertNotNull($captured);
		$this->assertSame(0, $captured->getSortOrder());
	}

	public function testAddItemHonoursExplicitSortOrderOverMax(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->never())->method('maxSortOrder');
		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$this->svc->addItem(1, ['name' => 'Bread', 'sortOrder' => 2]);
		$this->assertNotNull($captured);
		$this->assertSame(2, $captured->getSortOrder());
	}

	public function testAddItemStoresSetPrice(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('insert')->willReturnCallback(fn (ChecklistItem $i) => $i);
		$captured = null;
		$this->itemPriceMapper->method('setPricesForItem')
			->willReturnCallback(function (int $id, array $prices) use (&$captured): void {
				$captured = $prices;
			});

		$this->svc->addItem(1, [
			'name' => 'Milk',
			'prices' => [['storeId' => null, 'priceType' => 'set', 'priceMin' => 9.99, 'priceCurrency' => 'usd']],
		]);
		// Currency is uppercased; max is null for a 'set' price.
		$this->assertSame([
			['storeId' => null, 'priceType' => 'set', 'priceMin' => 9.99, 'priceMax' => null, 'priceCurrency' => 'USD'],
		], $captured);
	}

	public function testAddItemNormalizesRangePriceOrder(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('insert')->willReturnCallback(fn (ChecklistItem $i) => $i);
		$captured = null;
		$this->itemPriceMapper->method('setPricesForItem')
			->willReturnCallback(function (int $id, array $prices) use (&$captured): void {
				$captured = $prices;
			});

		// Min/max supplied out of order are swapped; a per-store price is kept.
		$this->svc->addItem(1, [
			'name' => 'Milk',
			'prices' => [['storeId' => 5, 'priceType' => 'range', 'priceMin' => 10, 'priceMax' => 1, 'priceCurrency' => 'ILS']],
		]);
		$this->assertSame([
			['storeId' => 5, 'priceType' => 'range', 'priceMin' => 1.0, 'priceMax' => 10.0, 'priceCurrency' => 'ILS'],
		], $captured);
	}

	public function testAddItemDropsPriceWithoutMinAmount(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('insert')->willReturnCallback(fn (ChecklistItem $i) => $i);
		$captured = null;
		$this->itemPriceMapper->method('setPricesForItem')
			->willReturnCallback(function (int $id, array $prices) use (&$captured): void {
				$captured = $prices;
			});

		$this->svc->addItem(1, [
			'name' => 'Milk',
			'prices' => [['storeId' => null, 'priceType' => 'set', 'priceCurrency' => 'USD']],
		]);
		$this->assertSame([], $captured);
	}

	public function testAddItemCollapsesDuplicateStorelessAndKeepsPerStore(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('insert')->willReturnCallback(fn (ChecklistItem $i) => $i);
		$captured = null;
		$this->itemPriceMapper->method('setPricesForItem')
			->willReturnCallback(function (int $id, array $prices) use (&$captured): void {
				$captured = $prices;
			});

		$this->svc->addItem(1, [
			'name' => 'Milk',
			'prices' => [
				['storeId' => null, 'priceType' => 'set', 'priceMin' => 5, 'priceCurrency' => 'USD'],
				['storeId' => null, 'priceType' => 'set', 'priceMin' => 6, 'priceCurrency' => 'USD'],
				['storeId' => 7, 'priceType' => 'set', 'priceMin' => 9, 'priceCurrency' => 'USD'],
			],
		]);
		// Only the last store-less entry survives; the per-store price is kept.
		$this->assertSame([
			['storeId' => null, 'priceType' => 'set', 'priceMin' => 6.0, 'priceMax' => null, 'priceCurrency' => 'USD'],
			['storeId' => 7, 'priceType' => 'set', 'priceMin' => 9.0, 'priceMax' => null, 'priceCurrency' => 'USD'],
		], $captured);
	}

	public function testUpdateItemClearsPricesWithEmptyArray(): void {
		$item = $this->withId($this->makeItem(), 9);
		$this->itemMapper->method('findById')->willReturn($item);
		$captured = null;
		$this->itemPriceMapper->method('setPricesForItem')
			->willReturnCallback(function (int $id, array $prices) use (&$captured): void {
				$captured = $prices;
			});

		$this->svc->updateItem(9, ['prices' => []]);
		$this->assertSame([], $captured);
	}

	public function testUpdateItemLeavesPricesUntouchedWhenKeyAbsent(): void {
		$item = $this->withId($this->makeItem(), 9);
		$this->itemMapper->method('findById')->willReturn($item);
		// No 'prices' key in the patch means the price set is not rewritten.
		$this->itemPriceMapper->expects($this->never())->method('setPricesForItem');

		$this->svc->updateItem(9, ['name' => 'Renamed']);
		$this->assertSame('Renamed', $item->getName());
	}

	public function testAddItemStoresAddedByUid(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$this->svc->addItem(1, ['name' => 'Eggs'], 'alice');
		$this->assertNotNull($captured);
		$this->assertSame('alice', $captured->getAddedBy());
	}

	public function testAddItemAttachesStoresWhenProvided(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$saved = $this->withId($this->makeItem(), 42);
		$this->itemMapper->method('insert')->willReturn($saved);

		$this->itemStoreMapper->expects($this->once())
			->method('setStoresForItem')
			->with(42, [3, 7]);

		$this->svc->addItem(1, ['name' => 'Milk', 'storeIds' => [3, 7]]);
	}

	public function testAddItemSkipsStoreWriteWhenKeyAbsent(): void {
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('insert')->willReturn($this->withId($this->makeItem(), 42));

		$this->itemStoreMapper->expects($this->never())->method('setStoresForItem');

		$this->svc->addItem(1, ['name' => 'Milk']);
	}

	public function testUpdateItemReplacesStoresWhenKeyPresent(): void {
		$item = $this->withId($this->makeItem(), 9);
		$this->itemMapper->method('findById')->willReturn($item);

		$this->itemStoreMapper->expects($this->once())
			->method('setStoresForItem')
			->with(9, [1]);

		$this->svc->updateItem(9, ['storeIds' => [1]]);
	}

	public function testPermanentlyDeleteItemRemovesStoreLinks(): void {
		$item = $this->withId($this->makeItem(), 12);
		$this->itemMapper->method('findById')->willReturn($item);

		$this->itemStoreMapper->expects($this->once())->method('deleteByItem')->with(12);
		$this->itemMapper->expects($this->once())->method('delete')->with($item);

		$this->svc->permanentlyDeleteItem(12);
	}

	private function withId(ChecklistItem $item, int $id): ChecklistItem {
		$ref = new \ReflectionProperty($item, 'id');
		$ref->setValue($item, $id);
		return $item;
	}

	public function testListForHousePassesSortBy(): void {
		$this->listMapper->expects($this->once())
			->method('findByHouse')
			->with(42, 'name_asc')
			->willReturn([]);

		$this->svc->listForHouse(42, 'name_asc');
	}

	public function testHouseItemsAreChecklistItemsUnlessAnotherKindIsAsked(): void {
		$this->itemMapper->method('findDueRecurring')->willReturn([]);
		$this->itemMapper->expects($this->exactly(2))
			->method('findByHouse')
			->willReturnCallback(function (int $houseId, string $sortBy, string $categorySort, string $kind): array {
				$this->assertSame(42, $houseId);
				$this->assertSame('category', $sortBy);
				return [$this->makeItem(['name' => $kind])];
			});

		$this->assertSame('checklist', $this->svc->listItemsForHouse(42, 'category')[0]->getName());
		$this->assertSame('inventory', $this->svc->listItemsForHouse(42, 'category', kind: Checklist::KIND_INVENTORY)[0]->getName());
	}

	public function testReorderListsUpdatesSortOrderForHouseLists(): void {
		$a = new Checklist();
		$a->setId(1);
		$a->setHouseId(7);
		$a->setSortOrder(0);
		$b = new Checklist();
		$b->setId(2);
		$b->setHouseId(7);
		$b->setSortOrder(1);

		$this->listMapper->method('findById')->willReturnMap([
			[1, $a],
			[2, $b],
		]);

		$updated = [];
		$this->listMapper->expects($this->exactly(2))
			->method('update')
			->willReturnCallback(function (Checklist $l) use (&$updated) {
				$updated[(int)$l->getId()] = $l->getSortOrder();
				return $l;
			});

		$this->svc->reorderLists(7, [
			['id' => 1, 'sortOrder' => 1],
			['id' => 2, 'sortOrder' => 0],
		]);

		$this->assertSame(1, $updated[1]);
		$this->assertSame(0, $updated[2]);
	}

	public function testReorderListsSkipsListsFromOtherHouses(): void {
		$other = new Checklist();
		$other->setId(5);
		$other->setHouseId(99);
		$other->setSortOrder(0);

		$this->listMapper->method('findById')->willReturn($other);
		$this->listMapper->expects($this->never())->method('update');

		$this->svc->reorderLists(7, [['id' => 5, 'sortOrder' => 3]]);
	}

	public function testReorderItemsRunsInASingleTransaction(): void {
		$a = $this->makeItem(['listId' => 1]);
		$a->setId(1);
		$b = $this->makeItem(['listId' => 1]);
		$b->setId(2);
		$this->itemMapper->method('findById')->willReturnMap([
			[1, false, $a],
			[2, false, $b],
		]);

		// The whole reseed is wrapped in one begin/commit; both rows update inside.
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');
		$this->itemMapper->expects($this->exactly(2))->method('update');

		$this->svc->reorderItems(1, [
			['id' => 1, 'sortOrder' => 1],
			['id' => 2, 'sortOrder' => 0],
		]);

		$this->assertSame(1, $a->getSortOrder());
		$this->assertSame(0, $b->getSortOrder());
	}

	public function testReorderItemsRollsBackOnFailure(): void {
		$a = $this->makeItem(['listId' => 1]);
		$a->setId(1);
		$this->itemMapper->method('findById')->willReturn($a);
		$this->itemMapper->method('update')->willThrowException(new \RuntimeException('boom'));

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->never())->method('commit');
		$this->db->expects($this->once())->method('rollBack');

		$this->expectException(\RuntimeException::class);
		$this->svc->reorderItems(1, [['id' => 1, 'sortOrder' => 0]]);
	}

	public function testAddItemLeavesAddedByNullWhenOmitted(): void {
		// Back-compat: rows created without a uid (e.g., older callers, or
		// migrated data) leave added_by null, which the UI treats as "unknown".
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$captured = null;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$captured) {
				$captured = $i;
				return $i;
			});

		$this->svc->addItem(1, ['name' => 'Bread']);
		$this->assertNotNull($captured);
		$this->assertNull($captured->getAddedBy());
	}

	// ----- List soft-delete + trash -----

	public function testDeleteListSoftDeletesInsteadOfHardDelete(): void {
		$list = new Checklist();
		$list->setHouseId(7);
		$list->setName('Groceries');
		$this->listMapper->method('findById')->willReturn($list);
		$this->listMapper->expects($this->never())->method('delete');
		$this->itemMapper->expects($this->never())->method('deleteByList');
		$this->listMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Checklist $l) => $l->getDeletedAt() !== null));

		$this->svc->deleteList(1);
		$this->assertNotNull($list->getDeletedAt());
	}

	public function testListDeletedForHouseDelegatesToMapper(): void {
		$deleted = [new Checklist()];
		$this->listMapper->expects($this->once())
			->method('findDeletedByHouse')
			->with(7)
			->willReturn($deleted);

		$this->assertSame($deleted, $this->svc->listDeletedForHouse(7));
	}

	public function testRestoreListClearsDeletedAt(): void {
		$list = new Checklist();
		$list->setDeletedAt(123);
		$this->listMapper->method('findById')->willReturn($list);
		$this->listMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (Checklist $l) => $l->getDeletedAt() === null));

		$restored = $this->svc->restoreList(1);
		$this->assertNull($restored->getDeletedAt());
	}

	public function testPermanentlyDeleteListWipesItemsAndRow(): void {
		$list = new Checklist();
		$ref = new \ReflectionProperty($list, 'id');
		$ref->setValue($list, 99);
		$this->listMapper->method('findById')->willReturn($list);
		$this->itemMapper->expects($this->once())->method('deleteByList')->with(99);
		$this->listTemplateMapper->expects($this->once())->method('deleteByList')->with(99);
		$this->listMapper->expects($this->once())->method('delete')->with($list);

		$this->svc->permanentlyDeleteList(99);
	}

	public function testPermanentlyDeleteListForgetsItsItemMemory(): void {
		$list = new Checklist();
		$list->setId(99);
		$this->listMapper->method('findById')->willReturn($list);
		$this->categoryMapper->method('findIdsByList')->with(99)->willReturn([4, 5]);
		$this->memory->expects($this->once())->method('forgetList')->with(99, [4, 5]);

		$this->svc->permanentlyDeleteList(99);
	}

	public function testEmptyListsTrashRemovesListsAndTheirItems(): void {
		$a = new Checklist();
		$refA = new \ReflectionProperty($a, 'id');
		$refA->setValue($a, 1);
		$b = new Checklist();
		$refB = new \ReflectionProperty($b, 'id');
		$refB->setValue($b, 2);

		$this->listMapper->expects($this->once())
			->method('emptyTrashForHouse')
			->with(7)
			->willReturn([$a, $b]);

		$deletedListIds = [];
		$this->itemMapper->expects($this->exactly(2))
			->method('deleteByList')
			->willReturnCallback(function (int $id) use (&$deletedListIds) {
				$deletedListIds[] = $id;
			});

		$detachedListIds = [];
		$this->listTemplateMapper->method('deleteByList')
			->willReturnCallback(function (int $id) use (&$detachedListIds) {
				$detachedListIds[] = $id;
			});

		$this->svc->emptyListsTrash(7);
		$this->assertSame([1, 2], $deletedListIds);
		$this->assertSame([1, 2], $detachedListIds, 'purged lists lose their template attachments');
	}

	// ----- Batch (group) actions -----

	public function testMoveItemsSetsListIdOnEach(): void {
		$a = $this->makeItem(['listId' => 1]);
		$b = $this->makeItem(['listId' => 1]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findById')->willReturnOnConsecutiveCalls($a, $b);
		$this->itemMapper->expects($this->exactly(2))->method('update');

		$result = $this->svc->moveItems([10, 20], 5);

		$this->assertCount(2, $result);
		$this->assertSame(5, $a->getListId());
		$this->assertSame(5, $b->getListId());
	}

	public function testMoveItemsSkipsMissing(): void {
		$a = $this->makeItem(['listId' => 1]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findById')->willReturnCallback(function (int $id) use ($a) {
			if ($id === 10) {
				return $a;
			}
			throw new DoesNotExistException('missing');
		});
		$this->itemMapper->expects($this->once())->method('update');

		$result = $this->svc->moveItems([10, 999], 5);

		$this->assertCount(1, $result);
	}

	public function testSetItemsCategoryAssignsEach(): void {
		$a = $this->makeItem(['categoryId' => null]);
		$b = $this->makeItem(['categoryId' => 3]);
		$this->itemMapper->method('findById')->willReturnOnConsecutiveCalls($a, $b);
		$this->itemMapper->expects($this->exactly(2))->method('update');

		$assigned = $this->svc->setItemsCategory([1, 2], 7);

		$this->assertCount(2, $assigned);
		$this->assertSame(7, $a->getCategoryId());
		$this->assertSame(7, $b->getCategoryId());
	}

	public function testSetItemsCategoryClearsWhenNull(): void {
		$c = $this->makeItem(['categoryId' => 7]);
		$this->itemMapper->method('findById')->willReturn($c);
		$this->itemMapper->expects($this->once())->method('update');

		$this->svc->setItemsCategory([1], null);

		$this->assertNull($c->getCategoryId());
	}

	public function testDeleteItemsSoftDeletesEach(): void {
		$a = $this->makeItem();
		$b = $this->makeItem();
		$this->itemMapper->method('findById')->willReturnOnConsecutiveCalls($a, $b);
		$this->itemMapper->expects($this->exactly(2))->method('update');
		$this->itemMapper->expects($this->never())->method('delete');

		$this->svc->deleteItems([1, 2]);

		$this->assertNotNull($a->getDeletedAt());
		$this->assertNotNull($b->getDeletedAt());
	}

	public function testPermanentlyDeleteItemsHardDeletesEach(): void {
		$a = $this->makeItem();
		$b = $this->makeItem();
		$this->itemMapper->method('findById')->willReturnOnConsecutiveCalls($a, $b);
		$this->itemMapper->expects($this->exactly(2))->method('delete');
		$this->itemMapper->expects($this->never())->method('update');

		$this->svc->permanentlyDeleteItems([1, 2]);
	}

	public function testArchiveItemSetsArchivedAt(): void {
		$item = $this->makeItem();
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->expects($this->never())->method('delete');
		$this->itemMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (ChecklistItem $i) => $i->getArchivedAt() !== null));

		$this->svc->archiveItem(42);
		$this->assertNotNull($item->getArchivedAt());
	}

	public function testUnarchiveItemClearsArchivedAt(): void {
		$item = $this->makeItem(['archivedAt' => 123]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->expects($this->once())
			->method('update')
			->with($this->callback(fn (ChecklistItem $i) => $i->getArchivedAt() === null));

		$unarchived = $this->svc->unarchiveItem(42);
		$this->assertNull($unarchived->getArchivedAt());
	}

	public function testListArchivedItemsDelegatesToMapper(): void {
		$items = [$this->makeItem(), $this->makeItem()];
		$this->itemMapper->expects($this->once())
			->method('findArchivedByList')
			->with(7)
			->willReturn($items);

		$this->assertSame($items, $this->svc->listArchivedItems(7));
	}

	public function testArchiveItemsArchivesEach(): void {
		$a = $this->makeItem();
		$b = $this->makeItem();
		$this->itemMapper->method('findById')->willReturnOnConsecutiveCalls($a, $b);
		$this->itemMapper->expects($this->exactly(2))->method('update');
		$this->itemMapper->expects($this->never())->method('delete');

		$this->svc->archiveItems([1, 2]);

		$this->assertNotNull($a->getArchivedAt());
		$this->assertNotNull($b->getArchivedAt());
	}

	// ----- Default recurrence -----

	private function makeListWithRecurrence(array $overrides = []): Checklist {
		$list = new Checklist();
		$list->setId($overrides['id'] ?? 3);
		$list->setHouseId(1);
		$list->setName('Groceries');
		$entry = Version39Date20261009000000::recurrenceEntry(
			$overrides['mode'] ?? Checklist::RECURRENCE_MODE_REMEMBER,
			$overrides['kind'] ?? Checklist::RECURRENCE_KIND_NONE,
			$overrides['rrule'] ?? null,
			$overrides['repeatFromCompletion'] ?? false,
		);
		$list->setItemDefaults($entry === null ? null : ItemDefaults::encode(['recurrence' => $entry]));
		$this->listMapper->method('findById')->willReturn($list);
		return $list;
	}

	/**
	 * @return array{mode: string, kind: string, rrule: string|null, repeatFromCompletion: bool}
	 */
	private function recurrenceOf(Checklist $list): array {
		$json = $list->jsonSerialize();
		return [
			'mode' => $json['defaultRecurrenceMode'],
			'kind' => $json['defaultRecurrenceKind'],
			'rrule' => $json['defaultRrule'],
			'repeatFromCompletion' => $json['defaultRepeatFromCompletion'],
		];
	}

	public function testNewListRemembersTheLastRecurrenceUsed(): void {
		$this->listMapper->method('insert')->willReturnArgument(0);

		$list = $this->svc->createList(1, 'Groceries', null);

		$this->assertSame(Checklist::RECURRENCE_MODE_REMEMBER, $this->recurrenceOf($list)['mode']);
		$this->assertSame(Checklist::RECURRENCE_KIND_NONE, $this->recurrenceOf($list)['kind']);
		$this->assertSame(ItemDefaults::MODE_REMEMBER, $list->jsonSerialize()['itemDefaults']['recurrence']['mode']);
	}

	public function testPinningARecurrenceAlsoSetsWhatNewItemsStartWith(): void {
		$list = $this->makeListWithRecurrence();

		$this->svc->updateList(3, [
			'defaultRecurrenceMode' => Checklist::RECURRENCE_KIND_ONCE,
		]);

		$this->assertSame(Checklist::RECURRENCE_KIND_ONCE, $this->recurrenceOf($list)['mode']);
		$this->assertSame(Checklist::RECURRENCE_KIND_ONCE, $this->recurrenceOf($list)['kind']);
		$this->assertSame(
			['mode' => ItemDefaults::MODE_FIXED, 'value' => ['kind' => 'once', 'rrule' => null, 'repeatFromCompletion' => false]],
			$list->jsonSerialize()['itemDefaults']['recurrence'],
		);
	}

	public function testPinningARecurringDefaultWithoutARuleFallsBackToWeekly(): void {
		$list = $this->makeListWithRecurrence();

		$this->svc->updateList(3, [
			'defaultRecurrenceMode' => Checklist::RECURRENCE_KIND_RECURRING,
		]);

		$this->assertSame('FREQ=WEEKLY;INTERVAL=1', $this->recurrenceOf($list)['rrule']);
	}

	public function testPinningStaplesClearsTheRecurrenceDefault(): void {
		$list = $this->makeListWithRecurrence(['mode' => Checklist::RECURRENCE_KIND_ONCE]);

		$this->svc->updateList(3, [
			'defaultRecurrenceMode' => Checklist::RECURRENCE_KIND_NONE,
		]);

		$this->assertSame(Checklist::RECURRENCE_KIND_NONE, $this->recurrenceOf($list)['mode']);
		$this->assertSame(['mode' => ItemDefaults::MODE_NONE], $list->jsonSerialize()['itemDefaults']['recurrence']);
	}

	public function testUpdatingOtherListFieldsLeavesItemDefaultsAlone(): void {
		$list = $this->makeListWithRecurrence(['mode' => Checklist::RECURRENCE_KIND_ONCE]);
		$before = $list->getItemDefaults();

		$this->svc->updateList(3, ['name' => 'Pharmacy']);

		$this->assertSame($before, $list->getItemDefaults());
	}

	public function testARecurrenceThatIsNotRecurringCarriesNoRule(): void {
		$list = $this->makeListWithRecurrence([
			'mode' => Checklist::RECURRENCE_KIND_RECURRING,
			'kind' => Checklist::RECURRENCE_KIND_RECURRING,
			'rrule' => 'FREQ=DAILY;INTERVAL=2',
			'repeatFromCompletion' => true,
		]);

		$this->svc->updateList(3, [
			'defaultRecurrenceMode' => Checklist::RECURRENCE_KIND_ONCE,
		]);

		$this->assertNull($this->recurrenceOf($list)['rrule']);
		$this->assertFalse($this->recurrenceOf($list)['repeatFromCompletion']);
	}

	public function testRememberingLeavesTheModeAloneWhileTrackingTheLastItemAdded(): void {
		$list = $this->makeListWithRecurrence();

		$this->svc->updateList(3, [
			'defaultRecurrenceKind' => Checklist::RECURRENCE_KIND_RECURRING,
			'defaultRrule' => 'FREQ=DAILY;INTERVAL=2',
			'defaultRepeatFromCompletion' => true,
		]);

		$this->assertSame([
			'mode' => Checklist::RECURRENCE_MODE_REMEMBER,
			'kind' => Checklist::RECURRENCE_KIND_RECURRING,
			'rrule' => 'FREQ=DAILY;INTERVAL=2',
			'repeatFromCompletion' => true,
		], $this->recurrenceOf($list));
	}

	public function testTheOnceToggleFromOlderClientsLandsOnTheRecurrenceDefault(): void {
		$list = $this->makeListWithRecurrence();

		$this->svc->updateList(3, ['deleteOnDoneDefault' => true]);

		$this->assertSame(Checklist::RECURRENCE_KIND_ONCE, $this->recurrenceOf($list)['kind']);
		$this->assertTrue($list->jsonSerialize()['deleteOnDoneDefault']);
	}

	public function testAnUnknownRecurrenceIsRejected(): void {
		$this->makeListWithRecurrence();

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->updateList(3, ['defaultRecurrenceMode' => 'sometimes']);
	}

	public function testAnUnparseableDefaultRuleIsRejected(): void {
		$this->makeListWithRecurrence();

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->updateList(3, [
			'defaultRecurrenceMode' => Checklist::RECURRENCE_KIND_RECURRING,
			'defaultRrule' => 'every other tuesday',
		]);
	}

	// ----- List completion stamp -----

	public function testCheckingTheLastOpenItemStampsTheList(): void {
		$now = 1_700_000_000;
		$item = $this->makeItem(['listId' => 9]);
		$list = new Checklist();
		$list->setId(9);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->method('update')->willReturn($item);
		$this->itemMapper->method('countOpenByList')->with(9)->willReturn(0);
		$this->listMapper->method('findById')->willReturn($list);
		$this->listMapper->expects($this->once())->method('update')->willReturn($list);

		$this->svc->toggleItem(42, 'alice', $now);
		$this->assertSame($now, $list->getLastCompletedAt());
	}

	public function testCheckingAnItemLeavesTheStampAloneWhileOthersAreOpen(): void {
		$item = $this->makeItem(['listId' => 9]);
		$list = new Checklist();
		$list->setId(9);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->method('update')->willReturn($item);
		$this->itemMapper->method('countOpenByList')->with(9)->willReturn(2);
		$this->listMapper->method('findById')->willReturn($list);
		$this->listMapper->expects($this->never())->method('update');

		$this->svc->toggleItem(42, 'alice', 1_700_000_000);
		$this->assertNull($list->getLastCompletedAt());
	}

	public function testCheckingTheLastOnceItemStampsTheList(): void {
		// A "once" item is soft-deleted by the check rather than left done, and
		// it still closes out the list.
		$now = 1_700_000_000;
		$item = $this->makeItem(['listId' => 9, 'deleteOnDone' => true]);
		$list = new Checklist();
		$list->setId(9);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->method('update')->willReturn($item);
		$this->itemMapper->method('countOpenByList')->with(9)->willReturn(0);
		$this->listMapper->method('findById')->willReturn($list);
		$this->listMapper->expects($this->once())->method('update')->willReturn($list);

		$this->svc->toggleItem(42, 'alice', $now);
		$this->assertSame($now, $list->getLastCompletedAt());
	}

	public function testUncheckingAnItemKeepsTheStamp(): void {
		$item = $this->makeItem(['listId' => 9, 'done' => true, 'doneAt' => 500, 'doneBy' => 'alice']);
		$list = new Checklist();
		$list->setId(9);
		$list->setLastCompletedAt(500);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->method('update')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($list);
		$this->listMapper->expects($this->never())->method('update');

		$this->svc->toggleItem(42, 'alice', 1_700_000_000);
		$this->assertSame(500, $list->getLastCompletedAt());
	}

	// ----- Duplicate list -----

	/**
	 * @param ChecklistItem[] $items
	 * @return array{0: Checklist, 1: list<ChecklistItem>} The inserted list copy and
	 *                                                     the item copies captured on their way into the mapper.
	 */
	private function captureDuplicate(Checklist $source, array $items, bool $resetDone, ?string $kind = null): array {
		$this->listMapper->method('findById')->willReturn($source);
		$insertedList = null;
		$this->listMapper->method('insert')
			->willReturnCallback(function (Checklist $l) use (&$insertedList) {
				$l->setId(77);
				$insertedList = $l;
				return $l;
			});
		$this->itemMapper->method('findByList')->willReturn($items);
		$copies = [];
		$nextId = 100;
		$this->itemMapper->method('insert')
			->willReturnCallback(function (ChecklistItem $i) use (&$copies, &$nextId) {
				$i->setId($nextId++);
				$copies[] = $i;
				return $i;
			});

		$this->svc->duplicateList(
			(int)$source->getId(),
			'Duplicate of Leaving the yacht',
			$resetDone,
			'alice',
			static fn (int $fileId, string $owner): ?int => null,
			$kind,
		);

		$this->assertNotNull($insertedList);
		return [$insertedList, $copies];
	}

	private function makeSourceList(): Checklist {
		$source = new Checklist();
		$source->setId(5);
		$source->setHouseId(1);
		$source->setName('Leaving the yacht');
		$source->setDescription('Before stepping off');
		$source->setIcon('clipboard-check');
		// A source that has been run through and shelved — every duplicate test
		// starts from one, so a stamp leaking onto the copy fails loudly.
		$source->setLastCompletedAt(1500);
		$source->setArchivedAt(1600);
		$source->setDeletedAt(1700);
		return $source;
	}

	public function testDuplicateListCopiesTheListAttributesUnderTheNewName(): void {
		[$copy] = $this->captureDuplicate($this->makeSourceList(), [], true);

		$this->assertSame('Duplicate of Leaving the yacht', $copy->getName());
		$this->assertSame('Before stepping off', $copy->getDescription());
		$this->assertSame(1, $copy->getHouseId());
	}

	public function testDuplicateListStartsTheCopyWithAFreshHistory(): void {
		[$copy] = $this->captureDuplicate($this->makeSourceList(), [], true);

		// The copy is a list nobody has finished, archived or trashed yet, however
		// far the source got.
		$this->assertNull($copy->getLastCompletedAt());
		$this->assertNull($copy->getArchivedAt());
		$this->assertNull($copy->getDeletedAt());
	}

	public function testDuplicateListStartsEveryItemCopyWithAFreshHistory(): void {
		$item = $this->makeItem(['archivedAt' => 1600]);
		$item->setId(1);
		$item->setDeletedAt(1700);

		[, $copies] = $this->captureDuplicate($this->makeSourceList(), [$item], true);

		$this->assertNull($copies[0]->getArchivedAt());
		$this->assertNull($copies[0]->getDeletedAt());
	}

	public function testDuplicateListResetsEveryItemToUndone(): void {
		$done = $this->makeItem(['done' => true, 'doneAt' => 500, 'doneBy' => 'bob']);
		$done->setId(1);

		[, $copies] = $this->captureDuplicate($this->makeSourceList(), [$done], true);

		$this->assertCount(1, $copies);
		$this->assertFalse($copies[0]->getDone());
		$this->assertNull($copies[0]->getDoneAt());
		$this->assertNull($copies[0]->getDoneBy());
		$this->assertSame(77, $copies[0]->getListId());
		$this->assertSame('alice', $copies[0]->getAddedBy());
	}

	public function testDuplicateListCanKeepEveryItemAsItWasChecked(): void {
		$done = $this->makeItem(['done' => true, 'doneAt' => 500, 'doneBy' => 'bob']);
		$done->setId(1);
		$open = $this->makeItem(['name' => 'Close seacocks']);
		$open->setId(2);

		[, $copies] = $this->captureDuplicate($this->makeSourceList(), [$done, $open], false);

		$this->assertTrue($copies[0]->getDone());
		$this->assertSame(500, $copies[0]->getDoneAt());
		$this->assertSame('bob', $copies[0]->getDoneBy());
		$this->assertFalse($copies[1]->getDone());
	}

	public function testDuplicateListPointsItemsAtTheCopiedCategory(): void {
		$scoped = new \OCA\Pantry\Db\Category();
		$scoped->setId(31);
		$scoped->setHouseId(1);
		$scoped->setListId(5);
		$scoped->setName('Engine room');
		$scoped->setIcon('wrench');
		$scoped->setColor('#4caf50');
		$global = new \OCA\Pantry\Db\Category();
		$global->setId(32);
		$global->setHouseId(1);
		$global->setName('Shared');
		$global->setIcon('tag');
		$global->setColor('#2196f3');
		$this->categoryMapper->method('findByHouse')->willReturn([$scoped, $global]);
		$this->categoryMapper->method('insert')
			->willReturnCallback(static function (\OCA\Pantry\Db\Category $c) {
				$c->setId(131);
				return $c;
			});

		$scopedItem = $this->makeItem(['categoryId' => 31]);
		$scopedItem->setId(1);
		$globalItem = $this->makeItem(['categoryId' => 32]);
		$globalItem->setId(2);

		[, $copies] = $this->captureDuplicate($this->makeSourceList(), [$scopedItem, $globalItem], true);

		$this->assertSame(131, $copies[0]->getCategoryId(), 'A list-scoped category is remapped');
		$this->assertSame(32, $copies[1]->getCategoryId(), 'A house-wide category is shared');
	}

	public function testDuplicateListPointsItemDefaultsAtTheCopiedCategory(): void {
		$scoped = new \OCA\Pantry\Db\Category();
		$scoped->setId(31);
		$scoped->setHouseId(1);
		$scoped->setListId(5);
		$scoped->setName('Engine room');
		$scoped->setIcon('wrench');
		$scoped->setColor('#4caf50');
		$this->categoryMapper->method('findByHouse')->willReturn([$scoped]);
		$this->categoryMapper->method('insert')
			->willReturnCallback(static function (\OCA\Pantry\Db\Category $c) {
				$c->setId(131);
				return $c;
			});
		$source = $this->makeSourceList();
		$source->setItemDefaults(ItemDefaults::encode([
			'category' => ['mode' => 'fixed', 'value' => 31],
			'stores' => ['mode' => 'remember', 'value' => [2]],
		]));

		[$copy] = $this->captureDuplicate($source, [], true);

		$defaults = ItemDefaults::decode($copy->getItemDefaults());
		$this->assertSame(['mode' => 'fixed', 'value' => 131], $defaults['category']);
		$this->assertSame(['mode' => 'remember', 'value' => [2]], $defaults['stores']);
	}

	public function testDuplicateListCarriesTheSourceRoleAccess(): void {
		$this->listRoleMapper->method('findRoleIdsForList')->willReturn([4, 6]);
		$this->listRoleMapper->expects($this->once())
			->method('setRolesForList')
			->with(77, [4, 6]);

		$this->captureDuplicate($this->makeSourceList(), [], true);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('kindPairs')]
	public function testDuplicateListAsAKindKeepsWhatFits(string $fromKind, string $toKind): void {
		$source = $this->makeSourceList();
		$source->setKind($fromKind);
		$item = $this->makeItem([
			'listId' => 5,
			'done' => true,
			'doneAt' => 500,
			'doneBy' => 'bob',
			'rrule' => 'FREQ=WEEKLY',
			'deleteOnDone' => true,
			'nextDueAt' => 900,
		]);
		$item->setId(1);

		// Asking to keep the done state shows it survives only checklist to checklist.
		[$copy, $copies] = $this->captureDuplicate($source, [$item], false, $toKind);

		$this->assertSame($toKind, $copy->getKind());
		$this->assertSame('Before stepping off', $copy->getDescription());
		$this->assertCrossedRecurrence($copies[0], $toKind);
		$keptDone = $fromKind === Checklist::KIND_CHECKLIST && $toKind === Checklist::KIND_CHECKLIST;
		$this->assertSame($keptDone, $copies[0]->getDone());
		$this->assertSame($keptDone ? 'bob' : null, $copies[0]->getDoneBy());
		if ($toKind !== Checklist::KIND_CHECKLIST) {
			$this->assertNull($copies[0]->getNextDueAt(), 'only checklists run recurrence');
		}
	}

	public function testDuplicateListKeepsTheSourceKindByDefault(): void {
		$source = $this->makeSourceList();
		$source->setKind(Checklist::KIND_TEMPLATE);

		[$copy] = $this->captureDuplicate($source, [], true);

		$this->assertSame(Checklist::KIND_TEMPLATE, $copy->getKind());
	}

	public function testDuplicateListAsAnInventoryDropsTheRecurrenceDefault(): void {
		$source = $this->makeSourceList();
		$source->setItemDefaults(ItemDefaults::encode([
			'recurrence' => ['mode' => 'fixed', 'value' => ['kind' => 'recurring', 'rrule' => 'FREQ=WEEKLY', 'repeatFromCompletion' => false]],
			'stores' => ['mode' => 'remember', 'value' => [2]],
		]));

		[$copy] = $this->captureDuplicate($source, [], true, Checklist::KIND_INVENTORY);

		$defaults = ItemDefaults::decode($copy->getItemDefaults());
		$this->assertArrayNotHasKey('recurrence', $defaults);
		$this->assertSame(['mode' => 'remember', 'value' => [2]], $defaults['stores']);
	}

	public function testDuplicateListAsAChecklistDropsTheStockDefaults(): void {
		$source = $this->makeSourceList();
		$source->setKind(Checklist::KIND_INVENTORY);
		$source->setItemDefaults(ItemDefaults::encode([
			'stockMode' => ['mode' => 'remember', 'value' => 'level'],
			'target' => ['mode' => 'fixed', 'value' => '12'],
			'quantity' => ['mode' => 'fixed', 'value' => '2'],
		]));

		[$copy] = $this->captureDuplicate($source, [], true, Checklist::KIND_CHECKLIST);

		$this->assertSame(['quantity' => ['mode' => 'fixed', 'value' => '2']], ItemDefaults::decode($copy->getItemDefaults()));
	}

	public function testDuplicateListAsATemplateKeepsTheRecurrenceDefault(): void {
		$recurrence = ['mode' => 'fixed', 'value' => ['kind' => 'recurring', 'rrule' => 'FREQ=WEEKLY', 'repeatFromCompletion' => false]];
		$source = $this->makeSourceList();
		$source->setItemDefaults(ItemDefaults::encode(['recurrence' => $recurrence]));

		[$copy] = $this->captureDuplicate($source, [], true, Checklist::KIND_TEMPLATE);

		$this->assertSame($recurrence, ItemDefaults::decode($copy->getItemDefaults())['recurrence']);
	}

	public function testDuplicateListRejectsAnUnknownKind(): void {
		$this->listMapper->method('findById')->willReturn($this->makeSourceList());
		$this->listMapper->expects($this->never())->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->duplicateList(5, 'Shelf', true, 'alice', static fn (int $f, string $o): ?int => null, 'shelf');
	}

	public function testDuplicateListRejectsAnEmptyName(): void {
		$this->listMapper->method('findById')->willReturn($this->makeSourceList());

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->duplicateList(5, '   ', true, 'alice', static fn (int $f, string $o): ?int => null);
	}

	// ----- Stock links -----

	public function testAddingAnInventoryItemLetsItMatchByName(): void {
		$inventory = $this->makeList(Checklist::KIND_INVENTORY);
		$this->listMapper->method('findById')->willReturn($inventory);
		$this->itemMapper->method('insert')->willReturnArgument(0);
		$this->stockLinks->expects($this->once())->method('onInventoryItemSaved')
			->with($this->isInstanceOf(ChecklistItem::class), $inventory);
		$this->stockLinks->expects($this->never())->method('onChecklistRowSaved');

		$this->svc->addItem(1, ['name' => 'Eggs']);
	}

	public function testAddingAChecklistItemLetsInventoriesMatchIt(): void {
		$checklist = $this->makeList(Checklist::KIND_CHECKLIST);
		$this->listMapper->method('findById')->willReturn($checklist);
		$this->itemMapper->method('insert')->willReturnArgument(0);
		$this->stockLinks->expects($this->once())->method('onChecklistRowSaved')
			->with($this->isInstanceOf(ChecklistItem::class), $checklist);

		$this->svc->addItem(1, ['name' => 'Eggs']);
	}

	public function testAddingATemplateItemMatchesNothing(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_TEMPLATE));
		$this->itemMapper->method('insert')->willReturnArgument(0);
		$this->stockLinks->expects($this->never())->method('onInventoryItemSaved');
		$this->stockLinks->expects($this->never())->method('onChecklistRowSaved');

		$this->svc->addItem(1, ['name' => 'Eggs']);
	}

	public function testRenamingAnItemLetsItMatchAgain(): void {
		$item = $this->withId($this->makeItem(['name' => 'Milk']), 42);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_CHECKLIST));
		$this->stockLinks->expects($this->once())->method('onChecklistRowSaved')->with($item);

		$this->svc->updateItem(42, ['name' => 'Whole milk']);
	}

	public function testEditingWithoutRenamingMatchesNothing(): void {
		$item = $this->withId($this->makeItem(['name' => 'Milk']), 42);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->stockLinks->expects($this->never())->method('onInventoryItemSaved');

		$this->svc->updateItem(42, ['name' => 'Milk', 'quantity' => '2']);
	}

	public function testTurningAutoLinkOnLetsTheItemMatch(): void {
		$item = $this->withId($this->makeItem(), 42);
		$item->setAutoLink(false);
		$inventory = $this->makeList(Checklist::KIND_INVENTORY);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($inventory);
		$this->stockLinks->expects($this->once())->method('onInventoryItemSaved')->with($item, $inventory);

		$this->svc->updateItem(42, ['autoLink' => true]);

		$this->assertTrue($item->autoLinks());
	}

	public function testTurningAutoLinkOffMatchesNothing(): void {
		$item = $this->withId($this->makeItem(), 42);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->stockLinks->expects($this->never())->method('onInventoryItemSaved');

		$this->svc->updateItem(42, ['autoLink' => false]);

		$this->assertFalse($item->autoLinks());
	}

	public function testMovingAnItemWithinItsKindReportsTheMove(): void {
		$item = $this->withId($this->makeItem(['listId' => 10]), 42);
		$this->itemMapper->method('findById')->willReturn($item);
		$lists = [10 => $this->makeList(Checklist::KIND_INVENTORY), 20 => $this->makeList(Checklist::KIND_INVENTORY)];
		$this->listMapper->method('findById')->willReturnCallback(static fn (int $id): Checklist => $lists[$id]);
		$this->stockLinks->expects($this->once())->method('onItemMoved')->with($item, $lists[10], $lists[20]);

		$this->svc->updateItem(42, ['listId' => 20]);

		$this->assertSame(20, $item->getListId());
	}

	public function testMovingItemsAcrossKindsReportsEachMove(): void {
		$item = $this->withId($this->makeItem(['listId' => 10]), 42);
		$this->itemMapper->method('findById')->willReturn($item);
		$lists = [10 => $this->makeList(Checklist::KIND_INVENTORY), 20 => $this->makeList(Checklist::KIND_CHECKLIST)];
		$lists[10]->setId(10);
		$lists[20]->setId(20);
		$this->listMapper->method('findById')->willReturnCallback(static fn (int $id): Checklist => $lists[$id]);
		$this->db->method('beginTransaction');
		$this->stockLinks->expects($this->once())->method('onItemMoved')->with($item, $lists[10], $lists[20]);

		$this->svc->moveItems([42], 20);
	}

	public function testTickingARowLinksBeforeItIsMarkedDone(): void {
		$item = $this->withId($this->makeItem(['deleteOnDone' => true]), 42);
		$checklist = $this->makeList(Checklist::KIND_CHECKLIST);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($checklist);
		$this->stockLinks->expects($this->once())->method('onChecklistRowSaved')
			->willReturnCallback(function (ChecklistItem $row, Checklist $list) use ($checklist): void {
				$this->assertSame($checklist, $list);
				$this->assertFalse($row->getDone(), 'the row still reads as open');
				$this->assertNull($row->getDeletedAt(), 'a once item is not in the trash yet');
			});

		$this->assertTrue($this->svc->toggleItem(42, 'alice')->getDone());
	}

	public function testUncheckingARowMatchesNothing(): void {
		$this->itemMapper->method('findById')->willReturn($this->withId($this->makeItem(['done' => true]), 42));
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_CHECKLIST));
		$this->stockLinks->expects($this->never())->method('onChecklistRowSaved');

		$this->svc->toggleItem(42, 'alice');
	}

	public function testCopyingAnItemLetsTheCopyMatch(): void {
		$this->stockLinks->expects($this->once())->method('onInventoryItemSaved');

		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_INVENTORY, $this->makeItem());

		$this->assertNull($copy->getLinkedItemId());
	}

	public function testACopyNeverCarriesTheLink(): void {
		$source = $this->makeItem();
		$source->setLinkedItemId(9);
		$source->setAutoLink(false);

		$copy = $this->copyAcross(Checklist::KIND_INVENTORY, Checklist::KIND_INVENTORY, $source);

		$this->assertNull($copy->getLinkedItemId());
		$this->assertTrue($copy->autoLinks());
	}

	public function testSettingTheRestockChecklistMatchesTheInventory(): void {
		$inventory = $this->makeList(Checklist::KIND_INVENTORY);
		$this->listMapper->method('findById')->willReturn($inventory);
		$this->stockLinks->expects($this->once())->method('assertRestockChecklist')->with($inventory, 10);
		$this->stockLinks->expects($this->once())->method('matchInventory')->with($inventory);

		$this->svc->updateList(1, ['restockChecklistId' => 10]);

		$this->assertSame(10, $inventory->getRestockChecklistId());
	}

	public function testClearingTheRestockChecklistMatchesNothing(): void {
		$inventory = $this->makeList(Checklist::KIND_INVENTORY);
		$inventory->setRestockChecklistId(10);
		$this->listMapper->method('findById')->willReturn($inventory);
		$this->stockLinks->expects($this->never())->method('assertRestockChecklist');
		$this->stockLinks->expects($this->once())->method('matchInventory');

		$this->svc->updateList(1, ['restockChecklistId' => 0]);

		$this->assertNull($inventory->getRestockChecklistId());
	}

	public function testAnInvalidRestockChecklistIsNotStored(): void {
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->stockLinks->method('assertRestockChecklist')->willThrowException(new \InvalidArgumentException('nope'));
		$this->listMapper->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->updateList(1, ['restockChecklistId' => 10]);
	}

	public function testOnlyAnInventoryHasARestockChecklist(): void {
		$checklist = $this->makeList(Checklist::KIND_CHECKLIST);
		$this->listMapper->method('findById')->willReturn($checklist);
		$this->stockLinks->expects($this->never())->method('matchInventory');

		$this->svc->updateList(1, ['restockChecklistId' => 10]);

		$this->assertNull($checklist->getRestockChecklistId());
	}

	public function testDuplicatingAnInventoryKeepsItsRestockChecklistAndMatchesTheCopy(): void {
		$source = $this->makeSourceList();
		$source->setKind(Checklist::KIND_INVENTORY);
		$source->setRestockChecklistId(10);
		$linked = $this->makeItem();
		$linked->setLinkedItemId(9);
		$this->stockLinks->expects($this->once())->method('matchInventory')
			->with($this->callback(static fn (Checklist $l): bool => $l->getId() === 77));

		[$copy, [$item]] = $this->captureDuplicate($source, [$linked], true);

		$this->assertSame(10, $copy->getRestockChecklistId());
		$this->assertNull($item->getLinkedItemId());
	}

	public function testDuplicatingAnInventoryAsAChecklistHasNoRestockChecklist(): void {
		$source = $this->makeSourceList();
		$source->setKind(Checklist::KIND_INVENTORY);
		$source->setRestockChecklistId(10);

		[$copy] = $this->captureDuplicate($source, [], true, Checklist::KIND_CHECKLIST);

		$this->assertNull($copy->getRestockChecklistId());
	}

	// ----- Restock sync state -----

	public function testSystemDoneTicksTheItemOffWithNobodyCredited(): void {
		$item = $this->makeItem(['quantity' => '8 eggs']);
		$item->setQuantityPinned(true);
		$item->setMemberReopened(true);
		$this->itemMapper->expects($this->once())->method('update');

		$this->svc->systemDone($item, 500);

		$this->assertTrue($item->getDone());
		$this->assertSame(500, $item->getDoneAt());
		$this->assertNull($item->getDoneBy());
		$this->assertTrue($item->isSystemDone());
		$this->assertFalse($item->isQuantityPinned());
		$this->assertFalse($item->isMemberReopened());
	}

	public function testSystemDoneTrashesAOnceItem(): void {
		$item = $this->makeItem(['deleteOnDone' => true]);

		$this->svc->systemDone($item, 500);

		$this->assertSame(500, $item->getDeletedAt());
	}

	public function testSystemDoneSchedulesARecurringItemsReopen(): void {
		$item = $this->makeItem(['rrule' => 'FREQ=WEEKLY', 'repeatFromCompletion' => true]);

		$this->svc->systemDone($item, 1_700_000_000);

		$this->assertNotNull($item->getNextDueAt());
	}

	public function testAMembersTickEndsAPinAndAReopen(): void {
		$item = $this->makeItem();
		$item->setQuantityPinned(true);
		$item->setMemberReopened(true);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$this->svc->toggleItem(42, 'alice', 500);

		$this->assertSame('alice', $item->getDoneBy());
		$this->assertFalse($item->isSystemDone());
		$this->assertFalse($item->isQuantityPinned());
		$this->assertFalse($item->isMemberReopened());
	}

	public function testAMemberUncheckingAnItemMarksItReopened(): void {
		$item = $this->makeItem(['done' => true, 'doneBy' => 'alice']);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$this->svc->toggleItem(42, 'alice', 500);

		$this->assertTrue($item->isMemberReopened());
	}

	public function testUncheckAllMarksItemsReopened(): void {
		$item = $this->makeItem(['done' => true, 'doneBy' => 'alice']);
		$item->setId(42);
		$this->itemMapper->method('findById')->willReturn($item);

		$this->svc->uncheckItems([42]);

		$this->assertTrue($item->isMemberReopened());
	}

	public function testARecurringReopenMarksTheItemReopened(): void {
		$item = $this->makeItem([
			'rrule' => 'FREQ=DAILY',
			'createdAt' => strtotime('2026-04-06 13:00:00 UTC'),
			'done' => true,
			'nextDueAt' => strtotime('2026-04-08 13:00:00 UTC'),
		]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findDueRecurring')->willReturn([$item]);

		$this->svc->reopenDueItems(strtotime('2026-04-08 09:00:00 UTC'));

		$this->assertTrue($item->isMemberReopened());
	}

	public function testReviveForRestockUnarchivesAndUnchecksWithoutAReopen(): void {
		$item = $this->makeItem(['done' => true, 'doneAt' => 5, 'doneBy' => 'alice', 'archivedAt' => 6, 'nextDueAt' => 7]);
		$this->itemMapper->expects($this->once())->method('update');

		$this->svc->reviveForRestock($item, 500);

		$this->assertNull($item->getArchivedAt());
		$this->assertFalse($item->getDone());
		$this->assertNull($item->getDoneBy());
		$this->assertNull($item->getNextDueAt());
		$this->assertFalse($item->isMemberReopened());
	}

	private const RESTOCK_ENTRY = ['itemId' => 30, 'listId' => 20, 'itemName' => 'Eggs', 'listName' => 'Kitchen', 'added' => '8', 'previousLevel' => null, 'replaced' => false, 'previousOnHand' => null, 'previousExpiresAt' => null, 'expiresAt' => null];

	public function testReviveForRestockDropsTheRestockRecord(): void {
		$item = $this->makeItem(['done' => true, 'doneBy' => 'alice']);
		$item->setRestock([self::RESTOCK_ENTRY]);

		$this->svc->reviveForRestock($item, 500);

		$this->assertNull($item->getRestock());
	}

	public function testUncheckAllDropsTheRestockRecord(): void {
		$item = $this->makeItem(['done' => true, 'doneBy' => 'alice']);
		$item->setId(42);
		$item->setRestock([self::RESTOCK_ENTRY]);
		$this->itemMapper->method('findById')->willReturn($item);

		$this->svc->uncheckItems([42]);

		$this->assertNull($item->getRestock());
	}

	public function testARecurringReopenDropsTheRestockRecord(): void {
		$item = $this->makeItem([
			'rrule' => 'FREQ=DAILY',
			'createdAt' => strtotime('2026-04-06 13:00:00 UTC'),
			'done' => true,
			'nextDueAt' => strtotime('2026-04-08 13:00:00 UTC'),
		]);
		$item->setRestock([self::RESTOCK_ENTRY]);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findDueRecurring')->willReturn([$item]);

		$this->svc->reopenDueItems(strtotime('2026-04-08 09:00:00 UTC'));

		$this->assertNull($item->getRestock());
	}

	public function testATickReplacesAnEarlierRestockRecord(): void {
		$item = $this->makeItem();
		$item->setRestock([self::RESTOCK_ENTRY]);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$this->svc->toggleItem(42, 'alice', 500);

		$this->assertNull($item->getRestock());
	}

	public function testChangingTheQuantityOfALinkedRowPinsIt(): void {
		$row = $this->makeItem(['quantity' => '8 eggs']);
		$row->setId(9);
		$this->itemMapper->method('findById')->willReturn($row);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findLinkedTo')->with([9])->willReturn([$this->makeItem(['listId' => 20])]);

		$this->svc->updateItem(9, ['quantity' => '2 dozen']);

		$this->assertTrue($row->isQuantityPinned());
	}

	public function testChangingTheQuantityOfAnUnlinkedRowPinsNothing(): void {
		$row = $this->makeItem(['quantity' => '8 eggs']);
		$row->setId(9);
		$this->itemMapper->method('findById')->willReturn($row);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->method('findLinkedTo')->willReturn([]);

		$this->svc->updateItem(9, ['quantity' => '2 dozen']);

		$this->assertFalse($row->isQuantityPinned());
	}

	public function testSendingTheSameQuantityPinsNothing(): void {
		$row = $this->makeItem(['quantity' => '8 eggs']);
		$row->setId(9);
		$this->itemMapper->method('findById')->willReturn($row);
		$this->listMapper->method('findById')->willReturn(new Checklist());
		$this->itemMapper->expects($this->never())->method('findLinkedTo');

		$this->svc->updateItem(9, ['quantity' => '8 eggs']);

		$this->assertFalse($row->isQuantityPinned());
	}

	public function testAPinCanBeCleared(): void {
		$row = $this->makeItem(['quantity' => '2 dozen']);
		$row->setId(9);
		$row->setQuantityPinned(true);
		$this->itemMapper->method('findById')->willReturn($row);
		$this->listMapper->method('findById')->willReturn(new Checklist());

		$this->svc->updateItem(9, ['quantityPinned' => false]);

		$this->assertFalse($row->isQuantityPinned());
	}

	public function testAnInventoryItemIsNeverPinned(): void {
		$item = $this->makeItem(['quantity' => '4 eggs', 'listId' => 20]);
		$item->setId(9);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->listMapper->method('findById')->willReturn($this->makeList(Checklist::KIND_INVENTORY));
		$this->itemMapper->method('findLinkedTo')->willReturn([$this->makeItem()]);

		$this->svc->updateItem(9, ['quantity' => '5 eggs', 'quantityPinned' => true]);

		$this->assertFalse($item->isQuantityPinned());
	}

	// ----- Scoped taxonomy across lists -----

	/** @var list<object> Categories, labels, fields and options inserted, in order. */
	private array $insertedTaxonomy = [];

	/**
	 * Item 42 sits on checklist 10; checklist 20 is where it goes. A copy of
	 * the item gets id 77, and every category, label, field or option inserted
	 * gets id 900.
	 */
	private function itemOnSourceList(?int $categoryId = null): ChecklistItem {
		$item = $this->withId($this->makeItem(['listId' => 10, 'categoryId' => $categoryId]), 42);
		$this->itemMapper->method('findById')->willReturn($item);
		$this->itemMapper->method('insert')->willReturnCallback(fn (ChecklistItem $i): ChecklistItem => $this->withId($i, 77));
		$this->listMapper->method('findById')->willReturnCallback(function (int $id): Checklist {
			$list = $this->makeList(Checklist::KIND_CHECKLIST);
			$list->setId($id);
			return $list;
		});
		$insert = function ($entity) {
			$entity->setId(900);
			$this->insertedTaxonomy[] = $entity;
			return $entity;
		};
		foreach ([$this->categoryMapper, $this->labelMapper, $this->fieldDefMapper, $this->fieldOptionMapper] as $mapper) {
			$mapper->method('insert')->willReturnCallback($insert);
		}
		return $item;
	}

	private function category(int $id, string $name, ?int $listId): Category {
		$c = new Category();
		$c->setId($id);
		$c->setHouseId(1);
		$c->setListId($listId);
		$c->setName($name);
		return $c;
	}

	private function label(int $id, string $name, ?int $listId): Label {
		$l = new Label();
		$l->setId($id);
		$l->setHouseId(1);
		$l->setListId($listId);
		$l->setName($name);
		return $l;
	}

	/**
	 * Select field 70 scoped to list 10 and its twin 72 on list 20, each with
	 * a "Dairy" option, and the item's value picking 70's.
	 */
	private function aisleFieldOnBothLists(): void {
		$field = static function (int $id, ?int $listId): FieldDefinition {
			$f = new FieldDefinition();
			$f->setId($id);
			$f->setHouseId(1);
			$f->setListId($listId);
			$f->setName('Aisle');
			$f->setType(FieldDefinition::TYPE_SELECT);
			return $f;
		};
		$option = static function (int $id, int $fieldId): FieldOption {
			$o = new FieldOption();
			$o->setId($id);
			$o->setFieldId($fieldId);
			$o->setLabel('Dairy');
			return $o;
		};
		$this->fieldDefMapper->method('findByHouse')->willReturn([$field(70, 10), $field(72, 20)]);
		$this->fieldOptionMapper->method('findByField')->willReturnCallback(
			fn (int $id): array => [$option($id * 10, $id)],
		);
		$this->fieldValueMapper->method('findForItem')->willReturn([['fieldId' => 70, 'valueOptionId' => 700]]);
	}

	public function testACopyUsesTheTargetsCategoryOfTheSameName(): void {
		$this->itemOnSourceList(30);
		$this->categoryMapper->method('findByHouse')->willReturn([
			$this->category(30, 'Dairy', 10),
			$this->category(31, ' dairy', 20),
		]);
		$this->categoryMapper->expects($this->never())->method('insert');

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);

		$this->assertSame(31, $copy->getCategoryId());
	}

	public function testACopyBringsAlongACategoryTheTargetLacks(): void {
		$this->itemOnSourceList(30);
		$this->categoryMapper->method('findByHouse')->willReturn([$this->category(30, 'Dairy', 10)]);

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);

		$this->assertCount(1, $this->insertedTaxonomy);
		[$inserted] = $this->insertedTaxonomy;
		$this->assertInstanceOf(Category::class, $inserted);
		$this->assertSame(20, $inserted->getListId());
		$this->assertSame('Dairy', $inserted->getName());
		$this->assertSame(900, $copy->getCategoryId());
	}

	public function testACopyKeepsAHouseWideCategory(): void {
		$this->itemOnSourceList(30);
		$this->categoryMapper->method('findByHouse')->willReturn([$this->category(30, 'Dairy', null)]);
		$this->categoryMapper->expects($this->never())->method('insert');

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);

		$this->assertSame(30, $copy->getCategoryId());
	}

	public function testACopyCarriesItsLabelsAndFieldValuesOntoTheTarget(): void {
		$this->itemOnSourceList();
		$this->itemLabelMapper->method('findLabelIdsForItem')->willReturn([60, 61]);
		$this->labelMapper->method('findByHouse')->willReturn([
			$this->label(60, 'Organic', 10),
			$this->label(61, 'On sale', null),
			$this->label(62, 'organic', 20),
		]);
		$this->aisleFieldOnBothLists();

		$this->itemLabelMapper->expects($this->once())->method('setLabelsForItem')->with(77, [62, 61]);
		$this->fieldValueMapper->expects($this->once())->method('setValuesForItem')
			->with(77, [['fieldId' => 72, 'valueOptionId' => 720]]);

		$this->svc->copyItem(42, 20, 'bob', null, null);
	}

	public function testACopyKeepsTheBarcode(): void {
		$item = $this->itemOnSourceList();
		$item->setBarcode('4006381333931');

		$copy = $this->svc->copyItem(42, 20, 'bob', null, null);

		$this->assertSame('4006381333931', $copy->getBarcode());
	}

	public function testAMovedItemTakesTheTargetsCategoryLabelsAndFields(): void {
		$item = $this->itemOnSourceList(30);
		$this->categoryMapper->method('findByHouse')->willReturn([
			$this->category(30, 'Dairy', 10),
			$this->category(31, 'Dairy', 20),
		]);
		$this->itemLabelMapper->method('findLabelIdsForItem')->willReturn([60]);
		$this->labelMapper->method('findByHouse')->willReturn([$this->label(60, 'Organic', 10)]);
		$this->aisleFieldOnBothLists();

		$this->itemLabelMapper->expects($this->once())->method('setLabelsForItem')->with(42, [900]);
		$this->fieldValueMapper->expects($this->once())->method('setValuesForItem')
			->with(42, [['fieldId' => 72, 'valueOptionId' => 720]])
			->willReturn([]);

		$this->svc->moveItems([42], 20);

		$this->assertSame(20, $item->getListId());
		$this->assertSame(31, $item->getCategoryId());
	}

	public function testAnItemMovedOntoItsOwnListKeepsItsReferences(): void {
		$item = $this->itemOnSourceList(30);
		$this->categoryMapper->method('findByHouse')->willReturn([$this->category(30, 'Dairy', 10)]);
		$this->itemLabelMapper->method('findLabelIdsForItem')->willReturn([60]);
		$this->labelMapper->method('findByHouse')->willReturn([$this->label(60, 'Organic', 10)]);
		$this->categoryMapper->expects($this->never())->method('insert');
		$this->itemLabelMapper->expects($this->never())->method('setLabelsForItem');

		$this->svc->moveItems([42], 10);

		$this->assertSame(30, $item->getCategoryId());
	}

	public function testMovingOneItemCarriesWhatTheMoveSends(): void {
		$item = $this->itemOnSourceList(30);
		$this->categoryMapper->method('findByHouse')->willReturn([
			$this->category(30, 'Dairy', 10),
			$this->category(31, 'Dairy', 20),
		]);
		$this->labelMapper->method('findByHouse')->willReturn([
			$this->label(60, 'Organic', 10),
			$this->label(62, 'Organic', 20),
		]);

		$this->itemLabelMapper->expects($this->once())->method('setLabelsForItem')->with(42, [62]);

		$this->svc->updateItem(42, ['listId' => 20, 'labelIds' => [60]]);

		$this->assertSame(20, $item->getListId());
		$this->assertSame(31, $item->getCategoryId());
	}
}
