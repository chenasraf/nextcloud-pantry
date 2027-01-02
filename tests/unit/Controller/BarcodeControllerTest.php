<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Controller;

use OCA\Pantry\Controller\BarcodeController;
use OCA\Pantry\Db\BarcodeCache;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Service\BarcodeService;
use OCA\Pantry\Service\HouseAuthService;
use OCA\Pantry\Service\PermissionService;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BarcodeControllerTest extends TestCase {
	/** @var BarcodeService&MockObject */
	private BarcodeService $barcodes;
	/** @var HouseAuthService&MockObject */
	private HouseAuthService $auth;
	/** @var PermissionService&MockObject */
	private PermissionService $permissions;
	private BarcodeController $controller;

	protected function setUp(): void {
		$this->barcodes = $this->createMock(BarcodeService::class);
		$this->auth = $this->createMock(HouseAuthService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$this->controller = new BarcodeController(
			'pantry',
			$this->createMock(IRequest::class),
			$this->barcodes,
			$this->auth,
			$this->permissions,
			$session,
		);
	}

	private function makeCache(): BarcodeCache {
		$c = new BarcodeCache();
		$c->setEan('4001724819103');
		$c->setName('Cola Zero');
		$c->setBrand('Acme');
		$c->setCategory('Beverages');
		$c->setImageUrl('https://images/x.jpg');
		$c->setProvider('openfoodfacts');
		return $c;
	}

	public function testShowReturnsCachedBarcode(): void {
		$this->barcodes->method('getFromCache')->with('4001724819103')->willReturn($this->makeCache());

		$response = $this->controller->show('4001724819103');

		$this->assertSame([
			'ean' => '4001724819103',
			'name' => 'Cola Zero',
			'brand' => 'Acme',
			'category' => 'Beverages',
			'imageUrl' => 'https://images/x.jpg',
			'provider' => 'openfoodfacts',
			'names' => null,
		], $response->getData());
	}

	public function testShowReturnsNameParts(): void {
		$cache = $this->makeCache();
		$cache->setNames('{"productName":"Zero","genericName":"Soda","brands":["Acme"]}');
		$this->barcodes->method('getFromCache')->willReturn($cache);

		$response = $this->controller->show('4001724819103');

		$this->assertSame(['productName' => 'Zero', 'genericName' => 'Soda', 'brands' => ['Acme']], $response->getData()['names']);
	}

	public function testShowThrowsNotFoundOnMiss(): void {
		$this->barcodes->method('getFromCache')->willReturn(null);
		$this->expectException(OCSNotFoundException::class);
		$this->controller->show('0000000000000');
	}

	public function testStoreDelegatesToService(): void {
		$names = ['productName' => 'Zero', 'genericName' => null, 'brands' => ['Acme']];
		$this->barcodes->expects($this->once())
			->method('saveResult')
			->with($this->callback(fn (array $d) => $d['ean'] === '4001724819103' && $d['name'] === 'Cola Zero' && $d['names'] === $names))
			->willReturn($this->makeCache());

		$response = $this->controller->store('4001724819103', 'Cola Zero', 'Acme', 'Beverages', 'https://images/x.jpg', 'openfoodfacts', null, $names);
		$this->assertSame('Cola Zero', $response->getData()['name']);
	}

	public function testHouseShowReturnsTheHouseName(): void {
		$this->permissions->method('canAccessList')->willReturn(true);
		$this->barcodes->expects($this->once())
			->method('findHouseName')
			->willReturnCallback(function (int $houseId, string $ean, callable $canAccess): array {
				$this->assertSame(3, $houseId);
				$this->assertTrue($canAccess(10));
				return ['name' => 'OxiClean', 'categoryId' => 7];
			});

		$response = $this->controller->houseShow(3, '4001724819103');

		$this->assertSame(['name' => 'OxiClean', 'categoryId' => 7], $response->getData());
	}

	public function testHouseShowThrowsNotFoundWithoutMatch(): void {
		$this->barcodes->method('findHouseName')->willReturn(null);
		$this->expectException(OCSNotFoundException::class);
		$this->controller->houseShow(3, '4001724819103');
	}

	public function testHouseShowRefusesNonMembers(): void {
		$this->auth->method('requireMember')->willThrowException(new ForbiddenException('Not a member of this house'));
		$this->barcodes->expects($this->never())->method('findHouseName');
		$this->expectException(OCSForbiddenException::class);
		$this->controller->houseShow(3, '4001724819103');
	}
}
