<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Migration;

use OCA\Pantry\AppInfo\Application;
use OCP\DB\Types;

/**
 * Single source of truth for optional columns that item and shopping-mode
 * queries depend on but that schema drift can leave behind.
 *
 * When a migration is recorded as executed without its column actually landing,
 * the app keeps querying a column that isn't there
 * and every affected request errors out. Declaring the columns here lets both
 * `occ db:add-missing-columns` (via {@see \OCA\Pantry\Listener\AddMissingColumnsListener})
 * and `occ pantry:repair-schema` (via {@see SchemaRepairService}) recreate them.
 *
 * Only nullable columns already introduced by an earlier migration belong here;
 * this is a self-healing net for drift, not a place to define new schema.
 */
final class ExpectedColumns {
	/**
	 * @return list<array{table: string, name: string, type: string, options: array<string, mixed>}>
	 */
	public static function all(): array {
		return [
			// list_items — checklist item columns queried on every list load.
			// archived_at (Version13); the item-list filter references it
			// unconditionally, so a missing column takes down the whole checklist.
			self::col('list_items', 'archived_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// list_items — stock columns (Version45). Items hydrate with SELECT *,
			// so a missing one breaks every list load.
			self::col('list_items', 'stock_mode', Types::STRING, ['notnull' => false, 'length' => 8, 'default' => null]),
			self::col('list_items', 'stock_level', Types::STRING, ['notnull' => false, 'length' => 8, 'default' => null]),
			self::col('list_items', 'target', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),
			self::col('list_items', 'reorder_point', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),

			// list_items — expiry columns (Version46). Same SELECT * hydration as
			// the stock columns above.
			self::col('list_items', 'expires_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('list_items', 'shelf_life_days', Types::INTEGER, ['notnull' => false, 'default' => null]),

			// list_items — stock link columns (Version47). Same SELECT * hydration
			// as the stock columns above.
			self::col('list_items', 'linked_item_id', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('list_items', 'linked_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('list_items', 'auto_link', Types::BOOLEAN, ['notnull' => false, 'default' => true]),
			self::col('list_items', 'quantity_pinned', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('list_items', 'member_reopened', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('list_items', 'restock_record', Types::TEXT, ['notnull' => false, 'default' => null]),
			self::col('list_items', 'expiry_synced_status', Types::STRING, ['notnull' => false, 'length' => 8, 'default' => null]),
			self::col('list_items', 'summarized_stock_status', Types::STRING, ['notnull' => false, 'length' => 10, 'default' => null]),
			self::col('list_items', 'summarized_expiry_status', Types::STRING, ['notnull' => false, 'length' => 10, 'default' => null]),

			// lists — archived_at (Version29); the active-list query filters on it
			// unconditionally, so a missing column breaks the whole list index.
			self::col('lists', 'archived_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// lists — per-list item defaults (Version39). The list SELECT *
			// hydrates every column into the entity, so a missing one breaks the
			// list index and, with it, the add-item form.
			self::col('lists', 'item_defaults', Types::TEXT, ['notnull' => false, 'default' => null]),

			// lists — list completion stamp (Version38). Same SELECT * hydration as
			// the item defaults above, so a missing column breaks the index.
			self::col('lists', 'last_completed_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// lists — list kind (Version42). Every list query filters on it, so a
			// missing column breaks the list index for every kind.
			self::col('lists', 'kind', Types::STRING, ['notnull' => false, 'length' => 16, 'default' => 'checklist']),

			// lists — template attached to every list (Version43). Every add-item
			// search reads it through the suggestions endpoint.
			self::col('lists', 'every_list', Types::BOOLEAN, ['notnull' => false, 'default' => false]),

			// lists — template learns new items from its lists (Version57). Same
			// SELECT * hydration as the item defaults above.
			self::col('lists', 'learn_items', Types::BOOLEAN, ['notnull' => false, 'default' => false]),

			// lists — template keeps its items up to date from its lists
			// (Version60). Same SELECT * hydration as the item defaults above.
			self::col('lists', 'update_items', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('lists', 'update_skip_fields', Types::TEXT, ['notnull' => false, 'default' => null]),

			// lists — fill drawn items from item defaults (Version44). Same SELECT *
			// hydration as the item defaults above.
			self::col('lists', 'fill_from_defaults', Types::BOOLEAN, ['notnull' => false, 'default' => true]),

			// lists — inventory expiry warning (Version46). Same SELECT *
			// hydration as the item defaults above.
			self::col('lists', 'expiry_lead_days', Types::INTEGER, ['notnull' => false, 'default' => null]),
			self::col('lists', 'stock_summary', Types::BOOLEAN, ['notnull' => false, 'default' => true]),
			self::col('lists', 'summarized_on', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// lists — inventory restock checklist (Version47). Same SELECT *
			// hydration as the item defaults above.
			self::col('lists', 'restock_checklist_id', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// lists — private list owner (Version61). Every list access check
			// reads it, so a missing column would leave private lists open.
			self::col('lists', 'owner_uid', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),

			// categories — list scoping (Version27); category queries filter on
			// list_id, so a missing column breaks category loading and the
			// category-sorted item list.
			self::col('categories', 'list_id', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// shopsess_items — per-trip snapshot columns (Version21).
			self::col('shopsess_items', 'item_name', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => null]),
			self::col('shopsess_items', 'quantity', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),
			self::col('shopsess_items', 'price_type', Types::STRING, ['notnull' => false, 'length' => 8, 'default' => null]),
			self::col('shopsess_items', 'price_min', Types::FLOAT, ['notnull' => false, 'default' => null]),
			self::col('shopsess_items', 'price_max', Types::FLOAT, ['notnull' => false, 'default' => null]),
			self::col('shopsess_items', 'price_currency', Types::STRING, ['notnull' => false, 'length' => 8, 'default' => null]),
			// shopsess_items — who checked the item on the trip (Version52).
			self::col('shopsess_items', 'checked_by', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),

			// shopping_sessions — combined-stores trip flag (Version41). The session
			// SELECT * hydrates every column, so a missing one breaks shopping mode.
			self::col('shopping_sessions', 'all_stores', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			// shopping_sessions — cancelled-trip stamp (Version53).
			self::col('shopping_sessions', 'aborted_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			// shopping_sessions — undone-trip stamp (Version55).
			self::col('shopping_sessions', 'undone_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// photos — linked-file flag (Version56). Photos hydrate with SELECT *,
			// so a missing column breaks the photo board.
			self::col('photos', 'file_linked', Types::BOOLEAN, ['notnull' => false, 'default' => false]),

			// roles — custom-fields capability (Version30). The role SELECT * hydrates
			// every column into the entity, so a missing column breaks role loading
			// and, with it, every permission-gated request.
			self::col('roles', 'can_edit_fields', Types::BOOLEAN, ['notnull' => false, 'default' => false]),

			// field_defs — optional config columns (Version30). Definition queries
			// hydrate the whole row, so a missing one breaks custom-field loading.
			self::col('field_defs', 'list_id', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('field_defs', 'hint', Types::STRING, ['notnull' => false, 'length' => 255]),
			self::col('field_defs', 'multiline', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('field_defs', 'default_text', Types::STRING, ['notnull' => false, 'length' => 1024]),
			self::col('field_defs', 'default_number', Types::FLOAT, ['notnull' => false, 'default' => null]),
			self::col('field_defs', 'default_bool', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('field_defs', 'default_option_id', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('field_defs', 'date_mode', Types::STRING, ['notnull' => false, 'length' => 16]),
			self::col('field_defs', 'default_offset_days', Types::INTEGER, ['notnull' => false, 'default' => null]),
			self::col('field_defs', 'notify_default', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('field_defs', 'lead_days', Types::INTEGER, ['notnull' => false, 'default' => 0]),
			self::col('field_defs', 'override_policy', Types::STRING, ['notnull' => false, 'length' => 16]),
			self::col('field_defs', 'stop_when_done', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('field_defs', 'deleted_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// field_values — typed value + reminder columns (Version30). Populated by
			// value writes; the reminder scan and SELECT * hydration touch these.
			self::col('field_values', 'value_text', Types::TEXT, ['notnull' => false, 'default' => null]),
			self::col('field_values', 'value_number', Types::FLOAT, ['notnull' => false, 'default' => null]),
			self::col('field_values', 'value_bool', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('field_values', 'value_date', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('field_values', 'value_option_id', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('field_values', 'offset_days', Types::INTEGER, ['notnull' => false, 'default' => null]),
			self::col('field_values', 'notify_override', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('field_values', 'notify_enabled', Types::BOOLEAN, ['notnull' => false, 'default' => false]),
			self::col('field_values', 'notify_lead_days', Types::INTEGER, ['notnull' => false, 'default' => null]),
			self::col('field_values', 'notified_for_date', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// notes — file sync binding (Version37). Every file write on the
			// instance looks a note up by sync_file_id, so a missing column takes
			// down writes to unrelated files as well as the notes wall.
			self::col('notes', 'sync_file_id', Types::BIGINT, ['notnull' => false, 'length' => 20]),
			self::col('notes', 'sync_owner_uid', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),
			self::col('notes', 'sync_hash', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),
			self::col('notes', 'sync_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// task_links — read on every item write while a list syncs to Tasks.
			self::col('task_links', 'unlinked_at', Types::BIGINT, ['notnull' => false, 'length' => 20]),

			// barcode_cache — product name parts (Version62). Cache rows hydrate
			// with SELECT *, so a missing column breaks every barcode lookup.
			self::col('barcode_cache', 'names', Types::TEXT, ['notnull' => false, 'default' => null]),

			// houses — timezone (Version59). Houses hydrate with SELECT *, and
			// every reopen and reminder run reads it.
			self::col('houses', 'timezone', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]),
		];
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{table: string, name: string, type: string, options: array<string, mixed>}
	 */
	private static function col(string $table, string $name, string $type, array $options): array {
		return [
			'table' => Application::tableName($table),
			'name' => $name,
			'type' => $type,
			'options' => $options,
		];
	}
}
