<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Notification;

use OCA\Pantry\AppInfo\Application;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Pantry');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw $this->unknownNotification();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$params = $notification->getSubjectParameters();

		$count = (int)($params['count'] ?? 1);
		$userId = (string)($params['userId'] ?? '');
		// Writes nobody made, such as a restock sync after a setting changed,
		// are the app's own.
		$userParam = $userId === ''
			? ['type' => 'highlight', 'id' => 'pantry', 'name' => 'Pantry']
			: ['type' => 'user', 'id' => $userId, 'name' => (string)($params['userDisplayName'] ?? '')];
		$houseParam = [
			'type' => 'highlight',
			'id' => (string)($params['houseId'] ?? ''),
			'name' => (string)($params['houseName'] ?? ''),
		];

		switch ($notification->getSubject()) {
			case 'photo_uploaded':
				if ($count <= 1) {
					$notification->setRichSubject(
						$l->t('{user} uploaded a photo in {house}'),
						['user' => $userParam, 'house' => $houseParam],
					);
				} else {
					$notification->setRichSubject(
						$l->n(
							'{user} uploaded %n photo in {house}',
							'{user} uploaded %n photos in {house}',
							$count,
						),
						['user' => $userParam, 'house' => $houseParam],
					);
				}
				break;

			case 'note_created':
				if ($count <= 1) {
					$notification->setRichSubject(
						$l->t('{user} added note "{title}" in {house}'),
						[
							'user' => $userParam,
							'title' => [
								'type' => 'highlight',
								'id' => (string)($params['noteId'] ?? ''),
								'name' => (string)($params['noteTitle'] ?? ''),
							],
							'house' => $houseParam,
						],
					);
				} else {
					$notification->setRichSubject(
						$l->n(
							'{user} added %n note in {house}',
							'{user} added %n notes in {house}',
							$count,
						),
						['user' => $userParam, 'house' => $houseParam],
					);
				}
				break;

			case 'note_edited':
				if ($count <= 1) {
					$notification->setRichSubject(
						$l->t('{user} edited note "{title}" in {house}'),
						[
							'user' => $userParam,
							'title' => [
								'type' => 'highlight',
								'id' => (string)($params['noteId'] ?? ''),
								'name' => (string)($params['noteTitle'] ?? ''),
							],
							'house' => $houseParam,
						],
					);
				} else {
					$notification->setRichSubject(
						$l->n(
							'{user} edited %n note in {house}',
							'{user} edited %n notes in {house}',
							$count,
						),
						['user' => $userParam, 'house' => $houseParam],
					);
				}
				break;

			case 'item_added':
				$listParam = [
					'type' => 'highlight',
					'id' => 'list',
					'name' => (string)($params['listName'] ?? ''),
				];
				if ($count <= 1) {
					$notification->setRichSubject(
						$l->t('{user} added "{item}" to {list} in {house}'),
						[
							'user' => $userParam,
							'item' => [
								'type' => 'highlight',
								'id' => 'item',
								'name' => (string)($params['itemName'] ?? ''),
							],
							'list' => $listParam,
							'house' => $houseParam,
						],
					);
				} else {
					$notification->setRichSubject(
						$l->n(
							'{user} added %n item to {list} in {house}',
							'{user} added %n items to {list} in {house}',
							$count,
						),
						[
							'user' => $userParam,
							'list' => $listParam,
							'house' => $houseParam,
						],
					);
				}
				break;

			case 'item_done':
				$listParam = [
					'type' => 'highlight',
					'id' => 'list',
					'name' => (string)($params['listName'] ?? ''),
				];
				if ($count <= 1) {
					$notification->setRichSubject(
						$l->t('{user} completed "{item}" on {list} in {house}'),
						[
							'user' => $userParam,
							'item' => [
								'type' => 'highlight',
								'id' => 'item',
								'name' => (string)($params['itemName'] ?? ''),
							],
							'list' => $listParam,
							'house' => $houseParam,
						],
					);
				} else {
					$notification->setRichSubject(
						$l->n(
							'{user} completed %n item on {list} in {house}',
							'{user} completed %n items on {list} in {house}',
							$count,
						),
						[
							'user' => $userParam,
							'list' => $listParam,
							'house' => $houseParam,
						],
					);
				}
				break;

			case 'item_reminder':
				$names = array_map(strval(...), (array)($params['itemNames'] ?? []));
				$count = (int)($params['itemCount'] ?? count($names));
				$reminderLabel = $count <= 3
					? implode(', ', $names)
					: $l->n('%n item', '%n items', $count);
				// TRANSLATORS: {items} is either an inline list of item names ("Milk, Eggs") or a count ("5 items"); "still undone" means not yet completed.
				$notification->setRichSubject(
					$l->t('{items} still undone on {list} in {house}'),
					[
						'items' => [
							'type' => 'highlight',
							'id' => 'items',
							'name' => $reminderLabel,
						],
						'list' => [
							'type' => 'highlight',
							'id' => 'list',
							'name' => (string)($params['listName'] ?? ''),
						],
						'house' => [
							'type' => 'highlight',
							'id' => (string)($params['houseId'] ?? ''),
							'name' => (string)($params['houseName'] ?? ''),
						],
					]
				);
				break;

			case 'item_recurred':
				$names = array_map(strval(...), (array)($params['itemNames'] ?? []));
				$count = (int)($params['itemCount'] ?? count($names));
				$itemLabel = $count <= 3
					? implode(', ', $names)
					: $l->n('%n item', '%n items', $count);
				// TRANSLATORS: {items} is either an inline list of item names ("Milk, Eggs") or a count ("5 items"); "back on {list}" means the recurring items reappeared on the list.
				$notification->setRichSubject(
					$l->t('{items} back on {list} in {house}'),
					[
						'items' => [
							'type' => 'highlight',
							'id' => 'items',
							'name' => $itemLabel,
						],
						'list' => [
							'type' => 'highlight',
							'id' => 'list',
							'name' => (string)($params['listName'] ?? ''),
						],
						'house' => [
							'type' => 'highlight',
							'id' => (string)($params['houseId'] ?? ''),
							'name' => (string)($params['houseName'] ?? ''),
						],
					]
				);
				break;

			case 'stock_summary':
				$parts = [];
				foreach ([
					// TRANSLATORS: Part of the daily stock summary: how many items newly ran low, e.g. "2 low".
					'low' => fn (int $n): string => $l->n('%n low', '%n low', $n),
					// TRANSLATORS: Part of the daily stock summary: how many items newly ran out, e.g. "1 out".
					'out' => fn (int $n): string => $l->n('%n out', '%n out', $n),
					// TRANSLATORS: Part of the daily stock summary: how many items started expiring, e.g. "3 expiring".
					'expiring' => fn (int $n): string => $l->n('%n expiring', '%n expiring', $n),
					// TRANSLATORS: Part of the daily stock summary: how many items expired, e.g. "1 expired".
					'expired' => fn (int $n): string => $l->n('%n expired', '%n expired', $n),
				] as $key => $text) {
					$n = (int)($params[$key] ?? 0);
					if ($n > 0) {
						$parts[] = $text($n);
					}
				}
				// TRANSLATORS: Daily stock summary of an inventory. {summary} is e.g. "2 low, 3 expiring, 1 expired".
				$notification->setRichSubject(
					$l->t('{list}: {summary}'),
					[
						'list' => [
							'type' => 'highlight',
							'id' => (string)($params['listId'] ?? ''),
							'name' => (string)($params['listName'] ?? ''),
						],
						'summary' => [
							'type' => 'highlight',
							'id' => 'summary',
							'name' => implode(', ', $parts),
						],
					]
				);
				break;

			case 'field_reminder':
				$ts = (int)($params['date'] ?? 0);
				$dateStr = (string)$l->l('date', new \DateTime('@' . $ts));
				$notification->setRichSubject(
					// TRANSLATORS: A custom date field is due. {item} is the item name, {field} the field name, %s a formatted date. Example: "Oat milk — Buy before: 5 Sep 2026"
					$l->t('{item} — {field}: %s', [$dateStr]),
					[
						'item' => [
							'type' => 'highlight',
							'id' => (string)($params['itemId'] ?? ''),
							'name' => (string)($params['itemName'] ?? ''),
						],
						'field' => [
							'type' => 'highlight',
							'id' => (string)($params['fieldId'] ?? ''),
							'name' => (string)($params['fieldName'] ?? ''),
						],
					],
				);
				break;

			case 'tasks_sync_stopped':
				$notification->setRichSubject(
					// TRANSLATORS: {list} is the name of a Pantry checklist, e.g. "Groceries". "Tasks" is the Nextcloud Tasks app.
					$l->t('Tasks sync for {list} stopped because its task list is gone'),
					[
						'list' => [
							'type' => 'highlight',
							'id' => (string)($params['listId'] ?? ''),
							'name' => (string)($params['listName'] ?? ''),
						],
					],
				);
				break;

			default:
				throw $this->unknownNotification();
		}

		$this->setParsedSubjectFromRichSubject($notification);
		return $notification;
	}

	private function unknownNotification(): \InvalidArgumentException {
		if (class_exists(UnknownNotificationException::class)) {
			/** @var \InvalidArgumentException $exception */
			$exception = new UnknownNotificationException('Unknown notification');
			return $exception;
		}
		return new \InvalidArgumentException('Unknown notification');
	}

	private function setParsedSubjectFromRichSubject(INotification $notification): void {
		$placeholders = $replacements = [];
		foreach ($notification->getRichSubjectParameters() as $placeholder => $parameter) {
			$placeholders[] = '{' . $placeholder . '}';
			$replacements[] = (string)($parameter['name'] ?? '');
		}
		$notification->setParsedSubject(str_replace($placeholders, $replacements, $notification->getRichSubject()));
	}
}
