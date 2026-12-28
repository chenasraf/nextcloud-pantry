<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Controller;

use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\Photo;
use OCA\Pantry\Db\PhotoMapper;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Service\HouseAuthService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\OCSController;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Serve images from the owner's storage so any house member can view them,
 * regardless of Nextcloud sharing settings.
 *
 * @psalm-api
 */
final class ImageController extends OCSController {
	use TranslatesDomainExceptions;

	public function __construct(
		string $appName,
		IRequest $request,
		private HouseAuthService $auth,
		private PhotoMapper $photoMapper,
		private ChecklistItemMapper $itemMapper,
		private IRootFolder $rootFolder,
		private IPreview $previewManager,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Serve a photo board image preview
	 *
	 * @param int $houseId House id.
	 * @param int $photoId Photo record id.
	 * @param int $size Preview size (longest edge).
	 *
	 * @return FileDisplayResponse<Http::STATUS_OK, array{Content-Type: string}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Preview returned
	 * 404: Image not found
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/photos/{photoId}/preview')]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function photoPreview(int $houseId, int $photoId, int $size = 300): FileDisplayResponse|DataResponse {
		return $this->runAction(function () use ($houseId, $photoId, $size) {
			$photo = $this->findHousePhoto($houseId, $photoId);
			return $this->servePreview($photo->getUploadedBy(), $photo->getFileId(), $size);
		});
	}

	/**
	 * Download a photo board image's original file
	 *
	 * @param int $houseId House id.
	 * @param int $photoId Photo record id.
	 *
	 * @return FileDisplayResponse<Http::STATUS_OK, array{Content-Type: string, Content-Disposition: string}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Original file returned
	 * 404: Image not found
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/photos/{photoId}/download')]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function photoDownload(int $houseId, int $photoId): FileDisplayResponse|DataResponse {
		return $this->runAction(function () use ($houseId, $photoId) {
			$photo = $this->findHousePhoto($houseId, $photoId);
			return $this->serveOriginal($photo->getUploadedBy(), $photo->getFileId());
		});
	}

	/**
	 * Serve a checklist item image preview
	 *
	 * @param int $houseId House id.
	 * @param int $fileId Nextcloud file id.
	 * @param string $owner File owner uid.
	 * @param int $size Preview size (longest edge).
	 *
	 * @return FileDisplayResponse<Http::STATUS_OK, array{Content-Type: string}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Preview returned
	 * 404: Image not found
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/image-preview')]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function itemImagePreview(int $houseId, int $fileId, string $owner, int $size = 300): FileDisplayResponse|DataResponse {
		return $this->runAction(function () use ($houseId, $fileId, $owner, $size) {
			if (!$this->isHouseItemImage($houseId, $fileId, $owner)) {
				return new DataResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND);
			}
			return $this->servePreview($owner, $fileId, $size);
		});
	}

	/**
	 * Download a checklist item image's original file
	 *
	 * @param int $houseId House id.
	 * @param int $fileId Nextcloud file id.
	 * @param string $owner File owner uid.
	 *
	 * @return FileDisplayResponse<Http::STATUS_OK, array{Content-Type: string, Content-Disposition: string}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Original file returned
	 * 404: Image not found
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/image-download')]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function itemImageDownload(int $houseId, int $fileId, string $owner): FileDisplayResponse|DataResponse {
		return $this->runAction(function () use ($houseId, $fileId, $owner) {
			if (!$this->isHouseItemImage($houseId, $fileId, $owner)) {
				return new DataResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND);
			}
			return $this->serveOriginal($owner, $fileId);
		});
	}

	private function findHousePhoto(int $houseId, int $photoId): Photo {
		$this->auth->requireMember($houseId, $this->requireUid());

		// Trashed photos still render in the trash view, and their files stay in place until purged.
		try {
			$photo = $this->photoMapper->findById($photoId, true);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Photo not found');
		}
		if ($photo->getHouseId() !== $houseId) {
			throw new NotFoundException('Photo does not belong to this house');
		}
		return $photo;
	}

	private function isHouseItemImage(int $houseId, int $fileId, string $owner): bool {
		$this->auth->requireMember($houseId, $this->requireUid());

		// Images are read straight from the owner's storage, so only files that
		// are an item image in this house may be served.
		return $this->itemMapper->houseHasItemImage($houseId, $fileId, $owner);
	}

	private function findImage(string $ownerUid, int $fileId): ?File {
		$nodes = $this->rootFolder->getUserFolder($ownerUid)->getById($fileId);
		$file = $nodes[0] ?? null;
		if (!$file instanceof File || !str_starts_with($file->getMimetype(), 'image/')) {
			return null;
		}
		return $file;
	}

	/**
	 * @return FileDisplayResponse<Http::STATUS_OK, array{Content-Type: string, Content-Disposition: string}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 */
	private function serveOriginal(string $ownerUid, int $fileId): FileDisplayResponse|DataResponse {
		$file = $this->findImage($ownerUid, $fileId);
		if ($file === null) {
			return new DataResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND);
		}

		$name = $file->getName();
		$ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name) ?? 'image';
		$disposition = 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
		$resp = new FileDisplayResponse($file, Http::STATUS_OK, [
			'Content-Type' => $file->getMimeType(),
			'Content-Disposition' => $disposition,
		]);
		// The constructor overwrites the disposition with an inline one.
		$resp->addHeader('Content-Disposition', $disposition);
		$resp->cacheFor(3600);
		return $resp;
	}

	/**
	 * @return FileDisplayResponse<Http::STATUS_OK, array{Content-Type: string}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 */
	private function servePreview(string $ownerUid, int $fileId, int $size): FileDisplayResponse|DataResponse {
		$size = max(16, min($size, 2048));

		$file = $this->findImage($ownerUid, $fileId);
		if ($file === null) {
			return new DataResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND);
		}

		if ($this->previewManager->isAvailable($file)) {
			$preview = $this->previewManager->getPreview($file, $size, $size);
			$resp = new FileDisplayResponse($preview, Http::STATUS_OK, [
				'Content-Type' => $preview->getMimeType(),
			]);
		} else {
			$resp = new FileDisplayResponse($file, Http::STATUS_OK, [
				'Content-Type' => $file->getMimeType(),
			]);
		}
		$resp->cacheFor(3600);
		return $resp;
	}

	private function requireUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new ForbiddenException('Not authenticated');
		}
		return $user->getUID();
	}
}
