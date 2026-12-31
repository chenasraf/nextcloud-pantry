<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Controller;

use OCA\Pantry\Activity\ActivityPublisher;
use OCA\Pantry\Db\Photo;
use OCA\Pantry\Db\PhotoFolder;
use OCA\Pantry\Db\Share;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Permission\Permission;
use OCA\Pantry\ResponseDefinitions;
use OCA\Pantry\Service\HouseAuthService;
use OCA\Pantry\Service\HouseService;
use OCA\Pantry\Service\ImageService;
use OCA\Pantry\Service\NotificationService;
use OCA\Pantry\Service\PermissionService;
use OCA\Pantry\Service\PhotoService;
use OCA\Pantry\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type PantryPhoto from ResponseDefinitions
 * @psalm-import-type PantryPhotoFolder from ResponseDefinitions
 * @psalm-import-type PantrySuccess from ResponseDefinitions
 * @psalm-api
 */
final class PhotoController extends OCSController {
	use TranslatesDomainExceptions;

	public function __construct(
		string $appName,
		IRequest $request,
		private PhotoService $photos,
		private HouseAuthService $auth,
		private HouseService $houses,
		private ImageService $images,
		private NotificationService $notifications,
		private ActivityPublisher $activity,
		private PermissionService $permissions,
		private ShareService $shares,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	// ----- Folders -----

	/**
	 * List all photo folders in a house
	 *
	 * @param int $houseId House id.
	 * @param string $sortBy Sort mode (custom, newest, oldest, description_asc, description_desc).
	 * @param int<1, 500> $limit Maximum number of folders to return.
	 * @param int<0, max> $offset Number of folders to skip.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryPhotoFolder>, array{}>
	 *
	 * 200: Folders returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/photos/folders')]
	#[NoAdminRequired]
	#[Permission(['canViewPhotos'])]
	public function indexFolders(int $houseId, string $sortBy = 'custom', int $limit = 100, int $offset = 0): DataResponse {
		return $this->runAction(function () use ($houseId, $sortBy, $limit, $offset): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$all = $this->photos->listFolders($houseId, $sortBy);
			$sliced = array_slice($all, max(0, $offset), max(0, $limit));
			$roleEdit = $this->permissions->can($houseId, $uid, 'canMovePhotos');
			$shareMap = $this->shares->userShareMap($houseId, $uid);
			return new DataResponse(array_map(fn ($f) => $this->folderJson($f, $roleEdit, $shareMap), $sliced));
		});
	}

	/**
	 * Create a photo folder
	 *
	 * @param int $houseId House id.
	 * @param string $name Folder name.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryPhotoFolder, array{}>
	 *
	 * 200: Folder created
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/photos/folders')]
	#[NoAdminRequired]
	#[Permission(['canMovePhotos'])]
	public function createFolder(int $houseId, string $name): DataResponse {
		return $this->runAction(function () use ($houseId, $name): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$folder = $this->photos->createFolder($houseId, $name);
			$this->activity->publishFolderCreated(
				$houseId,
				$this->houses->get($houseId)->getName(),
				$uid,
				(int)$folder->getId(),
				$folder->getName(),
			);
			$roleEdit = $this->permissions->can($houseId, $uid, 'canMovePhotos');
			return new DataResponse($this->folderJson($folder, $roleEdit, $this->shares->userShareMap($houseId, $uid)));
		});
	}

	/**
	 * Update a photo folder
	 *
	 * @param int $houseId House id.
	 * @param int $folderId Folder id.
	 * @param string|null $name New name.
	 * @param int|null $sortOrder New sort order.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryPhotoFolder, array{}>
	 *
	 * 200: Folder updated
	 */
	#[ApiRoute(verb: 'PATCH', url: '/api/houses/{houseId}/photos/folders/{folderId}')]
	#[NoAdminRequired]
	#[Permission(['canViewPhotos'])]
	public function updateFolder(int $houseId, int $folderId, ?string $name = null, ?int $sortOrder = null): DataResponse {
		return $this->runAction(function () use ($houseId, $folderId, $name, $sortOrder): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$existing = $this->photos->getFolder($folderId);
			$this->assertInHouse($existing->getHouseId(), $houseId, 'Folder');
			// Editing a folder needs the move capability or an editor share on it.
			if (!$this->permissions->can($houseId, $uid, 'canMovePhotos')
				&& !$this->shares->hasEditShare($houseId, $uid, Share::TYPE_PHOTO_FOLDER, $folderId)) {
				throw new ForbiddenException('Missing permission: canMovePhotos');
			}
			$oldName = $existing->getName();
			$patch = [];
			if ($name !== null) {
				$patch['name'] = $name;
			}
			if ($sortOrder !== null) {
				$patch['sortOrder'] = $sortOrder;
			}
			$folder = $this->photos->updateFolder($folderId, $patch);
			if ($name !== null && $folder->getName() !== $oldName) {
				$this->activity->publishFolderRenamed(
					$houseId,
					$this->houses->get($houseId)->getName(),
					$uid,
					$folderId,
					$oldName,
					$folder->getName(),
				);
			}
			$roleEdit = $this->permissions->can($houseId, $uid, 'canMovePhotos');
			return new DataResponse($this->folderJson($folder, $roleEdit, $this->shares->userShareMap($houseId, $uid)));
		});
	}

