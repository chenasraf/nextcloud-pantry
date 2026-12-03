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
 * Whether a template keeps its items up to date from the edits made on its
 * attached lists, and which item fields it leaves out of that.
 */
class Version60Date20261203000000 extends SimpleMigrationStep {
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
		$changed = false;
		if (!$lists->hasColumn('update_items')) {
			$lists->addColumn('update_items', Types::BOOLEAN, [
				'notnull' => false,
				'default' => false,
			]);
			$changed = true;
		}
		if (!$lists->hasColumn('update_skip_fields')) {
			$lists->addColumn('update_skip_fields', Types::TEXT, [
				'notnull' => false,
				'default' => null,
			]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
