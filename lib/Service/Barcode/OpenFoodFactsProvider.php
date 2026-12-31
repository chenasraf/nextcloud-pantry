<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Barcode;

use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Resolves barcodes against the free Open Food Facts, Open Beauty Facts,
 * and Open Products Facts databases.
 *
 * No API key required; the API asks only for a descriptive User-Agent.
 * @see https://openfoodfacts.github.io/openfoodfacts-server/api/
 */
class OpenFoodFactsProvider implements BarcodeLookupProvider {
	public const ID = 'openfoodfacts';

	private const ENDPOINTS = [
		'https://world.openfoodfacts.org/api/v2/product/%s.json',
		'https://world.openbeautyfacts.org/api/v2/product/%s.json',
		'https://world.openproductsfacts.org/api/v2/product/%s.json',
	];
	private const USER_AGENT = 'NextcloudPantry - https://github.com/chenasraf/nextcloud-pantry';

	public function __construct(
		private IClientService $clientService,
		private LoggerInterface $logger,
	) {
	}

	public function getId(): string {
		return self::ID;
	}

	public function lookup(string $ean): ?BarcodeResult {
		$candidates = match (true) {
			strlen($ean) === 11 => [$ean, '0' . $ean, '00' . $ean],
			strlen($ean) === 12 => [$ean, '0' . $ean],
			strlen($ean) === 13 && str_starts_with($ean, '0') => [$ean, substr($ean, 1)],
			default => [$ean],
		};

		foreach ($candidates as $candidate) {
			foreach (self::ENDPOINTS as $endpoint) {
				$url = sprintf($endpoint, rawurlencode($candidate));
				try {
					$response = $this->clientService->newClient()->get($url, [
						'headers' => ['User-Agent' => self::USER_AGENT],
						'timeout' => 10,
					]);
				} catch (\Throwable $e) {
					$this->logger->info('Open Facts lookup failed for {ean}: {message}', [
						'ean' => $candidate,
						'message' => $e->getMessage(),
						'app' => 'pantry',
					]);
					continue;
				}

				$body = json_decode((string)$response->getBody(), true);
				if (!is_array($body) || (int)($body['status'] ?? 0) !== 1 || !is_array($body['product'] ?? null)) {
					// status 0 => product not found.
					continue;
				}

				/** @var array<string, mixed> $product */
				$product = $body['product'];
				$brand = $this->firstOf((string)($product['brands'] ?? ''));
				$category = $this->firstOf((string)($product['categories'] ?? ''));
				$name = $this->pickName($product) ?? $category ?? $brand;
				if ($name === null) {
					// A row with no usable name is not worth caching.
					continue;
				}

				$raw = json_encode($product);
				return new BarcodeResult(
					ean: $ean,
					name: $name,
					brand: $brand,
					category: $category,
					imageUrl: $this->strOrNull($product['image_url'] ?? null),
					provider: self::ID,
					raw: $raw === false ? null : $raw,
				);
			}
		}

		return null;
	}

	/**
	 * Products often carry their name only under a language-suffixed key, and
	 * some carry none at all — callers fall back to the category or brand so a
	 * known product never reads as "not found".
	 *
	 * @param array<string, mixed> $product
	 */
	private function pickName(array $product): ?string {
		$lang = $this->strOrNull($product['lang'] ?? null);
		$keys = [];
		foreach (['product_name', 'generic_name'] as $base) {
			$keys[] = $base;
			if ($lang !== null) {
				$keys[] = $base . '_' . $lang;
			}
			$keys[] = $base . '_en';
		}
		$keys[] = 'abbreviated_product_name';

		foreach ($keys as $key) {
			$value = $this->strOrNull($product[$key] ?? null);
			if ($value !== null) {
				return $value;
			}
		}
		return null;
	}

	/**
	 * Open Food Facts returns comma-separated lists for brands/categories.
	 * Keep the first entry, which is the most specific/primary one.
	 */
	private function firstOf(string $csv): ?string {
		$first = trim(explode(',', $csv)[0] ?? '');
		return $first === '' ? null : $first;
	}

	private function strOrNull(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		return $value === '' ? null : $value;
	}
}
