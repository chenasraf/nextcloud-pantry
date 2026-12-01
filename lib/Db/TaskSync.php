<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One member syncing one checklist into one of their task lists.
 *
 * @method int getHouseId()
 * @method void setHouseId(int $houseId)
 * @method int getListId()
 * @method void setListId(int $listId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getCalendarId()
 * @method void setCalendarId(int $calendarId)
 * @method bool|null getOwnsCalendar()
 * @method void setOwnsCalendar(bool $ownsCalendar)
 * @method string getScope()
 * @method void setScope(string $scope)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class TaskSync extends Entity {
	public const SCOPE_ALL = 'all';
	public const SCOPE_SCHEDULED = 'scheduled';
	public const SCOPES = [self::SCOPE_ALL, self::SCOPE_SCHEDULED];

	protected int $houseId = 0;
	protected int $listId = 0;
	protected string $userId = '';
	protected int $calendarId = 0;
	protected ?bool $ownsCalendar = false;
	protected string $scope = self::SCOPE_ALL;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('houseId', 'integer');
		$this->addType('listId', 'integer');
		$this->addType('calendarId', 'integer');
		$this->addType('ownsCalendar', 'boolean');
		$this->addType('createdAt', 'integer');
		// The bool and scope defaults match their initial values, so the magic
		// setters would never mark them dirty and INSERTs would omit them.
		$this->markFieldUpdated('ownsCalendar');
		$this->markFieldUpdated('scope');
	}

	public function ownsCalendar(): bool {
		return $this->ownsCalendar === true;
	}
}
