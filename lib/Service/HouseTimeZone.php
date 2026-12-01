<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\House;
use OCP\IConfig;

/**
 * The timezone a house counts its days and times of day in.
 *
 * Nextcloud runs PHP in UTC whatever the server's locale, so every day
 * boundary and configured time of day goes through the house's own zone.
 */
class HouseTimeZone {
	public function __construct(
		private IConfig $config,
	) {
	}

	/**
	 * The zone a new house of $uid starts with: the account's Nextcloud
	 * timezone, then the server's default, then UTC.
	 */
	public function defaultFor(string $uid): string {
		$candidates = [
			$this->config->getUserValue($uid, 'core', 'timezone', ''),
			$this->config->getSystemValueString('default_timezone', ''),
		];
		foreach ($candidates as $name) {
			if (self::isValid($name)) {
				return $name;
			}
		}
		return 'UTC';
	}

	/** @psalm-assert-if-true non-empty-string $name */
	public static function isValid(?string $name): bool {
		return $name !== null && $name !== '' && in_array($name, \DateTimeZone::listIdentifiers(), true);
	}

	public static function of(?House $house): \DateTimeZone {
		$name = $house?->getTimezone();
		return self::isValid($name) ? new \DateTimeZone($name) : new \DateTimeZone('UTC');
	}

	/** Midnight, in $zone, of the day containing $timestamp. */
	public static function startOfDay(int $timestamp, \DateTimeZone $zone): \DateTimeImmutable {
		return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->setTime(0, 0, 0);
	}

	/** $minutes past midnight on the day $day starts, in $day's zone. */
	public static function atMinutes(\DateTimeImmutable $day, int $minutes): \DateTimeImmutable {
		return $day->setTime(intdiv($minutes, 60), $minutes % 60, 0);
	}

	/**
	 * Midnight, in $zone, of the calendar day a date value stands for. Date
	 * values are midnight wherever they were picked, so the nearest UTC
	 * midnight names their day.
	 */
	public static function dayOfDateValue(int $value, \DateTimeZone $zone): \DateTimeImmutable {
		$utcDay = (int)round($value / 86400) * 86400;
		return new \DateTimeImmutable(gmdate('Y-m-d', $utcDay) . ' 00:00:00', $zone);
	}
}
