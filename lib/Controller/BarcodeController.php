<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Controller;

use OCA\Pantry\Db\BarcodeCache;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Permission\Permission;
use OCA\Pantry\ResponseDefinitions;
use OCA\Pantry\Service\BarcodeService;
use OCA\Pantry\Service\HouseAuthService;
use OCA\Pantry\Service\PermissionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-import-type PantryBarcode from ResponseDefinitions
 * @psalm-import-type PantryHouseBarcodeName from ResponseDefinitions
 * @psalm-api
 */
final class BarcodeController extends OCSController {
	use TranslatesDomainExceptions;

	public function __construct(
		string $appName,
		IRequest $request,
		private BarcodeService $barcodes,
		private HouseAuthService $auth,
		private PermissionService $permissions,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Look up a barcode in the shared cache
	 *
	 * Cache-only: never makes an external call. A miss returns 404 so the
	 * client resolves it from its own IP and writes the result back.
	 *
	 * @param string $ean Barcode digits (EAN/UPC).
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryBarcode, array{}>
	 *
	 * 200: Barcode found in cache
	 */
	#[ApiRoute(verb: 'GET', url: '/api/barcode/{ean}', requirements: ['ean' => '\d+'])]
	#[NoAdminRequired]
	public function show(string $ean): DataResponse {
		return $this->runAction(function () use ($ean): DataResponse {
			$cached = $this->barcodes->getFromCache($ean);
			if ($cached === null) {
				throw new NotFoundException('Barcode not found');
			}
			return new DataResponse($this->serialize($cached));
		});
	}

	/**
	 * Write a resolved barcode back to the shared cache
	 *
	 * @param string $ean Barcode digits (EAN/UPC).
	 * @param string $name Resolved product name.
	 * @param string|null $brand Brand name.
	 * @param string|null $category Provider category hint (for best-match).
	 * @param string|null $imageUrl Product image URL.
	 * @param string|null $provider Id of the source that resolved it.
	 * @param string|null $raw Raw provider payload.
	 * @param array<string, mixed>|null $names The name parts the provider gave: `productName` and `genericName` (strings or null) and `brands` (every listed brand, in order). Anything else is dropped; when it isn't an object, the row keeps the parts it already has.
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryBarcode, array{}>
	 *
	 * 200: Barcode cached
	 */
	#[ApiRoute(verb: 'POST', url: '/api/barcode')]
	#[NoAdminRequired]
	public function store(
		string $ean,
		string $name,
		?string $brand = null,
		?string $category = null,
		?string $imageUrl = null,
		?string $provider = null,
		?string $raw = null,
		?array $names = null,
	): DataResponse {
		return $this->runAction(function () use ($ean, $name, $brand, $category, $imageUrl, $provider, $raw, $names): DataResponse {
			$cached = $this->barcodes->saveResult([
				'ean' => $ean,
				'name' => $name,
				'brand' => $brand,
				'category' => $category,
				'imageUrl' => $imageUrl,
				'provider' => $provider,
				'raw' => $raw,
				'names' => $names,
			]);
			return new DataResponse($this->serialize($cached));
		});
	}

	/**
	 * Look up what the house calls a barcode
	 *
	 * The name and category of the most recently changed item in the house
	 * carrying this barcode, on any list the caller can open, archived items
	 * included. Use it ahead of the shared cache: it is the name the household
	 * chose. It never leaves the house.
	 *
	 * @param int $houseId House id.
	 * @param string $ean Barcode digits (EAN/UPC).
	 *
	 * @return DataResponse<Http::STATUS_OK, PantryHouseBarcodeName, array{}>
	 *
	 * 200: An item in the house carries this barcode
	 */
	#[ApiRoute(verb: 'GET', url: '/api/houses/{houseId}/barcode/{ean}', requirements: ['ean' => '\d+'])]
	#[NoAdminRequired]
	#[Permission(['canViewLists'])]
	public function houseShow(int $houseId, string $ean): DataResponse {
		return $this->runAction(function () use ($houseId, $ean): DataResponse {
			$user = $this->userSession->getUser();
			if ($user === null) {
				throw new ForbiddenException('Not authenticated');
			}
			$uid = $user->getUID();
			$this->auth->requireMember($houseId, $uid);
			$access = [];
			$found = $this->barcodes->findHouseName(
				$houseId,
				$ean,
				function (int $listId) use ($houseId, $uid, &$access): bool {
					return $access[$listId] ??= $this->permissions->canAccessList($houseId, $uid, $listId);
				},
			);
			if ($found === null) {
				throw new NotFoundException('Barcode not found in this house');
			}
			return new DataResponse($found);
		});
	}

	/**
	 * @return PantryBarcode
	 */
	private function serialize(BarcodeCache $cache): array {
		return [
			'ean' => $cache->getEan(),
			'name' => $cache->getName(),
			'brand' => $cache->getBrand(),
			'category' => $cache->getCategory(),
			'imageUrl' => $cache->getImageUrl(),
			'provider' => $cache->getProvider(),
			'names' => $cache->decodedNames(),
		];
	}
}
