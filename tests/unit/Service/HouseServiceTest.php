<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Db\CategoryMapper;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\House;
use OCA\Pantry\Db\HouseMapper;
use OCA\Pantry\Db\HouseMemberMapper;
use OCA\Pantry\Db\HouseMemberRoleMapper;
use OCA\Pantry\Db\ListRoleMapper;
use OCA\Pantry\Db\NoteMapper;
use OCA\Pantry\Db\PhotoFolderMapper;
use OCA\Pantry\Db\PhotoMapper;
use OCA\Pantry\Db\RoleMapper;
use OCA\Pantry\Db\ShareMapper;
use OCA\Pantry\Service\HouseService;
use OCA\Pantry\Service\RoleService;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class HouseServiceTest extends TestCase {
	/** @var HouseMapper&MockObject */
	private HouseMapper $houseMapper;
	/** @var \OCA\Pantry\Db\ListTemplateMapper&MockObject */
	private \OCA\Pantry\Db\ListTemplateMapper $listTemplateMapper;
	/** @var \OCA\Pantry\Service\ItemMemoryService&MockObject */
	private \OCA\Pantry\Service\ItemMemoryService $memory;
	private HouseService $svc;

	protected function setUp(): void {
		$this->houseMapper = $this->createMock(HouseMapper::class);
		$this->listTemplateMapper = $this->createMock(\OCA\Pantry\Db\ListTemplateMapper::class);
		$this->svc = new HouseService(
			$this->houseMapper,
			$this->createMock(HouseMemberMapper::class),
			$this->createMock(ChecklistMapper::class),
			$this->createMock(ChecklistItemMapper::class),
			$this->createMock(CategoryMapper::class),
			$this->createMock(\OCA\Pantry\Db\LabelMapper::class),
			$this->createMock(\OCA\Pantry\Db\ItemLabelMapper::class),
			$this->createMock(\OCA\Pantry\Db\StoreMapper::class),
			$this->createMock(\OCA\Pantry\Db\ItemStoreMapper::class),
			$this->createMock(\OCA\Pantry\Db\StoreCategoryOrderMapper::class),
			$this->createMock(\OCA\Pantry\Db\ItemPriceMapper::class),
			$this->createMock(\OCA\Pantry\Db\ShoppingReminderMapper::class),
			$this->createMock(\OCA\Pantry\Db\FieldDefinitionMapper::class),
			$this->createMock(\OCA\Pantry\Db\FieldOptionMapper::class),
			$this->createMock(\OCA\Pantry\Db\FieldValueMapper::class),
			$this->createMock(PhotoMapper::class),
			$this->createMock(PhotoFolderMapper::class),
			$this->createMock(NoteMapper::class),
			$this->createMock(RoleMapper::class),
			$this->createMock(HouseMemberRoleMapper::class),
			$this->createMock(ListRoleMapper::class),
			$this->createMock(ShareMapper::class),
			$this->createMock(RoleService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IUserManager::class),
			$this->listTemplateMapper,
			$this->memory = $this->createMock(\OCA\Pantry\Service\ItemMemoryService::class),
			$this->createMock(\OCP\EventDispatcher\IEventDispatcher::class),
			new \OCA\Pantry\Service\HouseTimeZone($this->createMock(\OCP\IConfig::class)),
		);
	}

	public function testUpdateAcceptsAnIanaTimezone(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);

		$updated = $this->svc->update(1, ['timezone' => 'America/Toronto']);
		$this->assertSame('America/Toronto', $updated->getTimezone());
	}

	public function testUpdateRejectsAnUnknownTimezone(): void {
		$this->houseMapper->method('findById')->willReturn($this->makeHouse());

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->update(1, ['timezone' => '+02:00']);
	}

	public function testDeleteClearsTemplateAttachments(): void {
		$this->houseMapper->method('findById')->willReturn($this->makeHouse());
		$this->listTemplateMapper->expects($this->once())->method('deleteByHouse')->with(7);

		$this->svc->delete(7);
	}

	public function testDeleteForgetsTheHousesItemMemory(): void {
		$this->houseMapper->method('findById')->willReturn($this->makeHouse());
		$this->memory->expects($this->once())->method('forgetHouse')->with(7);

		$this->svc->delete(7);
	}

	private function makeHouse(): House {
		$house = new House();
		$house->setName('Home');
		$house->setOwnerUid('alice');
		$house->setTrashRetentionDays(30);
		return $house;
	}

	public function testUpdateAcceptsTrashRetentionDays(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->houseMapper->expects($this->once())->method('update')->with($house);

		$updated = $this->svc->update(1, ['trashRetentionDays' => 7]);
		$this->assertSame(7, $updated->getTrashRetentionDays());
	}

	public function testUpdateAllowsZeroToDisableAutoPurge(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->houseMapper->expects($this->once())->method('update')->with($house);

		$updated = $this->svc->update(1, ['trashRetentionDays' => 0]);
		$this->assertSame(0, $updated->getTrashRetentionDays());
	}

	public function testUpdateCapsTrashRetentionAtMax(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->houseMapper->expects($this->once())->method('update')->with($house);

		$updated = $this->svc->update(1, ['trashRetentionDays' => 99_999]);
		$this->assertSame(House::MAX_TRASH_RETENTION_DAYS, $updated->getTrashRetentionDays());
	}

	public function testUpdateRejectsNegativeTrashRetention(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->expectException(\InvalidArgumentException::class);

		$this->svc->update(1, ['trashRetentionDays' => -1]);
	}

	public function testUpdateRejectsNonNumericTrashRetention(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->expectException(\InvalidArgumentException::class);

		$this->svc->update(1, ['trashRetentionDays' => 'never']);
	}

	public function testUpdateAcceptsRecurrenceTime(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->houseMapper->expects($this->once())->method('update')->with($house);

		$updated = $this->svc->update(1, ['recurrenceTime' => 90]);
		$this->assertSame(90, $updated->getRecurrenceTime());
	}

	public function testUpdateCapsRecurrenceTimeAtMax(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->houseMapper->expects($this->once())->method('update')->with($house);

		$updated = $this->svc->update(1, ['recurrenceTime' => 5_000]);
		$this->assertSame(House::MAX_RECURRENCE_TIME, $updated->getRecurrenceTime());
	}

	public function testUpdateRejectsNegativeRecurrenceTime(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->expectException(\InvalidArgumentException::class);

		$this->svc->update(1, ['recurrenceTime' => -1]);
	}

	public function testUpdateAcceptsFieldReminderTime(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->houseMapper->expects($this->once())->method('update')->with($house);

		$updated = $this->svc->update(1, ['fieldReminderTime' => 90]);
		$this->assertSame(90, $updated->getFieldReminderTime());
	}

	public function testUpdateCapsFieldReminderTimeAtMax(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->houseMapper->expects($this->once())->method('update')->with($house);

		$updated = $this->svc->update(1, ['fieldReminderTime' => 5_000]);
		$this->assertSame(House::MAX_FIELD_REMINDER_TIME, $updated->getFieldReminderTime());
	}

	public function testUpdateRejectsNegativeFieldReminderTime(): void {
		$house = $this->makeHouse();
		$this->houseMapper->method('findById')->willReturn($house);
		$this->expectException(\InvalidArgumentException::class);

		$this->svc->update(1, ['fieldReminderTime' => -1]);
	}
}
