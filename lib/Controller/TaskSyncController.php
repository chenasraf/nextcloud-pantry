<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Controller;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\TaskSync;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Permission\Permission;
use OCA\Pantry\ResponseDefinitions;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\HouseAuthService;
use OCA\Pantry\Service\Tasks\TaskSyncService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Syncing a checklist's items into the current account's Nextcloud Tasks.
 * Every member turns it on for themselves; nothing here affects other members.
 *
 * @psalm-import-type PantryTaskList from ResponseDefinitions
 * @psalm-import-type PantryTaskSync from ResponseDefinitions
 * @psalm-api
 */
final class TaskSyncController extends OCSController {
	use TranslatesDomainExceptions;

	public function __construct(
		string $appName,
		IRequest $request,
		private TaskSyncService $tasks,
		private ChecklistService $lists,
		private HouseAuthService $auth,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the task lists the current account can sync into
	 *
	 * @param int<1, 1000>|null $limit Maximum number of task lists to return; all when omitted.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryTaskList>, array{}>
	 *
	 * 200: Task lists returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/tasks/lists')]
	#[NoAdminRequired]
	public function taskLists(?int $limit = null): DataResponse {
		return $this->runAction(function () use ($limit): DataResponse {
			return new DataResponse(self::limitList($this->tasks->taskLists($this->requireUid()), $limit));
		});
	}

	/**
	 * Get the current account's Tasks sync for a checklist
	 *
	 * @param int $houseId House id.
	 * @param int $listId Checklist id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryTaskSync, array{}>
	 *
	 * 200: Sync returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/lists/{listId}/tasks-sync', requirements: ['listId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function show(int $houseId, int $listId): DataResponse {
		return $this->runAction(function () use ($houseId, $listId): DataResponse {
			$uid = $this->requireUid();
			$this->loadList($houseId, $listId, $uid);
			return new DataResponse($this->shape($this->tasks->find($listId, $uid)));
		});
	}

	/**
	 * Turn on or change the current account's Tasks sync for a checklist
	 *
	 * Pushes the checklist's items to the task list straight away.
	 *
	 * @param int $houseId House id.
	 * @param int $listId Checklist id.
	 * @param int|null $taskListId Task list to sync into, or null to create a new one.
	 * @param string|null $newTaskListName Name of the task list to create when `taskListId` is null. Defaults to the checklist's name.
	 * @param 'all'|'scheduled' $scope Which items sync: every item, or only those with a schedule.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryTaskSync, array{}>
	 *
	 * 200: Sync turned on
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/houses/{houseId}/lists/{listId}/tasks-sync', requirements: ['listId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function enable(int $houseId, int $listId, ?int $taskListId = null, ?string $newTaskListName = null, string $scope = TaskSync::SCOPE_ALL): DataResponse {
		return $this->runAction(function () use ($houseId, $listId, $taskListId, $newTaskListName, $scope): DataResponse {
			$uid = $this->requireUid();
			$list = $this->loadList($houseId, $listId, $uid);
			$sync = $this->tasks->enable($list, $uid, $taskListId, $newTaskListName, $scope);
			return new DataResponse($this->shape($sync));
		});
	}

	/**
	 * Turn off the current account's Tasks sync for a checklist
	 *
	 * By default removes the synced tasks, and the task list too when Pantry
	 * created it and nothing else is left in it. With `keepTasks` they stay in
	 * Tasks as the account's own tasks, which Pantry no longer changes.
	 *
	 * @param int $houseId House id.
	 * @param int $listId Checklist id.
	 * @param bool $keepTasks Keep the synced tasks as normal tasks instead of removing them.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryTaskSync, array{}>
	 *
	 * 200: Sync turned off
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/houses/{houseId}/lists/{listId}/tasks-sync', requirements: ['listId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function disable(int $houseId, int $listId, bool $keepTasks = false): DataResponse {
		return $this->runAction(function () use ($houseId, $listId, $keepTasks): DataResponse {
			$uid = $this->requireUid();
			$this->loadList($houseId, $listId, $uid);
			$this->tasks->disable($listId, $uid, $keepTasks);
			return new DataResponse($this->shape(null));
		});
	}

	/**
	 * Sync an item the current account unlinked back into their Tasks
	 *
	 * An item is unlinked for a member when they delete its task in Tasks.
	 * Syncing it again recreates the task from the item's current state.
	 *
	 * @param int $houseId House id.
	 * @param int $listId Checklist id.
	 * @param int $itemId Item id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryTaskSync, array{}>
	 *
	 * 200: Item synced again
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/lists/{listId}/items/{itemId}/tasks-sync', requirements: ['listId' => '\d+', 'itemId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function relinkItem(int $houseId, int $listId, int $itemId): DataResponse {
		return $this->runAction(function () use ($houseId, $listId, $itemId): DataResponse {
			$uid = $this->requireUid();
			$this->loadList($houseId, $listId, $uid);
			$sync = $this->tasks->find($listId, $uid);
			if ($sync === null || $this->lists->getItem($itemId)->getListId() !== $listId) {
				throw new NotFoundException('Item not found');
			}
			$this->tasks->relinkItem($sync, $itemId);
			return new DataResponse($this->shape($sync));
		});
	}

	private function loadList(int $houseId, int $listId, string $uid): Checklist {
		$this->auth->requireMember($houseId, $uid);
		$list = $this->lists->getList($listId, false, Checklist::KIND_CHECKLIST);
		if ($list->getHouseId() !== $houseId) {
			throw new NotFoundException('List not found');
		}
		return $list;
	}

	/**
	 * @return PantryTaskSync
	 */
	private function shape(?TaskSync $sync): array {
		if ($sync === null) {
			return ['enabled' => false, 'taskList' => null, 'scope' => null, 'unlinkedItemIds' => []];
		}
		$scope = $sync->getScope() === TaskSync::SCOPE_SCHEDULED ? TaskSync::SCOPE_SCHEDULED : TaskSync::SCOPE_ALL;
		return [
			'enabled' => true,
			'taskList' => $this->tasks->taskListOf($sync),
			'scope' => $scope,
			'unlinkedItemIds' => $this->tasks->unlinkedItemIds($sync),
		];
	}

	private function requireUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new ForbiddenException('Not authenticated');
		}
		return $user->getUID();
	}
}
