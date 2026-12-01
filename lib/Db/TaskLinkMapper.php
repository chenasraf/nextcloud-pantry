<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Db;

use OCA\Pantry\AppInfo\Application;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<TaskLink>
 */
class TaskLinkMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, Application::tableName('task_links'), TaskLink::class);
	}

	/**
	 * @return TaskLink[]
	 */
	public function findBySync(int $syncId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('sync_id', $qb->createNamedParameter($syncId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/**
	 * @return TaskLink[]
	 */
	public function findByItem(int $itemId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/**
	 * @return list<int>
	 */
	public function findUnlinkedItemIds(int $syncId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('item_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('sync_id', $qb->createNamedParameter($syncId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('unlinked_at'))
			->orderBy('item_id');
		return IntColumn::read($qb->executeQuery());
	}

	public function findForSyncAndItem(int $syncId, int $itemId): ?TaskLink {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('sync_id', $qb->createNamedParameter($syncId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		$rows = $this->findEntities($qb);
		return $rows[0] ?? null;
	}

	public function findByObject(int $calendarId, string $objectUri): ?TaskLink {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('calendar_id', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('object_uri', $qb->createNamedParameter($objectUri)));
		$rows = $this->findEntities($qb);
		return $rows[0] ?? null;
	}

	public function deleteBySync(int $syncId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('sync_id', $qb->createNamedParameter($syncId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