	/**
	 * Delete a photo folder
	 *
	 * When deleteContents is false (default), photos are moved to the board root.
	 * When true, the folder and all its photos (including files) are permanently deleted.
	 *
	 * @param int $houseId House id.
	 * @param int $folderId Folder id.
	 * @param bool $deleteContents Whether to also delete photos inside the folder.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Folder deleted
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/houses/{houseId}/photos/folders/{folderId}')]
	#[NoAdminRequired]
	#[Permission(['canDeletePhotos'])]
	public function deleteFolder(int $houseId, int $folderId, bool $deleteContents = false): DataResponse {
		return $this->runAction(function () use ($houseId, $folderId, $deleteContents): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$existing = $this->photos->getFolder($folderId);
			$this->assertInHouse($existing->getHouseId(), $houseId, 'Folder');
			$folderName = $existing->getName();
			$this->photos->deleteFolder($folderId, $deleteContents, $uid);
			$this->activity->publishFolderDeleted(
				$houseId,
				$this->houses->get($houseId)->getName(),
				$uid,
				$folderId,
				$folderName,
			);
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Batch reorder folders
	 *
	 * @param int $houseId House id.
	 * @param list<array{id: int, sortOrder: int}> $items Reorder entries.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Folders reordered
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/photos/folders/reorder')]
	#[NoAdminRequired]
	#[Permission(['canMovePhotos'])]
	public function reorderFolders(int $houseId, array $items = []): DataResponse {
		return $this->runAction(function () use ($houseId, $items): DataResponse {
			$this->auth->requireMember($houseId, $this->requireUid());
			$this->photos->reorderFolders($houseId, $items);
			return new DataResponse(['success' => true]);
		});
	}

	// ----- Photos -----

	/**
	 * List all photos in a house
	 *
	 * @param int $houseId House id.
	 * @param string $sortBy Sort mode (custom, newest, oldest, description_asc, description_desc).
	 * @param int<1, 1000> $limit Maximum number of photos to return.
	 * @param int<0, max> $offset Number of photos to skip.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryPhoto>, array{}>
	 *
	 * 200: Photos returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/photos')]
	#[NoAdminRequired]
	#[Permission(['canViewPhotos'])]
	public function indexPhotos(int $houseId, string $sortBy = 'custom', int $limit = 200, int $offset = 0): DataResponse {
		return $this->runAction(function () use ($houseId, $sortBy, $limit, $offset): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$all = $this->photos->listPhotos($houseId, $sortBy);
			$sliced = array_slice($all, max(0, $offset), max(0, $limit));
			$roleEdit = $this->permissions->can($houseId, $uid, 'canUpdatePhotos');
			$shareMap = $this->shares->userShareMap($houseId, $uid);
			return new DataResponse(array_map(fn ($p) => $this->photoJson($p, $roleEdit, $shareMap), $sliced));
		});
	}

	/**
	 * List soft-deleted photos in a house (trash)
	 *
	 * Returns photos whose deleted_at is set, most recently deleted first.
	 *
	 * @param int $houseId House id.
	 * @param int<1, 1000> $limit Maximum number of photos to return.
	 * @param int<0, max> $offset Number of photos to skip.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<PantryPhoto>, array{}>
	 *
	 * 200: Deleted photos returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/photos/trash')]
	#[NoAdminRequired]
	#[Permission(['canViewPhotos'])]
	public function indexDeletedPhotos(int $houseId, int $limit = 200, int $offset = 0): DataResponse {
		return $this->runAction(function () use ($houseId, $limit, $offset): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$all = $this->photos->listDeletedPhotos($houseId);
			$sliced = array_slice($all, max(0, $offset), max(0, $limit));
			$roleEdit = $this->permissions->can($houseId, $uid, 'canUpdatePhotos');
			$shareMap = $this->shares->userShareMap($houseId, $uid);
			return new DataResponse(array_map(fn ($p) => $this->photoJson($p, $roleEdit, $shareMap), $sliced));
		});
	}

	/**
	 * Empty the photos trash, permanently deleting every soft-deleted photo
	 *
	 * @param int $houseId House id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Trash emptied
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/houses/{houseId}/photos/trash')]
	#[NoAdminRequired]
	#[Permission(['canDeletePhotos'])]
	public function emptyTrash(int $houseId): DataResponse {
		return $this->runAction(function () use ($houseId): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$this->photos->emptyTrash($houseId, $uid);
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Upload a photo
	 *
	 * Expects a multipart/form-data request with the image file in a field
	 * named **image**. The optional folderId and caption may be sent as
	 * additional form fields.
	 *
	 * @param int $houseId House id.
	 * @param int|null $folderId Optional folder id to place the photo in.
	 * @param string|null $caption Optional caption.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryPhoto, array{}>
	 *
	 * 200: Photo uploaded
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/photos')]
	#[NoAdminRequired]
	#[Permission(['canUploadPhotos'])]
	public function uploadPhoto(int $houseId, ?int $folderId = null, ?string $caption = null): DataResponse {
		return $this->runAction(function () use ($houseId, $folderId, $caption): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$folderId = $this->resolveTargetFolder($houseId, $folderId);

			$data = $this->request->getUploadedFile('image');
			if ($data === null || !is_array($data) || ($data['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
				throw new \InvalidArgumentException('No image uploaded');
			}
			$tmp = (string)($data['tmp_name'] ?? '');
			if ($tmp === '' || !is_uploaded_file($tmp)) {
				throw new \InvalidArgumentException('Invalid upload');
			}
			$bytes = file_get_contents($tmp);
			if ($bytes === false) {
				throw new \RuntimeException('Could not read uploaded file');
			}
			$original = (string)($data['name'] ?? 'image.jpg');
			$fileId = $this->images->uploadPhoto($uid, $houseId, $original, $bytes);

			return new DataResponse($this->addPhoto($houseId, $uid, $fileId, $folderId, $caption, false));
		});
	}

	/**
	 * Add a photo from the account's own files
	 *
	 * In **link** mode the photo shows the picked file itself, which stays where
	 * it is and is never deleted with the photo. In **import** mode the file is
	 * copied into the Pantry photo folder and the photo owns that copy.
	 *
	 * @param int $houseId House id.
	 * @param int $fileId Nextcloud file id of an image the account can read.
	 * @param 'link'|'import' $mode Whether to link the file or import a copy.
	 * @param int|null $folderId Optional folder id to place the photo in.
	 * @param string|null $caption Optional caption.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryPhoto, array{}>
	 *
	 * 200: Photo added
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/photos/files')]
	#[NoAdminRequired]
	#[Permission(['canUploadPhotos'])]
	public function addPhotoFromFiles(int $houseId, int $fileId, string $mode, ?int $folderId = null, ?string $caption = null): DataResponse {
		return $this->runAction(function () use ($houseId, $fileId, $mode, $folderId, $caption): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$folderId = $this->resolveTargetFolder($houseId, $folderId);

			$photoFileId = $this->images->attachPhotoFromFiles($uid, $houseId, $fileId, $mode);

			return new DataResponse($this->addPhoto($houseId, $uid, $photoFileId, $folderId, $caption, $this->images->isLinkMode($mode)));
		});
	}

	private function resolveTargetFolder(int $houseId, ?int $folderId): ?int {
		if ($folderId === null || $folderId <= 0) {
			return null;
		}
		$folder = $this->photos->getFolder($folderId);
		$this->assertInHouse($folder->getHouseId(), $houseId, 'Folder');
		return $folderId;
	}

	private function addPhoto(int $houseId, string $uid, int $fileId, ?int $folderId, ?string $caption, bool $fileLinked): array {
		$photo = $this->photos->addPhoto($houseId, $uid, $fileId, $folderId, $caption, $fileLinked);
		$this->notifications->notifyPhotoUploaded($houseId, $uid);
		$folderName = null;
		if ($folderId !== null) {
			try {
				$folderName = $this->photos->getFolder($folderId)->getName();
			} catch (\Throwable) {
				// best-effort
			}
		}
		$this->activity->publishPhotoUploaded(
			$houseId,
			$this->houses->get($houseId)->getName(),
			$uid,
			(int)$photo->getId(),
			$photo->getCaption(),
			$folderId,
			$folderName,
		);
		$roleEdit = $this->permissions->can($houseId, $uid, 'canUpdatePhotos');
		return $this->photoJson($photo, $roleEdit, $this->shares->userShareMap($houseId, $uid));
	}

	/**
	 * Update a photo
	 *
	 * @param int $houseId House id.
	 * @param int $photoId Photo id.
	 * @param string|null $caption New caption (empty string clears).
	 * @param int|null $folderId New folder id (0 or negative moves to root).
	 * @param int|null $sortOrder New sort order.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryPhoto, array{}>
	 *
	 * 200: Photo updated
	 */
	#[ApiRoute(verb: 'PATCH', url: '/api/houses/{houseId}/photos/{photoId}', requirements: ['photoId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canViewPhotos'])]
	public function updatePhoto(int $houseId, int $photoId, ?string $caption = null, ?int $folderId = null, ?int $sortOrder = null): DataResponse {
		return $this->runAction(function () use ($houseId, $photoId, $caption, $folderId, $sortOrder): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$existing = $this->photos->getPhoto($photoId);
			$this->assertInHouse($existing->getHouseId(), $houseId, 'Photo');
			// Editing needs the role capability or an editor share on the photo
			// (or its containing folder).
			if (!$this->permissions->can($houseId, $uid, 'canUpdatePhotos')
				&& !$this->shares->hasEditShare($houseId, $uid, Share::TYPE_PHOTO, $photoId)) {
				throw new ForbiddenException('Missing permission: canUpdatePhotos');
			}
			$previousFolderId = $existing->getFolderId();

			$patch = [];
			if ($caption !== null) {
				$patch['caption'] = $caption;
			}
			if ($folderId !== null) {
				// Changing the folder is a move and needs the move capability.
				$normalizedFolderId = $folderId > 0 ? $folderId : null;
				if ($normalizedFolderId !== $previousFolderId
					&& !$this->permissions->isAdmin($houseId, $uid)
					&& !$this->permissions->can($houseId, $uid, 'canMovePhotos')) {
					throw new ForbiddenException('Missing permission: canMovePhotos');
				}
				if ($folderId > 0) {
					$folder = $this->photos->getFolder($folderId);
					$this->assertInHouse($folder->getHouseId(), $houseId, 'Folder');
				}
				$patch['folderId'] = $folderId;
			}
			if ($sortOrder !== null) {
				$patch['sortOrder'] = $sortOrder;
			}
			$photo = $this->photos->updatePhoto($photoId, $patch);

			if ($folderId !== null && $photo->getFolderId() !== $previousFolderId) {
				$this->activity->publishPhotoMoved(
					$houseId,
					$this->houses->get($houseId)->getName(),
					$uid,
					$photoId,
					$photo->getCaption(),
					$previousFolderId,
					$this->safeFolderName($previousFolderId),
					$photo->getFolderId(),
					$this->safeFolderName($photo->getFolderId()),
				);
			}
			$roleEdit = $this->permissions->can($houseId, $uid, 'canUpdatePhotos');
			return new DataResponse($this->photoJson($photo, $roleEdit, $this->shares->userShareMap($houseId, $uid)));
		});
	}

	/**
	 * Delete a photo
	 *
	 * @param int $houseId House id.
	 * @param int $photoId Photo id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Photo deleted
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/houses/{houseId}/photos/{photoId}', requirements: ['photoId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canDeletePhotos'])]
	public function deletePhoto(int $houseId, int $photoId): DataResponse {
		return $this->runAction(function () use ($houseId, $photoId): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$existing = $this->photos->getPhoto($photoId);
			$this->assertInHouse($existing->getHouseId(), $houseId, 'Photo');
			$caption = $existing->getCaption();
			$folderId = $existing->getFolderId();
			$folderName = $this->safeFolderName($folderId);
			$this->photos->deletePhoto($photoId);
			$this->activity->publishPhotoDeleted(
				$houseId,
				$this->houses->get($houseId)->getName(),
				$uid,
				$photoId,
				$caption,
				$folderId,
				$folderName,
			);
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Restore a soft-deleted photo back into the active gallery
	 *
	 * @param int $houseId House id.
	 * @param int $photoId Photo id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryPhoto, array{}>
	 *
	 * 200: Photo restored
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/photos/{photoId}/restore', requirements: ['photoId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canDeletePhotos'])]
	public function restorePhoto(int $houseId, int $photoId): DataResponse {
		return $this->runAction(function () use ($houseId, $photoId): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$existing = $this->photos->getPhoto($photoId, includeDeleted: true);
			$this->assertInHouse($existing->getHouseId(), $houseId, 'Photo');
			$restored = $this->photos->restorePhoto($photoId);
			$roleEdit = $this->permissions->can($houseId, $uid, 'canUpdatePhotos');
			return new DataResponse($this->photoJson($restored, $roleEdit, $this->shares->userShareMap($houseId, $uid)));
		});
	}

	/**
	 * Permanently delete a photo, bypassing the trash
	 *
	 * Works on both live photos and photos already in trash. Also removes
	 * the underlying file from the user's storage.
	 *
	 * @param int $houseId House id.
	 * @param int $photoId Photo id.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Photo permanently deleted
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/houses/{houseId}/photos/{photoId}/permanent', requirements: ['photoId' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canDeletePhotos'])]
	public function permanentlyDeletePhoto(int $houseId, int $photoId): DataResponse {
		return $this->runAction(function () use ($houseId, $photoId): DataResponse {
			$uid = $this->requireUid();
			$this->auth->requireMember($houseId, $uid);
			$existing = $this->photos->getPhoto($photoId, includeDeleted: true);
			$this->assertInHouse($existing->getHouseId(), $houseId, 'Photo');
			$this->photos->permanentlyDeletePhoto($photoId, $uid);
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Batch reorder photos
	 *
	 * @param int $houseId House id.
	 * @param list<array{id: int, sortOrder: int}> $items Reorder entries.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantrySuccess, array{}>
	 *
	 * 200: Photos reordered
	 */
	#[ApiRoute(verb: 'POST', url: '/api/houses/{houseId}/photos/reorder')]
	#[NoAdminRequired]
	#[Permission(['canMovePhotos'])]
	public function reorderPhotos(int $houseId, array $items = []): DataResponse {
		return $this->runAction(function () use ($houseId, $items): DataResponse {
			$this->auth->requireMember($houseId, $this->requireUid());
			$this->photos->reorderPhotos($houseId, $items);
			return new DataResponse(['success' => true]);
		});
	}

	/**
	 * Serialize a photo with the current user's effective `canEdit` flag (role
	 * capability, or an editor share on the photo or its containing folder).
	 *
	 * @param array<string, array<int, string>> $shareMap
	 */
	private function photoJson(Photo $photo, bool $roleEdit, array $shareMap): array {
		return array_merge($photo->jsonSerialize(), [
			'canEdit' => $this->shares->canEditFromMap(
				Share::TYPE_PHOTO,
				(int)$photo->getId(),
				$roleEdit,
				$shareMap,
				$photo->getFolderId(),
			),
		]);
	}

	/**
	 * Serialize a folder with the current user's effective `canEdit` flag (the
	 * move capability, or an editor share on the folder).
	 *
	 * @param array<string, array<int, string>> $shareMap
	 */
	private function folderJson(PhotoFolder $folder, bool $roleEdit, array $shareMap): array {
		return array_merge($folder->jsonSerialize(), [
			'canEdit' => $this->shares->canEditFromMap(Share::TYPE_PHOTO_FOLDER, (int)$folder->getId(), $roleEdit, $shareMap),
		]);
	}

	private function requireUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new ForbiddenException('Not authenticated');
		}
		return $user->getUID();
	}

	private function assertInHouse(int $entityHouseId, int $routeHouseId, string $label): void {
		if ($entityHouseId !== $routeHouseId) {
			throw new NotFoundException($label . ' does not belong to this house');
		}
	}

	private function safeFolderName(?int $folderId): ?string {
		if ($folderId === null) {
			return null;
		}
		try {
			return $this->photos->getFolder($folderId)->getName();
		} catch (\Throwable) {
			return null;
		}
	}
}
