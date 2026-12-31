<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\ListTemplateMapper;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Service\TemplateAttachmentService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TemplateAttachmentServiceTest extends TestCase {
	/** @var ChecklistMapper&MockObject */
	private ChecklistMapper $listMapper;
	/** @var ChecklistItemMapper&MockObject */
	private ChecklistItemMapper $itemMapper;
	/** @var ListTemplateMapper&MockObject */
	private ListTemplateMapper $attachments;
	private TemplateAttachmentService $svc;

	/** @var array<string, list<Checklist>> Active lists in house 1, by kind. */
	private array $active = [];

	protected function setUp(): void {
		$this->listMapper = $this->createMock(ChecklistMapper::class);
		$this->itemMapper = $this->createMock(ChecklistItemMapper::class);
		$this->attachments = $this->createMock(ListTemplateMapper::class);
		$this->listMapper->method('findByHouse')->willReturnCallback(
			fn (int $houseId, string $sort, ?string $kind): array => $this->active[$kind] ?? [],
		);
		$this->svc = new TemplateAttachmentService($this->listMapper, $this->itemMapper, $this->attachments);
	}

	private function makeList(int $id, string $kind, string $name = 'List', bool $everyList = false, bool $learnItems = false): Checklist {
		$list = new Checklist();
		$list->setId($id);
		$list->setHouseId(1);
		$list->setKind($kind);
		$list->setName($name);
		$list->setEveryList($everyList);
		$list->setLearnItems($learnItems);
		$this->active[$kind][] = $list;
		return $list;
	}

	private function makeItem(int $id, int $listId, string $name, int $updatedAt = 0): ChecklistItem {
		$item = new ChecklistItem();
		$item->setId($id);
		$item->setListId($listId);
		$item->setName($name);
		$item->setUpdatedAt($updatedAt);
		return $item;
	}

	private static function anyone(): callable {
		return static fn (int $id): bool => true;
	}

	public function testForListNamesExplicitAndEveryListTemplates(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->makeList(11, Checklist::KIND_TEMPLATE, everyList: true);
		// 12 is an attachment to a template that is archived or trashed.
		$this->attachments->method('findTemplateIdsForList')->with(1)->willReturn([10, 12]);

		$this->assertSame(
			['templateIds' => [10], 'everyListTemplateIds' => [11]],
			$this->svc->forList($list),
		);
	}

	public function testTemplatesNeverAttachToTemplates(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE);

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->forList($template);
	}

	public function testSetForListRejectsAListThatIsNotATemplate(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(2, Checklist::KIND_INVENTORY);
		$this->attachments->expects($this->never())->method('setTemplatesForList');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->setForList($list, [2], self::anyone());
	}

	public function testSetForListRefusesATemplateTheCallerCannotAccess(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->attachments->expects($this->never())->method('setTemplatesForList');

		$this->expectException(ForbiddenException::class);
		$this->svc->setForList($list, [10], static fn (int $id): bool => false);
	}

	public function testSetForListKeepsAttachmentsTheCallerCannotSee(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->makeList(11, Checklist::KIND_TEMPLATE);
		$this->makeList(13, Checklist::KIND_TEMPLATE);
		// 11 is out of the caller's reach, 12 is archived; 13 is being detached.
		$this->attachments->method('findTemplateIdsForList')->willReturn([11, 12, 13]);
		$this->attachments->expects($this->once())->method('setTemplatesForList')->with(1, 1, [11, 12, 10]);

		$this->svc->setForList($list, [10], static fn (int $id): bool => $id !== 11);
	}

	public function testSetForTemplateReplacesListsAndTheEveryListSwitch(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(2, Checklist::KIND_INVENTORY);
		$this->makeList(3, Checklist::KIND_CHECKLIST);
		$this->attachments->method('findListIdsForTemplate')->willReturn([3]);
		$this->attachments->expects($this->once())->method('setListsForTemplate')->with(1, 10, [3, 1, 2]);
		$this->listMapper->expects($this->once())->method('update')->with($template);

		$this->svc->setForTemplate($template, true, [1, 2], static fn (int $id): bool => $id !== 3);

		$this->assertTrue($template->isEveryList());
	}

	public function testSetForTemplateRejectsATemplateAsAList(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->makeList(11, Checklist::KIND_TEMPLATE);
		$this->attachments->expects($this->never())->method('setListsForTemplate');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->setForTemplate($template, false, [11], self::anyone());
	}

	public function testOnlyATemplateHasAnEveryListSwitch(): void {
		$list = new Checklist();
		$list->setKind(Checklist::KIND_CHECKLIST);
		$list->setEveryList(true);

		$this->assertFalse($list->isEveryList());
	}

	public function testSuggestionsComeFromAttachedAndEveryListTemplates(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Weekly');
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Staples', everyList: true);
		$this->makeList(12, Checklist::KIND_TEMPLATE, 'Not attached');
		$this->attachments->method('findTemplateIdsForList')->willReturn([10]);
		$this->itemMapper->method('findByList')->willReturnCallback(fn (int $id): array => match ($id) {
			10 => [$this->makeItem(100, 10, 'Bread')],
			11 => [$this->makeItem(110, 11, 'Rice')],
			12 => [$this->makeItem(120, 12, 'Caviar')],
		});

		$rows = $this->svc->suggestions($list, self::anyone());

		$this->assertSame(['Bread', 'Rice'], array_map(static fn (array $r): string => $r['item']->getName(), $rows));
		$this->assertSame([['id' => 11, 'name' => 'Staples']], $rows[1]['templates']);
	}

	public function testSuggestionsSkipTemplatesTheCallerCannotAccess(): void {
		$list = $this->makeList(1, Checklist::KIND_INVENTORY);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Private', everyList: true);
		$this->itemMapper->expects($this->never())->method('findByList');

		$this->assertSame([], $this->svc->suggestions($list, static fn (int $id): bool => false));
	}

	public function testSuggestionsCollapseOneNameIntoTheLatestCopy(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Weekly');
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Party');
		$this->attachments->method('findTemplateIdsForList')->willReturn([10, 11]);
		$newer = $this->makeItem(110, 11, ' oat  MILK ', 200);
		$this->itemMapper->method('findByList')->willReturnCallback(fn (int $id): array => match ($id) {
			10 => [$this->makeItem(100, 10, 'Oat milk', 100)],
			11 => [$newer],
		});

		$rows = $this->svc->suggestions($list, self::anyone());

		$this->assertCount(1, $rows);
		$this->assertSame($newer, $rows[0]['item']);
		$this->assertSame([['id' => 10, 'name' => 'Weekly'], ['id' => 11, 'name' => 'Party']], $rows[0]['templates']);
	}

	public function testSuggestionsPreferAnExplicitTemplateOverAnEveryListOne(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Weekly');
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Staples', everyList: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([10]);
		$explicitCopy = $this->makeItem(100, 10, 'Milk', 100);
		$this->itemMapper->method('findByList')->willReturnCallback(fn (int $id): array => match ($id) {
			10 => [$explicitCopy],
			11 => [$this->makeItem(110, 11, 'milk', 200)],
		});

		$rows = $this->svc->suggestions($list, self::anyone());

		$this->assertSame($explicitCopy, $rows[0]['item']);
		$this->assertSame(['item', 'templates'], array_keys($rows[0]));
	}

	public function testForTemplateReportsTheLearnItemsSwitch(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE, learnItems: true);
		$this->attachments->method('findListIdsForTemplate')->willReturn([]);

		$this->assertSame(
			['everyList' => false, 'listIds' => [], 'learnItems' => true, 'updateItems' => false, 'updateSkipFields' => []],
			$this->svc->forTemplate($template),
		);
	}

	public function testSetForTemplateStoresUpdatesAndTheFieldsLeftOut(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->attachments->method('findListIdsForTemplate')->willReturn([]);

		$this->svc->setForTemplate($template, false, [], self::anyone(), null, true, ['stores', 'image', 'stores']);

		$this->assertSame(
			['everyList' => false, 'listIds' => [], 'learnItems' => true, 'updateItems' => true, 'updateSkipFields' => ['image', 'stores']],
			$this->svc->forTemplate($template),
		);
	}

	public function testTurningLearningOffTurnsUpdatesOff(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->attachments->method('findListIdsForTemplate')->willReturn([]);
		$this->svc->setForTemplate($template, false, [], self::anyone(), null, true);

		$this->svc->setForTemplate($template, false, [], self::anyone(), false);

		$this->assertFalse($template->learnsItems());
		$this->assertFalse($template->updatesItems());
	}

	public function testSetForTemplateRejectsAnUnknownField(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->attachments->expects($this->never())->method('setListsForTemplate');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->setForTemplate($template, false, [], self::anyone(), null, true, ['name']);
	}

	public function testDuplicateCarriesUpdatesAndTheFieldsLeftOut(): void {
		$source = $this->makeList(10, Checklist::KIND_TEMPLATE);
		$source->setUpdateItems(true);
		$source->setUpdateSkipFields('["image"]');
		$copy = $this->makeList(11, Checklist::KIND_TEMPLATE);
		$this->attachments->method('findListIdsForTemplate')->willReturn([]);

		$this->svc->copyAttachments($source, $copy);

		$this->assertTrue($copy->updatesItems());
		$this->assertSame(['image'], $copy->updateSkipFieldList());
	}

	private function updatingTemplate(int $id, string $name, bool $everyList = false): Checklist {
		$template = $this->makeList($id, Checklist::KIND_TEMPLATE, $name, everyList: $everyList, learnItems: true);
		$template->setUpdateItems(true);
		return $template;
	}

	public function testUpdatingEntryPrefersAnExplicitTemplateThenTheLatestEdit(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->updatingTemplate(10, 'Weekly');
		$this->updatingTemplate(11, 'Party');
		$this->updatingTemplate(12, 'Staples', everyList: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([10, 11]);
		$newer = $this->makeItem(110, 11, 'milk', 200);
		$this->itemMapper->method('findByList')->willReturnCallback(fn (int $id): array => match ($id) {
			10 => [$this->makeItem(100, 10, 'Milk', 100)],
			11 => [$newer],
			12 => [$this->makeItem(120, 12, 'Milk', 900)],
		});

		$entry = $this->svc->updatingEntry($list, ' MILK ', static fn (Checklist $t): bool => true);

		$this->assertSame($newer, $entry['item'] ?? null);
		$this->assertSame(11, $entry['template']->getId());
	}

	public function testUpdatingEntrySkipsTemplatesThatDoNotUpdateOrTheCallerCannotEdit(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Learns only', everyList: true, learnItems: true);
		$this->updatingTemplate(11, 'Read only', everyList: true);
		$this->itemMapper->method('findByList')->willReturn([$this->makeItem(100, 10, 'Milk')]);

		$this->assertNull($this->svc->updatingEntry($list, 'Milk', static fn (Checklist $t): bool => $t->getId() !== 11));
	}

	public function testTemplateEntriesListEveryAttachedTemplateWithTheNameWhateverItsSettings(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Weekly');
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Staples', everyList: true);
		$this->makeList(12, Checklist::KIND_TEMPLATE, 'Not attached');
		$this->attachments->method('findTemplateIdsForList')->willReturn([10]);
		$latest = $this->makeItem(101, 10, 'milk', 300);
		$this->itemMapper->method('findByList')->willReturnCallback(fn (int $id): array => match ($id) {
			10 => [$this->makeItem(100, 10, 'Milk', 100), $latest],
			11 => [$this->makeItem(110, 11, 'MILK')],
			12 => [$this->makeItem(120, 12, 'Milk')],
		});

		$entries = $this->svc->templateEntries($list, 'Milk');

		$this->assertSame([10, 11], array_map(static fn (array $e): int => $e['template']->getId(), $entries));
		$this->assertSame($latest, $entries[0]['item']);
		$this->assertSame([true, false], array_column($entries, 'explicit'));
	}

	public function testUpdatingEntryFindsNothingForANameNoTemplateHas(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->updatingTemplate(10, 'Weekly', everyList: true);
		$this->itemMapper->method('findByList')->willReturn([$this->makeItem(100, 10, 'Bread')]);

		$this->assertNull($this->svc->updatingEntry($list, 'Milk', static fn (Checklist $t): bool => true));
	}

	public function testSetForTemplateTurnsLearningOnAndLeavesItWhenOmitted(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE);
		$this->attachments->method('findListIdsForTemplate')->willReturn([]);
		$this->listMapper->expects($this->once())->method('update')->with($template);

		$this->svc->setForTemplate($template, false, [], self::anyone(), true);
		$this->svc->setForTemplate($template, false, [], self::anyone());

		$this->assertTrue($template->learnsItems());
	}

	public function testOnlyATemplateLearnsItems(): void {
		$list = new Checklist();
		$list->setKind(Checklist::KIND_CHECKLIST);
		$list->setLearnItems(true);

		$this->assertFalse($list->learnsItems());
	}

	public function testANewItemIsLearnedByTheAttachedLearningTemplate(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Weekly');
		$learner = $this->makeList(11, Checklist::KIND_TEMPLATE, 'Staples', learnItems: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([10, 11]);
		$this->itemMapper->method('findByList')->willReturn([$this->makeItem(100, 10, 'Bread')]);

		$this->assertSame($learner, $this->svc->learningTemplate($list, 'Milk', self::anyone()));
	}

	public function testAHouseTemplateNeverLearnsFromAPrivateList(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$list->setOwnerUid('alice');
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Staples', everyList: true, learnItems: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([]);
		$this->itemMapper->method('findByList')->willReturn([]);

		$this->assertNull($this->svc->learningTemplate($list, 'Milk', self::anyone()));
		$this->assertSame([], $this->svc->templateEntries($list, 'Milk'));
	}

	public function testAPrivateTemplateServesOnlyListsPrivateToTheSamePerson(): void {
		$house = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$mine = $this->makeList(2, Checklist::KIND_CHECKLIST);
		$mine->setOwnerUid('alice');
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Mine', everyList: true)->setOwnerUid('alice');
		$this->attachments->method('findTemplateIdsForList')->willReturn([]);

		$this->assertSame(['templateIds' => [], 'everyListTemplateIds' => []], $this->svc->forList($house));
		$this->assertSame(['templateIds' => [], 'everyListTemplateIds' => [11]], $this->svc->forList($mine));
	}

	public function testAPrivateTemplateCannotBeAttachedToAHouseList(): void {
		$house = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Mine')->setOwnerUid('alice');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->setForList($house, [11], self::anyone());
	}

	public function testANameAnyAttachedTemplateHasIsNotLearned(): void {
		$list = $this->makeList(1, Checklist::KIND_INVENTORY);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Hand-tuned', everyList: true);
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Learner', learnItems: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([11]);
		$this->itemMapper->method('findByList')->willReturnCallback(fn (int $id): array => match ($id) {
			10 => [$this->makeItem(100, 10, 'Oat milk')],
			11 => [],
		});

		$this->assertNull($this->svc->learningTemplate($list, ' oat  MILK ', self::anyone()));
	}

	public function testAnExplicitLearningTemplateBeatsAnEveryListOne(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Everywhere', everyList: true, learnItems: true);
		$explicit = $this->makeList(11, Checklist::KIND_TEMPLATE, 'Weekly', learnItems: true);
		$this->makeList(12, Checklist::KIND_TEMPLATE, 'Party', learnItems: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([12, 11]);
		$this->itemMapper->method('findByList')->willReturn([]);

		// 11 and 12 are both explicit; 11 comes first in the house's template order.
		$this->assertSame($explicit, $this->svc->learningTemplate($list, 'Milk', self::anyone()));
	}

	public function testAnEveryListLearningTemplateLearnsWhenNoExplicitOneDoes(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$everywhere = $this->makeList(10, Checklist::KIND_TEMPLATE, 'Everywhere', everyList: true, learnItems: true);
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Weekly');
		$this->attachments->method('findTemplateIdsForList')->willReturn([11]);
		$this->itemMapper->method('findByList')->willReturn([]);

		$this->assertSame($everywhere, $this->svc->learningTemplate($list, 'Milk', self::anyone()));
	}

	public function testNothingLearnsWithoutALearningTemplate(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Weekly', everyList: true);
		$this->makeList(11, Checklist::KIND_TEMPLATE, 'Not attached', learnItems: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([]);
		$this->itemMapper->expects($this->never())->method('findByList');

		$this->assertNull($this->svc->learningTemplate($list, 'Milk', self::anyone()));
	}

	public function testALearningTemplateTheCallerCannotAccessLearnsNothing(): void {
		$list = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$this->makeList(10, Checklist::KIND_TEMPLATE, 'Private', learnItems: true);
		$this->attachments->method('findTemplateIdsForList')->willReturn([10]);

		$this->assertNull($this->svc->learningTemplate($list, 'Milk', static fn (int $id): bool => false));
	}

	public function testAnItemOnATemplateIsNotLearned(): void {
		$template = $this->makeList(10, Checklist::KIND_TEMPLATE, learnItems: true, everyList: true);

		$this->assertNull($this->svc->learningTemplate($template, 'Milk', self::anyone()));
	}

	public function testDuplicatingAListKeepsItsTemplates(): void {
		$source = $this->makeList(1, Checklist::KIND_CHECKLIST);
		$copy = $this->makeList(2, Checklist::KIND_INVENTORY);
		$this->attachments->method('findTemplateIdsForList')->with(1)->willReturn([10, 11]);
		$this->attachments->expects($this->once())->method('setTemplatesForList')->with(1, 2, [10, 11]);

		$this->svc->copyAttachments($source, $copy);
	}

	public function testDuplicatingATemplateKeepsItsListsAndSwitches(): void {
		$source = $this->makeList(10, Checklist::KIND_TEMPLATE, everyList: true, learnItems: true);
		$copy = $this->makeList(20, Checklist::KIND_TEMPLATE);
		$this->attachments->method('findListIdsForTemplate')->with(10)->willReturn([1]);
		$this->attachments->expects($this->once())->method('setListsForTemplate')->with(1, 20, [1]);

		$this->svc->copyAttachments($source, $copy);

		$this->assertTrue($copy->isEveryList());
		$this->assertTrue($copy->learnsItems());
	}

	public function testDuplicatingIntoOrOutOfATemplateDropsAttachments(): void {
		$this->attachments->expects($this->never())->method('setTemplatesForList');
		$this->attachments->expects($this->never())->method('setListsForTemplate');

		$this->svc->copyAttachments($this->makeList(1, Checklist::KIND_CHECKLIST), $this->makeList(20, Checklist::KIND_TEMPLATE));
		$this->svc->copyAttachments($this->makeList(10, Checklist::KIND_TEMPLATE), $this->makeList(2, Checklist::KIND_INVENTORY));
	}
}
