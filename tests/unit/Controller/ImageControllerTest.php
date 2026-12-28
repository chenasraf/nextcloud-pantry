<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Controller;

use OCA\Pantry\Controller\ImageController;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\Photo;
use OCA\Pantry\Db\PhotoMapper;
use OCA\Pantry\Service\HouseAuthService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ImageControllerTest extends TestCase {
	/** @var ChecklistItemMapper&MockObject */
	private ChecklistItemMapper $itemMapper;
	/** @var IRootFolder&MockObject */
	private IRootFolder $rootFolder;
	/** @var PhotoMapper&MockObject */
	private PhotoMapper $photoMapper;
	/** @var IPreview&MockObject */
	private IPreview $preview;
	private ImageController $controller;

	protected function setUp(): void {
		$this->itemMapper = $this->createMock(ChecklistItemMapper::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->photoMapper = $this->createMock(PhotoMapper::class);
		$this->preview = $this->createMock(IPreview::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$this->controller = new ImageController(
			'pantry',
			$this->createMock(IRequest::class),
			$this->createMock(HouseAuthService::class),
			$this->photoMapper,
			$this->itemMapper,
			$this->rootFolder,
			$this->preview,
			$session,
		);
	}

	public function testItemPreviewRefusesFileThatIsNoItemImageInTheHouse(): void {
		$this->itemMapper->expects($this->once())
			->method('houseHasItemImage')
			->with(1, 42, 'alice')
			->willReturn(false);
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$resp = $this->controller->itemImagePreview(1, 42, 'alice');

		$this->assertInstanceOf(DataResponse::class, $resp);
		$this->assertSame(Http::STATUS_NOT_FOUND, $resp->getStatus());
	}

	public function testItemDownloadRefusesFileThatIsNoItemImageInTheHouse(): void {
		$this->itemMapper->method('houseHasItemImage')->willReturn(false);
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$resp = $this->controller->itemImageDownload(1, 42, 'alice');

		$this->assertInstanceOf(DataResponse::class, $resp);
		$this->assertSame(Http::STATUS_NOT_FOUND, $resp->getStatus());
	}

	public function testPhotoDownloadServesTheOriginalAsAnAttachment(): void {
		$photo = new Photo();
		$photo->setHouseId(1);
		$photo->setUploadedBy('alice');
		$photo->setFileId(42);
		$this->photoMapper->method('findById')->with(7, true)->willReturn($photo);
		$this->givenFile('alice', 42, 'Christmas tree.jpg', 'image/jpeg');
		$this->preview->expects($this->never())->method('getPreview');

		$resp = $this->controller->photoDownload(1, 7);

		$this->assertInstanceOf(FileDisplayResponse::class, $resp);
		$headers = $resp->getHeaders();
		$this->assertSame('image/jpeg', $headers['Content-Type']);
		$this->assertSame(
			'attachment; filename="Christmas tree.jpg"; filename*=UTF-8\'\'Christmas%20tree.jpg',
			$headers['Content-Disposition'],
		);
	}

	public function testPhotoDownloadRefusesPhotoFromAnotherHouse(): void {
		$photo = new Photo();
		$photo->setHouseId(2);
		$photo->setUploadedBy('alice');
		$photo->setFileId(42);
		$this->photoMapper->method('findById')->willReturn($photo);
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->expectException(OCSNotFoundException::class);

		$this->controller->photoDownload(1, 7);
	}

	public function testItemDownloadRefusesFilesThatAreNotImages(): void {
		$this->itemMapper->method('houseHasItemImage')->willReturn(true);
		$this->givenFile('alice', 42, 'notes.txt', 'text/plain');

		$resp = $this->controller->itemImageDownload(1, 42, 'alice');

		$this->assertInstanceOf(DataResponse::class, $resp);
		$this->assertSame(Http::STATUS_NOT_FOUND, $resp->getStatus());
	}

	private function givenFile(string $owner, int $fileId, string $name, string $mime): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getMimetype')->willReturn($mime);
		$file->method('getMimeType')->willReturn($mime);
		$file->method('getMTime')->willReturn(0);
		// getUserFolder returns a Folder on older servers and an IUserFolder on
		// newer ones, so mock whichever this server declares.
		$returnType = (new \ReflectionMethod(IRootFolder::class, 'getUserFolder'))->getReturnType();
		/** @var class-string<Folder> $folderClass */
		$folderClass = $returnType instanceof \ReflectionNamedType ? $returnType->getName() : Folder::class;
		$folder = $this->createMock($folderClass);
		$folder->method('getById')->with($fileId)->willReturn([$file]);
		$this->rootFolder->method('getUserFolder')->with($owner)->willReturn($folder);
	}
}
