<?php

declare(strict_types=1);

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Service\ShoppingListItemAdapter;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mapping contract items onto Pantry checklist items.
 */
class ShoppingListItemAdapterTest extends TestCase {
	private ShoppingListItemAdapter $adapter;

	protected function setUp(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $params = []) => $params === [] ? $text : vsprintf($text, $params));
		$this->adapter = new ShoppingListItemAdapter($l);
	}

	public function testRawOnlyBecomesTheName(): void {
		$this->assertSame(
			['name' => '200 g de farine', 'quantity' => null, 'description' => null],
			$this->adapter->toPantryItem(['raw' => '  200 g de farine '], 0),
		);
	}

	public function testFullItemMapsQuantityUnitNoteAndSource(): void {
		$this->assertSame(
			['name' => 'farine', 'quantity' => '200 g', 'description' => "bio\nFrom: Crêpes"],
			$this->adapter->toPantryItem([
				'raw' => '200 g de farine',
				'name' => 'farine',
				'quantity' => 200,
				'unit' => 'g',
				'note' => 'bio',
				'source' => ['app' => 'cookbook', 'id' => '42', 'label' => 'Crêpes', 'url' => 'javascript:alert(1)'],
			], 0),
		);
	}

	public function testSourceUrlAndIdAreNotStored(): void {
		$mapped = $this->adapter->toPantryItem(['raw' => 'x', 'source' => ['id' => '42', 'url' => '/apps/cookbook/#/recipe/42']], 0);
		$this->assertNull($mapped['description']);
	}

	public function testBlankNameFallsBackToRaw(): void {
		$this->assertSame('œufs', $this->adapter->toPantryItem(['raw' => 'œufs', 'name' => '   '], 0)['name']);
	}

	/**
	 * @return array<string, array{mixed, mixed, string|null}>
	 */
	public static function quantities(): array {
		return [
			'integer' => [3, null, '3'],
			'whole float' => [200.0, 'g', '200 g'],
			'fraction' => [0.25, 'l', '0.25 l'],
			'rounded' => [1.333333, null, '1.3333'],
			'unit only' => [null, 'pincée', 'pincée'],
			'none' => [null, null, null],
		];
	}

	#[DataProvider('quantities')]
	public function testQuantityFormatting(mixed $quantity, mixed $unit, ?string $expected): void {
		$this->assertSame($expected, $this->adapter->toPantryItem(['raw' => 'x', 'quantity' => $quantity, 'unit' => $unit], 0)['quantity']);
	}

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function invalidItems(): array {
		return [
			'not an object' => ['farine', 'items[2] must be an object'],
			'missing raw' => [['name' => 'farine'], 'items[2].raw is required'],
			'blank raw' => [['raw' => '  '], 'items[2].raw is required'],
			'raw not a string' => [['raw' => 12], 'items[2].raw must be a string'],
			'quantity as string' => [['raw' => 'x', 'quantity' => '200'], 'items[2].quantity must be a non-negative number'],
			'negative quantity' => [['raw' => 'x', 'quantity' => -1], 'items[2].quantity must be a non-negative number'],
			'unit not a string' => [['raw' => 'x', 'unit' => 5], 'items[2].unit must be a string'],
			'source not an object' => [['raw' => 'x', 'source' => 'cookbook'], 'items[2].source must be an object'],
			'name too long' => [['raw' => 'x', 'name' => str_repeat('a', 256)], 'items[2].name is longer than 255 characters'],
			'raw too long for a name' => [['raw' => str_repeat('a', 300)], 'items[2].raw is longer than 255 characters'],
			'quantity too long' => [['raw' => 'x', 'quantity' => 1, 'unit' => str_repeat('u', 64)], 'must fit in 64 characters'],
		];
	}

	#[DataProvider('invalidItems')]
	public function testInvalidItemNamesTheField(mixed $item, string $message): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage($message);
		$this->adapter->toPantryItem($item, 2);
	}

	public function testLongRawIsAcceptedWithAShortName(): void {
		$this->assertSame('farine', $this->adapter->toPantryItem(['raw' => str_repeat('a', 300), 'name' => 'farine'], 0)['name']);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidPayloads(): array {
		return [
			'missing' => [null],
			'empty' => [[]],
			'object' => [['a' => ['raw' => 'x']]],
			'too many' => [array_fill(0, 201, ['raw' => 'x'])],
		];
	}

	#[DataProvider('invalidPayloads')]
	public function testPayloadSizeIsBounded(mixed $items): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('items must be a list of 1 to 200 entries');
		$this->adapter->toPantryItems($items);
	}

	public function testPayloadAcceptsTheMaximum(): void {
		$this->assertCount(200, $this->adapter->toPantryItems(array_fill(0, 200, ['raw' => 'x'])));
	}

	public function testOneBadItemRejectsThePayload(): void {
		$this->expectExceptionMessage('items[1].raw is required');
		$this->adapter->toPantryItems([['raw' => 'ok'], ['name' => 'no raw']]);
	}
}
