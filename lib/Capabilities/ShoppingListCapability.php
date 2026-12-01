<?php

declare(strict_types=1);

namespace OCA\Pantry\Capabilities;

use OCA\Pantry\AppInfo\Application;
use OCP\Capabilities\ICapability;

/**
 * Advertises Pantry as a provider of the cross-app shopping-list contract
 * (see SHOPPING_LIST_PROVIDER.md). Core merges capabilities with array_replace_recursive, so
 * each provider nests its block under its own app id and none overwrite another.
 */
class ShoppingListCapability implements ICapability {
	public const VERSION = 1;

	/**
	 * @return array{
	 *     shoppinglist: array{
	 *         providers: array{
	 *             pantry: array{
	 *                 version: int,
	 *                 name: string,
	 *                 endpoints: array{lists: string, addItems: string},
	 *             },
	 *         },
	 *     },
	 * }
	 */
	#[\Override]
	public function getCapabilities(): array {
		$base = '/ocs/v2.php/apps/' . Application::APP_ID . '/api/shoppinglist/v1';
		return [
			'shoppinglist' => [
				'providers' => [
					Application::APP_ID => [
						'version' => self::VERSION,
						'name' => 'Pantry',
						'endpoints' => [
							'lists' => $base . '/lists',
							'addItems' => $base . '/lists/{listId}/items',
						],
					],
				],
			],
		];
	}
}
