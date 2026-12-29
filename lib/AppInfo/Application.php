<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\AppInfo;

use OCA\DAV\Events\CalendarDeletedEvent;
use OCA\DAV\Events\CalendarMovedToTrashEvent;
use OCA\DAV\Events\CalendarObjectDeletedEvent as DavCalendarObjectDeletedEvent;
use OCA\DAV\Events\CalendarObjectMovedToTrashEvent as DavCalendarObjectMovedToTrashEvent;
use OCA\DAV\Events\CalendarObjectRestoredEvent as DavCalendarObjectRestoredEvent;
use OCA\DAV\Events\CalendarObjectUpdatedEvent as DavCalendarObjectUpdatedEvent;
use OCA\DAV\Events\CalendarShareUpdatedEvent;
use OCA\Pantry\Capabilities;
use OCA\Pantry\Capabilities\ShoppingListCapability;
use OCA\Pantry\Config\ConfigLexicon;
use OCA\Pantry\Event\HouseAccessChangedEvent;
use OCA\Pantry\Event\ItemDeletedEvent;
use OCA\Pantry\Event\ItemWrittenEvent;
use OCA\Pantry\Event\ListDeletedEvent;
use OCA\Pantry\Event\ListStateChangedEvent;
use OCA\Pantry\Listener\AddMissingColumnsListener;
use OCA\Pantry\Listener\AddMissingIndicesListener;
use OCA\Pantry\Listener\ItemTaskSyncListener;
use OCA\Pantry\Listener\NoteFileSyncListener;
use OCA\Pantry\Listener\TaskAccessListener;
use OCA\Pantry\Listener\TaskChangeListener;
use OCA\Pantry\Listener\TaskListChangeListener;
use OCA\Pantry\Listener\TaskRemovedListener;
use OCA\Pantry\Listener\TaskRestoredListener;
use OCA\Pantry\Listener\UserDeletedListener;
use OCA\Pantry\Middleware\PermissionMiddleware;
use OCA\Pantry\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Calendar\Events\CalendarObjectDeletedEvent;
use OCP\Calendar\Events\CalendarObjectMovedToTrashEvent;
use OCP\Calendar\Events\CalendarObjectRestoredEvent;
use OCP\Calendar\Events\CalendarObjectUpdatedEvent;
use OCP\Config\Lexicon\ILexicon;
use OCP\DB\Events\AddMissingColumnsEvent;
use OCP\DB\Events\AddMissingIndicesEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'pantry';
	public const DIST_DIR = '../dist';
	public const JS_DIR = self::DIST_DIR . '/js';
	public const CSS_DIR = self::DIST_DIR . '/css';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);
		$context->registerCapability(Capabilities::class);
		$context->registerCapability(ShoppingListCapability::class);
		$context->registerMiddleware(PermissionMiddleware::class);
		$context->registerEventListener(AddMissingColumnsEvent::class, AddMissingColumnsListener::class);
		$context->registerEventListener(AddMissingIndicesEvent::class, AddMissingIndicesListener::class);
		$context->registerEventListener(NodeWrittenEvent::class, NoteFileSyncListener::class);
		$context->registerEventListener(NodeRenamedEvent::class, NoteFileSyncListener::class);
		$context->registerEventListener(ItemWrittenEvent::class, ItemTaskSyncListener::class);
		$context->registerEventListener(ItemDeletedEvent::class, ItemTaskSyncListener::class);
		$context->registerEventListener(ListStateChangedEvent::class, ItemTaskSyncListener::class);
		$context->registerEventListener(ListDeletedEvent::class, ItemTaskSyncListener::class);
		$context->registerEventListener(HouseAccessChangedEvent::class, TaskAccessListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(CalendarMovedToTrashEvent::class, TaskListChangeListener::class);
		$context->registerEventListener(CalendarDeletedEvent::class, TaskListChangeListener::class);
		$context->registerEventListener(CalendarShareUpdatedEvent::class, TaskListChangeListener::class);
		// Servers with the OCP calendar events also fire the DAV app's older
		// ones for every change; listening to both would apply each edit twice.
		$ocpCalendarEvents = class_exists(CalendarObjectUpdatedEvent::class)
			&& class_exists(CalendarObjectMovedToTrashEvent::class)
			&& class_exists(CalendarObjectDeletedEvent::class)
			&& class_exists(CalendarObjectRestoredEvent::class);
		if ($ocpCalendarEvents) {
			$context->registerEventListener(CalendarObjectUpdatedEvent::class, TaskChangeListener::class);
			$context->registerEventListener(CalendarObjectMovedToTrashEvent::class, TaskRemovedListener::class);
			$context->registerEventListener(CalendarObjectDeletedEvent::class, TaskRemovedListener::class);
			$context->registerEventListener(CalendarObjectRestoredEvent::class, TaskRestoredListener::class);
		} else {
			$context->registerEventListener(DavCalendarObjectUpdatedEvent::class, TaskChangeListener::class);
			$context->registerEventListener(DavCalendarObjectMovedToTrashEvent::class, TaskRemovedListener::class);
			$context->registerEventListener(DavCalendarObjectDeletedEvent::class, TaskRemovedListener::class);
			$context->registerEventListener(DavCalendarObjectRestoredEvent::class, TaskRestoredListener::class);
		}
		// Nextcloud 31 has registerConfigLexicon() but expects the lexicon
		// under NCU\Config\Lexicon, so check for the OCP interface instead.
		if (interface_exists(ILexicon::class)) {
			$context->registerConfigLexicon(ConfigLexicon::class);
		}
	}

	public function boot(IBootContext $context): void {
	}

	/**
	 * Helper to parse Vite Manifest
	 */
	public static function getViteEntryScript(string $entryName): string {
		$jsDir = realpath(__DIR__ . '/../' . Application::JS_DIR);
		if ($jsDir === false) {
			return '';
		}
		$manifestPath = dirname($jsDir) . '/.vite/manifest.json';

		if (!file_exists($manifestPath)) {
			return '';
		}

		$raw = file_get_contents($manifestPath);
		if ($raw === false) {
			return '';
		}
		$manifest = json_decode($raw, true);
		if (!is_array($manifest)) {
			return '';
		}

		$entry = $manifest[$entryName] ?? null;
		if (!is_array($entry)) {
			return '';
		}
		$manifestFile = $entry['file'] ?? null;
		if (!is_string($manifestFile)) {
			return '';
		}
		$fullPath = dirname($jsDir) . '/' . $manifestFile;

		if (!file_exists($fullPath)) {
			return '';
		}

		return pathinfo($manifestFile, PATHINFO_FILENAME);
	}

	public static function tableName(string $table): string {
		return self::APP_ID . '_' . $table;
	}
}
