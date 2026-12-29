<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\ItemPriceMapper;
use OCA\Pantry\Db\ItemStoreMapper;
use OCA\Pantry\Db\ShoppingSession;
use OCA\Pantry\Db\ShoppingSessionItem;
use OCA\Pantry\Db\ShoppingSessionItemMapper;
use OCA\Pantry\Db\ShoppingSessionListMapper;
use OCA\Pantry\Db\ShoppingSessionMapper;
use OCA\Pantry\Db\ShoppingSessionMember;
use OCA\Pantry\Db\ShoppingSessionMemberMapper;
use OCA\Pantry\Db\ShoppingSessionSkip;
use OCA\Pantry\Db\ShoppingSessionSkipMapper;
use OCA\Pantry\Db\ShoppingSessionStore;
use OCA\Pantry\Db\ShoppingSessionStoreMapper;
use OCA\Pantry\Db\Store;
use OCA\Pantry\Db\StoreMapper;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Exception\ShoppingSessionConflictException;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\RestockService;
use OCA\Pantry\Service\ShoppingSessionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ShoppingSessionServiceTest extends TestCase {
	private const TEMPLATE_LIST_ID = 99;
	private const PRIVATE_LIST_ID = 98;
	private const DISPLAY_NAMES = ['alice' => 'Alice Ångström', 'bob' => 'Bob'];

	/** @var ShoppingSessionMapper&MockObject */
	private ShoppingSessionMapper $sessions;
	/** @var ShoppingSessionListMapper&MockObject */
	private ShoppingSessionListMapper $sessionLists;
	/** @var ShoppingSessionStoreMapper&MockObject */
	private ShoppingSessionStoreMapper $sessionStores;
	/** @var ShoppingSessionItemMapper&MockObject */
	private ShoppingSessionItemMapper $sessionItems;
	/** @var ShoppingSessionSkipMapper&MockObject */
	private ShoppingSessionSkipMapper $sessionSkips;
	/** @var ShoppingSessionMemberMapper&MockObject */
	private ShoppingSessionMemberMapper $sessionMembers;
	/** @var ChecklistItemMapper&MockObject */
	private ChecklistItemMapper $items;
	/** @var ItemStoreMapper&MockObject */
	private ItemStoreMapper $itemStores;
	/** @var ItemPriceMapper&MockObject */
	private ItemPriceMapper $itemPrices;
	/** @var ChecklistService&MockObject */
	private ChecklistService $checklists;
	/** @var StoreMapper&MockObject */
	private StoreMapper $storeMapper;
	/** @var RestockService&MockObject */
	private RestockService $restock;
	/** @var IUserManager&MockObject */
	private IUserManager $userManager;
	private ShoppingSessionService $svc;

	/**
	 * Item prices keyed by item id, returned by the price mapper's findForItems.
	 * makeItem() populates this so live-trip estimates resolve real prices.
	 *
	 * @var array<int, list<array{storeId: ?int, priceType: ?string, priceMin: ?float, priceMax: ?float, priceCurrency: ?string}>>
	 */
	private array $priceRegistry = [];

	protected function setUp(): void {
		$this->sessions = $this->createMock(ShoppingSessionMapper::class);
		$this->sessionLists = $this->createMock(ShoppingSessionListMapper::class);
		$this->sessionStores = $this->createMock(ShoppingSessionStoreMapper::class);
		$this->sessionItems = $this->createMock(ShoppingSessionItemMapper::class);
		$this->sessionSkips = $this->createMock(ShoppingSessionSkipMapper::class);
		$this->sessionMembers = $this->createMock(ShoppingSessionMemberMapper::class);
		$this->items = $this->createMock(ChecklistItemMapper::class);
		$this->itemStores = $this->createMock(ItemStoreMapper::class);
		$this->itemPrices = $this->createMock(ItemPriceMapper::class);
		$this->priceRegistry = [];
		$this->itemPrices->method('findForItems')->willReturnCallback(
			fn (array $ids): array => array_intersect_key(
				$this->priceRegistry,
				array_flip(array_map('intval', $ids)),
			),
		);
		$this->checklists = $this->createMock(ChecklistService::class);
		$this->checklists->method('getList')->willReturnCallback(function (int $id): Checklist {
			$list = new Checklist();
			$list->setHouseId(1);
			$list->setKind($id === self::TEMPLATE_LIST_ID ? Checklist::KIND_TEMPLATE : Checklist::KIND_CHECKLIST);
			$list->setOwnerUid($id === self::PRIVATE_LIST_ID ? 'alice' : null);
			return $list;
		});
		$this->storeMapper = $this->createMock(StoreMapper::class);
		$this->restock = $this->createMock(RestockService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userManager->method('getDisplayName')->willReturnCallback(
			fn (string $uid): ?string => self::DISPLAY_NAMES[$uid] ?? null,
		);
		$this->svc = new ShoppingSessionService(
			$this->sessions,
			$this->sessionLists,
			$this->sessionStores,
			$this->sessionItems,
			$this->sessionSkips,
			$this->sessionMembers,
			$this->items,
			$this->itemStores,
			$this->itemPrices,
			$this->checklists,
			$this->storeMapper,
			$this->restock,
			$this->userManager,
		);
	}

	private function makeItem(array $o = []): ChecklistItem {
		$i = new ChecklistItem();
		$i->setListId($o['listId'] ?? 1);
		$i->setName($o['name'] ?? 'Milk');
		$i->setDone($o['done'] ?? false);
		$i->setQuantity($o['quantity'] ?? null);
		if (isset($o['id'])) {
			$ref = new \ReflectionProperty($i, 'id');
			$ref->setValue($i, $o['id']);
		}
		// Prices now live in a related table; expose the item's price as a single
		// store-less price and register it so the price-mapper mock returns it.
		if (($o['priceType'] ?? null) !== null) {
			$price = [
				'storeId' => $o['priceStoreId'] ?? null,
				'priceType' => $o['priceType'],
				'priceMin' => $o['priceMin'] ?? null,
				'priceMax' => $o['priceMax'] ?? null,
				'priceCurrency' => $o['priceCurrency'] ?? null,
			];
			$i->setResolvedPrices([$price]);
			if (isset($o['id'])) {
				$this->priceRegistry[(int)$o['id']] = [$price];
			}
		}
		return $i;
	}

	private function makeLog(int $itemId, ?int $storeId, array $snap = []): ShoppingSessionItem {
		$l = new ShoppingSessionItem();
		$l->setItemId($itemId);
		$l->setStoreId($storeId);
		$l->setCheckedAt(1000);
		if ($snap !== []) {
			$l->setItemName($snap['name'] ?? 'Item');
			$l->setQuantity($snap['quantity'] ?? null);
			$l->setPriceType($snap['priceType'] ?? null);
			$l->setPriceMin($snap['priceMin'] ?? null);
			$l->setPriceMax($snap['priceMax'] ?? null);
			$l->setPriceCurrency($snap['priceCurrency'] ?? null);
		}
		return $l;
	}

	private function makeSession(array $overrides = []): ShoppingSession {
		$s = new ShoppingSession();
		$s->setHouseId($overrides['houseId'] ?? 1);
		$s->setUserId($overrides['userId'] ?? 'alice');
		$s->setActiveStoreId($overrides['activeStoreId'] ?? null);
		$s->setLastSeenAt($overrides['lastSeenAt'] ?? 0);
		$s->setClosedAt($overrides['closedAt'] ?? null);
		$s->setIncludeUnassigned($overrides['includeUnassigned'] ?? true);
		$s->setIsPrivate($overrides['isPrivate'] ?? false);
		$s->setCreatedAt($overrides['createdAt'] ?? 0);
		if (isset($overrides['id'])) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, $overrides['id']);
		}
		return $s;
	}

	private function makeStore(int $id, string $name): Store {
		$s = new Store();
		$s->setName($name);
		$ref = new \ReflectionProperty($s, 'id');
		$ref->setValue($s, $id);
		return $s;
	}

	private function makeSessionStore(int $storeId, int $position): ShoppingSessionStore {
		$s = new ShoppingSessionStore();
		$s->setStoreId($storeId);
		$s->setPosition($position);
		return $s;
	}

	public function testCreateThrowsConflictWhenLiveSessionExists(): void {
		$existing = $this->makeSession(['id' => 9, 'userId' => 'alice']);
		$this->sessions->method('findLiveByUser')->with('alice')->willReturn($existing);
		$this->sessions->expects($this->never())->method('insert');

		try {
			$this->svc->create(1, 'alice', [10], [], true);
			$this->fail('Expected conflict');
		} catch (ShoppingSessionConflictException $e) {
			$this->assertSame($existing, $e->getSession());
		}
	}

	public function testCreateIsUnaffectedByAHousemateShoppingSeparately(): void {
		// Joining is an offer, never a requirement: a live trip belonging to
		// someone the caller has not joined must not block their own.
		$this->sessions->method('findLiveByUser')->with('bob')->willReturn(null);
		$this->sessionMembers->method('findLiveJoinedSessionId')->with('bob')->willReturn(null);
		$this->sessions->expects($this->once())
			->method('insert')
			->willReturnCallback(function (ShoppingSession $s) {
				$ref = new \ReflectionProperty($s, 'id');
				$ref->setValue($s, 43);
				return $s;
			});

		$session = $this->svc->create(1, 'bob', [10], [], true);

		$this->assertSame('bob', $session->getUserId());
		$this->assertNull($session->getClosedAt());
	}

	public function testCreateRejectsEmptyLists(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->create(1, 'alice', [], [2], true);
	}

	public function testCreateLeavesTemplatesOutOfTheScope(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 42);
			return $s;
		});
		$this->sessionLists->expects($this->once())
			->method('setListsForSession')
			->with(42, [10]);

		$this->svc->create(1, 'alice', [10, self::TEMPLATE_LIST_ID], [], true);
	}

	public function testCreateRejectsAScopeOfOnlyTemplates(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->expects($this->never())->method('insert');
		$this->expectException(\InvalidArgumentException::class);
		$this->svc->create(1, 'alice', [self::TEMPLATE_LIST_ID], [], true);
	}

	public function testCreateInsertsSessionWithFirstStoreActive(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->expects($this->once())
			->method('insert')
			->willReturnCallback(function (ShoppingSession $s) {
				$ref = new \ReflectionProperty($s, 'id');
				$ref->setValue($s, 42);
				return $s;
			});
		$this->sessionLists->expects($this->once())
			->method('setListsForSession')
			->with(42, [10, 11]);
		$this->sessionStores->expects($this->once())
			->method('setStoresForSession')
			->with(42, [3, 7]);

		$session = $this->svc->create(1, 'alice', [10, 11], [3, 7], false);

		$this->assertSame(3, $session->getActiveStoreId());
		$this->assertFalse($session->getIncludeUnassigned());
		$this->assertNull($session->getClosedAt());
		$this->assertSame('alice', $session->getUserId());
	}

	public function testCreateWithNoStoresLeavesActiveStoreNull(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 1);
			return $s;
		});

		$session = $this->svc->create(1, 'alice', [10], [], true);
		$this->assertNull($session->getActiveStoreId());
	}

	public function testCreateWithoutAnItemSelectionShopsTheWholeScope(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 7);
			return $s;
		});
		$this->items->expects($this->never())->method('findForShoppingScope');
		$this->sessionSkips->expects($this->never())->method('insert');

		$this->svc->create(1, 'alice', [10], [], true);
	}

	public function testCreateWithAnEmptyItemSelectionShopsTheWholeScope(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 7);
			return $s;
		});
		$this->sessionSkips->expects($this->never())->method('insert');

		$this->svc->create(1, 'alice', [10], [], true, []);
	}

	public function testCreateSkipsTheItemsLeftOutOfTheSelection(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 7);
			return $s;
		});
		$this->items->expects($this->once())
			->method('findForShoppingScope')
			->with([10, 11], null, true)
			->willReturn([
				$this->makeItem(['id' => 1]),
				$this->makeItem(['id' => 2]),
				$this->makeItem(['id' => 3]),
			]);
		$skipped = [];
		$this->sessionSkips->method('insert')->willReturnCallback(
			function (ShoppingSessionSkip $row) use (&$skipped) {
				$this->assertSame(7, $row->getSessionId());
				$skipped[] = (int)$row->getItemId();
				return $row;
			},
		);

		$this->svc->create(1, 'alice', [10, 11], [], true, [2]);

		$this->assertSame([1, 3], $skipped);
	}

	public function testAdvanceRejectsStoreOutsideSequence(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([
			$this->makeSessionStore(3, 0),
			$this->makeSessionStore(7, 1),
		]);
		$this->sessions->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->advance($session, 99);
	}

	public function testAdvanceSetsActiveStore(): void {
		$session = $this->makeSession(['id' => 5, 'activeStoreId' => 3]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([
			$this->makeSessionStore(3, 0),
			$this->makeSessionStore(7, 1),
		]);
		$this->sessions->expects($this->once())->method('update')->willReturnArgument(0);

		$updated = $this->svc->advance($session, 7);
		$this->assertSame(7, $updated->getActiveStoreId());
	}

	public function testCloseThrowsConflictWhenAlreadyClosed(): void {
		$session = $this->makeSession(['id' => 5, 'closedAt' => 1000]);
		$this->sessions->expects($this->never())->method('update');

		try {
			$this->svc->close($session);
			$this->fail('Expected conflict');
		} catch (ShoppingSessionConflictException $e) {
			$this->assertSame($session, $e->getSession());
		}
	}

	public function testCloseStampsClosedAt(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->expects($this->once())->method('update')->willReturnArgument(0);

		$closed = $this->svc->close($session);
		$this->assertNotNull($closed->getClosedAt());
	}

	public function testAbortLeavesCheckedItemsAndStockUntouched(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, 3)]);
		$this->restock->expects($this->never())->method('toggle');
		$this->restock->expects($this->never())->method('putAway');
		$this->sessionItems->expects($this->never())->method('update');
		$this->sessionItems->expects($this->once())->method('deleteBySession')->with(5);

		$this->svc->abort($session);
	}

	public function testAbortEndsTheTripForEveryoneAndMarksItCancelled(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->expects($this->once())->method('update')->willReturnArgument(0);
		$this->sessionMembers->expects($this->once())->method('markAllLeft')->with(5, $this->isType('int'));

		$aborted = $this->svc->abort($session);

		$this->assertNotNull($aborted->getClosedAt());
		$this->assertSame($aborted->getClosedAt(), $aborted->getAbortedAt());
		$this->assertFalse($aborted->jsonSerialize()['live']);
	}

	public function testAbortThrowsConflictWhenAlreadyClosed(): void {
		$session = $this->makeSession(['id' => 5, 'closedAt' => 1000]);
		$this->sessions->expects($this->never())->method('update');
		$this->sessionItems->expects($this->never())->method('deleteBySession');

		try {
			$this->svc->abort($session);
			$this->fail('Expected conflict');
		} catch (ShoppingSessionConflictException $e) {
			$this->assertSame($session, $e->getSession());
		}
	}

	public function testReviewOfAbortedTripIsEmpty(): void {
		$session = $this->makeSession(['id' => 5, 'closedAt' => 500]);
		$session->setAbortedAt(500);
		$session->setBilledTotal(20.0);
		$this->sessionItems->expects($this->never())->method('findBySession');

		$this->assertSame(
			['stores' => [], 'grandTotal' => [], 'uncheckedCount' => 0],
			$this->svc->review($session),
		);
	}

	public function testHistoryShowsAbortedTripWithoutTotals(): void {
		$session = $this->makeSession(['id' => 5, 'houseId' => 1, 'userId' => 'alice', 'closedAt' => 500]);
		$session->setAbortedAt(500);
		$session->setBilledTotal(20.0);
		$session->setBilledCurrency('USD');
		$this->sessions->method('findClosedForHistory')->willReturn([$session]);
		$this->storeMapper->method('findByHouse')->willReturn([]);
		$this->sessionStores->method('findBySession')->willReturn([]);
		$this->sessionItems->method('countBySession')->willReturn(0);

		$rows = $this->svc->history(1, 'alice', 'mine', 30, 0);

		$this->assertSame(500, $rows[0]['abortedAt']);
		$this->assertSame(0, $rows[0]['itemCount']);
		$this->assertSame([], $rows[0]['grandTotal']);
	}

	public function testUndoWalksBackEachCheckAsTheTripMadeIt(): void {
		$session = $this->makeSession(['id' => 5, 'closedAt' => 2000]);
		$this->sessions->expects($this->once())->method('update')->willReturnArgument(0);
		$byCarol = $this->makeLog(10, 3);
		$byCarol->setCheckedAt(700);
		$byCarol->setCheckedBy('carol');
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$byCarol, $this->makeLog(11, null)]);
		$reverted = [];
		$this->restock->method('revertTick')->willReturnCallback(function (int $itemId, int $doneAt, ?string $doneBy, string $uid) use (&$reverted): array {
			$reverted[] = [$itemId, $doneAt, $doneBy, $uid];
			return ['item' => new ChecklistItem(), 'restocked' => [], 'undone' => [], 'events' => []];
		});

		$result = $this->svc->undo($session, 'bob');

		$this->assertSame([[10, 700, 'carol', 'bob'], [11, 1000, null, 'bob']], $reverted);
		$this->assertSame([10, 11], $result['reverted']);
		$this->assertSame([], $result['skipped']);
		$this->assertNotNull($result['session']->getUndoneAt());
	}

	public function testUndoSkipsItemsChangedOrGoneSinceTheTrip(): void {
		$session = $this->makeSession(['id' => 5, 'closedAt' => 2000]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, null, ['name' => 'Milk']),
			$this->makeLog(11, null, ['name' => 'Eggs']),
			$this->makeLog(12, null, ['name' => 'Bread']),
		]);
		$this->restock->method('revertTick')->willReturnCallback(fn (int $itemId): ?array => match ($itemId) {
			10 => null,
			11 => throw new DoesNotExistException('purged'),
			default => ['item' => new ChecklistItem(), 'restocked' => [], 'undone' => [], 'events' => []],
		});

		$result = $this->svc->undo($session, 'alice');

		$this->assertSame([12], $result['reverted']);
		$this->assertSame([
			['itemId' => 10, 'itemName' => 'Milk', 'reason' => 'changed'],
			['itemId' => 11, 'itemName' => 'Eggs', 'reason' => 'gone'],
		], $result['skipped']);
	}

	public function testUndoConflictsOnALiveCancelledOrUndoneTrip(): void {
		$live = $this->makeSession(['id' => 5]);
		$cancelled = $this->makeSession(['id' => 6, 'closedAt' => 500]);
		$cancelled->setAbortedAt(500);
		$undone = $this->makeSession(['id' => 7, 'closedAt' => 500]);
		$undone->setUndoneAt(600);
		$this->restock->expects($this->never())->method('revertTick');
		$this->sessions->expects($this->never())->method('update');

		foreach ([$live, $cancelled, $undone] as $session) {
			try {
				$this->svc->undo($session, 'alice');
				$this->fail('Expected conflict');
			} catch (ShoppingSessionConflictException $e) {
				$this->assertSame($session, $e->getSession());
			}
		}
	}

	public function testHistoryShowsUndoneTripWithoutTotals(): void {
		$session = $this->makeSession(['id' => 5, 'houseId' => 1, 'userId' => 'alice', 'closedAt' => 500]);
		$session->setUndoneAt(600);
		$session->setBilledTotal(20.0);
		$session->setBilledCurrency('USD');
		$this->sessions->method('findClosedForHistory')->willReturn([$session]);
		$this->storeMapper->method('findByHouse')->willReturn([]);
		$this->sessionStores->method('findBySession')->willReturn([]);
		$this->sessionItems->method('countBySession')->willReturn(2);

		$rows = $this->svc->history(1, 'alice', 'mine', 30, 0);

		$this->assertSame(600, $rows[0]['undoneAt']);
		$this->assertSame(2, $rows[0]['itemCount']);
		$this->assertSame([], $rows[0]['grandTotal']);
	}

	public function testClosePutsAwayOnlyItemsTickedOnThisTrip(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, 3), $this->makeLog(11, null)]);
		$putAway = [];
		$this->restock->method('putAway')->willReturnCallback(function (int $itemId, array $picks, string $uid) use (&$putAway): array {
			$putAway[$itemId] = [$picks, $uid];
			return ['item' => new ChecklistItem(), 'restocked' => [], 'undone' => [], 'events' => []];
		});

		$this->svc->close($session, [
			10 => [['listId' => 20, 'amount' => 6.0], ['listId' => 21, 'amount' => 4.0]],
			11 => [],
			// Not ticked on this trip: someone else's item stays as it is.
			12 => [['listId' => 20, 'amount' => 1.0]],
		], 'alice');

		$this->assertSame([
			10 => [[['listId' => 20, 'amount' => 6.0], ['listId' => 21, 'amount' => 4.0]], 'alice'],
			11 => [[], 'alice'],
		], $putAway);
	}

	public function testABadPickPutsNothingAwayAndLeavesTheTripOpen(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, 3), $this->makeLog(11, 3)]);
		$this->restock->method('checkPutAway')->willReturnCallback(static function (int $itemId): void {
			if ($itemId === 11) {
				throw new \InvalidArgumentException('Items can only be put away in an inventory of the same house');
			}
		});
		$this->restock->expects($this->never())->method('putAway');
		$this->sessions->expects($this->never())->method('update');

		try {
			$this->svc->close($session, [
				10 => [['listId' => 20, 'amount' => 1.0]],
				11 => [['listId' => 11, 'amount' => 1.0]],
			], 'alice');
			$this->fail('a bad pick is refused');
		} catch (\InvalidArgumentException) {
		}
		$this->assertNull($session->getClosedAt());
	}

	public function testClosingWithoutPutAwayKeepsWhatTheTicksRestocked(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->restock->expects($this->never())->method('putAway');

		$this->svc->close($session, [], 'alice');
	}

	public function testItemsForSessionNarrowsByActiveStore(): void {
		$session = $this->makeSession(['id' => 5, 'activeStoreId' => 3, 'includeUnassigned' => false]);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([10, 11]);
		$this->items->expects($this->once())
			->method('findForShoppingScope')
			->with([10, 11], 3, false)
			->willReturn([]);

		$this->assertSame([], $this->svc->itemsForSession($session));
	}

	public function testCreateAllStoresKeepsSequenceWithNoActiveStore(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 42);
			return $s;
		});
		$this->sessionStores->expects($this->once())
			->method('setStoresForSession')
			->with(42, [3, 7]);

		$session = $this->svc->create(1, 'alice', [10], [3, 7], true, null, true);

		$this->assertTrue($session->getAllStores());
		$this->assertNull($session->getActiveStoreId());
	}

	public function testAdvanceRejectsAllStoresSession(): void {
		$session = $this->makeSession(['id' => 5]);
		$session->setAllStores(true);
		$this->sessions->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->advance($session, 3);
	}

	public function testItemsForAllStoresSessionNarrowsToEveryStoreInSequence(): void {
		$session = $this->makeSession(['id' => 5, 'includeUnassigned' => false]);
		$session->setAllStores(true);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([10]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([
			$this->makeSessionStore(3, 0),
			$this->makeSessionStore(7, 1),
		]);
		$this->items->expects($this->never())->method('findForShoppingScope');
		$this->items->expects($this->once())
			->method('findForShoppingStores')
			->with([10], [3, 7], false)
			->willReturn([]);

		$this->assertSame([], $this->svc->itemsForSession($session));
	}

	public function testItemsForAllStoresSessionWithoutStoresNarrowsNothing(): void {
		$session = $this->makeSession(['id' => 5]);
		$session->setAllStores(true);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([10]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([]);
		$this->items->expects($this->never())->method('findForShoppingStores');
		$this->items->expects($this->once())
			->method('findForShoppingScope')
			->with([10], null, true)
			->willReturn([]);

		$this->assertSame([], $this->svc->itemsForSession($session));
	}

	public function testReviewOfAllStoresSessionHasOneStorelessGroup(): void {
		$session = $this->makeSession(['id' => 5]);
		$session->setAllStores(true);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, null),
			$this->makeLog(11, null),
		]);
		$this->items->method('findByIds')->willReturn([
			$this->makeItem(['id' => 10, 'done' => true]),
			$this->makeItem(['id' => 11, 'done' => true]),
		]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([
			$this->makeSessionStore(3, 0),
			$this->makeSessionStore(7, 1),
		]);
		$this->sessionLists->method('findListIdsForSession')->willReturn([1]);
		$this->items->method('findForShoppingScope')->willReturn([]);

		$review = $this->svc->review($session);

		$this->assertCount(1, $review['stores']);
		$this->assertNull($review['stores'][0]['storeId']);
		$this->assertCount(2, $review['stores'][0]['items']);
	}

	public function testComposeDtoEmbedsScopeAndStores(): void {
		$session = $this->makeSession(['id' => 5, 'houseId' => 2, 'activeStoreId' => 3]);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([10, 11]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([
			$this->makeSessionStore(3, 0),
			$this->makeSessionStore(7, 1),
		]);

		$dto = $this->svc->composeDto($session);
		$this->assertSame([10, 11], $dto['listIds']);
		$this->assertCount(2, $dto['stores']);
		$this->assertSame(3, $dto['stores'][0]['storeId']);
		$this->assertTrue($dto['live']);
		$this->assertSame(2, $dto['houseId']);
	}

	public function testCheckItemOnlyLogsAgainstActiveStore(): void {
		$session = $this->makeSession(['id' => 5, 'activeStoreId' => 3]);
		$this->restock->expects($this->never())->method('toggle');
		$this->items->expects($this->never())->method('update');
		$this->sessionItems->method('findBySessionAndItem')->with(5, 10)->willReturn(null);
		$this->sessionItems->expects($this->once())
			->method('insert')
			->willReturnCallback(function (ShoppingSessionItem $row) {
				$this->assertSame(5, $row->getSessionId());
				$this->assertSame(10, $row->getItemId());
				$this->assertSame(3, $row->getStoreId());
				$this->assertSame('alice', $row->getCheckedBy());
				return $row;
			});

		$this->svc->checkItem($session, 10, 'alice');
	}

	public function testCheckItemAgainUpdatesTheLog(): void {
		$session = $this->makeSession(['id' => 5, 'activeStoreId' => 3]);
		$this->sessionItems->method('findBySessionAndItem')->with(5, 10)->willReturn($this->makeLog(10, null));
		$this->sessionItems->expects($this->once())->method('update');
		$this->sessionItems->expects($this->never())->method('insert');

		$this->svc->checkItem($session, 10, 'alice');
	}

	public function testUncheckItemOnlyDropsTheLog(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionItems->expects($this->once())->method('deleteBySessionAndItem')->with(5, 10);
		$this->items->expects($this->never())->method('update');
		$this->restock->expects($this->never())->method('afterMemberUncheck');

		$this->svc->uncheckItem($session, 10);
	}

	public function testCloseChecksOffEveryLoggedItemAsOfItsCheck(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->method('update')->willReturnArgument(0);
		$milk = $this->makeLog(10, 3);
		$milk->setCheckedAt(700);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$milk, $this->makeLog(11, null)]);
		$this->items->method('findById')->willReturnCallback(fn (int $id): ChecklistItem => $this->makeItem(['id' => $id]));
		$toggled = [];
		$this->restock->method('toggle')->willReturnCallback(function (int $itemId, string $uid, ?bool $done, ?int $now) use (&$toggled): array {
			$toggled[] = [$itemId, $uid, $done, $now];
			return ['item' => new ChecklistItem(), 'restocked' => [], 'undone' => [], 'events' => [], 'changed' => true];
		});

		$this->svc->close($session, [], 'bob');

		$this->assertSame([[10, 'bob', true, 700], [11, 'bob', true, 1000]], $toggled);
	}

	public function testCloseCreditsWhoeverCheckedEachItem(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->method('update')->willReturnArgument(0);
		$byCarol = $this->makeLog(10, null);
		$byCarol->setCheckedBy('carol');
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$byCarol, $this->makeLog(11, null)]);
		$this->items->method('findById')->willReturnCallback(fn (int $id): ChecklistItem => $this->makeItem(['id' => $id]));
		$credited = [];
		$this->restock->method('toggle')->willReturnCallback(function (int $itemId, string $uid) use (&$credited): array {
			$credited[$itemId] = $uid;
			return ['item' => new ChecklistItem(), 'restocked' => [], 'undone' => [], 'events' => [], 'changed' => true];
		});

		$this->svc->close($session, [], 'bob');

		// A check logged without a checker falls back to whoever finishes.
		$this->assertSame([10 => 'carol', 11 => 'bob'], $credited);
	}

	public function testCloseSkipsItemsGoneArchivedOrAlreadyDone(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, null),
			$this->makeLog(11, null),
			$this->makeLog(12, null),
			$this->makeLog(13, null),
		]);
		$archived = $this->makeItem(['id' => 11]);
		$archived->setArchivedAt(500);
		$this->items->method('findById')->willReturnCallback(fn (int $id): ChecklistItem => match ($id) {
			10 => throw new DoesNotExistException('gone'),
			11 => $archived,
			12 => $this->makeItem(['id' => 12, 'done' => true]),
			default => $this->makeItem(['id' => $id]),
		});
		$this->restock->expects($this->once())->method('toggle')->with(13, 'alice', true, 1000);

		$closed = $this->svc->close($session);

		$this->assertNotNull($closed->getClosedAt());
	}

	public function testCloseCommitsBeforePuttingAway(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, 3)]);
		$this->items->method('findById')->willReturn($this->makeItem(['id' => 10]));
		$calls = [];
		$this->restock->method('toggle')->willReturnCallback(function () use (&$calls): array {
			$calls[] = 'toggle';
			return ['item' => new ChecklistItem(), 'restocked' => [], 'undone' => [], 'events' => [], 'changed' => true];
		});
		$this->restock->method('putAway')->willReturnCallback(function () use (&$calls): array {
			$calls[] = 'putAway';
			return ['item' => new ChecklistItem(), 'restocked' => [], 'undone' => [], 'events' => []];
		});

		$this->svc->close($session, [10 => [['listId' => 20, 'amount' => 1.0]]], 'alice');

		$this->assertSame(['toggle', 'putAway'], $calls);
	}

	public function testItemsForSessionDropsItemsAlreadyInTheCart(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([10]);
		$this->items->method('findForShoppingScope')->willReturn([
			$this->makeItem(['id' => 10]),
			$this->makeItem(['id' => 11]),
		]);
		$this->sessionSkips->method('findItemIdsForSession')->willReturn([]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(11, null)]);

		$result = $this->svc->itemsForSession($session);

		$this->assertSame([10], array_map(static fn (ChecklistItem $i): int => (int)$i->getId(), $result));
	}

	public function testItemsForSessionDropsSkippedItems(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([10]);
		$this->items->method('findForShoppingScope')->willReturn([
			$this->makeItem(['id' => 10]),
			$this->makeItem(['id' => 11]),
			$this->makeItem(['id' => 12]),
		]);
		$this->sessionSkips->method('findItemIdsForSession')->with(5)->willReturn([11]);

		$result = $this->svc->itemsForSession($session);
		$this->assertSame([10, 12], array_map(static fn (ChecklistItem $i) => $i->getId(), $result));
	}

	public function testSkipItemInsertsWhenNotAlreadySkipped(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionSkips->method('findBySessionAndItem')->with(5, 10)->willReturn(null);
		$this->sessionSkips->expects($this->once())
			->method('insert')
			->willReturnCallback(function (ShoppingSessionSkip $row) {
				$this->assertSame(5, $row->getSessionId());
				$this->assertSame(10, $row->getItemId());
				return $row;
			});

		$this->svc->skipItem($session, 10);
	}

	public function testSkipItemIsIdempotent(): void {
		$session = $this->makeSession(['id' => 5]);
		$skip = new ShoppingSessionSkip();
		$skip->setSessionId(5);
		$skip->setItemId(10);
		$this->sessionSkips->method('findBySessionAndItem')->with(5, 10)->willReturn($skip);
		$this->sessionSkips->expects($this->never())->method('insert');

		$this->svc->skipItem($session, 10);
	}

	public function testSkipItemDoesNotToggleOrDeleteItem(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionSkips->method('findBySessionAndItem')->willReturn(null);
		$this->checklists->expects($this->never())->method('toggleItem');
		$this->items->expects($this->never())->method('update');

		$this->svc->skipItem($session, 10);
	}

	public function testUnskipItemDeletesSkipRow(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionSkips->expects($this->once())->method('deleteBySessionAndItem')->with(5, 10);

		$this->svc->unskipItem($session, 10);
	}

	public function testRemovedItemsForSessionEmptyWhenNoSkips(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionSkips->method('findItemIdsForSession')->with(5)->willReturn([]);
		$this->items->expects($this->never())->method('findByIds');

		$this->assertSame([], $this->svc->removedItemsForSession($session));
	}

	public function testRemovedItemsForSessionReturnsSkippedItemsSortedByName(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionSkips->method('findItemIdsForSession')->with(5)->willReturn([11, 12]);
		$this->items->method('findByIds')->with([11, 12])->willReturn([
			$this->makeItem(['id' => 11, 'name' => 'Zucchini']),
			$this->makeItem(['id' => 12, 'name' => 'Apples']),
		]);

		$result = $this->svc->removedItemsForSession($session);
		$this->assertSame([12, 11], array_map(static fn (ChecklistItem $i) => $i->getId(), $result));
	}

	public function testRemovedItemsForSessionDropsDeletedAndArchived(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionSkips->method('findItemIdsForSession')->with(5)->willReturn([11, 12, 13]);
		$deleted = $this->makeItem(['id' => 12, 'name' => 'Deleted']);
		$deleted->setDeletedAt(1000);
		$archived = $this->makeItem(['id' => 13, 'name' => 'Archived']);
		$archived->setArchivedAt(1000);
		$this->items->method('findByIds')->willReturn([
			$this->makeItem(['id' => 11, 'name' => 'Live']),
			$deleted,
			$archived,
		]);

		$result = $this->svc->removedItemsForSession($session);
		$this->assertSame([11], array_map(static fn (ChecklistItem $i) => $i->getId(), $result));
	}

	public function testReviewGroupsByStoreWithPerCurrencyEstimate(): void {
		$session = $this->makeSession(['id' => 5, 'houseId' => 1]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, 3),
			$this->makeLog(11, 7),
		]);
		$this->items->method('findByIds')->willReturn([
			$this->makeItem(['id' => 10, 'done' => true, 'priceType' => 'set', 'priceMin' => 2.0, 'priceCurrency' => 'USD']),
			$this->makeItem(['id' => 11, 'done' => true, 'priceType' => 'set', 'priceMin' => 3.0, 'priceCurrency' => 'USD']),
		]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([
			$this->makeSessionStore(3, 0),
			$this->makeSessionStore(7, 1),
		]);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([1]);
		$this->items->method('findForShoppingScope')->willReturn([]);

		$review = $this->svc->review($session);

		$this->assertCount(2, $review['stores']);
		$this->assertSame(3, $review['stores'][0]['storeId']);
		$this->assertSame(0, $review['uncheckedCount']);
		$this->assertSame([['currency' => 'USD', 'min' => 5.0, 'max' => 5.0]], $review['grandTotal']);
	}

	public function testReviewEstimateMultipliesPriceByQuantity(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, 3),
			$this->makeLog(11, 3),
			$this->makeLog(12, 3),
		]);
		$this->items->method('findByIds')->willReturn([
			$this->makeItem(['id' => 10, 'done' => true, 'quantity' => '5 steaks', 'priceType' => 'set', 'priceMin' => 10.0, 'priceCurrency' => 'USD']),
			$this->makeItem(['id' => 11, 'done' => true, 'quantity' => '2', 'priceType' => 'range', 'priceMin' => 1.0, 'priceMax' => 1.5, 'priceCurrency' => 'USD']),
			$this->makeItem(['id' => 12, 'done' => true, 'quantity' => 'a few', 'priceType' => 'set', 'priceMin' => 4.0, 'priceCurrency' => 'USD']),
		]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([$this->makeSessionStore(3, 0)]);
		$this->sessionLists->method('findListIdsForSession')->willReturn([1]);
		$this->items->method('findForShoppingScope')->willReturn([]);

		$review = $this->svc->review($session);
		// 5 × 10 + 2 × (1–1.5) + 4 (no number counts as one).
		$this->assertSame([['currency' => 'USD', 'min' => 56.0, 'max' => 57.0]], $review['stores'][0]['estimate']);
		$this->assertSame([['currency' => 'USD', 'min' => 56.0, 'max' => 57.0]], $review['grandTotal']);
	}

	public function testClosedReviewEstimateUsesSnapshotQuantity(): void {
		$session = $this->makeSession(['id' => 5, 'closedAt' => 500]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, 3, ['name' => 'Steak', 'quantity' => '5', 'priceType' => 'set', 'priceMin' => 10.0, 'priceCurrency' => 'USD']),
		]);
		$this->items->method('findByIds')->willReturn([]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([$this->makeSessionStore(3, 0)]);

		$review = $this->svc->review($session);
		$this->assertSame([['currency' => 'USD', 'min' => 50.0, 'max' => 50.0]], $review['grandTotal']);
	}

	public function testReviewUsesBilledOverEstimate(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, 3)]);
		$this->items->method('findByIds')->willReturn([
			$this->makeItem(['id' => 10, 'done' => true, 'priceType' => 'set', 'priceMin' => 2.0, 'priceCurrency' => 'USD']),
		]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$store = $this->makeSessionStore(3, 0);
		$store->setBilledTotal(9.5);
		$store->setBilledCurrency('USD');
		$this->sessionStores->method('findBySession')->with(5)->willReturn([$store]);
		$this->sessionLists->method('findListIdsForSession')->willReturn([1]);
		$this->items->method('findForShoppingScope')->willReturn([]);

		$review = $this->svc->review($session);
		$this->assertSame(9.5, $review['stores'][0]['billedTotal']);
		// Grand total uses the billed amount, not the 2.00 estimate.
		$this->assertSame([['currency' => 'USD', 'min' => 9.5, 'max' => 9.5]], $review['grandTotal']);
	}

	public function testLiveReviewListsCheckedItemsThatAreNotDoneYet(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, 3),
			$this->makeLog(11, 3),
			$this->makeLog(12, 3),
		]);
		$deleted = $this->makeItem(['id' => 12, 'priceType' => 'set', 'priceMin' => 5.0, 'priceCurrency' => 'USD']);
		$deleted->setDeletedAt(500);
		$this->items->method('findByIds')->willReturn([
			$this->makeItem(['id' => 10, 'priceType' => 'set', 'priceMin' => 2.0, 'priceCurrency' => 'USD']),
			$this->makeItem(['id' => 11, 'done' => true, 'priceType' => 'set', 'priceMin' => 3.0, 'priceCurrency' => 'USD']),
			$deleted,
		]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([$this->makeSessionStore(3, 0)]);
		$this->sessionLists->method('findListIdsForSession')->willReturn([1]);
		$this->items->method('findForShoppingScope')->willReturn([$this->makeItem(['id' => 10]), $this->makeItem(['id' => 20])]);

		$review = $this->svc->review($session);

		$this->assertSame([10, 11], array_column($review['stores'][0]['items'], 'id'));
		$this->assertSame([['currency' => 'USD', 'min' => 5.0, 'max' => 5.0]], $review['grandTotal']);
		$this->assertSame(1, $review['uncheckedCount']);
	}

	public function testLiveReviewShowsWhatFinishingWouldRestock(): void {
		$session = $this->makeSession(['id' => 5]);
		$entry = ['itemId' => 30, 'listId' => 3, 'itemName' => 'Eggs', 'listName' => 'Kitchen', 'added' => '8', 'previousLevel' => null, 'replaced' => false, 'previousOnHand' => null, 'previousExpiresAt' => null, 'expiresAt' => null];
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, null)]);
		$this->items->method('findByIds')->willReturn([$this->makeItem(['id' => 10])]);
		$this->items->expects($this->never())->method('update');
		$this->restock->method('preview')->willReturn([$entry]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$this->sessionStores->method('findBySession')->willReturn([]);
		$this->sessionLists->method('findListIdsForSession')->willReturn([1]);
		$this->items->method('findForShoppingScope')->willReturn([]);

		$review = $this->svc->review($session);

		$this->assertSame([$entry], $review['stores'][0]['items'][0]['restock']);
	}

	public function testClosedReviewRendersFromSnapshotEvenIfItemDeleted(): void {
		// A closed trip is frozen history: it renders from the per-row snapshot,
		// so it survives the item being hard-deleted (findByIds returns nothing).
		$session = $this->makeSession(['id' => 5, 'closedAt' => 500]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, 3, ['name' => 'Bread', 'priceType' => 'set', 'priceMin' => 4.0, 'priceCurrency' => 'USD']),
		]);
		$this->items->method('findByIds')->willReturn([]);
		$this->itemStores->method('findStoreIdsForItems')->willReturn([]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([$this->makeSessionStore(3, 0)]);
		// A closed trip must not recompute a live "still to buy" count.
		$this->items->expects($this->never())->method('findForShoppingScope');

		$review = $this->svc->review($session);
		$this->assertCount(1, $review['stores'][0]['items']);
		$this->assertSame('Bread', $review['stores'][0]['items'][0]['name']);
		$this->assertSame([['currency' => 'USD', 'min' => 4.0, 'max' => 4.0]], $review['grandTotal']);
		$this->assertSame(0, $review['uncheckedCount']);
	}

	public function testCloseSnapshotsCheckedItemsFromLiveItem(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, 3)]);
		$this->items->method('findByIds')->willReturn([
			$this->makeItem(['id' => 10, 'name' => 'Milk', 'done' => true, 'priceType' => 'set', 'priceMin' => 2.5, 'priceCurrency' => 'USD']),
		]);
		$this->sessionItems->expects($this->once())
			->method('update')
			->willReturnCallback(function (ShoppingSessionItem $log) {
				$this->assertSame('Milk', $log->getItemName());
				$this->assertSame(2.5, $log->getPriceMin());
				$this->assertSame('USD', $log->getPriceCurrency());
				return $log;
			});
		$this->sessions->method('update')->willReturnArgument(0);

		$closed = $this->svc->close($session);
		$this->assertNotNull($closed->getClosedAt());
	}

	public function testAmendStoreBilledRejectsUnknownStore(): void {
		$session = $this->makeSession(['id' => 5]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([$this->makeSessionStore(3, 0)]);
		$this->expectException(NotFoundException::class);
		$this->svc->amendStoreBilled($session, 99, 10.0, 'USD');
	}

	public function testHistoryRollsUpRowFields(): void {
		$session = $this->makeSession([
			'id' => 5, 'houseId' => 1, 'userId' => 'alice', 'createdAt' => 100, 'closedAt' => 500,
		]);
		$this->sessions->method('findClosedForHistory')->with(1, 'alice', 'mine', 30, 0)->willReturn([$session]);
		$this->storeMapper->method('findByHouse')->with(1)->willReturn([
			$this->makeStore(3, 'Aldi'),
			$this->makeStore(7, 'Rewe'),
		]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([
			$this->makeSessionStore(3, 0),
			$this->makeSessionStore(7, 1),
		]);
		$this->sessionItems->method('countBySession')->with(5)->willReturn(4);
		// Carol left before the trip ended; she still shopped it.
		$this->sessionMembers->method('findUserIdsForSessions')->with([5])->willReturn([5 => ['bob', 'carol']]);
		// A closed trip rolls up from the frozen per-row snapshot, one per store.
		$this->sessionItems->method('findBySession')->with(5)->willReturn([
			$this->makeLog(10, 3, ['name' => 'A', 'priceType' => 'set', 'priceMin' => 2.0, 'priceCurrency' => 'USD']),
			$this->makeLog(11, 7, ['name' => 'B', 'priceType' => 'set', 'priceMin' => 3.0, 'priceCurrency' => 'USD']),
		]);

		$rows = $this->svc->history(1, 'alice', 'mine', 30, 0);

		$this->assertCount(1, $rows);
		$row = $rows[0];
		$this->assertSame(5, $row['id']);
		$this->assertSame('alice', $row['userId']);
		$this->assertSame(['alice', 'bob', 'carol'], $row['memberIds']);
		$this->assertSame(100, $row['createdAt']);
		$this->assertSame(500, $row['closedAt']);
		$this->assertSame(['Aldi', 'Rewe'], $row['stores']);
		$this->assertSame(4, $row['itemCount']);
		// Point estimates collapse to their own amount (min === max midpoint).
		$this->assertSame([['currency' => 'USD', 'amount' => 5.0]], $row['grandTotal']);
	}

	public function testHistoryCollapsesRangeToMidpoint(): void {
		$session = $this->makeSession(['id' => 5, 'houseId' => 1, 'userId' => 'alice', 'closedAt' => 500]);
		$this->sessions->method('findClosedForHistory')->willReturn([$session]);
		$this->storeMapper->method('findByHouse')->willReturn([$this->makeStore(3, 'Aldi')]);
		$this->sessionStores->method('findBySession')->with(5)->willReturn([$this->makeSessionStore(3, 0)]);
		$this->sessionItems->method('countBySession')->willReturn(1);
		$this->sessionItems->method('findBySession')->willReturn([
			$this->makeLog(10, 3, ['name' => 'A', 'priceType' => 'range', 'priceMin' => 2.0, 'priceMax' => 6.0, 'priceCurrency' => 'USD']),
		]);

		$rows = $this->svc->history(1, 'alice', 'mine', 30, 0);
		// Range 2–6 collapses to its midpoint 4 for the glanceable row.
		$this->assertSame([['currency' => 'USD', 'amount' => 4.0]], $rows[0]['grandTotal']);
	}

	public function testHistoryReturnsEmptyWithoutTouchingStores(): void {
		$this->sessions->method('findClosedForHistory')->willReturn([]);
		$this->storeMapper->expects($this->never())->method('findByHouse');
		$this->assertSame([], $this->svc->history(1, 'alice', 'house', 30, 0));
	}

	/**
	 * Five closed trips: 1 Costco/milk, 2 Café Hillel/bread, 3 Costco/eggs,
	 * 4 Aldi/milk (cancelled), 5 Aldi/milk shopped with Bob.
	 */
	private function stubSearchableHistory(): void {
		$trips = [];
		foreach ([1, 2, 3, 4, 5] as $id) {
			$trips[$id] = $this->makeSession(['id' => $id, 'userId' => 'alice', 'closedAt' => 1000 - $id]);
		}
		$trips[4]->setAbortedAt(990);
		$this->sessions->method('findClosedForHistory')->willReturnCallback(
			fn (int $h, string $u, string $s, int $limit, int $offset): array => array_slice(array_values($trips), $offset, $limit),
		);
		$this->storeMapper->method('findByHouse')->willReturn([
			$this->makeStore(3, 'Costco'),
			$this->makeStore(4, 'Café Hillel'),
			$this->makeStore(5, 'Aldi'),
		]);
		$sequence = [1 => 3, 2 => 4, 3 => 3, 4 => 5, 5 => 5];
		$this->sessionStores->method('findBySession')->willReturnCallback(
			fn (int $id): array => [$this->makeSessionStore($sequence[$id], 0)],
		);
		$this->sessionItems->method('findItemNamesForSessions')->willReturn([
			1 => ['Whole Milk'], 2 => ['Bread'], 3 => ['Eggs'], 4 => ['Milk'], 5 => ['Milk'],
		]);
		$this->sessionMembers->method('findUserIdsForSessions')->willReturn([5 => ['bob']]);
		$this->sessionItems->method('findBySession')->willReturn([]);
	}

	/** @param list<array<string, mixed>> $rows */
	private static function rowIds(array $rows): array {
		return array_column($rows, 'id');
	}

	public function testHistorySearchMatchesItemsBoughtButNotOnCancelledTrips(): void {
		$this->stubSearchableHistory();
		$this->assertSame([1, 5], self::rowIds($this->svc->history(1, 'alice', 'mine', 30, 0, 'milk')));
	}

	public function testHistorySearchNeedsEveryWordInAnyField(): void {
		$this->stubSearchableHistory();
		$this->assertSame([1], self::rowIds($this->svc->history(1, 'alice', 'mine', 30, 0, 'milk COSTCO')));
	}

	public function testHistorySearchIgnoresAccents(): void {
		$this->stubSearchableHistory();
		$this->assertSame([2], self::rowIds($this->svc->history(1, 'alice', 'mine', 30, 0, 'cafe')));
		$this->assertSame([1, 2, 3, 4, 5], self::rowIds($this->svc->history(1, 'alice', 'mine', 30, 0, 'angstrom')));
	}

	public function testHistorySearchMatchesWhoShopped(): void {
		$this->stubSearchableHistory();
		$this->assertSame([5], self::rowIds($this->svc->history(1, 'alice', 'mine', 30, 0, 'bob')));
	}

	public function testHistorySearchPagesThroughMatches(): void {
		$this->stubSearchableHistory();
		$this->assertSame([3], self::rowIds($this->svc->history(1, 'alice', 'mine', 1, 1, 'costco')));
		$this->assertSame([], self::rowIds($this->svc->history(1, 'alice', 'mine', 30, 2, 'costco')));
	}

	public function testHistoryBlankSearchListsEverything(): void {
		$this->stubSearchableHistory();
		$this->sessionItems->expects($this->never())->method('findItemNamesForSessions');
		$this->assertSame([1, 2, 3, 4, 5], self::rowIds($this->svc->history(1, 'alice', 'mine', 30, 0, "  \t")));
	}

	public function testCloseIdleSessionsStampsLastSeenAsClosed(): void {
		$idle = $this->makeSession(['id' => 5, 'lastSeenAt' => 1000]);
		$this->sessions->method('findIdleLive')->willReturn([$idle]);
		$this->sessions->expects($this->once())->method('update')->willReturnArgument(0);

		$count = $this->svc->closeIdleSessions(4 * 3600, 100000);
		$this->assertSame(1, $count);
		// Closed at the last-seen time, not the job's "now".
		$this->assertSame(1000, $idle->getClosedAt());
	}

	public function testCloseIdleSessionsCommitsTheChecksAsTheStarter(): void {
		$idle = $this->makeSession(['id' => 5, 'userId' => 'carol', 'lastSeenAt' => 1000]);
		$this->sessions->method('findIdleLive')->willReturn([$idle]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->sessionItems->method('findBySession')->with(5)->willReturn([$this->makeLog(10, null)]);
		$this->items->method('findById')->willReturn($this->makeItem(['id' => 10]));
		$this->restock->expects($this->once())->method('toggle')->with(10, 'carol', true, 1000);

		$this->svc->closeIdleSessions(4 * 3600, 100000);
	}

	public function testPurgeAgedSessionsKeepsForeverWhenRetentionOff(): void {
		$this->sessions->expects($this->never())->method('findClosedBefore');
		$this->assertSame(0, $this->svc->purgeAgedSessions(0));
	}

	public function testPurgeAgedSessionsCascadesChildRows(): void {
		$aged = $this->makeSession(['id' => 5, 'closedAt' => 10]);
		$this->sessions->method('findClosedBefore')->willReturn([$aged]);
		$this->sessionItems->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessionStores->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessionLists->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessions->expects($this->once())->method('delete')->with($aged);

		$this->assertSame(1, $this->svc->purgeAgedSessions(180, 100000000));
	}

	public function testDeleteClosedSessionCascadesChildRows(): void {
		$closed = $this->makeSession(['id' => 5, 'closedAt' => 10]);
		$this->sessionMembers->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessionItems->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessionSkips->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessionStores->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessionLists->expects($this->once())->method('deleteBySession')->with(5);
		$this->sessions->expects($this->once())->method('delete')->with($closed);

		$this->svc->delete($closed);
	}

	public function testDeleteLiveSessionConflicts(): void {
		$live = $this->makeSession(['id' => 5]);
		$this->sessionItems->expects($this->never())->method('deleteBySession');
		$this->sessions->expects($this->never())->method('delete');

		$this->expectException(ShoppingSessionConflictException::class);
		$this->svc->delete($live);
	}

	public function testHeartbeatStampsOwnLiveSessionInHouse(): void {
		$session = $this->makeSession(['id' => 5, 'houseId' => 1, 'userId' => 'alice', 'lastSeenAt' => 100]);
		$this->sessions->method('findLiveByUser')->with('alice')->willReturn($session);
		$this->sessions->method('findPresentInHouse')->willReturn([]);
		$this->sessions->expects($this->once())->method('update')->willReturnArgument(0);

		$this->svc->heartbeat(1, 'alice', 5000);
		$this->assertSame(5000, $session->getLastSeenAt());
	}

	public function testHeartbeatSkipsWhenLiveSessionInAnotherHouse(): void {
		$session = $this->makeSession(['id' => 5, 'houseId' => 2, 'userId' => 'alice']);
		$this->sessions->method('findLiveByUser')->with('alice')->willReturn($session);
		$this->sessions->expects($this->never())->method('update');

		// House 1 heartbeat, but the caller's only live trip is in house 2.
		$this->svc->heartbeat(1, 'alice', 5000);
	}

	public function testHeartbeatSkipsWhenNoLiveSession(): void {
		$this->sessions->method('findLiveByUser')->with('alice')->willReturn(null);
		$this->sessions->expects($this->never())->method('update');

		$this->svc->heartbeat(1, 'alice', 5000);
	}

	public function testPresenceMapsFreshSessionsAndCutoff(): void {
		$now = 100000;
		$this->sessions->expects($this->once())
			->method('findPresentInHouse')
			->with(1, $now - ShoppingSessionService::PRESENCE_STALE_SECONDS)
			->willReturn([
				$this->makeSession(['id' => 7, 'userId' => 'alice', 'activeStoreId' => 3, 'lastSeenAt' => 99000]),
				$this->makeSession(['id' => 8, 'userId' => 'bob', 'activeStoreId' => null, 'lastSeenAt' => 99500]),
			]);
		$this->sessionMembers->expects($this->once())
			->method('findActiveUserIdsForSessions')
			->with([7, 8])
			->willReturn([7 => ['carol']]);

		$presence = $this->svc->presence(1, $now);

		$this->assertSame([
			['userId' => 'alice', 'sessionId' => 7, 'activeStoreId' => 3, 'lastSeenAt' => 99000, 'memberIds' => ['alice', 'carol']],
			['userId' => 'bob', 'sessionId' => 8, 'activeStoreId' => null, 'lastSeenAt' => 99500, 'memberIds' => ['bob']],
		], $presence);
	}

	public function testJoinAddsMemberToLiveSession(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$this->sessions->method('findLiveByUser')->with('bob')->willReturn(null);
		$this->sessionMembers->method('findBySessionAndUser')->with(7, 'bob')->willReturn(null);
		$this->sessionMembers->expects($this->once())
			->method('insert')
			->with($this->callback(static fn (ShoppingSessionMember $m): bool
				=> $m->getSessionId() === 7 && $m->getUserId() === 'bob' && $m->getJoinedAt() === 4242))
			->willReturnArgument(0);

		$this->svc->join($session, 'bob', 4242);
	}

	public function testJoinIsIdempotentForAnExistingMember(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$member = new ShoppingSessionMember();
		$member->setSessionId(7);
		$member->setUserId('bob');
		$this->sessions->method('findLiveByUser')->with('bob')->willReturn(null);
		$this->sessionMembers->method('findBySessionAndUser')->with(7, 'bob')->willReturn($member);
		$this->sessionMembers->expects($this->never())->method('insert');
		$this->sessionMembers->expects($this->never())->method('update');

		$this->svc->join($session, 'bob', 4242);
	}

	public function testJoinReopensTheRowAfterLeaving(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$member = new ShoppingSessionMember();
		$member->setSessionId(7);
		$member->setUserId('bob');
		$member->setLeftAt(100);
		$this->sessions->method('findLiveByUser')->with('bob')->willReturn(null);
		$this->sessionMembers->method('findBySessionAndUser')->with(7, 'bob')->willReturn($member);
		$this->sessionMembers->expects($this->never())->method('insert');
		$this->sessionMembers->expects($this->once())->method('update')->willReturnArgument(0);

		$this->svc->join($session, 'bob', 4242);

		$this->assertNull($member->getLeftAt());
		$this->assertSame(4242, $member->getJoinedAt());
	}

	public function testJoinMovesTheShopperOutOfADifferentJoinedTrip(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$previous = new ShoppingSessionMember();
		$previous->setSessionId(3);
		$previous->setUserId('bob');
		$this->sessions->method('findLiveByUser')->with('bob')->willReturn(null);
		$this->sessionMembers->method('findLiveJoinedSessionId')->with('bob')->willReturn(3);
		$this->sessionMembers->method('findBySessionAndUser')->willReturnMap([
			[3, 'bob', $previous],
			[7, 'bob', null],
		]);
		$this->sessionMembers->expects($this->once())->method('update')->willReturnArgument(0);
		$this->sessionMembers->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->svc->join($session, 'bob', 4242);

		$this->assertSame(4242, $previous->getLeftAt());
	}

	public function testJoinIsANoopForTheSessionOwner(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$this->sessionMembers->expects($this->never())->method('insert');

		$this->svc->join($session, 'alice', 4242);
	}

	public function testJoinConflictsWhenTheJoinerHasTheirOwnLiveTrip(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$own = $this->makeSession(['id' => 9, 'userId' => 'bob']);
		$this->sessions->method('findLiveByUser')->with('bob')->willReturn($own);
		$this->sessionMembers->expects($this->never())->method('insert');

		$this->expectException(ShoppingSessionConflictException::class);
		$this->svc->join($session, 'bob', 4242);
	}

	public function testJoinConflictsWhenTheSessionIsClosed(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice', 'closedAt' => 500]);
		$this->sessionMembers->expects($this->never())->method('insert');

		$this->expectException(ShoppingSessionConflictException::class);
		$this->svc->join($session, 'bob', 4242);
	}

	public function testClosingASharedTripReleasesEveryMember(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$this->sessionItems->method('findBySession')->willReturn([]);
		$this->sessions->method('update')->willReturnArgument(0);
		$this->sessionMembers->expects($this->once())->method('markAllLeft')->with(7, $this->isType('int'));

		$this->svc->close($session);
	}

	public function testLeaveStampsTheMemberRowWithoutClosingTheTrip(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$member = new ShoppingSessionMember();
		$member->setSessionId(7);
		$member->setUserId('bob');
		$this->sessionMembers->method('findBySessionAndUser')->with(7, 'bob')->willReturn($member);
		$this->sessionMembers->expects($this->once())->method('update')->willReturnArgument(0);
		$this->sessions->expects($this->never())->method('update');

		$this->svc->leave($session, 'bob', 900);

		$this->assertSame(900, $member->getLeftAt());
	}

	public function testTheStarterCannotLeaveTheirOwnTrip(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->leave($session, 'alice', 900);
	}

	public function testFindCurrentForUserFallsBackToAJoinedTrip(): void {
		$joined = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$this->sessions->method('findLiveByUser')->with('bob')->willReturn(null);
		$this->sessionMembers->method('findLiveJoinedSessionId')->with('bob')->willReturn(7);
		$this->sessions->method('findById')->with(7)->willReturn($joined);

		$this->assertSame($joined, $this->svc->findCurrentForUser('bob'));
	}

	public function testIsMemberCoversOwnerAndJoinedHousemate(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice']);
		$member = new ShoppingSessionMember();
		$member->setSessionId(7);
		$member->setUserId('bob');
		$this->sessionMembers->method('findBySessionAndUser')->willReturnMap([
			[7, 'bob', $member],
			[7, 'carol', null],
		]);

		$this->assertTrue($this->svc->isMember($session, 'alice'));
		$this->assertTrue($this->svc->isMember($session, 'bob'));
		$this->assertFalse($this->svc->isMember($session, 'carol'));
	}

	public function testHasShoppedCountsAHousemateWhoLeft(): void {
		$session = $this->makeSession(['id' => 7, 'userId' => 'alice', 'closedAt' => 500]);
		$left = new ShoppingSessionMember();
		$left->setSessionId(7);
		$left->setUserId('bob');
		$left->setLeftAt(400);
		$this->sessionMembers->method('findBySessionAndUser')->willReturnMap([
			[7, 'bob', $left],
			[7, 'carol', null],
		]);

		$this->assertTrue($this->svc->hasShopped($session, 'alice'));
		$this->assertTrue($this->svc->hasShopped($session, 'bob'));
		$this->assertFalse($this->svc->hasShopped($session, 'carol'));
	}

	public function testSetPrivacyPersistsFlag(): void {
		$session = $this->makeSession(['id' => 5, 'isPrivate' => false]);
		$this->sessions->expects($this->once())->method('update')->willReturnArgument(0);

		$updated = $this->svc->setPrivacy($session, true);
		$this->assertTrue($updated->getIsPrivate());
	}

	public function testATripThatShopsAPrivateListStartsPrivate(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 42);
			return $s;
		});

		$this->assertTrue($this->svc->create(1, 'alice', [10, self::PRIVATE_LIST_ID], [], true)->getIsPrivate());
	}

	public function testATripOfHouseListsStartsShared(): void {
		$this->sessions->method('findLiveByUser')->willReturn(null);
		$this->sessions->method('insert')->willReturnCallback(function (ShoppingSession $s) {
			$ref = new \ReflectionProperty($s, 'id');
			$ref->setValue($s, 42);
			return $s;
		});

		$this->assertFalse($this->svc->create(1, 'alice', [10], [], true)->getIsPrivate());
	}

	public function testATripThatShopsAPrivateListCannotBeShared(): void {
		$session = $this->makeSession(['id' => 5, 'isPrivate' => true]);
		$this->sessionLists->method('findListIdsForSession')->with(5)->willReturn([10, self::PRIVATE_LIST_ID]);
		$this->sessions->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->setPrivacy($session, false);
	}

	public function testGetWrapsMissingInNotFound(): void {
		$this->sessions->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->expectException(NotFoundException::class);
		$this->svc->get(123);
	}
}
