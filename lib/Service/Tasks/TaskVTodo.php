<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service\Tasks;

use OCA\Pantry\Db\ChecklistItem;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;

/**
 * The task a synced item becomes. {@see fields()} is also the snapshot Pantry
 * stores per task, so its keys and formats must stay stable: changes coming
 * back from Tasks are diffed against it field by field.
 *
 * @psalm-type TaskFieldSet = array{summary: string, description: string|null, due: string|null, done: bool, completed: string|null, categories: list<string>}
 */
final class TaskVTodo {
	public const PRODID = '-//Nextcloud//Pantry//EN';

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
		return $quantity === '' ? $name : sprintf('%s (%s)', $name, $quantity);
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
		$todo->add('X-PANTRY-ITEM-ID', (string)$itemId);
		return $calendar->serialize();
	}
}
