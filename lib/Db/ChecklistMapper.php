<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Db;

use OCA\Pantry\AppInfo\Application;
use OCA\Pantry\Event\HouseAccessChangedEvent;
use OCA\Pantry\Event\ListDeletedEvent;
use OCA\Pantry\Event\ListStateChangedEvent;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Checklist>
 */
class ChecklistMapper extends QBMapper {
	public function __construct(
		IDBConnection $db,
		private IEventDispatcher $dispatcher,
	) {
		parent::__construct($db, Application::tableName('lists'), Checklist::class);
	}

	public function update(Entity $entity): Entity {
		$changed = $entity->getUpdatedFields();
		$list = parent::update($entity);
		if (isset($changed['deletedAt']) || isset($changed['archivedAt'])) {
			$this->dispatcher->dispatchTyped(new ListStateChangedEvent((int)$list->getId()));
		}
		if (isset($changed['ownerUid'])) {
			$this->dispatcher->dispatchTyped(new HouseAccessChangedEvent($list->getHouseId()));
		}
		return $list;
	}

	public function delete(Entity $entity): Entity {
		$list = parent::delete($entity);
		$this->dispatcher->dispatchTyped(new ListDeletedEvent((int)$list->getId()));
		return $list;
	}

	/**
	 * Active lists in a house: every kind when `$kind` is null.
	 *
	 * @return Checklist[]
	 */
	public function findByHouse(int $houseId, string $sortBy = 'custom', ?string $kind = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('house_id', $qb->createNamedParameter($houseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->isNull('archived_at'));
		$this->whereKind($qb, $kind);
		switch ($sortBy) {
			case 'name_asc':
				$qb->orderBy('name', 'ASC');
				break;
			case 'name_desc':
				$qb->orderBy('name', 'DESC');
				break;
			default: // custom
				$qb->orderBy('sort_order', 'ASC')
					->addOrderBy('name', 'ASC');
				break;
		}

		return $this->findEntities($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findById(int $id, bool $includeDeleted = false): Checklist {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		if (!$includeDeleted) {
			$qb->andWhere($qb->expr()->isNull('deleted_at'));
		}

		return $this->findEntity($qb);
	}

	/**
	 * Find soft-deleted lists in a house, most recently deleted first.
	 *
	 * @return Checklist[]
	 */
	public function findDeletedByHouse(int $houseId, ?string $kind = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('house_id', $qb->createNamedParameter($houseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('deleted_at'))
			->orderBy('deleted_at', 'DESC');
		$this->whereKind($qb, $kind);

		return $this->findEntities($qb);
	}

	/**
	 * Find archived lists in a house, most recently archived first.
	 *
	 * @return Checklist[]
	 */
	public function findArchivedByHouse(int $houseId, ?string $kind = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('house_id', $qb->createNamedParameter($houseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('archived_at'))
			->orderBy('archived_at', 'DESC');
		$this->whereKind($qb, $kind);

		return $this->findEntities($qb);
	}

	/**
	 * Every list in a house, whatever its kind, archived or trashed.
	 *
	 * @return Checklist[]
	 */
	public function findAllByHouse(int $houseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('house_id', $qb->createNamedParameter($houseId, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	/**
	 * Live inventories not yet summarised on the day starting at `$today`.
	 *
	 * @return list<Checklist>
	 */
	public function findInventoriesToSummarize(int $today): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->isNull('archived_at'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('summarized_on'),
				$qb->expr()->lt('summarized_on', $qb->createNamedParameter($today, IQueryBuilder::PARAM_INT)),
			))
			->orderBy('house_id', 'ASC')
			->addOrderBy('id', 'ASC');
		$this->whereKind($qb, Checklist::KIND_INVENTORY);

		return $this->findEntities($qb);
	}

	/**
	 * Active inventories whose restock checklist is the given list.
	 *
	 * @return Checklist[]
	 */
	public function findRestockingInto(int $checklistId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('restock_checklist_id', $qb->createNamedParameter($checklistId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->isNull('archived_at'));
		$this->whereKind($qb, Checklist::KIND_INVENTORY);

		return $this->findEntities($qb);
	}

	/**
	 * Hold the list's row until the open transaction ends. A write that
	 * changes nothing still takes the row lock, on every supported database,
	 * where SELECT … FOR UPDATE is not portable.
	 */
	public function lock(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('updated_at', 'updated_at')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteByHouse(int $houseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('house_id', $qb->createNamedParameter($houseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * The owner of a private list, or null for a house list or a missing one.
	 */
	public function findOwnerUid(int $id): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('owner_uid')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$owner = $result->fetchOne();
		$result->closeCursor();
		return is_string($owner) && $owner !== '' ? $owner : null;
	}

	/**
	 * Every private list an account owns, in any house and any state.
	 *
	 * @return Checklist[]
	 */
	public function findOwnedBy(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)));
		return $this->findEntities($qb);
	}

	/**
	 * Hard-delete every soft-deleted list of a kind in the house that
	 * `$include` accepts (all of them when it is null).
	 *
	 * @param (\Closure(Checklist): bool)|null $include
	 * @return Checklist[] The rows that were removed (so callers can clean items).
	 */
	public function emptyTrashForHouse(int $houseId, ?string $kind = null, ?\Closure $include = null): array {
		$rows = $this->findDeletedByHouse($houseId, $kind);
		if ($include !== null) {
			$rows = array_values(array_filter($rows, $include));
		}
		foreach ($rows as $row) {
			$this->delete($row);
		}
		return $rows;
	}

	/**
	 * Find soft-deleted checklists in the house whose deleted_at is strictly
	 * before the cutoff (seconds since epoch). Used by the purge job.
	 *
	 * @return Checklist[]
	 */
	public function findExpiredTrashByHouse(int $houseId, int $cutoff): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('house_id', $qb->createNamedParameter($houseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('deleted_at'))
			->andWhere($qb->expr()->lt('deleted_at', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	/**
	 * A null kind column reads as a checklist (see {@see Checklist::getKind()}).
	 */
	private function whereKind(IQueryBuilder $qb, ?string $kind): void {
		if ($kind === null) {
			return;
		}
		$match = $qb->expr()->eq('kind', $qb->createNamedParameter($kind));
		if ($kind === Checklist::KIND_CHECKLIST) {
			$match = $qb->expr()->orX($match, $qb->expr()->isNull('kind'));
		}
		$qb->andWhere($match);
	}
}
