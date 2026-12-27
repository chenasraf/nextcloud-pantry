<?php

declare(strict_types=1);

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\Share;
use OCA\Pantry\Exception\ForbiddenException;
use OCP\IDBConnection;

/**
 * Pantry's side of the cross-app shopping-list contract (v1, see SHOPPING_LIST_PROVIDER.md):
 * the checklists a user may add to, and adding contract items to one.
 *
 * Write access follows the rule {@see \OCA\Pantry\Middleware\PermissionMiddleware}
 * applies to Pantry's own add-item route: a house member who is an admin, or
 * who holds `canAddItems` and reaches the list through a role or an edit share.
 */
class ShoppingListProviderService {
	public function __construct(
		private HouseService $houses,
		private HouseAuthService $auth,
		private PermissionService $permissions,
		private ChecklistService $lists,
		private ShoppingListItemAdapter $adapter,
		private IDBConnection $db,
	) {
	}

	/**
	 * The active checklists, across all the user's houses, the user may add items to.
	 *
	 * @return list<array{id: string, name: string, household: string}>
	 */
	public function writableLists(string $uid): array {
		$result = [];
		foreach ($this->houses->listForUser($uid) as $house) {
			$houseId = (int)$house->getId();
			$canWrite = $this->writeCheck($houseId, $uid);
			foreach ($this->lists->listForHouse($houseId, 'custom', Checklist::KIND_CHECKLIST) as $list) {
				if ($canWrite((int)$list->getId())) {
					$result[] = [
						'id' => (string)$list->getId(),
						'name' => $list->getName(),
						'household' => $house->getName(),
					];
				}
			}
		}
		return $result;
	}

	/**
	 * Add contract items to a checklist. Every item is validated before any is
	 * written, and the items are written in one transaction.
	 *
	 * @return list<ChecklistItem>
	 * @throws \OCA\Pantry\Exception\NotFoundException when the list does not exist or is not a checklist
	 * @throws ForbiddenException when the user may not add items to it
	 * @throws \InvalidArgumentException when an item is invalid
	 */
	public function addItems(string $uid, int $listId, mixed $items): array {
		$list = $this->lists->getList($listId, false, Checklist::KIND_CHECKLIST);
		if ($list->getArchivedAt() !== null) {
			throw new ForbiddenException('This list is archived');
		}
		if (!$this->writeCheck($list->getHouseId(), $uid)($listId)) {
			throw new ForbiddenException('You cannot add items to this list');
		}
		$mapped = $this->adapter->toPantryItems($items);

		$created = [];
		$this->db->beginTransaction();
		try {
			foreach ($mapped as $data) {
				$created[] = $this->lists->addItem($listId, $data, $uid);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $created;
	}

	/**
	 * Whether the user may add items to a list of the house, resolving the
	 * house-wide part of the rule once.
	 *
	 * @return callable(int): bool
	 */
	private function writeCheck(int $houseId, string $uid): callable {
		try {
			$this->auth->requireMember($houseId, $uid);
		} catch (ForbiddenException) {
			return static fn (int $listId): bool => false;
		}
		if ($this->permissions->isAdmin($houseId, $uid)) {
			return static fn (int $listId): bool => true;
		}
		if (!$this->permissions->can($houseId, $uid, 'canAddItems')) {
			return static fn (int $listId): bool => false;
		}
		return fn (int $listId): bool => $this->permissions->hasRoleAccessToList($houseId, $uid, $listId)
			|| $this->permissions->listShareLevel($houseId, $uid, $listId) === Share::PERM_EDIT;
	}
}
