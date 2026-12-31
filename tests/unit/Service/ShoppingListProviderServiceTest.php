<?php

declare(strict_types=1);

namespace OCA\Pantry\Tests\Unit\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\House;
use OCA\Pantry\Db\HouseMember;
use OCA\Pantry\Db\Share;
use OCA\Pantry\Exception\ForbiddenException;
use OCA\Pantry\Exception\NotFoundException;
use OCA\Pantry\Service\ChecklistService;
use OCA\Pantry\Service\HouseAuthService;
use OCA\Pantry\Service\HouseService;
use OCA\Pantry\Service\PermissionService;
use OCA\Pantry\Service\ShoppingListItemAdapter;
use OCA\Pantry\Service\ShoppingListProviderService;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Which lists a provider exposes, who may write to them, and adding items.
 */
class ShoppingListProviderServiceTest extends TestCase {
	private const UID = 'alice';
	private const HOUSE = 7;
	private const LIST = 12;

	/** @var HouseService&MockObject */
	private HouseService $houses;
	/** @var HouseAuthService&MockObject */
	private HouseAuthService $auth;
	/** @var PermissionService&MockObject */
	private PermissionService $permissions;
	/** @var ChecklistService&MockObject */
	private ChecklistService $lists;
	/** @var IDBConnection&MockObject */
	private IDBConnection $db;
	private ShoppingListProviderService $service;

	protected function setUp(): void {
		$this->houses = $this->createMock(HouseService::class);
		$this->auth = $this->createMock(HouseAuthService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->lists = $this->createMock(ChecklistService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $params = []) => $params === [] ? $text : vsprintf($text, $params));
		$this->service = new ShoppingListProviderService(
			$this->houses,
			$this->auth,
			$this->permissions,
			$this->lists,
			new ShoppingListItemAdapter($l),
			$this->db,
		);
	}

	private function house(int $id, string $name): House {
		$house = new House();
		$house->setId($id);
		$house->setName($name);
		return $house;
	}

	private function list(int $id, string $name, int $houseId = self::HOUSE): Checklist {
		$list = new Checklist();
		$list->setId($id);
		$list->setName($name);
		$list->setHouseId($houseId);
		return $list;
	}

	/**
	 * An admin holds every capability and role access to every house list, as
	 * {@see PermissionService} resolves them.
	 *
	 * @param array{member?: bool, admin?: bool, owner?: bool, canAddItems?: bool, roleAccess?: bool, share?: string|null} $rule
	 */
	private function grant(array $rule): void {
		if ($rule['member'] ?? true) {
			$this->auth->method('requireMember')->willReturn(new HouseMember());
		} else {
			$this->auth->method('requireMember')->willThrowException(new ForbiddenException('Not a member of this house'));
		}
		$admin = $rule['admin'] ?? false;
		$this->permissions->method('isAdmin')->willReturn($admin);
		$this->permissions->method('isListOwner')->willReturn($rule['owner'] ?? false);
		$this->permissions->method('can')->willReturnCallback(fn (int $h, string $u, string $cap) => $cap === 'canAddItems' && ($rule['canAddItems'] ?? $admin));
		$this->permissions->method('hasRoleAccessToList')->willReturn($rule['roleAccess'] ?? $admin);
		$this->permissions->method('listShareLevel')->willReturn($rule['share'] ?? null);
	}

	/**
	 * @return array<string, array{array<string, mixed>, bool}>
	 */
	public static function writeRules(): array {
		return [
			'admin' => [['admin' => true], true],
			'adder with role access' => [['canAddItems' => true, 'roleAccess' => true], true],
			'adder with an edit share' => [['canAddItems' => true, 'share' => Share::PERM_EDIT], true],
			'adder with a view share' => [['canAddItems' => true, 'share' => Share::PERM_VIEW], false],
			'adder without access to the list' => [['canAddItems' => true], false],
			'role access without canAddItems' => [['roleAccess' => true], false],
			'owner of a private list without canAddItems' => [['owner' => true], true],
			'admin without access to a private list' => [['admin' => true, 'roleAccess' => false], false],
			'not a member' => [['member' => false, 'admin' => true], false],
		];
	}

