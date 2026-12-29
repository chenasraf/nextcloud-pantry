<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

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
use OCA\Pantry\Db\StoreMapper;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Exception\ShoppingSessionConflictException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;

/**
 * Orchestrates the shopping-session aggregate: the session row plus its scope
 * (checklists), its ordered store sequence, and the aggregated shopping list.
 * Lifecycle is timestamp-driven and enforced here.
 *
 * @psalm-import-type PutAwayPick from RestockService
 */
class ShoppingSessionService {
	/**
	 * Presence staleness cutoff: a live session is "present" only if
	 * its last_seen_at is within this window. Chosen forgiving (~15 min) so a
	 * ~1-min heartbeat never flickers from dropped beats, yet a genuinely-gone
	 * shopper clears well before the ~4h abandonment auto-close.
	 */
	public const PRESENCE_STALE_SECONDS = 900;

	public function __construct(
		private ShoppingSessionMapper $sessions,
		private ShoppingSessionListMapper $sessionLists,
		private ShoppingSessionStoreMapper $sessionStores,
		private ShoppingSessionItemMapper $sessionItems,
		private ShoppingSessionSkipMapper $sessionSkips,
		private ShoppingSessionMemberMapper $sessionMembers,
		private ChecklistItemMapper $items,
		private ItemStoreMapper $itemStores,
		private ItemPriceMapper $itemPrices,
		private ChecklistService $checklists,
		private StoreMapper $storeMapper,
		private RestockService $restock,
		private IUserManager $userManager,
	) {
	}

	public function get(int $sessionId): ShoppingSession {
		try {
			return $this->sessions->findById($sessionId);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Shopping session not found');
		}
	}

