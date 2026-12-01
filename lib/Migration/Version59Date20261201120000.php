<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Migration;

use Closure;
use OCA\Pantry\AppInfo\Application;
use OCA\Pantry\Service\HouseTimeZone;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Add a per-house timezone (IANA name) that the reopen and reminder times of
 * day are read in.
 */
class Version59Date20261201120000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $connection,
		private HouseTimeZone $timeZones,
	) {
	}

	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		$housesTable = Application::tableName('houses');
		if ($schema->hasTable($housesTable)) {
			$table = $schema->getTable($housesTable);
			if (!$table->hasColumn('timezone')) {
				$table->addColumn('timezone', Types::STRING, [
					'notnull' => false,
					'length' => 64,
					'default' => null,
				]);
			}
		}

		return $schema;
	}

	/**
	 * Houses have been counting their times in UTC; their members meant local
	 * time. Start each one on its owner's timezone.
	 *
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$housesTable = Application::tableName('houses');

		$schema = $schemaClosure();
		if (!$schema->hasTable($housesTable) || !$schema->getTable($housesTable)->hasColumn('timezone')) {
			return;
		}

		$select = $this->connection->getQueryBuilder();
		$select->select('id', 'owner_uid')
			->from($housesTable)
			->where($select->expr()->isNull('timezone'));
		$result = $select->executeQuery();

		while ($row = $result->fetch()) {
			$update = $this->connection->getQueryBuilder();
			$update->update($housesTable)
				->set('timezone', $update->createNamedParameter($this->timeZones->defaultFor((string)$row['owner_uid'])))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
			$update->executeStatement();
		}
		$result->closeCursor();
	}
}
