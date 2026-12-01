<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Db;

use OCP\DB\IResult;

/**
 * Reads a single-column query result as ints. OCP types fetchAll() as rows
 * whatever the fetch mode, so FETCH_COLUMN results can't be cast safely.
 */
final class IntColumn {
	/**
	 * @return list<int>
	 */
	public static function read(IResult $result): array {
		$values = [];
		while (($value = $result->fetchOne()) !== false) {
			$values[] = (int)$value;
		}
		$result->closeCursor();
		return $values;
	}
}
