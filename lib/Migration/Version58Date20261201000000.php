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
 * Tasks sync:
 *
 * - pantry_task_syncs: one row per member syncing a checklist into one of
 *   their task lists (a VTODO calendar).
 * - pantry_task_links: one row per item synced for that member, naming the
 *   calendar object and holding the fields Pantry last wrote to it. A link
 *   the member unlinked by deleting the task stays, so the task isn't
 *   recreated.
 */
class Version58Date20261201000000 extends SimpleMigrationStep {
	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;

		$syncsTable = Application::tableName('task_syncs');
		if (!$schema->hasTable($syncsTable)) {
			$table = $schema->createTable($syncsTable);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('house_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('list_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('calendar_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('owns_calendar', Types::BOOLEAN, [
				'notnull' => false,
				'default' => false,
			]);
			$table->addColumn('scope', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'all']);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['list_id', 'user_id'], 'pantry_tsync_list_user_uniq');
			$table->addIndex(['user_id'], 'pantry_tsync_user_idx');
			$table->addIndex(['calendar_id'], 'pantry_tsync_cal_idx');
			$changed = true;
		}

		$linksTable = Application::tableName('task_links');
		if (!$schema->hasTable($linksTable)) {
			$table = $schema->createTable($linksTable);
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('sync_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('item_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('calendar_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('object_uri', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('etag', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('snapshot', Types::TEXT, ['notnull' => false]);
			$table->addColumn('unlinked_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['sync_id', 'item_id'], 'pantry_tlink_sync_item_uniq');
			$table->addIndex(['item_id'], 'pantry_tlink_item_idx');
			$table->addIndex(['calendar_id', 'object_uri'], 'pantry_tlink_obj_idx');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
