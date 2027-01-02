<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Db;

use OCA\Pantry\Service\Barcode\BarcodeNaming;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getEan()
 * @method void setEan(string $ean)
 * @method string getName()
 * @method void setName(string $name)
 * @method string|null getBrand()
 * @method void setBrand(?string $brand)
 * @method string|null getCategory()
 * @method void setCategory(?string $category)
 * @method string|null getImageUrl()
 * @method void setImageUrl(?string $imageUrl)
 * @method string getProvider()
 * @method void setProvider(string $provider)
 * @method string|null getRaw()
 * @method void setRaw(?string $raw)
 * @method string|null getNames()
 * @method void setNames(?string $names)
 * @method int getResolvedAt()
 * @method void setResolvedAt(int $resolvedAt)
 */
class BarcodeCache extends Entity implements \JsonSerializable {
	protected string $ean = '';
	protected string $name = '';
	protected ?string $brand = null;
	protected ?string $category = null;
	protected ?string $imageUrl = null;
	protected string $provider = '';
	protected ?string $raw = null;
	/** JSON name parts; null on rows cached before they were kept. */
	protected ?string $names = null;
	protected int $resolvedAt = 0;

	public function __construct() {
		$this->addType('resolvedAt', 'integer');
	}

	/**
	 * @return array{productName: string|null, genericName: string|null, brands: list<string>}|null
	 */
	public function decodedNames(): ?array {
		if ($this->names === null) {
			return null;
		}
		return BarcodeNaming::sanitize(json_decode($this->names, true));
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'ean' => $this->ean,
			'name' => $this->name,
			'brand' => $this->brand,
			'category' => $this->category,
			'imageUrl' => $this->imageUrl,
			'provider' => $this->provider,
			'names' => $this->decodedNames(),
			'resolvedAt' => $this->resolvedAt,
		];
	}
}
