<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Barcode;

use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

class OpenFoodFactsProvider implements BarcodeLookupProvider {
	public const ID = 'openfoodfacts';

	private const ENDPOINTS = [
		'https://world.openfoodfacts.org/api/v2/product/%s.json',
		'https://world.openbeautyfacts.org/api/v2/product/%s.json',
		'https://world.openproductsfacts.org/api/v2/product/%s.json',
	];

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
			strlen($ean) === 12 => [$ean, '0' . $ean],
			strlen($ean) === 13 && str_starts_with($ean, '0') => [$ean, substr($ean, 1)],
			default => [$ean],
		};

		foreach ($candidates as $candidate) {
			foreach (self::ENDPOINTS as $endpoint) {
				$url = sprintf($endpoint, rawurlencode($candidate));
				try {
					$response = $this->clientService->newClient()->get($url, [
						'headers' => ['User-Agent' => 'NextcloudPantry'],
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
					continue;
				}

				/** @var array<string, mixed> $product */
				$product = $body['product'];
				$brand = $this->firstCsv($product['brands'] ?? null);
				$category = $this->firstCsv($product['categories'] ?? null);
				$baseName = $this->pickName($product) ?? $category;
				$size = $this->clean($product['quantity'] ?? null);

				$parts = array_filter([
					$brand !== null && ($baseName === null || stripos($baseName, $brand) !== 0) ? $brand : null,
					$baseName,
					$size !== null && ($baseName === null || stripos($baseName, $size) === false) ? $size : null,
				]);

				if ($parts === []) {
					continue;
				}

				return new BarcodeResult(
					ean: $ean,
					name: implode(' - ', $parts),
					brand: $brand,
					category: $category,
					imageUrl: $this->clean($product['image_url'] ?? null),
					provider: self::ID,
					raw: json_encode($product) ?: null,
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
		$lang = $this->clean($product['lang'] ?? null);
		$keys = array_filter([
			'product_name',
			$lang ? "product_name_$lang" : null,
			'product_name_en',
			'generic_name',
			$lang ? "generic_name_$lang" : null,
			'generic_name_en',
			'abbreviated_product_name',
		]);

		foreach ($keys as $key) {
			if (($val = $this->clean($product[$key] ?? null)) !== null) {
				return $val;
			}
		}
		return null;
	}

	/**
	 * Open Food Facts returns comma-separated lists for brands/categories.
	 * Keep the first entry, which is the most specific/primary one.
	 */
	private function firstCsv(mixed $csv): ?string {
		return is_string($csv) ? $this->clean(explode(',', $csv)[0] ?? '') : null;
	}

	private function clean(mixed $value): ?string {
		return is_string($value) && trim($value) !== '' ? trim($value) : null;
	}
}
