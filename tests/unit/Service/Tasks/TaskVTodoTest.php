<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Tests\Unit\Service\Tasks;

use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Service\Tasks\TaskVTodo;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

class TaskVTodoTest extends TestCase {
	private function item(array $props = []): ChecklistItem {
		$item = new ChecklistItem();
		$item->setId($props['id'] ?? 7);
		$item->setName($props['name'] ?? 'Milk');
		$item->setQuantity($props['quantity'] ?? null);
		$item->setDescription($props['description'] ?? null);
		$item->setDone($props['done'] ?? false);
		$item->setDoneAt($props['doneAt'] ?? null);
		$item->setNextDueAt($props['nextDueAt'] ?? null);
		return $item;
	}

	public function testSummaryAddsQuantityInBrackets(): void {
		$this->assertSame('Milk (2 L)', TaskVTodo::summary('Milk', '2 L'));
		$this->assertSame('Milk', TaskVTodo::summary('Milk', null));
		$this->assertSame('Milk', TaskVTodo::summary('Milk', '  '));
	}

	public function testFieldsForAnOpenUnscheduledItem(): void {
		$fields = TaskVTodo::fields($this->item(['quantity' => '2 L', 'description' => '  ']), 'Dairy', false);
		$this->assertSame([
			'summary' => 'Milk (2 L)',
			'description' => null,
			'due' => null,
			'done' => false,
			'completed' => null,
			'categories' => ['Dairy'],
		], $fields);
	}

	public function testDueIsADayUnlessTheItemRepeatsWithinADay(): void {
		$previous = date_default_timezone_get();
		date_default_timezone_set('Asia/Jerusalem');
		try {
			// 2026-12-04 23:30 UTC is already 5 December in Jerusalem.
			$item = $this->item(['nextDueAt' => gmmktime(23, 30, 0, 12, 4, 2026)]);
			$this->assertSame('20261205', TaskVTodo::fields($item, null, false)['due']);
			$this->assertSame('20261204T233000Z', TaskVTodo::fields($item, null, true)['due']);
		} finally {
			date_default_timezone_set($previous);
		}
	}

	public function testCompletedOnlyWhenDone(): void {
		$doneAt = gmmktime(9, 0, 0, 12, 1, 2026);
		$this->assertSame('20261201T090000Z', TaskVTodo::fields($this->item(['done' => true, 'doneAt' => $doneAt]), null, false)['completed']);
		$this->assertNull(TaskVTodo::fields($this->item(['done' => false, 'doneAt' => $doneAt]), null, false)['completed']);
	}

	public function testRenderOpenTask(): void {
		$fields = TaskVTodo::fields($this->item(['quantity' => '2 L', 'description' => "Oat, not soy;\nthe blue one"]), 'Dairy', false);
		$fields['due'] = '20261205';
		$todo = Reader::read(TaskVTodo::render('pantry-7-3', 7, $fields, 0))->VTODO;

		$this->assertSame('pantry-7-3', (string)$todo->UID);
		$this->assertSame('Milk (2 L)', (string)$todo->SUMMARY);
		$this->assertSame("Oat, not soy;\nthe blue one", (string)$todo->DESCRIPTION);
		$this->assertSame('NEEDS-ACTION', (string)$todo->STATUS);
		$this->assertSame('20261205', (string)$todo->DUE);
		$this->assertSame('DATE', (string)$todo->DUE['VALUE']);
		$this->assertSame('Dairy', (string)$todo->CATEGORIES);
		$this->assertSame('7', (string)$todo->{'X-PANTRY-ITEM-ID'});
		$this->assertNull($todo->COMPLETED);
		$this->assertNull($todo->RRULE);
	}

	public function testRenderDoneTask(): void {
		$fields = TaskVTodo::fields($this->item(['done' => true, 'doneAt' => gmmktime(9, 0, 0, 12, 1, 2026)]), null, false);
		$todo = Reader::read(TaskVTodo::render('pantry-7-3', 7, $fields, 0))->VTODO;

		$this->assertSame('COMPLETED', (string)$todo->STATUS);
		$this->assertSame('20261201T090000Z', (string)$todo->COMPLETED);
		$this->assertSame('100', (string)$todo->{'PERCENT-COMPLETE'});
		$this->assertNull($todo->DUE);
		$this->assertNull($todo->CATEGORIES);
		$this->assertNull($todo->DESCRIPTION);
	}
}
