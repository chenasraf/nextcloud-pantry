<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\BarcodeCache;
use OCA\Pantry\Db\BarcodeCacheMapper;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Service\Barcode\BarcodeLookupProvider;
use OCA\Pantry\Service\Barcode\BarcodeNaming;
use OCA\Pantry\Service\Barcode\BarcodeResult;
use OCA\Pantry\Service\Barcode\OpenFoodFactsProvider;
use OCP\IAppConfig;

class BarcodeService {
	/** Matches the cache's `name` column length. */
	private const MAX_NAME_LENGTH = 512;
	/**
	 * Rows checked for one the caller can open. The latest few are nearly
	 * always on an open list; past that, guessing no name is fine.
	 */
	private const HOUSE_LOOKUP_CANDIDATES = 25;

	/** @var array<string, BarcodeLookupProvider> */
	private array $providers;

	public function __construct(
		private BarcodeCacheMapper $mapper,
		private ChecklistItemMapper $items,
		private IAppConfig $appConfig,
		OpenFoodFactsProvider $openFoodFacts,
	) {
		// Register available providers by id. Add new providers here.
		$this->providers = [$openFoodFacts->getId() => $openFoodFacts];
	}

	/**
	 * Shared-cache lookup only — never makes an external call. This is the
	 * common "do you know EAN X?" path.
	 */
	public function getFromCache(string $ean): ?BarcodeCache {
		return $this->mapper->findByEan($this->normalizeEan($ean));
	}

	/**
	 * Persist a resolved barcode into the shared cache (upsert). Used for
	 * client write-back and by the server-side proxy path.
	 *
	 * Name parts that aren't a well-formed object are ignored, keeping what the
	 * row already holds: a client that doesn't send them must not wipe them.
	 *
	 * @param array{ean?: mixed, name?: mixed, brand?: mixed, category?: mixed, imageUrl?: mixed, provider?: mixed, raw?: mixed, names?: mixed} $data
	 */
	public function saveResult(array $data): BarcodeCache {
		$ean = $this->normalizeEan((string)($data['ean'] ?? ''));
		$name = trim(mb_substr(trim((string)($data['name'] ?? '')), 0, self::MAX_NAME_LENGTH));
		if ($name === '') {
			throw new \InvalidArgumentException('Barcode name cannot be empty');
		}

		$existing = $this->mapper->findByEan($ean);
		$entity = $existing ?? new BarcodeCache();
		$entity->setEan($ean);
		$entity->setName($name);
		$names = BarcodeNaming::sanitize($data['names'] ?? null);
		if ($names !== null) {
			$entity->setNames(json_encode($names, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		}
		$entity->setBrand($this->strOrNull($data['brand'] ?? null));
		$entity->setCategory($this->strOrNull($data['category'] ?? null));
		$entity->setImageUrl($this->strOrNull($data['imageUrl'] ?? null));
		$entity->setProvider($this->strOrNull($data['provider'] ?? null) ?? 'client');
		$entity->setRaw($this->strOrNull($data['raw'] ?? null));
		$entity->setResolvedAt(time());

		$saved = $existing !== null ? $this->mapper->update($entity) : $this->mapper->insert($entity);
		return $saved;
	}

	/**
	 * The name and category the house gave the most recently changed item
	 * carrying this barcode, among the lists the caller can open. Trashed
	 * items don't count; archived ones do.
	 *
	 * @param callable(int):bool $canAccessList
	 * @return array{name: string, categoryId: int|null}|null
	 */
	public function findHouseName(int $houseId, string $ean, callable $canAccessList): ?array {
		foreach ($this->items->findLatestByBarcode($houseId, $this->normalizeEan($ean), self::HOUSE_LOOKUP_CANDIDATES) as $row) {
			if ($canAccessList($row['listId'])) {
				return ['name' => $row['name'], 'categoryId' => $row['categoryId']];
			}
		}
		return null;
	}

	/**
	 * Server-side resolution via the configured provider. Only used by the
	 * deferred proxy endpoint — the default path resolves client-side.
	 *
	 * @psalm-api
	 */
	public function resolveViaProvider(string $ean): ?BarcodeResult {
		return $this->provider()->lookup($this->normalizeEan($ean));
	}

	private function provider(): BarcodeLookupProvider {
		$id = $this->appConfig->getValueString('pantry', 'barcode_provider', OpenFoodFactsProvider::ID);
		return $this->providers[$id] ?? $this->providers[OpenFoodFactsProvider::ID];
	}

	private function normalizeEan(string $ean): string {
		$ean = trim($ean);
		if (!preg_match('/^\d{6,14}$/', $ean)) {
			throw new \InvalidArgumentException('Invalid barcode');
		}
		return $ean;
	}

	private function strOrNull(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		return $value === '' ? null : $value;
	}
}
