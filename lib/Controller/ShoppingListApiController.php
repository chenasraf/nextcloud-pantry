<?php

declare(strict_types=1);

namespace OCA\Pantry\Controller;

use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Service\ShoppingListProviderService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Pantry's endpoints for the cross-app shopping-list contract (v1, see
 * SHOPPING_LIST_PROVIDER.md), which other apps such as Cookbook use to push items into a
 * Pantry checklist. A thin adapter over {@see ShoppingListProviderService};
 * Pantry's own API is unchanged.
 *
 * @psalm-api
 */
final class ShoppingListApiController extends OCSController {
	use TranslatesDomainExceptions;

	public function __construct(
		string $appName,
		IRequest $request,
		private ShoppingListProviderService $provider,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the checklists the current user can add items to
	 *
	 * @param int<1, 1000>|null $limit Maximum number of lists to return; all when omitted.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<array{id: string, name: string, household: string}>, array{}>
	 *
	 * 200: Lists returned
	 */
	#[ApiRoute(verb: 'GET', url: '/api/shoppinglist/v1/lists')]
	#[NoAdminRequired]
	public function lists(?int $limit = null): DataResponse {
		return $this->runAction(fn (): DataResponse => new DataResponse(self::limitList($this->provider->writableLists($this->requireUid()), $limit)));
	}

	/**
	 * Add items to a checklist
	 *
	 * @param string $listId Target list id, from the lists endpoint.
	 * @param list<array{raw: string, name?: string, quantity?: float, unit?: string, note?: string, source?: array{app?: string, id?: string, label?: string, url?: string}}>|null $items 1 to 200 items. Only `raw` is required; it is the item name when `name` is missing.
	 *
	 * @return DataResponse<Http::STATUS_CREATED, array{items: list<array{id: string, merged: bool}>, count: int}, array{}>
	 * @throws OCSBadRequestException An item is invalid; the message names the field
	 * @throws OCSForbiddenException The user cannot add items to this list
	 * @throws OCSNotFoundException The list does not exist
	 *
	 * 201: Items added, one entry per request item in request order. Pantry never merges, so `merged` is always false.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/shoppinglist/v1/lists/{listId}/items', requirements: ['listId' => '\d+'])]
	#[NoAdminRequired]
	public function addItems(string $listId, mixed $items = null): DataResponse {
		return $this->runAction(function () use ($listId, $items): DataResponse {
			$created = $this->provider->addItems($this->requireUid(), (int)$listId, $items);
			return new DataResponse([
				'items' => array_map(static fn ($item): array => ['id' => (string)$item->getId(), 'merged' => false], $created),
				'count' => count($created),
			], Http::STATUS_CREATED);
		});
	}

	private function requireUid(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new ForbiddenException('Not authenticated');
		}
		return $user->getUID();
	}
}
