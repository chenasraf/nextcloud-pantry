<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\HouseMember;
use OCA\Pantry\Db\HouseMemberMapper;
use OCA\Pantry\Db\Note;
use OCA\Pantry\Db\NoteMapper;
use OCA\Pantry\Db\Photo;
use OCA\Pantry\Db\PhotoFolder;
use OCA\Pantry\Db\PhotoFolderMapper;
use OCA\Pantry\Db\PhotoMapper;
use OCA\Pantry\Db\Share;
use OCA\Pantry\Db\ShareMapper;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Service\PermissionService;
use OCA\Pantry\Service\ShareService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ShareServiceTest extends TestCase {
	/** @var ShareMapper&MockObject */
	private ShareMapper $shareMapper;
	/** @var PermissionService&MockObject */
	private PermissionService $permissions;
	/** @var PhotoMapper&MockObject */
	private PhotoMapper $photoMapper;
	/** @var NoteMapper&MockObject */
	private NoteMapper $noteMapper;
	/** @var HouseMemberMapper&MockObject */
	private HouseMemberMapper $memberMapper;
	/** @var ChecklistMapper&MockObject */
	private ChecklistMapper $checklistMapper;
	/** @var PhotoFolderMapper&MockObject */
	private PhotoFolderMapper $photoFolderMapper;
	private ShareService $svc;

	protected function setUp(): void {
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->photoMapper = $this->createMock(PhotoMapper::class);
		$this->noteMapper = $this->createMock(NoteMapper::class);
		$this->memberMapper = $this->createMock(HouseMemberMapper::class);
		$this->checklistMapper = $this->createMock(ChecklistMapper::class);
		$this->photoFolderMapper = $this->createMock(PhotoFolderMapper::class);
		$this->inHouse(1);
		$this->svc = new ShareService(
			$this->shareMapper,
			$this->permissions,
			$this->photoMapper,
			$this->noteMapper,
			$this->memberMapper,
			$this->createMock(\OCP\EventDispatcher\IEventDispatcher::class),
			$this->checklistMapper,
			$this->photoFolderMapper,
		);
	}

	/**
	 * Every entity the mappers return belongs to the given house, unless a test
	 * stubs its own entity.
	 */
	private function inHouse(int $houseId): void {
		$list = new Checklist();
		$list->setHouseId($houseId);
		$this->checklistMapper->method('findById')->willReturn($list);
		$folder = new PhotoFolder();
		$folder->setHouseId($houseId);
		$this->photoFolderMapper->method('findById')->willReturn($folder);
	}

	private function note(int $houseId, string $createdBy = 'alice'): Note {
		$note = new Note();
		$note->setHouseId($houseId);
		$note->setCreatedBy($createdBy);
		return $note;
	}

	private function share(string $permission): Share {
		$s = new Share();
		$s->setPermission($permission);
		return $s;
	}

	public function testRoleLevelWinsOverLowerShare(): void {
		// Role grants edit; a viewer share should not downgrade it.
		$this->permissions->method('roleLevel')->willReturn(PermissionService::LEVEL_EDIT);
		$this->noteMapper->method('findById')->willReturn($this->note(1));
		$this->shareMapper->method('findForUserAndEntity')->willReturn($this->share(Share::PERM_VIEW));

		$this->assertTrue($this->svc->canEdit(1, 'alice', Share::TYPE_NOTE, 5));
	}

	public function testShareUpgradesOverLowerRole(): void {
		// Role grants only view; an editor share upgrades to edit.
		$this->permissions->method('roleLevel')->willReturn(PermissionService::LEVEL_VIEW);
		$this->noteMapper->method('findById')->willReturn($this->note(1));
		$this->shareMapper->method('findForUserAndEntity')->willReturn($this->share(Share::PERM_EDIT));

		$this->assertTrue($this->svc->canEdit(1, 'alice', Share::TYPE_NOTE, 5));
		$this->assertTrue($this->svc->hasEditShare(1, 'alice', Share::TYPE_NOTE, 5));
	}

	public function testNoRoleNoShareGivesNoAccess(): void {
		$this->permissions->method('roleLevel')->willReturn(PermissionService::LEVEL_NONE);
		$this->noteMapper->method('findById')->willReturn($this->note(1));
		$this->shareMapper->method('findForUserAndEntity')->willReturn(null);

		$this->assertFalse($this->svc->canView(1, 'alice', Share::TYPE_NOTE, 5));
	}

	public function testPhotoInheritsFolderShare(): void {
		$this->permissions->method('roleLevel')->willReturn(PermissionService::LEVEL_NONE);
		$photo = new Photo();
		$photo->setHouseId(1);
		$photo->setFolderId(9);
		$this->photoMapper->method('findById')->willReturn($photo);
		// No direct share on the photo, but an editor share on its folder.
		$this->shareMapper->method('findForUserAndEntity')->willReturnCallback(
			function (int $houseId, string $uid, string $type, int $id): ?Share {
				if ($type === Share::TYPE_PHOTO_FOLDER && $id === 9) {
					return $this->share(Share::PERM_EDIT);
				}
				return null;
			},
		);

		$this->assertTrue($this->svc->canEdit(1, 'alice', Share::TYPE_PHOTO, 3));
		$this->assertTrue($this->svc->hasEditShare(1, 'alice', Share::TYPE_PHOTO, 3));
	}

	public function testCanManageSharesForNoteCreator(): void {
		$this->permissions->method('isAdmin')->willReturn(false);
		$this->noteMapper->method('findById')->willReturn($this->note(1));

		$this->assertTrue($this->svc->canManageShares(1, 'alice', Share::TYPE_NOTE, 5));
		$this->assertFalse($this->svc->canManageShares(1, 'bob', Share::TYPE_NOTE, 5));
	}

	public function testChecklistSharesAreAdminOnly(): void {
		$this->permissions->method('isAdmin')->willReturnCallback(fn ($h, $uid) => $uid === 'admin');

		$this->assertTrue($this->svc->canManageShares(1, 'admin', Share::TYPE_CHECKLIST, 5));
		$this->assertFalse($this->svc->canManageShares(1, 'alice', Share::TYPE_CHECKLIST, 5));
	}

	public function testPrivateListSharesBelongToItsOwnerAlone(): void {
		$this->permissions->method('isAdmin')->willReturnCallback(fn ($h, $uid) => $uid === 'admin');
		$this->permissions->method('listOwner')->willReturn('alice');

		$this->assertTrue($this->svc->canManageShares(1, 'alice', Share::TYPE_CHECKLIST, 5));
		$this->assertFalse($this->svc->canManageShares(1, 'admin', Share::TYPE_CHECKLIST, 5));
		$this->assertFalse($this->svc->canManageShares(1, 'bob', Share::TYPE_CHECKLIST, 5));
	}

	public function testSetSharesRejectsNonMember(): void {
		$this->permissions->method('isAdmin')->willReturn(true);
		$this->noteMapper->method('findById')->willReturn($this->note(1));
		$this->memberMapper->method('findForUserAndHouse')->willReturn(null);

		$this->expectException(\InvalidArgumentException::class);
		$this->svc->setSharesForEntity(1, 'admin', Share::TYPE_NOTE, 5, [
			['uid' => 'stranger', 'permission' => Share::PERM_VIEW],
		]);
	}

	public function testSetSharesRejectsUnauthorizedManager(): void {
		$this->permissions->method('isAdmin')->willReturn(false);
		$this->noteMapper->method('findById')->willReturn($this->note(1));

		$this->expectException(ForbiddenException::class);
		$this->svc->setSharesForEntity(1, 'bob', Share::TYPE_NOTE, 5, []);
	}

	public function testSetSharesPersistsForMember(): void {
		$this->permissions->method('isAdmin')->willReturn(true);
		$this->noteMapper->method('findById')->willReturn($this->note(1));
		$this->memberMapper->method('findForUserAndHouse')->willReturn(new HouseMember());
		$entries = [['uid' => 'bob', 'permission' => Share::PERM_EDIT]];
		$this->shareMapper->expects($this->once())
			->method('setSharesForEntity')
			->with(1, Share::TYPE_NOTE, 5, 'admin', $entries);

		$this->svc->setSharesForEntity(1, 'admin', Share::TYPE_NOTE, 5, $entries);
	}

	public function testAdminCannotManageSharesOnAnotherHousesEntity(): void {
		$this->permissions->method('isAdmin')->willReturn(true);
		$this->noteMapper->method('findById')->willReturn($this->note(2));

		$this->assertFalse($this->svc->canManageShares(1, 'admin', Share::TYPE_NOTE, 5));
	}

	public function testSetSharesRejectsAnotherHousesEntity(): void {
		$this->permissions->method('isAdmin')->willReturn(true);
		$this->memberMapper->method('findForUserAndHouse')->willReturn(new HouseMember());
		$this->noteMapper->method('findById')->willReturn($this->note(2));
		$this->shareMapper->expects($this->never())->method('setSharesForEntity');

		$this->expectException(ForbiddenException::class);
		$this->svc->setSharesForEntity(1, 'admin', Share::TYPE_NOTE, 5, [
			['uid' => 'admin', 'permission' => Share::PERM_EDIT],
		]);
	}

	public function testRoleGivesNoAccessToAnotherHousesEntity(): void {
		$this->permissions->method('roleLevel')->willReturn(PermissionService::LEVEL_EDIT);
		$this->noteMapper->method('findById')->willReturn($this->note(2));

		$this->assertFalse($this->svc->canView(1, 'admin', Share::TYPE_NOTE, 5));
	}

	public function testMissingEntityGivesNoAccess(): void {
		$this->permissions->method('roleLevel')->willReturn(PermissionService::LEVEL_EDIT);
		$this->noteMapper->method('findById')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException(''));

		$this->assertFalse($this->svc->canView(1, 'admin', Share::TYPE_NOTE, 5));
	}

	public function testShareLookupsAreScopedToTheHouse(): void {
		$this->shareMapper->expects($this->once())
			->method('findForUserAndEntity')
			->with(1, 'alice', Share::TYPE_NOTE, 5)
			->willReturn(null);

		$this->assertFalse($this->svc->hasEditShare(1, 'alice', Share::TYPE_NOTE, 5));
	}
}
