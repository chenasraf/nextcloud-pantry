<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Controller;

use OCA\Pantry\Activity\ActivityPublisher;
use OCA\Pantry\Controller\ChecklistController;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ItemPriceMapper;
use OCA\Pantry\Db\ItemStoreMapper;
use OCA\Pantry\Service\CategoryService;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\HouseAuthService;
use OCA\Pantry\Service\HouseService;
use OCA\Pantry\Service\ImageService;
use OCA\Pantry\Service\NotificationService;
use OCA\Pantry\Service\PermissionService;
use OCA\Pantry\Service\PrefsService;
use OCA\Pantry\Service\ShareService;
use OCA\Pantry\Service\StoreService;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Regression coverage: a failure loading item-store links (e.g.
 * the item-stores table is missing because its migration did not apply) must
 * not sink the whole item list. Items should still serialize, just without any
 * attached stores.
 */
class ChecklistControllerStoreSerializationTest extends TestCase {
	/** @var ItemStoreMapper&MockObject */
	private ItemStoreMapper $itemStores;
	/** @var ItemPriceMapper&MockObject */
	private ItemPriceMapper $itemPrices;
	/** @var \OCA\Pantry\Db\FieldValueMapper&MockObject */
	private \OCA\Pantry\Db\FieldValueMapper $fieldValues;
	/** @var array<int, list<array<string, mixed>>> */
	private array $fieldValueMap = [];
	/** @var LoggerInterface&MockObject */
	private LoggerInterface $logger;
	private ChecklistController $controller;

	protected function setUp(): void {
		$this->itemStores = $this->createMock(ItemStoreMapper::class);
		$this->itemPrices = $this->createMock(ItemPriceMapper::class);
		$this->itemPrices->method('findForItems')->willReturn([]);
		$this->itemPrices->method('findForItem')->willReturn([]);
		$this->fieldValues = $this->createMock(\OCA\Pantry\Db\FieldValueMapper::class);
		$this->fieldValues->method('findForItems')->willReturnCallback(fn () => $this->fieldValueMap);
		$this->fieldValues->method('findForItem')->willReturn([]);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->controller = new ChecklistController(
			'pantry',
			$this->createMock(IRequest::class),
			$this->createMock(ChecklistService::class),
			$this->createMock(CategoryService::class),
			$this->createMock(\OCA\Pantry\Service\LabelService::class),
			$this->createMock(StoreService::class),
			$this->itemStores,
			$this->createMock(\OCA\Pantry\Db\ItemLabelMapper::class),
			$this->itemPrices,
			$this->fieldValues,
			$this->createMock(\OCA\Pantry\Service\FieldDefinitionService::class),
			$this->createMock(HouseAuthService::class),
			$this->createMock(HouseService::class),
			$this->createMock(ImageService::class),
			$this->createMock(NotificationService::class),
			$this->createMock(ActivityPublisher::class),
			$this->createMock(PrefsService::class),
			$this->createMock(PermissionService::class),
			$this->createMock(ShareService::class),
			$this->createMock(\OCA\Pantry\Service\ItemDefaultsService::class),
			$this->createMock(IUserSession::class),
			$this->logger,
			$this->createMock(\OCA\Pantry\Service\TemplateAttachmentService::class),
			$this->createMock(\OCA\Pantry\Service\TemplateCopyService::class),
			$this->createMock(\OCA\Pantry\Service\StockLinkService::class),
			$this->createMock(\OCA\Pantry\Service\RestockSyncService::class),
			$this->createMock(\OCA\Pantry\Service\RestockService::class),
			$this->createMock(\OCA\Pantry\Service\ItemMemoryService::class),
			$this->createMock(\OCA\Pantry\Service\TemplateUpdateService::class),
		);
	}

	private function makeItem(int $id): ChecklistItem {
		$item = new ChecklistItem();
		$item->setId($id);
		$item->setListId(1);
		$item->setName('Item ' . $id);
		return $item;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function serializeItems(array $items): array {
		$m = new \ReflectionMethod($this->controller, 'serializeItems');
		$m->setAccessible(true);
		return $m->invoke($this->controller, $items);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeItem(ChecklistItem $item): array {
		$m = new \ReflectionMethod($this->controller, 'serializeItem');
		$m->setAccessible(true);
		return $m->invoke($this->controller, $item);
	}

	public function testSerializeItemsEmbedsStoreIdsOnSuccess(): void {
		$items = [$this->makeItem(1), $this->makeItem(2)];
		$this->itemStores->method('findStoreIdsForItems')->willReturn([1 => [10, 11]]);

		$out = $this->serializeItems($items);

		$this->assertCount(2, $out);
		$this->assertSame([10, 11], $out[0]['storeIds']);
		// Item with no attached stores gets an empty list, not a missing key.
		$this->assertSame([], $out[1]['storeIds']);
	}

	public function testSerializeItemsEmbedsCustomFieldsPerItem(): void {
		$items = [$this->makeItem(1), $this->makeItem(2)];
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$value = [
			'fieldId' => 5, 'valueText' => 'Aisle 4', 'valueNumber' => null,
			'valueBool' => false, 'valueDate' => null, 'valueOptionId' => null,
			'offsetDays' => null, 'notifyOverride' => false, 'notifyEnabled' => false,
			'notifyLeadDays' => null,
		];
		$this->fieldValueMap = [1 => [$value]];

		$out = $this->serializeItems($items);

		$this->assertSame([$value], $out[0]['customFields']);
		// Item with no values gets an empty list, not a missing key.
		$this->assertSame([], $out[1]['customFields']);
	}

	public function testSerializeItemsFallsBackToEmptyStoresWhenLookupThrows(): void {
		$items = [$this->makeItem(1), $this->makeItem(2)];
		$this->itemStores->method('findStoreIdsForItems')
			->willThrowException(new \RuntimeException('relation "oc_pantry_item_stores" does not exist'));
		$this->logger->expects($this->once())->method('error');

		// The store failure must not propagate — the item list still serializes.
		$out = $this->serializeItems($items);

		$this->assertCount(2, $out);
		$this->assertSame([], $out[0]['storeIds']);
		$this->assertSame([], $out[1]['storeIds']);
		$this->assertSame('Item 1', $out[0]['name']);
	}

	public function testSerializeItemFallsBackToEmptyStoresWhenLookupThrows(): void {
		$this->itemStores->method('findStoreIdsForItem')
			->willThrowException(new \RuntimeException('relation "oc_pantry_item_stores" does not exist'));
		$this->logger->expects($this->once())->method('error');

		$out = $this->serializeItem($this->makeItem(7));

		$this->assertSame([], $out['storeIds']);
		$this->assertSame('Item 7', $out['name']);
	}
}
