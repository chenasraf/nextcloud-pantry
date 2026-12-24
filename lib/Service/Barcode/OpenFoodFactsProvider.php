<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Barcode;

use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Resolves barcodes against Open Food Facts, with fallbacks to Open Beauty Facts
 * and Open Products Facts (supporting both 12-digit UPC-A and 13-digit EAN-13).
 *
 * No API key required; the API asks only for a descriptive User-Agent.
 * @see https://github.io
 */
class OpenFoodFactsProvider implements BarcodeLookupProvider {
        public const ID = 'openfoodfacts';

        private const ENDPOINTS = [
                'https://world.openfoodfacts.org/api/v2/product/%s.json',
                'https://world.openbeautyfacts.org/api/v2/product/%s.json',
                'https://world.openproductsfacts.org/api/v2/product/%s.json',
        ];
        private const USER_AGENT = 'NextcloudPantry - https://github.com';

        public function __construct(
                private IClientService $clientService,
                private LoggerInterface $logger,
        ) {
        }

        public function getId(): string {
                return self::ID;
        }

        public function lookup(string $ean): ?BarcodeResult {
                $candidates = [$ean];
                if (strlen($ean) === 12) {
                        $candidates[] = '0' . $ean;
                } elseif (strlen($ean) === 13 && str_starts_with($ean, '0')) {
                        $candidates[] = substr($ean, 1);
                }

                foreach ($candidates as $candidate) {
                        $encodedEan = rawurlencode($candidate);

                        foreach (self::ENDPOINTS as $endpoint) {
                                $url = sprintf($endpoint, $encodedEan);
                                try {
                                        $response = $this->clientService->newClient()->get($url, [
                                                'headers' => ['User-Agent' => self::USER_AGENT],
                                                'timeout' => 10,
                                        ]);
                                } catch (\Throwable $e) {
                                        $this->logger->info('Open Facts lookup failed for {ean} at {url}: {message}', [
                                                'ean' => $candidate,
                                                'url' => $url,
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
                                $brand = $this->firstOf((string)($product['brands'] ?? ''));
                                $category = $this->firstOf((string)($product['categories'] ?? ''));
                                $rawName = $this->pickName($product);
                                $size = $this->strOrNull($product['quantity'] ?? null);

                                $baseName = $rawName ?? $category;
                                $parts = [];

                                if ($brand !== null && ($baseName === null || stripos($baseName, $brand) !== 0)) {
                                        $parts[] = $brand;
                                }
                                if ($baseName !== null) {
                                        $parts[] = $baseName;
                                }
                                if ($size !== null && ($baseName === null || stripos($baseName, $size) === false)) {
                                        $parts[] = $size;
                                }

                                $name = $parts !== [] ? implode(' - ', $parts) : null;
                                if ($name === null) {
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
