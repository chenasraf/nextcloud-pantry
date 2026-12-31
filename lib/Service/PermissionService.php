<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\HouseMemberRoleMapper;
use OCA\Pantry\Db\ListRoleMapper;
use OCA\Pantry\Db\Role;
use OCA\Pantry\Db\RoleMapper;
use OCA\Pantry\Db\Share;
use OCA\Pantry\Db\ShareMapper;

/**
 * Resolves a user's effective permissions within a house from the roles they
 * hold. Effective capabilities are the OR across every role; an admin role
 * short-circuits to "everything granted".
 */
class PermissionService {
	public const LEVEL_NONE = 'none';
	public const LEVEL_VIEW = Share::PERM_VIEW;
	public const LEVEL_EDIT = Share::PERM_EDIT;

	/** @var array<int, string|null> */
	private array $owners = [];

	public function __construct(
		private RoleMapper $roleMapper,
		private HouseMemberRoleMapper $memberRoleMapper,
		private ListRoleMapper $listRoleMapper,
		private ShareMapper $shareMapper,
		private ChecklistMapper $checklistMapper,
	) {
	}

	/**
	 * The owner of a private list, or null for a house list.
	 */
	public function listOwner(int $listId): ?string {
		if (!array_key_exists($listId, $this->owners)) {
			$this->owners[$listId] = $this->checklistMapper->findOwnerUid($listId);
		}
		return $this->owners[$listId];
	}

	/**
	 * Record a list's owner after it changes, so checks later in the same
	 * request see the new value.
	 */
	public function rememberList(Checklist $list): void {
		$this->owners[(int)$list->getId()] = $list->isPrivate() ? $list->getOwnerUid() : null;
	}

	public function isListOwner(int $listId, string $uid): bool {
		return $this->listOwner($listId) === $uid;
	}

	/**
	 * Whether a house-wide listing may show something scoped to a list (a
	 * category, label or field): always for a house-wide one or a house
	 * list's, and for a private list's only to those who can open the list.
	 */
	public function canSeeListScoped(int $houseId, string $uid, ?int $listId): bool {
		if ($listId === null || $this->listOwner($listId) === null) {
			return true;
		}
		return $this->canAccessList($houseId, $uid, $listId);
	}

	/**
	 * The roles a user holds in a house.
	 *
	 * @return Role[]
	 */
	public function rolesForUser(int $houseId, string $uid): array {
		$roleIds = $this->memberRoleMapper->findRoleIdsForUserInHouse($uid, $houseId);
		if ($roleIds === []) {
			return [];
		}
		$byId = [];
		foreach ($this->roleMapper->findByHouse($houseId) as $role) {
			$byId[(int)$role->getId()] = $role;
		}
		$roles = [];
		foreach ($roleIds as $id) {
			if (isset($byId[$id])) {
				$roles[] = $byId[$id];
			}
		}
		return $roles;
	}

	public function isAdmin(int $houseId, string $uid): bool {
		foreach ($this->rolesForUser($houseId, $uid) as $role) {
			if ($role->isAdmin()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The effective capability map for a user: each capability key mapped to
	 * whether any of the user's roles grants it.
	 *
	 * @return array<string, bool>
	 */
	public function effectiveCapabilities(int $houseId, string $uid): array {
		$roles = $this->rolesForUser($houseId, $uid);
		$caps = [];
		foreach (array_keys(Role::CAPABILITIES) as $key) {
			$caps[$key] = false;
		}
		foreach ($roles as $role) {
			if ($role->isAdmin()) {
				foreach ($caps as $key => $_) {
					$caps[$key] = true;
				}
				break;
			}
			foreach ($caps as $key => $granted) {
				if (!$granted && $role->hasCapability($key)) {
					$caps[$key] = true;
				}
			}
		}
		return $caps;
	}

	public function can(int $houseId, string $uid, string $capKey): bool {
		foreach ($this->rolesForUser($houseId, $uid) as $role) {
			if ($role->hasCapability($capKey)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a user may access a specific checklist: through
	 * {@see self::hasRoleAccessToList()}, or a direct share on the list.
	 */
	public function canAccessList(int $houseId, string $uid, int $listId): bool {
		if ($this->hasRoleAccessToList($houseId, $uid, $listId)) {
			return true;
		}
		return $this->listShareLevel($houseId, $uid, $listId) !== null;
	}

	/**
	 * The level of a direct per-user share on a checklist, or null if none.
	 * One of LEVEL_VIEW, LEVEL_EDIT.
	 */
	public function listShareLevel(int $houseId, string $uid, int $listId): ?string {
		$share = $this->shareMapper->findForUserAndEntity($houseId, $uid, Share::TYPE_CHECKLIST, $listId);
		return $share?->getPermission();
	}

	/**
	 * Access to a checklist without counting per-user shares. A private list
	 * admits only its owner, admins included in the refusal. Otherwise admins
	 * always may; a list with no explicit role rows is open to everyone; and
	 * anyone else must hold at least one of the list's allowed roles.
	 */
	public function hasRoleAccessToList(int $houseId, string $uid, int $listId): bool {
		$owner = $this->listOwner($listId);
		if ($owner !== null) {
			return $owner === $uid;
		}
		$allowed = $this->listRoleMapper->findRoleIdsForList($listId);
		if ($allowed === []) {
			return true;
		}
		$userRoleIds = $this->memberRoleMapper->findRoleIdsForUserInHouse($uid, $houseId);
		if (array_intersect($userRoleIds, $allowed) !== []) {
			return true;
		}
		return $this->isAdmin($houseId, $uid);
	}

	/**
	 * The access level a user's roles alone grant on an entity, ignoring shares.
	 * One of LEVEL_NONE, LEVEL_VIEW, LEVEL_EDIT.
	 *
	 * @param Share::TYPE_* $type
	 */
	public function roleLevel(int $houseId, string $uid, string $type, int $entityId): string {
		switch ($type) {
			case Share::TYPE_CHECKLIST:
				if (!$this->hasRoleAccessToList($houseId, $uid, $entityId)) {
					return self::LEVEL_NONE;
				}
				if ($this->isListOwner($entityId, $uid)) {
					return self::LEVEL_EDIT;
				}
				return $this->can($houseId, $uid, 'canEditLists') ? self::LEVEL_EDIT : self::LEVEL_VIEW;
			case Share::TYPE_NOTE:
				if ($this->can($houseId, $uid, 'canUpdateNotes')) {
					return self::LEVEL_EDIT;
				}
				return $this->can($houseId, $uid, 'canViewNotes') ? self::LEVEL_VIEW : self::LEVEL_NONE;
			case Share::TYPE_PHOTO:
			case Share::TYPE_PHOTO_FOLDER:
				if ($this->can($houseId, $uid, 'canUpdatePhotos')) {
					return self::LEVEL_EDIT;
				}
				return $this->can($houseId, $uid, 'canViewPhotos') ? self::LEVEL_VIEW : self::LEVEL_NONE;
			default:
				return self::LEVEL_NONE;
		}
	}
}
