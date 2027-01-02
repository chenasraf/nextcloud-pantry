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
 * The name parts a product database gave for a barcode (product name, generic
 * name, every brand), as JSON, so clients can offer them as name suggestions.
 */
class Version62Date20270101000000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = Application::tableName('barcode_cache');
		if (!$schema->hasTable($table)) {
			return null;
		}
		$cache = $schema->getTable($table);
		if ($cache->hasColumn('names')) {
			return null;
		}
		$cache->addColumn('names', Types::TEXT, [
			'notnull' => false,
			'default' => null,
		]);
		return $schema;
	}
}