	/**
	 * @param array{member?: bool, admin?: bool, canAddItems?: bool, roleAccess?: bool, share?: string|null} $rule
	 */
	#[DataProvider('writeRules')]
	public function testWritableListsFollowTheAddItemRule(array $rule, bool $writable): void {
		$this->grant($rule);
		$this->houses->method('listForUser')->willReturn([$this->house(self::HOUSE, 'Maison')]);
		$this->lists->method('listForHouse')->with(self::HOUSE, 'custom', Checklist::KIND_CHECKLIST)->willReturn([$this->list(self::LIST, 'Courses')]);

		$expected = $writable ? [['id' => '12', 'name' => 'Courses', 'household' => 'Maison']] : [];
		$this->assertSame($expected, $this->service->writableLists(self::UID));
	}

	/**
	 * @param array{member?: bool, admin?: bool, canAddItems?: bool, roleAccess?: bool, share?: string|null} $rule
	 */
	#[DataProvider('writeRules')]
	public function testAddItemsFollowsTheAddItemRule(array $rule, bool $writable): void {
		$this->grant($rule);
		$this->lists->method('getList')->willReturn($this->list(self::LIST, 'Courses'));
		$this->lists->method('addItem')->willReturnCallback(function (): ChecklistItem {
			$item = new ChecklistItem();
			$item->setId(987);
			return $item;
		});

		if (!$writable) {
			$this->expectException(ForbiddenException::class);
			$this->lists->expects($this->never())->method('addItem');
		}
		$created = $this->service->addItems(self::UID, self::LIST, [['raw' => 'farine']]);
		$this->assertCount(1, $created);
	}

	public function testListsSpanHouses(): void {
		$this->grant(['admin' => true]);
		$this->houses->method('listForUser')->willReturn([$this->house(1, 'Maison'), $this->house(2, 'Chalet')]);
		$this->lists->method('listForHouse')->willReturnCallback(fn (int $houseId) => $houseId === 1
			? [$this->list(10, 'Courses', 1), $this->list(11, 'Bricolage', 1)]
			: [$this->list(20, 'Courses', 2)]);

		$this->assertSame([
			['id' => '10', 'name' => 'Courses', 'household' => 'Maison'],
			['id' => '11', 'name' => 'Bricolage', 'household' => 'Maison'],
			['id' => '20', 'name' => 'Courses', 'household' => 'Chalet'],
		], $this->service->writableLists(self::UID));
	}

	public function testAddItemsMapsContractFieldsAndRecordsTheAuthor(): void {
		$this->grant(['admin' => true]);
		$this->lists->method('getList')->with(self::LIST, false, Checklist::KIND_CHECKLIST)->willReturn($this->list(self::LIST, 'Courses'));
		$this->lists->expects($this->once())->method('addItem')
			->with(self::LIST, ['name' => 'farine', 'quantity' => '200 g', 'description' => 'From: Crêpes'], self::UID)
			->willReturn(new ChecklistItem());
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');

		$this->service->addItems(self::UID, self::LIST, [[
			'raw' => '200 g de farine',
			'name' => 'farine',
			'quantity' => 200,
			'unit' => 'g',
			'source' => ['app' => 'cookbook', 'id' => '42', 'label' => 'Crêpes'],
		]]);
	}

	public function testUnknownListIsNotFound(): void {
		$this->lists->method('getList')->willThrowException(new NotFoundException('List not found'));
		$this->expectException(NotFoundException::class);
		$this->service->addItems(self::UID, 999, [['raw' => 'x']]);
	}

	public function testArchivedListIsRejected(): void {
		$this->grant(['admin' => true]);
		$list = $this->list(self::LIST, 'Courses');
		$list->setArchivedAt(1);
		$this->lists->method('getList')->willReturn($list);
		$this->lists->expects($this->never())->method('addItem');
		$this->expectException(ForbiddenException::class);
		$this->service->addItems(self::UID, self::LIST, [['raw' => 'x']]);
	}

	public function testInvalidItemWritesNothing(): void {
		$this->grant(['admin' => true]);
		$this->lists->method('getList')->willReturn($this->list(self::LIST, 'Courses'));
		$this->lists->expects($this->never())->method('addItem');
		$this->db->expects($this->never())->method('beginTransaction');
		$this->expectException(\InvalidArgumentException::class);
		$this->service->addItems(self::UID, self::LIST, [['raw' => 'ok'], ['raw' => '']]);
	}

	public function testFailedWriteRollsBack(): void {
		$this->grant(['admin' => true]);
		$this->lists->method('getList')->willReturn($this->list(self::LIST, 'Courses'));
		$this->lists->method('addItem')->willReturnOnConsecutiveCalls(new ChecklistItem(), $this->throwException(new \RuntimeException('db down')));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->expectException(\RuntimeException::class);
		$this->service->addItems(self::UID, self::LIST, [['raw' => 'a'], ['raw' => 'b']]);
	}
}
