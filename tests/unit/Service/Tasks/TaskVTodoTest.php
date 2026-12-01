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
		$this->assertSame('Milk [2 L]', TaskVTodo::summary('Milk', '2 L'));
		$this->assertSame('Milk', TaskVTodo::summary('Milk', null));
		$this->assertSame('Milk', TaskVTodo::summary('Milk', '  '));
	}

	public function testFieldsForAnOpenUnscheduledItem(): void {
		$fields = TaskVTodo::fields($this->item(['quantity' => '2 L', 'description' => '  ']), 'Dairy', false);
		$this->assertSame([
			'summary' => 'Milk [2 L]',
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
		$this->assertSame('Milk [2 L]', (string)$todo->SUMMARY);
		$this->assertSame("Oat, not soy;\nthe blue one", (string)$todo->DESCRIPTION);
		$this->assertSame('NEEDS-ACTION', (string)$todo->STATUS);
		$this->assertSame('20261205', (string)$todo->DUE);
		$this->assertSame('DATE', (string)$todo->DUE['VALUE']);
		$this->assertSame('Dairy', (string)$todo->CATEGORIES);
		$this->assertSame('7', (string)$todo->{'X-PANTRY-ITEM-ID'});
		$this->assertNull($todo->COMPLETED);
		$this->assertNull($todo->RRULE);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string|null}>
	 */
	public static function summaries(): array {
		return [
			'name and quantity' => ['Oat milk [2 L]', 'Oat milk', '2 L'],
			'name only' => [' Milk ', 'Milk', null],
			'round brackets are part of the name' => ['Tea (green)', 'Tea (green)', null],
			'round brackets before the quantity' => ['Batteries (AA) [4]', 'Batteries (AA)', '4'],
			'last brackets are the quantity' => ['Tea [green] [2 boxes]', 'Tea [green]', '2 boxes'],
			'brackets inside the quantity' => ['Eggs [12 [free range]]', 'Eggs', '12 [free range]'],
			'brackets not at the end' => ['Tea [green] leaves', 'Tea [green] leaves', null],
			'empty brackets' => ['Milk []', 'Milk', null],
			'nothing before the brackets' => ['[2 L]', '[2 L]', null],
			'unbalanced' => ['Milk 2]', 'Milk 2]', null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('summaries')]
	public function testSplitSummary(string $summary, string $name, ?string $quantity): void {
		$this->assertSame(['name' => $name, 'quantity' => $quantity], TaskVTodo::splitSummary($summary));
	}

	public function testSplitSummaryReadsBackWhatSummaryWrote(): void {
		$this->assertSame(['name' => 'Oat milk', 'quantity' => '2 L'], TaskVTodo::splitSummary(TaskVTodo::summary('Oat milk', '2 L')));
		$this->assertSame(['name' => 'Milk', 'quantity' => null], TaskVTodo::splitSummary(TaskVTodo::summary('Milk', null)));
	}

	public function testParseReadsBackWhatRenderWrote(): void {
		$fields = TaskVTodo::fields($this->item(['quantity' => '2 L', 'description' => 'Oat, not soy', 'done' => true, 'doneAt' => gmmktime(9, 0, 0, 12, 1, 2026)]), 'Dairy', false);
		$fields['due'] = '20261205';

		$this->assertSame($fields, TaskVTodo::parse(TaskVTodo::render('pantry-7-3', 7, $fields, 0)));
	}

	public function testParseNormalizesAClientTimeToUtc(): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nBEGIN:VTODO\r\nUID:x\r\nSUMMARY:Milk\r\n"
			. "DUE;TZID=Asia/Jerusalem:20261205T090000\r\nSTATUS:NEEDS-ACTION\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
		$fields = TaskVTodo::parse($ics);

		$this->assertNotNull($fields);
		$this->assertSame('20261205T070000Z', $fields['due']);
		$this->assertFalse($fields['done']);
		$this->assertNull($fields['completed']);
	}

	public function testParseTreatsACompletedDateWithoutStatusAsDone(): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nBEGIN:VTODO\r\nUID:x\r\nSUMMARY:Milk\r\n"
			. "COMPLETED:20261201T090000Z\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";

		$this->assertTrue(TaskVTodo::parse($ics)['done'] ?? false);
	}

	public function testParseReadsTheTaskNotAnOccurrenceAClientStored(): void {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n"
			. "BEGIN:VTODO\r\nUID:x\r\nRECURRENCE-ID:20261208T000000Z\r\nSUMMARY:Filter\r\nSTATUS:COMPLETED\r\nEND:VTODO\r\n"
			. "BEGIN:VTODO\r\nUID:x\r\nSUMMARY:Filter\r\nRRULE:FREQ=WEEKLY\r\nSTATUS:NEEDS-ACTION\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";

		$this->assertFalse(TaskVTodo::parse($ics)['done'] ?? true);
	}

	public function testRepeats(): void {
		$fields = TaskVTodo::fields($this->item([]), null, false);
		$ics = TaskVTodo::render('pantry-7-3', 7, $fields, 0);
		$this->assertFalse(TaskVTodo::repeats($ics));
		$this->assertTrue(TaskVTodo::repeats(str_replace('END:VTODO', "RRULE:FREQ=WEEKLY\r\nEND:VTODO", $ics)));
		$this->assertFalse(TaskVTodo::repeats('not a calendar'));
	}

	public function testWithoutMarker(): void {
		$ics = TaskVTodo::render('pantry-7-3', 7, TaskVTodo::fields($this->item([]), null, false), 0);

		$released = TaskVTodo::withoutMarker($ics);

		$this->assertNotNull($released);
		$this->assertStringNotContainsString('X-PANTRY-ITEM-ID', $released);
		$this->assertStringContainsString('SUMMARY:', $released);
		$this->assertNull(TaskVTodo::withoutMarker($released));
	}

	public function testParseRejectsGarbage(): void {
		$this->assertNull(TaskVTodo::parse('not a calendar'));
		$this->assertNull(TaskVTodo::parse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n"));
	}

	public function testDueTimestamp(): void {
		$this->assertSame(gmmktime(7, 0, 0, 12, 5, 2026), TaskVTodo::dueTimestamp('20261205T070000Z'));
		$this->assertSame((new \DateTimeImmutable('2026-12-05 00:00:00'))->getTimestamp(), TaskVTodo::dueTimestamp('20261205'));
		$this->assertNull(TaskVTodo::dueTimestamp(null));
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
