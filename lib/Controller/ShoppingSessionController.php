<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Controller;

use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ItemStoreMapper;
use OCA\Pantry\Db\ShoppingSession;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Exception\ShoppingSessionConflictException;
use OCA\Pantry\Permission\Permission;
use OCA\Pantry\ResponseDefinitions;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\HouseAuthService;
use OCA\Pantry\Service\PermissionService;
use OCA\Pantry\Service\ShoppingSessionService;
use OCA\Pantry\Service\StockLinkService;
use OCA\Pantry\Service\StoreService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Shopping Mode — session lifecycle (create/current/advance/close/abort/undo), the live
 * store-narrowed shopping list, per-store check logging, and the review + price
 * totals. Checking an item off marks it done and records it in the session log
 * against the active store.
 *
 * @psalm-import-type PantryShoppingSession from ResponseDefinitions
 * @psalm-import-type PantryListItem from ResponseDefinitions
 * @psalm-import-type PantryShoppingCheckResult from ResponseDefinitions
 * @psalm-import-type PantryShoppingReview from ResponseDefinitions
 * @psalm-import-type PantryShoppingHistoryRow from ResponseDefinitions
 * @psalm-import-type PantryShoppingPresenceEntry from ResponseDefinitions
 * @psalm-import-type PantryShoppingUndo from ResponseDefinitions
 * @psalm-import-type PantrySuccess from ResponseDefinitions
 * @psalm-api
 */
final class ShoppingSessionController extends OCSController {
	use TranslatesDomainExceptions;