	/**
	 * The caller's live session, across all houses, or null. A trip they joined
	 * counts as theirs; their own trip wins if somehow both exist.
	 */
	public function findCurrentForUser(string $uid): ?ShoppingSession {
		$own = $this->sessions->findLiveByUser($uid);
		if ($own !== null) {
			return $own;
		}
		$joinedId = $this->sessionMembers->findLiveJoinedSessionId($uid);
		if ($joinedId === null) {
			return null;
		}
		try {
			return $this->sessions->findById($joinedId);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Whether the user is in this trip, as its starter or as a joined housemate.
	 */
	public function isMember(ShoppingSession $session, string $uid): bool {
		if ($session->getUserId() === $uid) {
			return true;
		}
		$member = $this->sessionMembers->findBySessionAndUser((int)$session->getId(), $uid);
		return $member !== null && $member->getLeftAt() === null;
	}

	/**
	 * Whether the user took part in this trip at any point, as its starter or
	 * as a housemate who joined it, even if they have left since.
	 */
	public function hasShopped(ShoppingSession $session, string $uid): bool {
		return $session->getUserId() === $uid
			|| $this->sessionMembers->findBySessionAndUser((int)$session->getId(), $uid) !== null;
	}

	/**
	 * Everyone in a trip: its starter first, then joined housemates by join time.
	 *
	 * @return list<string>
	 */
	public function memberUserIds(ShoppingSession $session): array {
		$uids = [$session->getUserId()];
		foreach ($this->sessionMembers->findActiveBySession((int)$session->getId()) as $member) {
			$uids[] = $member->getUserId();
		}
		return array_values(array_unique($uids));
	}

	/**
	 * Join a housemate to a live trip. Idempotent — joining a trip you are
	 * already in is a no-op rather than an error, so a double-tapped banner
	 * cannot fail. Rejoining after leaving clears `left_at` on the same row.
	 *
	 * The caller is responsible for ending the joiner's own live trip first;
	 * this throws rather than silently abandoning it.
	 *
	 * @throws ShoppingSessionConflictException when the trip is closed, or the
	 *                                          joiner still has a live trip of their own.
	 */
	public function join(ShoppingSession $session, string $uid, ?int $now = null): ShoppingSession {
		if ($session->getClosedAt() !== null) {
			throw new ShoppingSessionConflictException($session, 'Shopping session is already closed');
		}
		if ($session->getUserId() === $uid) {
			return $session;
		}
		$own = $this->sessions->findLiveByUser($uid);
		if ($own !== null) {
			throw new ShoppingSessionConflictException($own, 'End your own shopping session before joining another');
		}

		$now ??= time();
		// A shopper is on one trip at a time. Joining a second one moves them,
		// rather than leaving them listed as a shopper on a trip they walked away
		// from — which would keep showing their avatar at its store.
		$previousId = $this->sessionMembers->findLiveJoinedSessionId($uid);
		if ($previousId !== null && $previousId !== (int)$session->getId()) {
			$previous = $this->sessionMembers->findBySessionAndUser($previousId, $uid);
			if ($previous !== null) {
				$previous->setLeftAt($now);
				$this->sessionMembers->update($previous);
			}
		}

		$existing = $this->sessionMembers->findBySessionAndUser((int)$session->getId(), $uid);
		if ($existing !== null) {
			if ($existing->getLeftAt() === null) {
				return $session;
			}
			$existing->setLeftAt(null);
			$existing->setJoinedAt($now);
			$this->sessionMembers->update($existing);
			return $session;
		}

		$member = new ShoppingSessionMember();
		$member->setSessionId((int)$session->getId());
		$member->setUserId($uid);
		$member->setJoinedAt($now);
		$this->sessionMembers->insert($member);
		return $session;
	}

	/**
	 * Step out of a trip without ending it for everyone else. The starter cannot
	 * leave their own trip — closing it is the only way out.
	 */
	public function leave(ShoppingSession $session, string $uid, ?int $now = null): void {
		if ($session->getUserId() === $uid) {
			throw new \InvalidArgumentException('The shopper who started this trip cannot leave it');
		}
		$member = $this->sessionMembers->findBySessionAndUser((int)$session->getId(), $uid);
		if ($member === null || $member->getLeftAt() !== null) {
			return;
		}
		$member->setLeftAt($now ?? time());
		$this->sessionMembers->update($member);
	}

	/**
	 * Presence heartbeat: stamp the caller's live session as seen now
	 * if it belongs to this house. Pure liveness — it does not touch
	 * `active_store_id` (advancing is a separate explicit action). A caller with
	 * no live session here (or whose only live session is in another house) simply
	 * doesn't stamp; the presence read still returns.
	 */
	public function heartbeat(int $houseId, string $uid, ?int $now = null): void {
		$session = $this->findCurrentForUser($uid);
		if ($session === null || $session->getHouseId() !== $houseId) {
			return;
		}
		$now ??= time();
		$session->setLastSeenAt($now);
		$session->setUpdatedAt($now);
		$this->sessions->update($session);
	}

	/**
	 * Derived house presence: the live, fresh, opted-in sessions in the
	 * house, each attributed to its active store. Not self-filtered — the caller's
	 * own session is included; the client decides whether to render it.
	 *
	 * Each entry carries its session id and member list so a housemate can join
	 * the trip straight from the presence read.
	 *
	 * @return list<array{userId: string, sessionId: int, activeStoreId: int|null, lastSeenAt: int, memberIds: list<string>}>
	 */
	public function presence(int $houseId, ?int $now = null): array {
		$now ??= time();
		$cutoff = $now - self::PRESENCE_STALE_SECONDS;
		$sessions = $this->sessions->findPresentInHouse($houseId, $cutoff);
		$ids = array_map(static fn (ShoppingSession $s): int => (int)$s->getId(), $sessions);
		$memberMap = $this->sessionMembers->findActiveUserIdsForSessions(array_values($ids));
		$out = [];
		foreach ($sessions as $session) {
			$sessionId = (int)$session->getId();
			$out[] = [
				'userId' => $session->getUserId(),
				'sessionId' => $sessionId,
				'activeStoreId' => $session->getActiveStoreId(),
				'lastSeenAt' => (int)$session->getLastSeenAt(),
				'memberIds' => array_values(array_unique(array_merge(
					[$session->getUserId()],
					$memberMap[$sessionId] ?? [],
				))),
			];
		}
		return $out;
	}

	/**
	 * Start a trip. One live session per user globally: if one already exists,
	 * throws {@see ShoppingSessionConflictException} carrying it (→ 409) rather
	 * than auto-resuming — the client decides resume vs end-then-recreate.
	 *
	 * Scope validity (lists/stores in the house, list access) is enforced by the
	 * caller before this runs.
	 *
	 * @param int[] $listIds Non-empty set of checklist ids in scope.
	 * @param int[] $storeIds Ordered store sequence (may be empty = no narrowing).
	 * @param int[]|null $itemIds The items to shop; null or empty means all of them.
	 * @param bool $allStores Shop every store from one combined list instead of one store at a time.
	 *
	 * @throws ShoppingSessionConflictException when a live session already exists.
	 */
	public function create(int $houseId, string $uid, array $listIds, array $storeIds, bool $includeUnassigned, ?array $itemIds = null, bool $allStores = false): ShoppingSession {
		// Counts a joined housemate's trip too, so starting a second trip while
		// out shopping with someone is the same 409 as starting two of your own.
		$existing = $this->findCurrentForUser($uid);
		if ($existing !== null) {
			throw new ShoppingSessionConflictException($existing, 'A live shopping session already exists');
		}

		$listIds = array_values(array_filter(
			array_unique(array_map('intval', $listIds)),
			fn (int $listId): bool => $this->isChecklistInHouse($listId, $houseId),
		));
		if ($listIds === []) {
			throw new \InvalidArgumentException('Pick at least one checklist to shop');
		}
		$storeIds = array_values(array_unique(array_map('intval', $storeIds)));

		$now = time();
		$session = new ShoppingSession();
		$session->setHouseId($houseId);
		$session->setUserId($uid);
		// Active store is the first in the planned sequence, or none. A combined
		// trip is never at one store, so its checks log storeless.
		$session->setActiveStoreId($allStores ? null : ($storeIds[0] ?? null));
		$session->setAllStores($allStores);
		$session->setLastSeenAt($now);
		$session->setClosedAt(null);
		$session->setIncludeUnassigned($includeUnassigned);
		$session->setIsPrivate($this->includesPrivateList($listIds));
		$session->setCreatedAt($now);
		$session->setUpdatedAt($now);
		$saved = $this->sessions->insert($session);

		$sessionId = (int)$saved->getId();
		$this->sessionLists->setListsForSession($sessionId, $listIds);
		$this->sessionStores->setStoresForSession($sessionId, $storeIds);
		$this->applyItemSelection($sessionId, $listIds, $itemIds);

		return $saved;
	}

	/**
	 * Only checklists can be shopped; a list of another kind, or one outside
	 * the house, drops out of the scope.
	 */
	private function isChecklistInHouse(int $listId, int $houseId): bool {
		try {
			$list = $this->checklists->getList($listId);
		} catch (NotFoundException) {
			return false;
		}
		return $list->getHouseId() === $houseId && $list->isChecklist();
	}

	/**
	 * Whether a trip shops a private list. Such a trip is private, so its items
	 * never show in housemates' presence or history.
	 *
	 * @param int[] $listIds
	 */
	private function includesPrivateList(array $listIds): bool {
		foreach ($listIds as $listId) {
			try {
				if ($this->checklists->getList($listId, true)->isPrivate()) {
					return true;
				}
			} catch (NotFoundException) {
			}
		}
		return false;
	}

	/**
	 * Narrow a starting trip to a chosen subset of its scope by skipping
	 * everything else up front. The skip is the same one the shopper applies
	 * mid-trip, so an item left out of the plan lands in the trip's Removed
	 * section and can be brought back on the spot.
	 *
	 * A null or empty selection shops the whole scope.
	 *
	 * @param int[] $listIds
	 * @param int[]|null $itemIds
	 */
	private function applyItemSelection(int $sessionId, array $listIds, ?array $itemIds): void {
		if ($itemIds === null || $itemIds === []) {
			return;
		}
		$selected = array_fill_keys(array_map('intval', $itemIds), true);
		$now = time();
		foreach ($this->items->findForShoppingScope($listIds, null, true) as $item) {
			$itemId = $item->getId();
			if (isset($selected[$itemId])) {
				continue;
			}
			$row = new ShoppingSessionSkip();
			$row->setSessionId($sessionId);
			$row->setItemId($itemId);
			$row->setCreatedAt($now);
			$this->sessionSkips->insert($row);
		}
	}

	/**
	 * Set the active store to a member of the session's sequence. The client may
	 * move forward or back; "next" is computed client-side.
	 *
	 * @throws \InvalidArgumentException when $storeId is not in the sequence.
	 */
	public function advance(ShoppingSession $session, int $storeId): ShoppingSession {
		if ($session->getAllStores()) {
			throw new \InvalidArgumentException('A trip shopping all stores at once has no active store');
		}
		$sequence = $this->storeIdsForSession((int)$session->getId());
		if (!in_array($storeId, $sequence, true)) {
			throw new \InvalidArgumentException('Store is not part of this session');
		}
		$now = time();
		$session->setActiveStoreId($storeId);
		$session->setLastSeenAt($now);
		$session->setUpdatedAt($now);
		$this->sessions->update($session);
		return $session;
	}

	/**
	 * Check off everything checked on the trip, then stamp `closed_at`. Closing
	 * an already-closed session is a 409 (no reopen).
	 *
	 * `$putAway` maps an item ticked on this trip to the inventories its
	 * purchase goes to ({@see RestockService::putAway()}); an empty list of
	 * picks takes it back out of stock. Items left out keep what their tick
	 * restocked, as do items not ticked on this trip.
	 *
	 * @param array<int, list<PutAwayPick>> $putAway Checklist item id → picks.
	 * @throws ShoppingSessionConflictException when already closed.
	 */
	public function close(ShoppingSession $session, array $putAway = [], ?string $uid = null): ShoppingSession {
		if ($session->getClosedAt() !== null) {
			throw new ShoppingSessionConflictException($session, 'Shopping session is already closed');
		}
		$logs = $this->sessionItems->findBySession((int)$session->getId());
		if ($putAway !== [] && $uid !== null) {
			$ticked = [];
			foreach ($logs as $log) {
				$ticked[(int)$log->getItemId()] = true;
			}
			$putAway = array_intersect_key($putAway, $ticked);
			// Each item is put away in its own transaction, so a bad pick has to
			// be caught before the first one lands, not halfway through.
			foreach ($putAway as $itemId => $picks) {
				$this->restock->checkPutAway($itemId, $picks);
			}
		}
		$this->commitChecks($logs, $uid ?? $session->getUserId());
		if ($putAway !== [] && $uid !== null) {
			foreach ($putAway as $itemId => $picks) {
				$this->restock->putAway($itemId, $picks, $uid);
			}
		}
		$this->snapshotSessionItems($session);
		$now = time();
		$session->setClosedAt($now);
		$session->setLastSeenAt($now);
		$session->setUpdatedAt($now);
		$this->sessions->update($session);
		// Ending a shared trip ends it for everyone in it — no membership row
		// may outlive its session, or its holder keeps resolving to a dead trip.
		$this->sessionMembers->markAllLeft((int)$session->getId(), $now);
		return $session;
	}

	/**
	 * End a live trip without applying it: its checks are dropped rather than
	 * committed, so no list, inventory or restock is touched. The trip stays in
	 * history, marked cancelled, so a mis-tap is visible rather than silently
	 * erasing a trip.
	 *
	 * @throws ShoppingSessionConflictException when already closed.
	 */
	public function abort(ShoppingSession $session): ShoppingSession {
		if ($session->getClosedAt() !== null) {
			throw new ShoppingSessionConflictException($session, 'Shopping session is already closed');
		}
		$sessionId = (int)$session->getId();
		$this->sessionItems->deleteBySession($sessionId);
		$now = time();
		$session->setClosedAt($now);
		$session->setAbortedAt($now);
		$session->setLastSeenAt($now);
		$session->setUpdatedAt($now);
		$this->sessions->update($session);
		$this->sessionMembers->markAllLeft($sessionId, $now);
		return $session;
	}

	/**
	 * Walk a finished trip back, as if its checks had never landed: each item
	 * it checked off is unchecked, out of the trash if the check put it there,
	 * and what it restocked or put away is taken back out of stock. Each item is
	 * walked back in its own transaction ({@see RestockService::revertTick()}).
	 *
	 * An item changed since the trip — unchecked, checked again, reopened,
	 * archived — is left as it is and reported as skipped, as is one deleted
	 * for good. The trip stays in history, marked undone.
	 *
	 * @return array{session: ShoppingSession, reverted: list<int>, skipped: list<array{itemId: int, itemName: string|null, reason: 'changed'|'gone'}>}
	 * @throws ShoppingSessionConflictException when the trip is live, cancelled, or already undone.
	 */
	public function undo(ShoppingSession $session, string $uid): array {
		if ($session->getClosedAt() === null) {
			throw new ShoppingSessionConflictException($session, 'Shopping session is still live');
		}
		if ($session->getAbortedAt() !== null) {
			throw new ShoppingSessionConflictException($session, 'A cancelled shopping session checked nothing off');
		}
		if ($session->getUndoneAt() !== null) {
			throw new ShoppingSessionConflictException($session, 'Shopping session is already undone');
		}
		$reverted = [];
		$skipped = [];
		foreach ($this->sessionItems->findBySession((int)$session->getId()) as $log) {
			$itemId = (int)$log->getItemId();
			try {
				$result = $this->restock->revertTick($itemId, (int)$log->getCheckedAt(), $log->getCheckedBy(), $uid);
			} catch (DoesNotExistException|NotFoundException) {
				$skipped[] = ['itemId' => $itemId, 'itemName' => $log->getItemName(), 'reason' => 'gone'];
				continue;
			} catch (\InvalidArgumentException) {
				$result = null;
			}
			if ($result === null) {
				$skipped[] = ['itemId' => $itemId, 'itemName' => $log->getItemName(), 'reason' => 'changed'];
				continue;
			}
			$reverted[] = $itemId;
		}
		$now = time();
		$session->setUndoneAt($now);
		$session->setUpdatedAt($now);
		$this->sessions->update($session);
		return ['session' => $session, 'reverted' => $reverted, 'skipped' => $skipped];
	}

	/**
	 * Check off each logged item, once, as of when it was checked on the trip
	 * and by whoever checked it, each in its own transaction. Items gone,
	 * archived or already done since are skipped, so one of them never stops
	 * the trip from closing.
	 *
	 * @param ShoppingSessionItem[] $logs
	 * @param string $uid Credited for checks logged without a checker.
	 */
	private function commitChecks(array $logs, string $uid): void {
		foreach ($logs as $log) {
			$itemId = (int)$log->getItemId();
			try {
				$item = $this->items->findById($itemId);
				if ($item->getArchivedAt() !== null || $item->getDone()) {
					continue;
				}
				$this->restock->toggle($itemId, $log->getCheckedBy() ?? $uid, true, $log->getCheckedAt());
			} catch (DoesNotExistException|NotFoundException|\InvalidArgumentException) {
				continue;
			}
		}
	}

	/**
	 * Auto-close abandoned live sessions: those whose last activity
	 * (`last_seen_at`) predates now − $idleSeconds. An idle trip is one whose
	 * shopper forgot to finish it, so its checks are committed as a finish
	 * would. The trip is stamped closed at its last-seen time (the truthful
	 * end), so its history duration reflects real activity rather than when the
	 * job happened to run. Runs from the lifecycle
	 * {@see \OCA\Pantry\BackgroundJob\ShoppingSessionLifecycleJob}.
	 *
	 * @return int Number of sessions closed.
	 */
	public function closeIdleSessions(int $idleSeconds, ?int $now = null): int {
		$now ??= time();
		$cutoff = $now - $idleSeconds;
		$stale = $this->sessions->findIdleLive($cutoff);
		foreach ($stale as $session) {
			$this->commitChecks($this->sessionItems->findBySession((int)$session->getId()), $session->getUserId());
			$this->snapshotSessionItems($session);
			$session->setClosedAt((int)$session->getLastSeenAt());
			$session->setUpdatedAt($now);
			$this->sessions->update($session);
			$this->sessionMembers->markAllLeft((int)$session->getId(), $now);
		}
		return count($stale);
	}

	/**
	 * Retention purge: permanently delete closed sessions whose
	 * `closed_at` predates now − $retentionDays, cascading their child rows
	 * (lists/stores/items). A retention of 0 (or less) means "keep forever" and
	 * short-circuits. Runs as the second pass of the lifecycle job.
	 *
	 * @return int Number of sessions purged.
	 */
	public function purgeAgedSessions(int $retentionDays, ?int $now = null): int {
		if ($retentionDays <= 0) {
			return 0;
		}
		$now ??= time();
		$cutoff = $now - $retentionDays * 86400;
		$aged = $this->sessions->findClosedBefore($cutoff);
		foreach ($aged as $session) {
			$this->deleteWithChildren($session);
		}
		return count($aged);
	}

	/**
	 * Permanently delete a closed trip from history, with its child rows. A live
	 * trip is refused: deleting it would pull the session out from under anyone
	 * still shopping it.
	 *
	 * @throws ShoppingSessionConflictException when the session is still live.
	 */
	public function delete(ShoppingSession $session): void {
		if ($session->getClosedAt() === null) {
			throw new ShoppingSessionConflictException($session, 'Shopping session is still live');
		}
		$this->deleteWithChildren($session);
	}

	private function deleteWithChildren(ShoppingSession $session): void {
		$sessionId = (int)$session->getId();
		$this->sessionMembers->deleteBySession($sessionId);
		$this->sessionItems->deleteBySession($sessionId);
		$this->sessionSkips->deleteBySession($sessionId);
		$this->sessionStores->deleteBySession($sessionId);
		$this->sessionLists->deleteBySession($sessionId);
		$this->sessions->delete($session);
	}

	/**
	 * The in-scope items still to shop, ordered: narrowed to the active store,
	 * or — on a trip shopping all stores at once — to any store in its
	 * sequence. Items checked on this trip are not done until it is finished,
	 * so the trip's log leaves them out. Flat array; the client groups by
	 * category.
	 *
	 * @return ChecklistItem[]
	 */
	public function itemsForSession(ShoppingSession $session): array {
		$sessionId = (int)$session->getId();
		$listIds = $this->sessionLists->findListIdsForSession($sessionId);
		$storeIds = $session->getAllStores() ? $this->storeIdsForSession($sessionId) : [];
		// A combined trip with no stores picked narrows nothing, like any
		// storeless trip.
		$items = $storeIds !== []
			? $this->items->findForShoppingStores($listIds, $storeIds, $session->getIncludeUnassigned())
			: $this->items->findForShoppingScope(
				$listIds,
				$session->getActiveStoreId(),
				$session->getIncludeUnassigned(),
			);
		// Drop items the shopper skipped from this trip (kept on the list, not
		// marked done — the skip is session-scoped and reversible) and those
		// already in the cart.
		$hidden = array_fill_keys([
			...$this->sessionSkips->findItemIdsForSession($sessionId),
			...$this->checkedItemIds($sessionId),
		], true);
		if ($hidden !== []) {
			$items = array_values(array_filter(
				$items,
				static fn (ChecklistItem $item) => !isset($hidden[(int)$item->getId()]),
			));
		}
		$this->attachPrices($items);
		return $items;
	}

	/**
	 * @return list<int> The items checked on this trip.
	 */
	private function checkedItemIds(int $sessionId): array {
		return array_map(
			static fn (ShoppingSessionItem $log): int => (int)$log->getItemId(),
			$this->sessionItems->findBySession($sessionId),
		);
	}

	/**
	 * Attach each item's prices (bulk-loaded) so per-store resolution and
	 * serialization have them. A lookup failure leaves items price-less rather
	 * than failing the trip.
	 *
	 * @param ChecklistItem[] $items
	 */
	private function attachPrices(array $items): void {
		if ($items === []) {
			return;
		}
		$ids = array_map(static fn (ChecklistItem $i) => (int)$i->getId(), $items);
		try {
			$priceMap = $this->itemPrices->findForItems($ids);
		} catch (\Throwable) {
			return;
		}
		foreach ($items as $item) {
			$item->setResolvedPrices($priceMap[(int)$item->getId()] ?? []);
		}
	}

	/**
	 * The items removed (skipped) from this trip, still live on the checklist and
	 * recoverable via unskip. Flat array with prices attached, ordered by name so
	 * the client can list them under a "Removed" section. Items that were since
	 * deleted or archived off the checklist are dropped — restoring them would be
	 * a no-op.
	 *
	 * @return ChecklistItem[]
	 */
	public function removedItemsForSession(ShoppingSession $session): array {
		$skipped = $this->sessionSkips->findItemIdsForSession((int)$session->getId());
		if ($skipped === []) {
			return [];
		}
		$items = array_values(array_filter(
			$this->items->findByIds($skipped),
			static fn (ChecklistItem $item) => $item->getDeletedAt() === null && $item->getArchivedAt() === null,
		));
		usort($items, static fn (ChecklistItem $a, ChecklistItem $b) => strcasecmp($a->getName(), $b->getName()));
		$this->attachPrices($items);
		return $items;
	}

	/**
	 * Skip an item for this trip only: hide it from the session's shopping list
	 * without marking it done or removing it from the checklist. Idempotent.
	 */
	public function skipItem(ShoppingSession $session, int $itemId): void {
		$sessionId = (int)$session->getId();
		if ($this->sessionSkips->findBySessionAndItem($sessionId, $itemId) !== null) {
			return;
		}
		$row = new ShoppingSessionSkip();
		$row->setSessionId($sessionId);
		$row->setItemId($itemId);
		$row->setCreatedAt(time());
		$this->sessionSkips->insert($row);
	}

	/**
	 * Undo a skip: the item reappears in the session's shopping list. Idempotent.
	 */
	public function unskipItem(ShoppingSession $session, int $itemId): void {
		$this->sessionSkips->deleteBySessionAndItem((int)$session->getId(), $itemId);
	}

	/**
	 * Check an item off during the trip: record it in the session log against
	 * the currently active store. The item itself is checked off when the trip
	 * is finished, so the trip can still be walked back without touching any
	 * list. Idempotent.
	 */
	public function checkItem(ShoppingSession $session, int $itemId, string $uid): void {
		$sessionId = (int)$session->getId();
		$now = time();
		$existing = $this->sessionItems->findBySessionAndItem($sessionId, $itemId);
		if ($existing === null) {
			$row = new ShoppingSessionItem();
			$row->setSessionId($sessionId);
			$row->setItemId($itemId);
			$row->setStoreId($session->getActiveStoreId());
			$row->setCheckedAt($now);
			$row->setCheckedBy($uid);
			$this->sessionItems->insert($row);
		} else {
			$existing->setStoreId($session->getActiveStoreId());
			$existing->setCheckedAt($now);
			$existing->setCheckedBy($uid);
			$this->sessionItems->update($existing);
		}
	}

	/**
	 * Undo a check: drop the log row, so finishing the trip leaves the item as
	 * it is.
	 */
	public function uncheckItem(ShoppingSession $session, int $itemId): void {
		$this->sessionItems->deleteBySessionAndItem((int)$session->getId(), $itemId);
	}

	/**
	 * The review payload: items checked this trip grouped by the store they were
	 * checked at, each group carrying a per-currency estimate (range-aware) with a
	 * no-price count and any amended billed total; plus the blended grand total
	 * (billed where set, otherwise estimate) and a soft count of items still
	 * unchecked in scope.
	 *
	 * @return array<string, mixed>
	 */
	public function review(ShoppingSession $session): array {
		// A cancelled trip bought nothing, even if a till total was typed in
		// before it was cancelled.
		if ($session->getAbortedAt() !== null) {
			return ['stores' => [], 'grandTotal' => [], 'uncheckedCount' => 0];
		}
		$sessionId = (int)$session->getId();
		$byStore = $this->bucketCheckedItems($session);
		$grand = [];
		$groups = [];

		// A trip shopping all stores at once checks everything storeless, so its
		// stores would only add empty groups; it has the one till below.
		$sessionStores = $session->getAllStores() ? [] : $this->sessionStores->findBySession($sessionId);
		foreach ($sessionStores as $store) {
			$sid = (int)$store->getStoreId();
			$groups[] = $this->buildReviewGroup($sid, $byStore[$sid] ?? [], $store, null, $grand);
			unset($byStore[$sid]);
		}

		// Checks with no active store (storeless and all-stores sessions). The
		// session-level billed total is the fallback here.
		if (isset($byStore['none'])) {
			$groups[] = $this->buildReviewGroup(null, $byStore['none'], null, $session, $grand);
			unset($byStore['none']);
		}

		// Any remaining buckets are stores dropped from the sequence; show them
		// last with an estimate (no billed override target).
		foreach ($byStore as $key => $items) {
			$sid = $key === 'none' ? null : (int)$key;
			$groups[] = $this->buildReviewGroup($sid, $items, null, null, $grand);
		}

		return [
			'stores' => $groups,
			'grandTotal' => $this->formatEstimate($grand),
			// "Still to buy" is a live, mid-trip prompt computed from the scope's
			// currently-unchecked items. It is meaningless once the trip is closed
			// (recurring items reappear, lists change), so a finished trip reports 0.
			'uncheckedCount' => $session->getClosedAt() !== null ? 0 : $this->uncheckedCount($session),
		];
	}

	/**
	 * Read-only history of closed trips, newest first. Each row carries
	 * cheap roll-ups: everyone who shopped it (its starter first, then whoever
	 * joined, even if they left before the end), the store-sequence names, the
	 * checked-item count, and the blended grand total collapsed to a single
	 * figure per currency (the ≈X–Y range and no-price count are detail-view
	 * only, so a row stays glanceable).
	 *
	 * A non-empty `$q` keeps only the trips where every word of it turns up in
	 * a store name, the name of an item bought, or the display name of someone
	 * who shopped it; `$limit` and `$offset` then page through the matches.
	 *
	 * @param 'mine'|'house' $scope
	 * @return list<array<string, mixed>>
	 */
	public function history(int $houseId, string $uid, string $scope, int $limit, int $offset, string $q = ''): array {
		$query = new SearchQuery($q);
		$storeNames = null;
		if ($query->isEmpty()) {
			$sessions = $this->sessions->findClosedForHistory($houseId, $uid, $scope, $limit, $offset);
		} else {
			$storeNames = $this->storeNamesForHouse($houseId);
			$sessions = $this->searchHistory($query, $storeNames, $houseId, $uid, $scope, $limit, $offset);
		}
		if ($sessions === []) {
			return [];
		}
		$storeNames ??= $this->storeNamesForHouse($houseId);
		$joined = $this->sessionMembers->findUserIdsForSessions(self::sessionIds($sessions));
		$rows = [];
		foreach ($sessions as $session) {
			$sessionId = (int)$session->getId();
			$rows[] = [
				'id' => $sessionId,
				'userId' => $session->getUserId(),
				'memberIds' => $this->historyMemberIds($session, $joined),
				'createdAt' => $session->getCreatedAt(),
				'closedAt' => $session->getClosedAt(),
				'abortedAt' => $session->getAbortedAt(),
				'undoneAt' => $session->getUndoneAt(),
				'stores' => $this->sequenceStoreNames($sessionId, $storeNames),
				'itemCount' => $this->sessionItems->countBySession($sessionId),
				// An undone trip's purchases were walked back, so it no longer
				// counts towards what was spent.
				'grandTotal' => $session->getAbortedAt() !== null || $session->getUndoneAt() !== null
					? []
					: $this->collapseTotal($this->computeGrandTotal($session)),
			];
		}
		return $rows;
	}

	/**
	 * The page of history trips matching a search. Item names live only on each
	 * trip's check log, so the matching runs here over batches of the unfiltered
	 * history rather than in the query.
	 *
	 * @param array<int, string> $storeNames
	 * @param 'mine'|'house' $scope
	 * @return list<ShoppingSession>
	 */
	private function searchHistory(SearchQuery $query, array $storeNames, int $houseId, string $uid, string $scope, int $limit, int $offset): array {
		$batchSize = 200;
		$skip = $offset;
		$matches = [];
		$displayNames = [];
		for ($from = 0; ; $from += $batchSize) {
			$batch = $this->sessions->findClosedForHistory($houseId, $uid, $scope, $batchSize, $from);
			if ($batch === []) {
				break;
			}
			$ids = self::sessionIds($batch);
			$joined = $this->sessionMembers->findUserIdsForSessions($ids);
			$itemNames = $this->sessionItems->findItemNamesForSessions($ids);
			foreach ($batch as $session) {
				$sessionId = (int)$session->getId();
				$fields = $this->sequenceStoreNames($sessionId, $storeNames);
				// A cancelled trip bought nothing, whatever was checked on it.
				if ($session->getAbortedAt() === null) {
					array_push($fields, ...($itemNames[$sessionId] ?? []));
				}
				foreach ($this->historyMemberIds($session, $joined) as $memberId) {
					$fields[] = $displayNames[$memberId] ??= ($this->userManager->getDisplayName($memberId) ?? $memberId);
				}
				if (!$query->matches($fields)) {
					continue;
				}
				if ($skip > 0) {
					$skip--;
					continue;
				}
				$matches[] = $session;
				if (count($matches) >= $limit) {
					return $matches;
				}
			}
			if (count($batch) < $batchSize) {
				break;
			}
		}
		return $matches;
	}

	/**
	 * @param ShoppingSession[] $sessions
	 * @return list<int>
	 */
	private static function sessionIds(array $sessions): array {
		return array_values(array_map(
			static fn (ShoppingSession $s): int => (int)$s->getId(),
			$sessions,
		));
	}

	/**
	 * Everyone who shopped a trip: its starter first, then whoever joined, even
	 * if they left before the end.
	 *
	 * @param array<int, list<string>> $joined
	 * @return list<string>
	 */
	private function historyMemberIds(ShoppingSession $session, array $joined): array {
		return array_values(array_unique([$session->getUserId(), ...($joined[(int)$session->getId()] ?? [])]));
	}

	/**
	 * @param array<int, string> $storeNames
	 * @return list<string>
	 */
	private function sequenceStoreNames(int $sessionId, array $storeNames): array {
		$names = [];
		foreach ($this->sessionStores->findBySession($sessionId) as $store) {
			$name = $storeNames[(int)$store->getStoreId()] ?? null;
			// A store deleted since the trip drops out of the sequence label.
			if ($name !== null) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Bucket a session's checked items by the store they were checked at. Keys are
	 * store ids; storeless checks bucket under `'none'`.
	 *
	 * A **closed** trip is frozen history: it renders from the per-row snapshot
	 * captured at close, independent of the live item (which may since have been
	 * edited, un-done, or hard-deleted). A **live** trip reads the live items in
	 * its log, dropping any deleted or archived since. One not yet done carries
	 * what finishing the trip would restock, so the put-away step can show it.
	 *
	 * @return array<int|string, ChecklistItem[]>
	 */
	private function bucketCheckedItems(ShoppingSession $session): array {
		$logs = $this->sessionItems->findBySession((int)$session->getId());
		/** @var array<int|string, ChecklistItem[]> $byStore */
		$byStore = [];

		if ($session->getClosedAt() !== null) {
			foreach ($logs as $log) {
				// A row with no snapshot (checked before this feature and its item
				// already gone at migration time) has nothing to render.
				if ($log->getItemName() === null) {
					continue;
				}
				$key = $log->getStoreId() === null ? 'none' : (int)$log->getStoreId();
				$byStore[$key][] = $this->hydrateFromSnapshot($log);
			}
			return $byStore;
		}

		$itemIds = array_map(static fn (ShoppingSessionItem $l) => (int)$l->getItemId(), $logs);
		$found = $this->items->findByIds($itemIds);
		$this->attachPrices($found);
		$itemsById = [];
		foreach ($found as $item) {
			$itemsById[(int)$item->getId()] = $item;
		}
		foreach ($logs as $log) {
			$item = $itemsById[(int)$log->getItemId()] ?? null;
			if ($item === null || $item->getDeletedAt() !== null || $item->getArchivedAt() !== null) {
				continue;
			}
			if (!$item->getDone()) {
				$preview = $this->restock->preview($item);
				$item->setRestock($preview === [] ? null : $preview);
			}
			$key = $log->getStoreId() === null ? 'none' : (int)$log->getStoreId();
			$byStore[$key][] = $item;
		}
		return $byStore;
	}

	/**
	 * Freeze an item snapshot (name/quantity/price) onto each of the session's
	 * check-log rows, from the live item at this moment. Called when a trip closes
	 * (normal close or idle auto-close) so the finished trip stands alone. A log
	 * row whose item is already gone is left as-is.
	 */
	private function snapshotSessionItems(ShoppingSession $session): void {
		$logs = $this->sessionItems->findBySession((int)$session->getId());
		if ($logs === []) {
			return;
		}
		$itemIds = array_map(static fn (ShoppingSessionItem $l) => (int)$l->getItemId(), $logs);
		$found = $this->items->findByIds($itemIds);
		$this->attachPrices($found);
		$itemsById = [];
		foreach ($found as $item) {
			$itemsById[(int)$item->getId()] = $item;
		}
		foreach ($logs as $log) {
			$item = $itemsById[(int)$log->getItemId()] ?? null;
			if ($item === null) {
				continue;
			}
			// Freeze the price resolved for the store the item was checked at.
			$price = $item->priceForStore($log->getStoreId() === null ? null : (int)$log->getStoreId());
			$log->setItemName($item->getName());
			$log->setQuantity($item->getQuantity());
			$log->setPriceType($price['priceType']);
			$log->setPriceMin($price['priceMin']);
			$log->setPriceMax($price['priceMax']);
			$log->setPriceCurrency($price['priceCurrency']);
			$this->sessionItems->update($log);
		}
	}

	/**
	 * Build a display-only {@see ChecklistItem} from a closed trip's frozen log
	 * snapshot, so the existing serialize/estimate paths work uniformly whether or
	 * not the underlying item still exists. Marked done — it is historical.
	 */
	private function hydrateFromSnapshot(ShoppingSessionItem $log): ChecklistItem {
		$item = new ChecklistItem();
		(new \ReflectionProperty($item, 'id'))->setValue($item, (int)$log->getItemId());
		$item->setName((string)$log->getItemName());
		$item->setQuantity($log->getQuantity());
		// The frozen snapshot holds a single resolved price; expose it as the
		// item's store-less price so estimate/serialize resolve it uniformly.
		if ($log->getPriceType() !== null) {
			$item->setResolvedPrices([[
				'storeId' => null,
				'priceType' => $log->getPriceType(),
				'priceMin' => $log->getPriceMin(),
				'priceMax' => $log->getPriceMax(),
				'priceCurrency' => $log->getPriceCurrency(),
			]]);
		}
		$item->setDone(true);
		return $item;
	}

	/**
	 * The blended grand total for a session (billed where set, otherwise the
	 * range-aware estimate), per currency. Shared by review() and the history
	 * roll-up; does not serialize items.
	 *
	 * @return array<string, array{min: float, max: float}>
	 */
	private function computeGrandTotal(ShoppingSession $session): array {
		$sessionId = (int)$session->getId();
		$byStore = $this->bucketCheckedItems($session);
		$grand = [];
		foreach ($this->sessionStores->findBySession($sessionId) as $store) {
			$sid = (int)$store->getStoreId();
			$this->foldGroupIntoTotal($byStore[$sid] ?? [], $sid, $store, null, $grand);
			unset($byStore[$sid]);
		}
		if (isset($byStore['none'])) {
			$this->foldGroupIntoTotal($byStore['none'], null, null, $session, $grand);
			unset($byStore['none']);
		}
		foreach ($byStore as $key => $items) {
			$this->foldGroupIntoTotal($items, $key === 'none' ? null : (int)$key, null, null, $grand);
		}
		return $grand;
	}

	/**
	 * Build one review group and fold its contribution into the running grand
	 * total.
	 *
	 * @param ChecklistItem[] $items
	 * @param array<string, array{min: float, max: float}> $grand accumulator, by reference
	 * @return array<string, mixed>
	 */
	private function buildReviewGroup(?int $storeId, array $items, ?ShoppingSessionStore $store, ?ShoppingSession $session, array &$grand): array {
		$folded = $this->foldGroupIntoTotal($items, $storeId, $store, $session, $grand);
		return [
			'storeId' => $storeId,
			'items' => $this->serializeItems($items),
			'estimate' => $this->formatEstimate($folded['estimate']['byCurrency']),
			'noPriceCount' => $folded['estimate']['noPrice'],
			'billedTotal' => $folded['billedTotal'] !== null ? (float)$folded['billedTotal'] : null,
			'billedCurrency' => $folded['billedCurrency'],
		];
	}

	/**
	 * Fold one store/storeless group's contribution into the running grand total:
	 * the billed amount when set (a point), otherwise the range-aware estimate.
	 * Returns the group's estimate + resolved billed fields for callers that also
	 * render the group.
	 *
	 * @param ChecklistItem[] $items
	 * @param int|null $storeId The group's store (null for the store-less group); prices resolve against it.
	 * @param array<string, array{min: float, max: float}> $grand accumulator, by reference
	 * @return array{estimate: array{byCurrency: array<string, array{min: float, max: float}>, noPrice: int}, billedTotal: float|null, billedCurrency: string|null}
	 */
	private function foldGroupIntoTotal(array $items, ?int $storeId, ?ShoppingSessionStore $store, ?ShoppingSession $session, array &$grand): array {
		$estimate = $this->estimateForItems($items, $storeId);
		$billedTotal = $store?->getBilledTotal() ?? $session?->getBilledTotal();
		$billedCurrency = $store?->getBilledCurrency() ?? $session?->getBilledCurrency();

		if ($billedTotal !== null) {
			$this->addToTotal($grand, $billedCurrency ?? '', (float)$billedTotal, (float)$billedTotal);
		} else {
			foreach ($estimate['byCurrency'] as $currency => $range) {
				$this->addToTotal($grand, (string)$currency, $range['min'], $range['max']);
			}
		}

		return [
			'estimate' => $estimate,
			'billedTotal' => $billedTotal !== null ? (float)$billedTotal : null,
			'billedCurrency' => $billedCurrency,
		];
	}

	/**
	 * Collapse a per-currency min/max total to a single amount per currency (the
	 * range midpoint) for the glanceable history row.
	 *
	 * @param array<string, array{min: float, max: float}> $totals
	 * @return list<array{currency: string, amount: float}>
	 */
	private function collapseTotal(array $totals): array {
		$out = [];
		foreach ($totals as $currency => $range) {
			$out[] = ['currency' => (string)$currency, 'amount' => ($range['min'] + $range['max']) / 2.0];
		}
		return $out;
	}

	/**
	 * A house's store id → name map, for cheap sequence labelling.
	 *
	 * @return array<int, string>
	 */
	private function storeNamesForHouse(int $houseId): array {
		$names = [];
		foreach ($this->storeMapper->findByHouse($houseId) as $store) {
			$names[(int)$store->getId()] = $store->getName();
		}
		return $names;
	}

	/**
	 * Amend the actual paid amount for a store in the session's sequence.
	 */
	public function amendStoreBilled(ShoppingSession $session, int $storeId, ?float $billedTotal, ?string $billedCurrency): ShoppingSessionStore {
		$store = null;
		foreach ($this->sessionStores->findBySession((int)$session->getId()) as $candidate) {
			if ((int)$candidate->getStoreId() === $storeId) {
				$store = $candidate;
				break;
			}
		}
		if ($store === null) {
			throw new NotFoundException('Store is not part of this session');
		}
		$store->setBilledTotal($this->normalizeBilledTotal($billedTotal));
		$store->setBilledCurrency($this->normalizeCurrency($billedCurrency));
		$this->sessionStores->update($store);
		return $store;
	}

	/**
	 * Toggle the per-session "shop privately" opt-out. A private trip
	 * is hidden from housemates' presence and from their history.
	 * A contextual, per-trip visibility choice — not a lifecycle transition.
	 */
	public function setPrivacy(ShoppingSession $session, bool $isPrivate): ShoppingSession {
		if (!$isPrivate && $this->includesPrivateList($this->sessionLists->findListIdsForSession((int)$session->getId()))) {
			throw new \InvalidArgumentException('A trip that shops a private list stays private');
		}
		$session->setIsPrivate($isPrivate);
		$session->setUpdatedAt(time());
		$this->sessions->update($session);
		return $session;
	}

	/**
	 * Amend the storeless-session grand total (used when the trip has no stores).
	 */
	public function amendSessionBilled(ShoppingSession $session, ?float $billedTotal, ?string $billedCurrency): ShoppingSession {
		$session->setBilledTotal($this->normalizeBilledTotal($billedTotal));
		$session->setBilledCurrency($this->normalizeCurrency($billedCurrency));
		$session->setUpdatedAt(time());
		$this->sessions->update($session);
		return $session;
	}

	/**
	 * Count of items still unchecked in the session's scope (across all stores).
	 */
	private function uncheckedCount(ShoppingSession $session): int {
		$sessionId = (int)$session->getId();
		$listIds = $this->sessionLists->findListIdsForSession($sessionId);
		$checked = array_fill_keys($this->checkedItemIds($sessionId), true);
		return count(array_filter(
			$this->items->findForShoppingScope($listIds, null, true),
			static fn (ChecklistItem $item): bool => !isset($checked[(int)$item->getId()]),
		));
	}

	/**
	 * Per-currency, range-aware estimate over a set of items. `'set'` prices are
	 * a point; `'range'` prices spread min..max. A price is per unit, multiplied
	 * by the first number in the free-text quantity (one when it has none).
	 * Items with no usable price are excluded and counted.
	 *
	 * Each item's price is resolved for the group's store (store-less fallback).
	 *
	 * @param ChecklistItem[] $items
	 * @param int|null $storeId The store to resolve prices for (null = store-less).
	 * @return array{byCurrency: array<string, array{min: float, max: float}>, noPrice: int}
	 */
	private function estimateForItems(array $items, ?int $storeId = null): array {
		$byCurrency = [];
		$noPrice = 0;
		foreach ($items as $item) {
			$price = $item->priceForStore($storeId);
			$type = $price['priceType'];
			$min = $price['priceMin'];
			if (($type !== 'set' && $type !== 'range') || $min === null) {
				$noPrice++;
				continue;
			}
			$max = ($type === 'range' && $price['priceMax'] !== null) ? (float)$price['priceMax'] : (float)$min;
			$units = StockRules::firstNumber($item->getQuantity()) ?? 1.0;
			$this->addToTotal($byCurrency, $price['priceCurrency'] ?? '', (float)$min * $units, $max * $units);
		}
		return ['byCurrency' => $byCurrency, 'noPrice' => $noPrice];
	}

	/**
	 * @param array<string, array{min: float, max: float}> $totals by reference
	 */
	private function addToTotal(array &$totals, string $currency, float $min, float $max): void {
		if (!isset($totals[$currency])) {
			$totals[$currency] = ['min' => 0.0, 'max' => 0.0];
		}
		$totals[$currency]['min'] += $min;
		$totals[$currency]['max'] += $max;
	}

	/**
	 * Shape a per-currency total map into a stable list for the API.
	 *
	 * @param array<string, array{min: float, max: float}> $totals
	 * @return list<array{currency: string, min: float, max: float}>
	 */
	private function formatEstimate(array $totals): array {
		$out = [];
		foreach ($totals as $currency => $range) {
			$out[] = ['currency' => (string)$currency, 'min' => $range['min'], 'max' => $range['max']];
		}
		return $out;
	}

	private function normalizeBilledTotal(?float $value): ?float {
		if ($value === null || $value < 0) {
			return null;
		}
		return $value;
	}

	private function normalizeCurrency(?string $value): ?string {
		if ($value === null) {
			return null;
		}
		$value = trim($value);
		return $value === '' ? null : strtoupper($value);
	}

	/**
	 * Serialize items with their attached store ids (batched), mirroring the
	 * checklist item shape.
	 *
	 * @param ChecklistItem[] $items
	 * @return list<array<string, mixed>>
	 */
	private function serializeItems(array $items): array {
		$ids = array_map(static fn (ChecklistItem $i) => (int)$i->getId(), $items);
		try {
			$storeMap = $this->itemStores->findStoreIdsForItems($ids);
		} catch (\Throwable) {
			$storeMap = [];
		}
		return array_values(array_map(static function (ChecklistItem $item) use ($storeMap) {
			$data = $item->jsonSerialize();
			$data['storeIds'] = $storeMap[(int)$item->getId()] ?? [];
			return $data;
		}, $items));
	}

	/**
	 * @return int[] The session's scope list ids.
	 */
	public function listIdsForSession(int $sessionId): array {
		return $this->sessionLists->findListIdsForSession($sessionId);
	}

	/**
	 * @return int[] The session's ordered store id sequence.
	 */
	public function storeIdsForSession(int $sessionId): array {
		return array_map(
			static fn ($s) => (int)$s->getStoreId(),
			$this->sessionStores->findBySession($sessionId),
		);
	}

	/**
	 * The session payload: identity + scope + lifecycle. Item collections live
	 * behind their own endpoints and are never inlined.
	 *
	 * @return array<string, mixed>
	 */
	public function composeDto(ShoppingSession $session): array {
		$sessionId = (int)$session->getId();
		$data = $session->jsonSerialize();
		$data['listIds'] = $this->sessionLists->findListIdsForSession($sessionId);
		$data['stores'] = array_map(
			static fn ($s) => $s->jsonSerialize(),
			$this->sessionStores->findBySession($sessionId),
		);
		$data['memberIds'] = $this->memberUserIds($session);
		return $data;
	}
}
