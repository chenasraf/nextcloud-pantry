<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Tasks;

use OCA\Pantry\Db\ChecklistItem;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Reader;

/**
 * The task a synced item becomes. {@see fields()} is also the snapshot Pantry
 * stores per task, so its keys and formats must stay stable: changes coming
 * back from Tasks are diffed against it field by field.
 *
 * @psalm-type TaskFieldSet = array{summary: string, description: string|null, due: string|null, done: bool, completed: string|null, categories: list<string>}
 */
final class TaskVTodo {
	public const PRODID = '-//Nextcloud//Pantry//EN';
	private const MARKER = 'X-PANTRY-ITEM-ID';

	/**
	 * @param bool $dueHasTime Whether the item repeats more often than daily, so
	 *                         its due date carries a time rather than just a day.
	 * @return TaskFieldSet
	 */
	public static function fields(ChecklistItem $item, ?string $category, bool $dueHasTime): array {
		$dueAt = $item->getNextDueAt();
		$doneAt = $item->getDoneAt();
		$description = $item->getDescription();
		return [
			'summary' => self::summary($item->getName(), $item->getQuantity()),
			'description' => $description === null || trim($description) === '' ? null : $description,
			'due' => $dueAt === null ? null : self::formatDue($dueAt, $dueHasTime),
			'done' => $item->getDone(),
			'completed' => $item->getDone() && $doneAt !== null ? gmdate('Ymd\THis\Z', $doneAt) : null,
			'categories' => $category === null || trim($category) === '' ? [] : [$category],
		];
	}

	public static function summary(string $name, ?string $quantity): string {
		$quantity = $quantity === null ? '' : trim($quantity);
		return $quantity === '' ? $name : sprintf('%s [%s]', $name, $quantity);
	}

	/**
	 * Split a task title back into the item's name and quantity, the reverse
	 * of {@see summary()}. The square brackets that close the title hold the
	 * quantity and everything before them is the name, so "Tea [green] [2
	 * boxes]" is "Tea [green]" × "2 boxes". Square brackets, unlike round
	 * ones, hardly ever appear in item names. A title without closing square
	 * brackets is all name and no quantity.
	 *
	 * @return array{name: string, quantity: string|null}
	 */
	public static function splitSummary(string $summary): array {
		$summary = trim($summary);
		if (!str_ends_with($summary, ']')) {
			return ['name' => $summary, 'quantity' => null];
		}
		// Walk back to the bracket that opens the closing pair, so a quantity
		// with brackets of its own stays whole.
		$depth = 0;
		for ($i = strlen($summary) - 1; $i >= 0; $i--) {
			if ($summary[$i] === ']') {
				$depth++;
			} elseif ($summary[$i] === '[' && --$depth === 0) {
				break;
			}
		}
		$name = $i > 0 ? trim(substr($summary, 0, $i)) : '';
		if ($name === '') {
			return ['name' => $summary, 'quantity' => null];
		}
		$quantity = trim(substr($summary, $i + 1, -1));
		return ['name' => $name, 'quantity' => $quantity === '' ? null : $quantity];
	}

	/**
	 * Read a task back into the same field set {@see fields()} produces, so the
	 * two can be compared field by field.
	 *
	 * @return TaskFieldSet|null Null when the data holds no readable task.
	 */
	public static function parse(string $ics): ?array {
		$todos = self::todos($ics);
		if ($todos === null) {
			return null;
		}
		// A client that adds a repeat rule may also store single occurrences next
		// to the task; the task itself is the one without a RECURRENCE-ID.
		$todo = null;
		foreach ($todos as $candidate) {
			if (self::prop($candidate, 'RECURRENCE-ID') === null) {
				$todo = $candidate;
				break;
			}
		}
		if ($todo === null) {
			return null;
		}

		$description = self::text(self::prop($todo, 'DESCRIPTION'));
		$completed = self::utc(self::prop($todo, 'COMPLETED'));
		$status = strtoupper(self::text(self::prop($todo, 'STATUS')) ?? '');
		$categories = [];
		$categoryProp = self::prop($todo, 'CATEGORIES');
		if ($categoryProp instanceof Property) {
			foreach ($categoryProp->getParts() as $part) {
				$part = trim((string)$part);
				if ($part !== '') {
					$categories[] = $part;
				}
			}
		}
		$done = $status === 'COMPLETED' || ($status === '' && $completed !== null);
		return [
			'summary' => self::text(self::prop($todo, 'SUMMARY')) ?? '',
			'description' => $description === null || trim($description) === '' ? null : $description,
			'due' => self::due(self::prop($todo, 'DUE')),
			'done' => $done,
			'completed' => $done ? $completed : null,
			'categories' => $categories,
		];
	}