	public function __construct(
		string $appName,
		IRequest $request,
		private ShoppingSessionService $sessions,
		private ChecklistService $lists,
		private StoreService $stores,
		private PermissionService $permissions,
		private HouseAuthService $auth,
		private ItemStoreMapper $itemStores,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private StockLinkService $stockLinks,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the caller's live shopping session (across all houses)
	 *
	 * Global discovery for the one-live-session-per-user guard: lets the client
	 * offer resume without provoking a failed create. Returns null when none.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingSession|null, array{}>
	 *
	 * 200: Live session (or null) returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/shopping/sessions/current')]
	#[NoAdminRequired]
	public function current(): DataResponse {
		return $this->runAction(function (): DataResponse {
			$uid = $this->requireUid();
			$session = $this->sessions->findCurrentForUser($uid);
			return new DataResponse($session !== null ? $this->sessions->composeDto($session) : null);
		});
	}

	/**
	 * Start a shopping session in a house
	 *
	 * One live session per user, globally: if one already exists this returns
	 * 409 with that session in the body so the client can offer resume/end.
	 *
	 * Items left out of `itemIds` start the trip removed from it: they stay on
	 * their checklist and the shopper can bring any of them back mid-trip.
	 *
	 * @param int $houseId House id.
	 * @param list<int> $listIds Checklist ids in scope (at least one).
	 * @param list<int> $storeIds Ordered store sequence (may be empty).
	 * @param bool $includeUnassigned Keep buy-anywhere items when narrowing by store.
	 * @param list<int>|null $itemIds Items to shop; null or empty shops every item in scope.
	 * @param bool $allStores Shop every store in `storeIds` from one combined list instead of one store at a time.
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_CONFLICT, PantryShoppingSession, array{}>
	 *
	 * 200: Session started
	 * 409: A live session already exists
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function create(int $houseId, array $listIds = [], array $storeIds = [], bool $includeUnassigned = true, ?array $itemIds = null, bool $allStores = false): DataResponse {
		return $this->runAction(function () use ($houseId, $listIds, $storeIds, $includeUnassigned, $itemIds, $allStores): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);

			$listIds = array_values(array_unique(array_map('intval', $listIds)));
			foreach ($listIds as $listId) {
				$list = $this->lists->getList($listId);
				$this->assertInHouse($list->getHouseId(), $houseId);
				if (!$this->permissions->canAccessList($houseId, $uid, $listId)) {
					throw new ForbiddenException('No access to list ' . $listId);
				}
			}
			$storeIds = array_map('intval', $storeIds);
			$this->stores->assertStoresInHouse($houseId, $storeIds);
			$itemIds = $itemIds === null ? null : array_values(array_unique(array_map('intval', $itemIds)));

			try {
				$session = $this->sessions->create($houseId, $uid, $listIds, $storeIds, $includeUnassigned, $itemIds, $allStores);
			} catch (ShoppingSessionConflictException $e) {
				return new DataResponse($this->sessions->composeDto($e->getSession()), Http::STATUS_CONFLICT);
			}
			return new DataResponse($this->sessions->composeDto($session));
		});
	}

	/**
	 * Set the active store of a shopping session
	 *
	 * The target store must be part of the session's planned sequence. The
	 * client may move forward or back; "next" is computed client-side.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int $storeId Store to make active.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingSession, array{}>
	 *
	 * 200: Active store set
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/advance')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function advance(int $houseId, int $sessionId, int $storeId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $storeId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$updated = $this->sessions->advance($session, $storeId);
			return new DataResponse($this->sessions->composeDto($updated));
		});
	}

	/**
	 * Close a shopping session
	 *
	 * Checks off every item checked on the trip, then stamps `closed_at`.
	 * Closing an already-closed session returns 409 (no reopen).
	 *
	 * `putAway` says where the items ticked on this trip were put away: each
	 * entry replaces what that item's tick restocked with the inventories and
	 * amounts given (an item an inventory does not have yet is added to it), and
	 * an empty `storages` list takes it back out of stock. Items left out keep
	 * what their tick restocked.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param list<array{itemId: int, storages: list<array{listId: int, amount?: float}>}> $putAway Where ticked items were put away. Without an amount, the inventory item is filled to its target.
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_CONFLICT, PantryShoppingSession, array{}>
	 *
	 * 200: Session closed
	 * 409: Session was already closed
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/close')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function close(int $houseId, int $sessionId, array $putAway = []): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $putAway): DataResponse {
			$uid = $this->requireUid();
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$picks = $this->putAwayPicks($houseId, $uid, $putAway);
			try {
				$closed = $this->sessions->close($session, $picks, $uid);
			} catch (ShoppingSessionConflictException $e) {
				return new DataResponse($this->sessions->composeDto($e->getSession()), Http::STATUS_CONFLICT);
			}
			return new DataResponse($this->sessions->composeDto($closed));
		});
	}

	/**
	 * Cancel a shopping session
	 *
	 * Ends the trip for everyone on it without checking anything off: every
	 * item checked on the trip stays as it is on its list, and no inventory is
	 * restocked. The trip stays in history, marked cancelled, with no totals.
	 * Cancelling a session that already ended returns 409 with it in the body.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_CONFLICT, PantryShoppingSession, array{}>
	 *
	 * 200: Session cancelled
	 * 409: Session had already ended
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/abort')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function abort(int $houseId, int $sessionId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			try {
				$aborted = $this->sessions->abort($session);
			} catch (ShoppingSessionConflictException $e) {
				return new DataResponse($this->sessions->composeDto($e->getSession()), Http::STATUS_CONFLICT);
			}
			return new DataResponse($this->sessions->composeDto($aborted));
		});
	}

	/**
	 * Undo a finished shopping trip
	 *
	 * Walks back everything finishing the trip did: each item it checked off is
	 * unchecked again (and brought back from the trash if checking it off
	 * deleted it), and what it restocked or put away is taken back out of the
	 * inventories, never below empty. An item changed since the trip is left as
	 * it is and listed in `skipped` — `changed` when it was unchecked, checked
	 * again, reopened or archived since, `gone` when it was deleted for good.
	 * The trip stays in history, marked undone, with no totals.
	 *
	 * Anyone who shopped the trip may undo it. Undoing a live, cancelled or
	 * already-undone trip returns 409 with the session in the body.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingUndo, array{}>|DataResponse<Http::STATUS_CONFLICT, PantryShoppingSession, array{}>
	 *
	 * 200: Trip undone
	 * 409: Trip is live, cancelled or already undone
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/undo')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function undo(int $houseId, int $sessionId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId): DataResponse {
			$uid = $this->requireUid();
			$session = $this->loadShoppedSession($sessionId, $houseId);
			try {
				$result = $this->sessions->undo($session, $uid);
			} catch (ShoppingSessionConflictException $e) {
				return new DataResponse($this->sessions->composeDto($e->getSession()), Http::STATUS_CONFLICT);
			}
			return new DataResponse([
				'session' => $this->sessions->composeDto($result['session']),
				'reverted' => $result['reverted'],
				'skipped' => $result['skipped'],
			]);
		});
	}

	/**
	 * Validate where ticked items are put away, merging repeat picks of one
	 * inventory and dropping zero amounts. Putting away is part of ticking, so
	 * it takes the same right, plus access to every inventory picked.
	 *
	 * @param array<array-key, mixed> $putAway
	 * @return array<int, list<array{listId: int, amount: float|null}>> Checklist item id → picks.
	 */
	private function putAwayPicks(int $houseId, string $uid, array $putAway): array {
		if ($putAway === []) {
			return [];
		}
		if (!$this->permissions->can($houseId, $uid, 'canCheckItems')) {
			throw new ForbiddenException('Missing capability: canCheckItems');
		}
		$out = [];
		foreach ($putAway as $entry) {
			$itemId = is_array($entry) ? (int)($entry['itemId'] ?? 0) : 0;
			$storages = is_array($entry) ? ($entry['storages'] ?? []) : null;
			if ($itemId <= 0 || !is_array($storages)) {
				throw new \InvalidArgumentException('Each put-away entry needs an item id and a list of storages');
			}
			/** @var array<int, float|null> $byList */
			$byList = [];
			foreach ($storages as $storage) {
				$listId = is_array($storage) ? (int)($storage['listId'] ?? 0) : 0;
				$raw = is_array($storage) ? ($storage['amount'] ?? null) : null;
				if ($listId <= 0 || ($raw !== null && (!is_numeric($raw) || (float)$raw < 0))) {
					throw new \InvalidArgumentException('Each storage needs an inventory id and an amount of 0 or more');
				}
				if (!$this->permissions->canAccessList($houseId, $uid, $listId)) {
					throw new ForbiddenException('No access to that inventory');
				}
				$amount = $raw === null ? null : (float)$raw;
				if ($amount === 0.0) {
					continue;
				}
				$byList[$listId] = array_key_exists($listId, $byList)
					? ($byList[$listId] === null || $amount === null ? null : $byList[$listId] + $amount)
					: $amount;
			}
			$out[$itemId] = array_map(
				static fn (int $listId, ?float $amount): array => ['listId' => $listId, 'amount' => $amount],
				array_keys($byList),
				array_values($byList),
			);
		}
		return $out;
	}

	/**
	 * Join a housemate's shopping session
	 *
	 * Shops the same trip rather than starting a parallel one: both shoppers see
	 * the same items, checks land in the same log, and whoever ends the trip ends
	 * it for everyone. The trip must be live and not private.
	 *
	 * A caller who still has a live trip of their own gets 409 with that trip in
	 * the body — end it first, then join.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id to join.
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_CONFLICT, PantryShoppingSession, array{}>
	 *
	 * 200: Joined the session
	 * 409: The caller has a live session, or the target session is closed
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/join')]
	#[NoAdminRequired]
	#[Permission(['canCheckItems'])]
	public function join(int $houseId, int $sessionId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId): DataResponse {
			$session = $this->loadJoinableSession($sessionId, $houseId);
			try {
				$joined = $this->sessions->join($session, $this->requireUid());
			} catch (ShoppingSessionConflictException $e) {
				return new DataResponse($this->sessions->composeDto($e->getSession()), Http::STATUS_CONFLICT);
			}
			return new DataResponse($this->sessions->composeDto($joined));
		});
	}

	/**
	 * Leave a shopping session you joined
	 *
	 * Steps out without ending the trip for the others. The shopper who started
	 * the trip cannot leave it — closing it is the only way out.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id to leave.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Left the session
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/leave')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function leave(int $houseId, int $sessionId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$this->sessions->leave($session, $this->requireUid());
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * List the items to shop for a session
	 *
	 * Unchecked, in-scope items narrowed by the active store, ordered by
	 * category then item sort order (uncategorized last). Flat array — the
	 * client groups by category. Re-query on each poll and after advancing.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int<1, 1000>|null $limit Maximum number of items to return; all when omitted.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryListItem>, array{}>
	 *
	 * 200: Items returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/items')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function items(int $houseId, int $sessionId, ?int $limit = null): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $limit): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$items = self::limitList($this->sessions->itemsForSession($session), $limit);
			return new DataResponse($this->serializeItems($items));
		});
	}

	/**
	 * Items removed from this shopping session
	 *
	 * The items skipped from this trip, still on the checklist and recoverable
	 * via unskip. Flat array — the client renders them in a "Removed" section
	 * with a restore action. Survives reloads (the still-to-buy list excludes
	 * them, so without this the shopper would lose sight of them).
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int<1, 1000>|null $limit Maximum number of items to return; all when omitted.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryListItem>, array{}>
	 *
	 * 200: Removed items returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/items/removed')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function removedItems(int $houseId, int $sessionId, ?int $limit = null): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $limit): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$items = self::limitList($this->sessions->removedItemsForSession($session), $limit);
			return new DataResponse($this->serializeItems($items));
		});
	}

	/**
	 * Check an item off during a shopping session
	 *
	 * Records the check in the session log against the active store. The item
	 * is checked off on its list when the trip is finished.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int $itemId Item id (must be in the session's scope).
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingCheckResult, array{}>
	 *
	 * 200: Item checked
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/items/{itemId}/check')]
	#[NoAdminRequired]
	#[Permission(['canCheckItems'])]
	public function checkItem(int $houseId, int $sessionId, int $itemId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $itemId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$this->assertItemInScope($session, $itemId);
			$this->sessions->checkItem($session, $itemId, $this->requireUid());
			return new DataResponse($this->checkResult());
		});
	}

	/**
	 * Undo an item check during a shopping session
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int $itemId Item id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingCheckResult, array{}>
	 *
	 * 200: Item unchecked
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/items/{itemId}/uncheck')]
	#[NoAdminRequired]
	#[Permission(['canCheckItems'])]
	public function uncheckItem(int $houseId, int $sessionId, int $itemId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $itemId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$this->sessions->uncheckItem($session, $itemId);
			return new DataResponse($this->checkResult());
		});
	}

	/**
	 * A trip's check touches no stock until the trip is finished, so there is
	 * nothing to report.
	 *
	 * @return PantryShoppingCheckResult
	 */
	private function checkResult(): array {
		return [
			'success' => true,
			'restock' => null,
			'restocked' => [],
			'restockUndone' => [],
			'restockSync' => [],
		];
	}

	/**
	 * Skip an item for this shopping session only
	 *
	 * Hides the item from this trip's shopping list without marking it done or
	 * removing it from the checklist. Reversible via unskip.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int $itemId Item id (must be in the session's scope).
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Item skipped
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/items/{itemId}/skip')]
	#[NoAdminRequired]
	#[Permission(['canCheckItems'])]
	public function skipItem(int $houseId, int $sessionId, int $itemId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $itemId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$this->assertItemInScope($session, $itemId);
			$this->sessions->skipItem($session, $itemId);
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Undo a skip during a shopping session
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int $itemId Item id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Item unskipped
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/items/{itemId}/unskip')]
	#[NoAdminRequired]
	#[Permission(['canCheckItems'])]
	public function unskipItem(int $houseId, int $sessionId, int $itemId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $itemId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$this->sessions->unskipItem($session, $itemId);
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Review a shopping session
	 *
	 * Items checked this trip grouped by the store they were checked at, each
	 * with a per-currency estimate, no-price count and any amended billed total;
	 * plus the blended grand total and a soft count of items still unchecked.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingReview, array{}>
	 *
	 * 200: Review returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/review')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function review(int $houseId, int $sessionId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			return new DataResponse($this->sessions->review($session));
		});
	}

	/**
	 * List closed shopping trips (history)
	 *
	 * Read-only history of finished trips, newest first. `scope=mine` (default)
	 * shows the trips the caller started or joined; `scope=house` adds housemates'
	 * non-private trips.
	 * Each row carries the store-sequence names, checked-item count, and a
	 * per-currency grand total collapsed to a single figure.
	 * `q` narrows the list to trips where every word of it appears in a store
	 * name, the name of an item bought, or the name of someone who shopped,
	 * ignoring case, word order, accents and diacritics; `limit` and `offset`
	 * then page through the matches.
	 *
	 * @param int $houseId House id.
	 * @param 'mine'|'house' $scope Whose trips to include.
	 * @param int<1, 100> $limit Page size (default 30).
	 * @param int $offset Rows to skip.
	 * @param string $q Search text; empty lists every trip.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryShoppingHistoryRow>, array{}>
	 *
	 * 200: History returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/shopping/sessions/history')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function history(int $houseId, string $scope = 'mine', int $limit = 30, int $offset = 0, string $q = ''): DataResponse {
		return $this->runAction(function () use ($houseId, $scope, $limit, $offset, $q): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$scope = $scope === 'house' ? 'house' : 'mine';
			$limit = max(1, min(100, $limit));
			$offset = max(0, $offset);
			return new DataResponse($this->sessions->history($houseId, $uid, $scope, $limit, $offset, $q));
		});
	}

	/**
	 * Read-only summary of a shopping trip
	 *
	 * The history detail view: the same grouped review computation as `/review`,
	 * exposed under its own route so history's read-only intent stays independent
	 * of the mid-trip amend contract. Viewable by anyone who shopped the trip, or
	 * by any house member when the trip is not private.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingReview, array{}>
	 *
	 * 200: Summary returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/summary')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function summary(int $houseId, int $sessionId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId): DataResponse {
			$session = $this->loadViewableSession($sessionId, $houseId);
			return new DataResponse($this->sessions->review($session));
		});
	}

	/**
	 * Delete a shopping trip from history
	 *
	 * Permanently removes a closed trip and everything logged against it. Only the
	 * shopper who started the trip may delete it. A live trip returns 409 with the
	 * session in the body — end it first.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>|DataResponse<Http::STATUS_CONFLICT, PantryShoppingSession, array{}>
	 *
	 * 200: Trip deleted
	 * 409: The trip is still live
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function destroy(int $houseId, int $sessionId): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId): DataResponse {
			$session = $this->loadOwnedSession($sessionId, $houseId);
			try {
				$this->sessions->delete($session);
			} catch (ShoppingSessionConflictException $e) {
				return new DataResponse($this->sessions->composeDto($e->getSession()), Http::STATUS_CONFLICT);
			}
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Presence heartbeat for a house
	 *
	 * Stamps the caller's live-session `last_seen_at` (if their trip is in this
	 * house) and returns the current house presence in the same round-trip. Pure
	 * liveness — it does not change the active store.
	 *
	 * @param int $houseId House id.
	 * @param int<1, 1000>|null $limit Maximum number of presence entries to return; all when omitted.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryShoppingPresenceEntry>, array{}>
	 *
	 * 200: Presence returned
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/shopping/presence/heartbeat')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function heartbeat(int $houseId, ?int $limit = null): DataResponse {
		return $this->runAction(function () use ($houseId, $limit): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$this->sessions->heartbeat($houseId, $uid);
			return new DataResponse(self::limitList($this->sessions->presence($houseId), $limit));
		});
	}

	/**
	 * Read the current shopping presence in a house
	 *
	 * The live, fresh (within the ~15-min cutoff), opted-in trips in the house,
	 * each attributed to its active store. Read-only and requires no live session,
	 * so a housemate at home can see a trip is underway.
	 *
	 * @param int $houseId House id.
	 * @param int<1, 1000>|null $limit Maximum number of presence entries to return; all when omitted.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryShoppingPresenceEntry>, array{}>
	 *
	 * 200: Presence returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/shopping/presence')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function presence(int $houseId, ?int $limit = null): DataResponse {
		return $this->runAction(function () use ($houseId, $limit): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			return new DataResponse(self::limitList($this->sessions->presence($houseId), $limit));
		});
	}

	/**
	 * Toggle "shop privately" on a shopping session
	 *
	 * A per-trip visibility opt-out: a private trip is hidden from housemates'
	 * presence and history. Owner-only.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param bool $isPrivate Whether the trip is private.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingSession, array{}>
	 *
	 * 200: Privacy updated
	 */
	#[ApiRoute(verb: 'PATCH', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/privacy')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function setPrivacy(int $houseId, int $sessionId, bool $isPrivate): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $isPrivate): DataResponse {
			$session = $this->loadOwnedSession($sessionId, $houseId);
			$updated = $this->sessions->setPrivacy($session, $isPrivate);
			return new DataResponse($this->sessions->composeDto($updated));
		});
	}

	/**
	 * Amend the actual paid amount for a store in a session
	 *
	 * The totals belong to the trip, not to the shopper who started it: anyone
	 * shopping it may correct what was paid at a till they stood at. Once the
	 * trip closes its joined members are no longer on it, leaving the starter
	 * as the only one who can amend a finished trip.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param int $storeId Store id (must be in the session's sequence).
	 * @param float|null $billedTotal Actual paid; null (or negative) clears it.
	 * @param string|null $billedCurrency Currency of the amount.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingSession, array{}>
	 *
	 * 200: Store billed amount amended
	 */
	#[ApiRoute(verb: 'PATCH', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}/stores/{storeId}')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function amendStoreBilled(int $houseId, int $sessionId, int $storeId, ?float $billedTotal = null, ?string $billedCurrency = null): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $storeId, $billedTotal, $billedCurrency): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$this->sessions->amendStoreBilled($session, $storeId, $billedTotal, $billedCurrency);
			return new DataResponse($this->sessions->composeDto($session));
		});
	}

	/**
	 * Amend the storeless-session grand total
	 *
	 * Amendable by anyone shopping the trip, on the same terms as a store's
	 * total.
	 *
	 * @param int $houseId House id.
	 * @param int $sessionId Session id.
	 * @param float|null $billedTotal Actual paid; null (or negative) clears it.
	 * @param string|null $billedCurrency Currency of the amount.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryShoppingSession, array{}>
	 *
	 * 200: Session billed amount amended
	 */
	#[ApiRoute(verb: 'PATCH', url: '/api/houses/{houseId}/shopping/sessions/{sessionId}')]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function amendSessionBilled(int $houseId, int $sessionId, ?float $billedTotal = null, ?string $billedCurrency = null): DataResponse {
		return $this->runAction(function () use ($houseId, $sessionId, $billedTotal, $billedCurrency): DataResponse {
			$session = $this->loadJoinedSession($sessionId, $houseId);
			$updated = $this->sessions->amendSessionBilled($session, $billedTotal, $billedCurrency);
			return new DataResponse($this->sessions->composeDto($updated));
		});
	}

	/**
	 * Assert the item belongs to one of the session's scope lists.
	 */
	private function assertItemInScope(ShoppingSession $session, int $itemId): void {
		$item = $this->lists->getItem($itemId);
		$listIds = $this->sessions->listIdsForSession((int)$session->getId());
		if (!in_array((int)$item->getListId(), $listIds, true)) {
			throw new NotFoundException('Item is not part of this session');
		}
	}

	/**
	 * Load a session and assert it belongs to this house and to the caller.
	 * Reserved for actions only the shopper who started the trip may take.
	 */
	private function loadOwnedSession(int $sessionId, int $houseId): ShoppingSession {
		$uid = $this->requireUid();
		$this->auth->requireMember($houseId, $uid);
		$session = $this->sessions->get($sessionId);
		if ($session->getHouseId() !== $houseId || $session->getUserId() !== $uid) {
			throw new NotFoundException('Shopping session not found');
		}
		return $session;
	}

	/**
	 * Load a session the caller is shopping — as its starter or as a housemate
	 * who joined it. The gate for everything done *during* a trip, so a joined
	 * housemate checks items, advances stores and ends the trip exactly as the
	 * starter does.
	 */
	private function loadJoinedSession(int $sessionId, int $houseId): ShoppingSession {
		$uid = $this->requireUid();
		$this->auth->requireMember($houseId, $uid);
		$session = $this->sessions->get($sessionId);
		if ($session->getHouseId() !== $houseId || !$this->sessions->isMember($session, $uid)) {
			throw new NotFoundException('Shopping session not found');
		}
		return $session;
	}

	/**
	 * Load a session the caller took part in, as its starter or as a housemate
	 * who joined it, even after the trip ended and they left it.
	 */
	private function loadShoppedSession(int $sessionId, int $houseId): ShoppingSession {
		$uid = $this->requireUid();
		$this->auth->requireMember($houseId, $uid);
		$session = $this->sessions->get($sessionId);
		if ($session->getHouseId() !== $houseId || !$this->sessions->hasShopped($session, $uid)) {
			throw new NotFoundException('Shopping session not found');
		}
		return $session;
	}

	/**
	 * Load a session the caller may join: in this house, and visible to them.
	 * A private trip is not offered to housemates, so it cannot be joined either
	 * — the same predicate that hides it from presence and history.
	 */
	private function loadJoinableSession(int $sessionId, int $houseId): ShoppingSession {
		$uid = $this->requireUid();
		$this->auth->requireMember($houseId, $uid);
		$session = $this->sessions->get($sessionId);
		if ($session->getHouseId() !== $houseId) {
			throw new NotFoundException('Shopping session not found');
		}
		if ($session->getUserId() !== $uid && $session->getIsPrivate()) {
			throw new NotFoundException('Shopping session not found');
		}
		return $session;
	}

	/**
	 * Load a session for read-only viewing (history detail): house member, and
	 * either a trip the caller shopped or a non-private one. Unlike
	 * loadOwnedSession, a housemate may view another member's non-private trip.
	 */
	private function loadViewableSession(int $sessionId, int $houseId): ShoppingSession {
		$uid = $this->requireUid();
		$this->auth->requireMember($houseId, $uid);
		$session = $this->sessions->get($sessionId);
		if ($session->getHouseId() !== $houseId) {
			throw new NotFoundException('Shopping session not found');
		}
		if ($session->getIsPrivate() && !$this->sessions->hasShopped($session, $uid)) {
			throw new NotFoundException('Shopping session not found');
		}
		return $session;
	}

	private function assertInHouse(int $entityHouseId, int $houseId): void {
		if ($entityHouseId !== $houseId) {
			throw new NotFoundException('Resource does not belong to this house');
		}
	}

	/**
	 * Serialize items, embedding each item's attached store ids in one batched
	 * query. A store-lookup failure degrades to empty store lists rather than
	 * failing the request (mirrors ChecklistController).
	 *
	 * @param ChecklistItem[] $items
	 * @return list<array<string, mixed>>
	 */
	private function serializeItems(array $items): array {
		$ids = array_map(static fn ($i) => (int)$i->getId(), $items);
		try {
			$storeMap = $this->itemStores->findStoreIdsForItems($ids);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to load store ids for shopping items; serializing without stores', ['exception' => $e]);
			$storeMap = [];
		}
		try {
			$restocks = $this->stockLinks->restocksFor($items);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to load stock links for shopping items; serializing without them', ['exception' => $e]);
			$restocks = [];
		}
		return array_values(array_map(static function ($i) use ($storeMap, $restocks) {
			$data = $i->jsonSerialize();
			$data['storeIds'] = $storeMap[(int)$i->getId()] ?? [];
			$data['restocks'] = $restocks[(int)$i->getId()] ?? [];
			return $data;
		}, $items));
	}

	private function requireUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new ForbiddenException('Not authenticated');
		}
		return $user->getUID();
	}
}
