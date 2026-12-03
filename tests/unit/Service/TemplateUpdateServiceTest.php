<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Db\Category;
use OCA\Pantry\Db\CategoryMapper;
use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\FieldDefinitionMapper;
use OCA\Pantry\Db\FieldOptionMapper;
use OCA\Pantry\Db\FieldValueMapper;
use OCA\Pantry\Db\ItemLabelMapper;
use OCA\Pantry\Db\ItemPriceMapper;
use OCA\Pantry\Db\ItemStoreMapper;
use OCA\Pantry\Db\LabelMapper;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\ScopedTaxonomyService;
use OCA\Pantry\Service\TemplateAttachmentService;
use OCA\Pantry\Service\TemplateUpdateService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TemplateUpdateServiceTest extends TestCase {
	private const TEMPLATE_ITEM_ID = 500;

	/** @var ChecklistService&MockObject */
	private ChecklistService $lists;
	/** @var TemplateAttachmentService&MockObject */
	private TemplateAttachmentService $attachments;
	/** @var ScopedTaxonomyService&MockObject */
	private ScopedTaxonomyService $taxonomy;
	private TemplateUpdateService $svc;

	private Checklist $template;
	private ChecklistItem $templateItem;

	/** @var array<int, list<int>> */
	private array $stores = [];
	/** @var array<int, list<array<string, mixed>>> */
	private array $fieldValues = [];
	/** @var list<array<string, mixed>> Patches written to the template entry. */
	private array $written = [];
	/** @var CategoryMapper&MockObject */
	private CategoryMapper $categoryMapper;
	/** @var list<Category> */
	private array $categories = [];

	protected function setUp(): void {
		$this->lists = $this->createMock(ChecklistService::class);
		$this->lists->method('updateItem')->willReturnCallback(function (int $id, array $patch): ChecklistItem {
			$this->assertSame(self::TEMPLATE_ITEM_ID, $id);
			$this->written[] = $patch;
			return $this->templateItem;
		});
		$this->attachments = $this->createMock(TemplateAttachmentService::class);
		$this->attachments->method('anyUpdatesItems')->willReturn(true);
		$this->template = new Checklist();
		$this->template->setId(10);
		$this->template->setHouseId(1);
		$this->template->setKind(Checklist::KIND_TEMPLATE);
		$this->template->setUpdateItems(true);
		$this->templateItem = $this->makeItem(self::TEMPLATE_ITEM_ID, 10);
		$this->attachments->method('updatingEntry')->willReturnCallback(
			fn (Checklist $list, string $name, callable $canEdit): ?array => $canEdit($this->template)
				? ['template' => $this->template, 'item' => $this->templateItem]
				: null,
		);
		$this->attachments->method('templateEntries')->willReturnCallback(
			fn (Checklist $list, string $name): array => [['template' => $this->template, 'item' => $this->templateItem, 'explicit' => true]],
		);
		$this->categoryMapper = $this->createMock(CategoryMapper::class);
		$this->categoryMapper->method('findByHouse')->willReturnCallback(fn (): array => $this->categories);

		$itemStores = $this->createMock(ItemStoreMapper::class);
		$itemStores->method('findStoreIdsForItem')->willReturnCallback(fn (int $id): array => $this->stores[$id] ?? []);
		$itemLabels = $this->createMock(ItemLabelMapper::class);
		$itemLabels->method('findLabelIdsForItem')->willReturn([]);
		$itemPrices = $this->createMock(ItemPriceMapper::class);
		$itemPrices->method('findForItem')->willReturn([]);
		$fieldValues = $this->createMock(FieldValueMapper::class);
		$fieldValues->method('findForItem')->willReturnCallback(fn (int $id): array => $this->fieldValues[$id] ?? []);
		$this->taxonomy = $this->createMock(ScopedTaxonomyService::class);
		$this->taxonomy->method('categoryIdFor')->willReturnArgument(0);
		$this->taxonomy->method('labelIdsFor')->willReturnArgument(0);
		$this->taxonomy->method('fieldValuesFor')->willReturnArgument(0);

		$this->svc = new TemplateUpdateService(
			$this->lists,
			$this->attachments,
			$itemStores,
			$itemLabels,
			$itemPrices,
			$fieldValues,
			$this->taxonomy,
			...$this->namingMappers(),
		);
	}

	/**
	 * @return array{0: CategoryMapper, 1: LabelMapper, 2: FieldDefinitionMapper, 3: FieldOptionMapper}
	 */
	private function namingMappers(): array {
		return [
			$this->categoryMapper,
			$this->createMock(LabelMapper::class),
			$this->createMock(FieldDefinitionMapper::class),
			$this->createMock(FieldOptionMapper::class),
		];
	}

	private function category(int $id, string $name, ?int $listId): Category {
		$category = new Category();
		$category->setId($id);
		$category->setHouseId(1);
		$category->setListId($listId);
		$category->setName($name);
		return $category;
	}

	private function makeList(int $id, string $kind = Checklist::KIND_CHECKLIST): Checklist {
		$list = new Checklist();
		$list->setId($id);
		$list->setHouseId(1);
		$list->setKind($kind);
		return $list;
	}

	private function makeItem(int $id, int $listId, array $o = []): ChecklistItem {
		$item = new ChecklistItem();
		$item->setId($id);
		$item->setListId($listId);
		$item->setName($o['name'] ?? 'Milk');
		$item->setQuantity($o['quantity'] ?? null);
		$item->setDescription($o['description'] ?? null);
		$item->setCategoryId($o['categoryId'] ?? null);
		$item->setStockMode($o['stockMode'] ?? null);
		$item->setTarget($o['target'] ?? null);
		$item->setUpdatedAt($o['updatedAt'] ?? 0);
		$item->setImageFileId($o['imageFileId'] ?? null);
		$item->setImageUploadedBy($o['imageUploadedBy'] ?? null);
		return $item;
	}

	private static function anyone(): callable {
		return static fn (Checklist $t): bool => true;
	}

	private static function noImages(): callable {
		return static fn (int $fileId, string $owner): ?int => null;
	}

	/**
	 * Edit `$before` into `$after` on `$list` and return what reached the template.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function edit(Checklist $list, ChecklistItem $before, ChecklistItem $after, ?callable $canEdit = null): array {
		$snapshot = $this->svc->before($list, $before);
		$this->assertNotNull($snapshot);
		$this->svc->afterUpdate($list, $before, $snapshot, $after, 'alice', $canEdit ?? self::anyone(), self::noImages());
		return $this->written;
	}

	public function testTheIssueTableFromHomeAndOffice(): void {
		$home = $this->makeList(1);
		$office = $this->makeList(2);

		$this->svc->afterCreate($home, $this->makeItem(101, 1, ['quantity' => '2']), 'alice', self::anyone(), self::noImages());
		$this->svc->afterCreate($office, $this->makeItem(201, 2, ['quantity' => '10']), 'alice', self::anyone(), self::noImages());
		$this->edit($home, $this->makeItem(101, 1, ['quantity' => '2']), $this->makeItem(101, 1, ['quantity' => '4']));

		$this->assertSame([['quantity' => '2'], ['quantity' => '10'], ['quantity' => '4']], $this->written);
	}

	public function testAnEditCarriesOnlyTheFieldsThatChanged(): void {
		$list = $this->makeList(1);
		$this->stores[101] = [3];

		$written = $this->edit(
			$list,
			$this->makeItem(101, 1, ['quantity' => '2', 'description' => 'Oat']),
			$this->makeItem(101, 1, ['quantity' => '2', 'description' => 'Oat, unsweetened']),
		);

		$this->assertSame([['description' => 'Oat, unsweetened']], $written);
	}

	public function testAFieldLeftOutNeverReachesTheTemplate(): void {
		$this->template->setUpdateSkipFields('["quantity"]');

		$written = $this->edit(
			$this->makeList(1),
			$this->makeItem(101, 1, ['quantity' => '2', 'description' => 'Oat']),
			$this->makeItem(101, 1, ['quantity' => '4', 'description' => 'Soy']),
		);

		$this->assertSame([['description' => 'Soy']], $written);
	}

	public function testAClearedValueLeavesTheTemplatesValue(): void {
		$written = $this->edit(
			$this->makeList(1),
			$this->makeItem(101, 1, ['quantity' => '2', 'description' => 'Oat']),
			$this->makeItem(101, 1, ['quantity' => '', 'description' => null]),
		);

		$this->assertSame([], $written);
	}

	public function testAMemberWhoCannotEditTheTemplateLeavesItAlone(): void {
		$written = $this->edit(
			$this->makeList(1),
			$this->makeItem(101, 1, ['quantity' => '2']),
			$this->makeItem(101, 1, ['quantity' => '4']),
			static fn (Checklist $t): bool => false,
		);

		$this->assertSame([], $written);
	}

	public function testARenameReachesNoTemplate(): void {
		$written = $this->edit(
			$this->makeList(1),
			$this->makeItem(101, 1, ['quantity' => '2']),
			$this->makeItem(101, 1, ['name' => 'Oat milk', 'quantity' => '4']),
		);

		$this->assertSame([], $written);
	}

	public function testNothingIsReadWhenNoTemplateKeepsItemsUpToDate(): void {
		$attachments = $this->createMock(TemplateAttachmentService::class);
		$attachments->method('anyUpdatesItems')->willReturn(false);
		$attachments->expects($this->never())->method('updatingEntry');
		$svc = new TemplateUpdateService(
			$this->lists,
			$attachments,
			$this->createMock(ItemStoreMapper::class),
			$this->createMock(ItemLabelMapper::class),
			$this->createMock(ItemPriceMapper::class),
			$this->createMock(FieldValueMapper::class),
			$this->taxonomy,
			...$this->namingMappers(),
		);

		$this->assertNull($svc->before($this->makeList(1), $this->makeItem(101, 1)));
		$svc->afterCreate($this->makeList(1), $this->makeItem(101, 1, ['quantity' => '2']), 'alice', self::anyone(), self::noImages());
	}

	public function testAnInventoryKeepsItsOnHandAmountButCarriesItsStockSettings(): void {
		$inventory = $this->makeList(3, Checklist::KIND_INVENTORY);

		$written = $this->edit(
			$inventory,
			$this->makeItem(301, 3, ['quantity' => '2', 'stockMode' => 'count', 'target' => '4']),
			$this->makeItem(301, 3, ['quantity' => '1', 'stockMode' => 'count', 'target' => '6']),
		);

		$this->assertSame([['target' => '6']], $written);
	}

	public function testANewItemCarriesWhatWasFilledIn(): void {
		$this->stores[101] = [3, 2];

		$this->svc->afterCreate(
			$this->makeList(1),
			$this->makeItem(101, 1, ['quantity' => '2', 'categoryId' => 7]),
			'alice',
			self::anyone(),
			self::noImages(),
		);

		$this->assertSame([['categoryId' => 7, 'storeIds' => [2, 3], 'quantity' => '2']], $this->written);
	}

	public function testAnImageIsSetOnlyOnAnEntryWithoutOne(): void {
		$copies = [];
		$duplicate = function (int $fileId, string $owner) use (&$copies): ?int {
			$copies[] = [$fileId, $owner];
			return 99;
		};
		$item = $this->makeItem(101, 1, ['imageFileId' => 40, 'imageUploadedBy' => 'bob']);

		$this->svc->afterCreate($this->makeList(1), $item, 'alice', self::anyone(), $duplicate);
		$this->templateItem->setImageFileId(99);
		$this->svc->afterCreate($this->makeList(1), $item, 'alice', self::anyone(), $duplicate);

		$this->assertSame([[40, 'bob']], $copies);
		$this->assertSame([['imageFileId' => 99, 'imageUploadedBy' => 'alice']], $this->written);
	}

	public function testCustomFieldsMergeIntoTheTemplatesOwnValues(): void {
		$value = static fn (int $fieldId, ?string $text): array => [
			'fieldId' => $fieldId, 'valueText' => $text, 'valueNumber' => null, 'valueBool' => false,
			'valueDate' => null, 'valueOptionId' => null, 'offsetDays' => null,
			'notifyOverride' => false, 'notifyEnabled' => false, 'notifyLeadDays' => null,
		];
		$this->fieldValues[self::TEMPLATE_ITEM_ID] = [$value(1, 'Aisle 4'), $value(2, 'Fridge')];
		$this->fieldValues[101] = [$value(1, 'Aisle 4'), $value(2, 'Fridge')];
		$before = $this->svc->before($this->makeList(1), $this->makeItem(101, 1));
		$this->assertNotNull($before);
		// Field 1 changes, field 2 is cleared: only field 1 reaches the template.
		$this->fieldValues[101] = [$value(1, 'Aisle 6'), $value(2, '')];

		$this->svc->afterUpdate($this->makeList(1), $this->makeItem(101, 1), $before, $this->makeItem(101, 1), 'alice', self::anyone(), self::noImages());

		$this->assertSame([['customFields' => [$value(1, 'Aisle 6'), $value(2, 'Fridge')]]], $this->written);
	}

	public function testThePreviewListsTheFieldsThatDiffer(): void {
		$this->templateItem->setQuantity('10');
		$this->templateItem->setDescription('Oat');

		$rows = $this->svc->preview($this->makeList(1), $this->makeItem(101, 1, ['quantity' => '4', 'description' => 'Oat']), self::anyone());

		$this->assertCount(1, $rows);
		$this->assertSame($this->template, $rows[0]['template']);
		$this->assertSame($this->templateItem, $rows[0]['item']);
		$this->assertSame(['quantity'], $rows[0]['fields']);
	}

	public function testThePreviewComparesCategoriesByName(): void {
		$this->categories = [$this->category(7, 'Dairy', 1), $this->category(8, 'dairy', 10)];
		$this->templateItem->setCategoryId(8);

		$rows = $this->svc->preview($this->makeList(1), $this->makeItem(101, 1, ['categoryId' => 7]), self::anyone());

		$this->assertSame([], $rows[0]['fields']);
	}

	public function testThePreviewLeavesOutTemplatesTheCallerCannotEdit(): void {
		$this->assertSame([], $this->svc->preview($this->makeList(1), $this->makeItem(101, 1), static fn (Checklist $t): bool => false));
	}

	public function testThePreviewNeverOffersAnInventorysAmountOnHand(): void {
		$this->templateItem->setQuantity('10');
		$this->templateItem->setTarget('4');

		$rows = $this->svc->preview(
			$this->makeList(3, Checklist::KIND_INVENTORY),
			$this->makeItem(301, 3, ['quantity' => '1', 'target' => '6']),
			self::anyone(),
		);

		$this->assertSame(['stock'], $rows[0]['fields']);
	}

	public function testUpdatingByHandWritesOnlyTheChosenFields(): void {
		$item = $this->makeItem(101, 1, ['quantity' => '4', 'description' => 'Oat']);

		$this->svc->updateFrom($this->makeList(1), $item, 10, ['description'], 'alice', self::anyone(), self::noImages());

		$this->assertSame([['description' => 'Oat']], $this->written);
	}

	public function testUpdatingByHandClearsAndWorksWithUpdatesOff(): void {
		$this->template->setUpdateItems(false);
		$this->template->setUpdateSkipFields('["quantity"]');

		$this->svc->updateFrom($this->makeList(1), $this->makeItem(101, 1), 10, ['quantity', 'category'], 'alice', self::anyone(), self::noImages());

		$this->assertSame([['quantity' => null, 'categoryId' => null]], $this->written);
	}

	public function testUpdatingByHandReplacesAnImage(): void {
		$this->templateItem->setImageFileId(55);
		$item = $this->makeItem(101, 1, ['imageFileId' => 40, 'imageUploadedBy' => 'bob']);

		$this->svc->updateFrom($this->makeList(1), $item, 10, ['image'], 'alice', self::anyone(), static fn (int $f, string $o): ?int => 99);

		$this->assertSame([['imageFileId' => 99, 'imageUploadedBy' => 'alice']], $this->written);
	}

	public function testUpdatingByHandNeedsEditRights(): void {
		$this->expectException(ForbiddenException::class);
		$this->svc->updateFrom($this->makeList(1), $this->makeItem(101, 1), 10, ['quantity'], 'alice', static fn (Checklist $t): bool => false, self::noImages());
	}

	public function testUpdatingByHandNeedsATemplateWithTheName(): void {
		$this->expectException(NotFoundException::class);
		$this->svc->updateFrom($this->makeList(1), $this->makeItem(101, 1), 99, ['quantity'], 'alice', self::anyone(), self::noImages());
	}

	public function testUpdatingAnInventorysAmountByHandIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->updateFrom($this->makeList(3, Checklist::KIND_INVENTORY), $this->makeItem(301, 3), 10, ['quantity'], 'alice', self::anyone(), self::noImages());
	}
}