	/**
	 * Whether a client gave the task a repeat schedule of its own. Pantry's
	 * item already repeats on its own schedule, and some clients complete a
	 * repeating task by creating the next one, so Pantry writes the task back
	 * without it.
	 */
	public static function repeats(string $ics): bool {
		foreach (self::todos($ics) ?? [] as $todo) {
			foreach (['RRULE', 'RDATE', 'EXDATE', 'RECURRENCE-ID'] as $name) {
				if (self::prop($todo, $name) !== null) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The task without the properties that mark it as Pantry's, or null when
	 * there's nothing to take off.
	 */
	public static function withoutMarker(string $ics): ?string {
		try {
			$calendar = Reader::read($ics);
		} catch (ParseException) {
			return null;
		}
		if (!$calendar instanceof VCalendar) {
			return null;
		}
		$changed = false;
		foreach ($calendar->select('VTODO') as $todo) {
			if ($todo instanceof Component && self::prop($todo, self::MARKER) !== null) {
				$todo->remove(self::MARKER);
				$changed = true;
			}
		}
		if (!$changed) {
			return null;
		}
		return $calendar->serialize();
	}

	/**
	 * @return list<Component>|null Null when the data isn't a calendar.
	 */
	private static function todos(string $ics): ?array {
		try {
			$calendar = Reader::read($ics);
		} catch (ParseException) {
			return null;
		}
		if (!$calendar instanceof VCalendar) {
			return null;
		}
		$todos = [];
		foreach ($calendar->select('VTODO') as $todo) {
			if ($todo instanceof Component) {
				$todos[] = $todo;
			}
		}
		return $todos;
	}

	/**
	 * The timestamp a due value from {@see fields()} or {@see parse()} stands
	 * for: a day starts at midnight in the server's timezone.
	 */
	public static function dueTimestamp(?string $due): ?int {
		if ($due === null) {
			return null;
		}
		$parsed = strlen($due) === 8
			? \DateTimeImmutable::createFromFormat('!Ymd', $due)
			: \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $due, new \DateTimeZone('UTC'));
		return $parsed === false ? null : $parsed->getTimestamp();
	}

	private static function prop(Component $component, string $name): ?Property {
		$found = $component->select($name)[0] ?? null;
		return $found instanceof Property ? $found : null;
	}

	private static function text(mixed $property): ?string {
		return $property instanceof Property ? (string)$property->getValue() : null;
	}

	private static function utc(mixed $property): ?string {
		if (!$property instanceof DateTimeProperty) {
			return null;
		}
		return $property->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
	}

	/**
	 * A day stays a day; a time (in whatever timezone the client wrote it) is
	 * normalized to UTC, the form {@see fields()} writes.
	 */
	private static function due(mixed $property): ?string {
		if (!$property instanceof DateTimeProperty) {
			return null;
		}
		if (!$property->hasTime()) {
			return $property->getDateTime()->format('Ymd');
		}
		return self::utc($property);
	}

	/**
	 * Days are written in the server's timezone, the same one recurrence counts
	 * days in, so an item due "today" in Pantry is due today in Tasks.
	 */
	private static function formatDue(int $timestamp, bool $withTime): string {
		if ($withTime) {
			return gmdate('Ymd\THis\Z', $timestamp);
		}
		return (new \DateTimeImmutable())->setTimestamp($timestamp)->format('Ymd');
	}

	/**
	 * @param TaskFieldSet $fields
	 */
	public static function render(string $uid, int $itemId, array $fields, int $now): string {
		$calendar = new VCalendar(['PRODID' => self::PRODID]);
		/** @var Component $todo */
		$todo = $calendar->add('VTODO', [
			'UID' => $uid,
			'DTSTAMP' => gmdate('Ymd\THis\Z', $now),
			'SUMMARY' => $fields['summary'],
			'STATUS' => $fields['done'] ? 'COMPLETED' : 'NEEDS-ACTION',
		]);
		if ($fields['description'] !== null) {
			$todo->add('DESCRIPTION', $fields['description']);
		}
		if ($fields['due'] !== null) {
			$todo->add('DUE', $fields['due'], strlen($fields['due']) === 8 ? ['VALUE' => 'DATE'] : []);
		}
		if ($fields['done']) {
			$todo->add('PERCENT-COMPLETE', 100);
			if ($fields['completed'] !== null) {
				$todo->add('COMPLETED', $fields['completed']);
			}
		}
		if ($fields['categories'] !== []) {
			$todo->add('CATEGORIES', $fields['categories']);
		}
		$todo->add(self::MARKER, (string)$itemId);
		return $calendar->serialize();
	}
}
