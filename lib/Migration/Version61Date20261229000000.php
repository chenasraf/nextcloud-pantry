<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Migration;

use Closure;
use OCA\Pantry\AppInfo\Application;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The account a private list belongs to. A list with an owner is visible only
 * to that account and the people it is shared with.
 */
class Version61Date20261229000000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = Application::tableName('lists');
		if (!$schema->hasTable($table)) {
			return null;
		}
		$lists = $schema->getTable($table);
		if ($lists->hasColumn('owner_uid')) {
			return null;
		}
		$lists->addColumn('owner_uid', Types::STRING, [
			'notnull' => false,
			'length' => 64,
			'default' => null,
		]);
		return $schema;
	}
}
