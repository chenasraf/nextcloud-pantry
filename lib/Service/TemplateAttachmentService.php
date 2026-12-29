<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry\Service;

use OCA\Pantry\Db\Checklist;
use OCA\Pantry\Db\ChecklistItem;
use OCA\Pantry\Db\ChecklistItemMapper;
use OCA\Pantry\Db\ChecklistMapper;
use OCA\Pantry\Db\ListTemplateMapper;
use OCA\Pantry\Exception\ForbiddenException;

/**
 * Which templates a checklist or inventory draws suggestions from.
 *
 * A template is attached to a list explicitly, from either side, or to every
 * checklist and inventory in its house through its every-list switch. Only
 * active templates count: an archived or trashed one keeps its attachments but
 * feeds no suggestions until it is back.
 */
class TemplateAttachmentService {
	public function __construct(
		private ChecklistMapper $listMapper,
		private ChecklistItemMapper $itemMapper,
		private ListTemplateMapper $attachments,
	) {
	}

	/**
	 * The active templates attached to a list: explicitly, and every-list.
	 *
	 * @return array{templateIds: list<int>, everyListTemplateIds: list<int>}
	 */
	public function forList(Checklist $list): array {
		$this->assertAttachable($list);
		$active = $this->templatesFor($list);
		$explicit = array_values(array_filter(
			$this->attachments->findTemplateIdsForList((int)$list->getId()),
			static fn (int $id): bool => isset($active[$id]),
		));
		$everyList = array_values(array_map(
			static fn (Checklist $t): int => (int)$t->getId(),
			array_filter($active, static fn (Checklist $t): bool => $t->isEveryList()),
		));
		return ['templateIds' => $explicit, 'everyListTemplateIds' => $everyList];
	}

	/**
	 * Replace the templates explicitly attached to a list.
	 *
	 * Attachments the caller cannot see — to a template they cannot access, or
	 * one that is archived or trashed — are kept as they are.
	 *
	 * @param int[] $templateIds
	 * @param callable(int $listId): bool $canAccess
	 */
	public function setForList(Checklist $list, array $templateIds, callable $canAccess): void {
		$this->assertAttachable($list);
		$houseId = (int)$list->getHouseId();
		$active = $this->activeTemplates($houseId);
		$wanted = array_values(array_unique(array_map('intval', $templateIds)));
		foreach ($wanted as $id) {
			if (!isset($active[$id])) {
				throw new \InvalidArgumentException('Not a template in this house: ' . $id);
			}
			if (!self::fits($active[$id], $list)) {
				throw new \InvalidArgumentException('A private template attaches only to lists private to the same person');
			}
			if (!$canAccess($id)) {
				throw new ForbiddenException('No access to template ' . $id);
			}
		}
		$kept = array_filter(
			$this->attachments->findTemplateIdsForList((int)$list->getId()),
			static fn (int $id): bool => !isset($active[$id]) || !$canAccess($id),
		);
		$this->attachments->setTemplatesForList($houseId, (int)$list->getId(), [...$kept, ...$wanted]);
	}

	/**
	 * The lists a template is attached to, whether it covers every list,
	 * whether it learns new items from them, and whether it keeps its items up
	 * to date from them. Lists that are archived or trashed are left out.
	 *
	 * @return array{everyList: bool, listIds: list<int>, learnItems: bool, updateItems: bool, updateSkipFields: list<string>}
	 */
	public function forTemplate(Checklist $template): array {
		$this->assertTemplate($template);
		$active = $this->activeAttachableLists((int)$template->getHouseId());
		$listIds = array_values(array_filter(
			$this->attachments->findListIdsForTemplate((int)$template->getId()),
			static fn (int $id): bool => isset($active[$id]) && self::fits($template, $active[$id]),
		));
		return [
			'everyList' => $template->isEveryList(),
			'listIds' => $listIds,
			'learnItems' => $template->learnsItems(),
			'updateItems' => $template->updatesItems(),
			'updateSkipFields' => $template->updateSkipFieldList(),
		];
	}

	/**
	 * Replace the lists a template is attached to, its every-list switch and,
	 * when given, its learn-items and update-items switches and the fields it
	 * leaves out of updates.
	 *
	 * Keeping items up to date is part of learning them, so switching updates
	 * on switches learning on, and switching learning off switches updates off.
	 *
	 * Attachments to lists the caller cannot see are kept as they are.
	 *
	 * @param int[] $listIds
	 * @param callable(int $listId): bool $canAccess
	 * @param list<string>|null $updateSkipFields
	 */
	public function setForTemplate(
		Checklist $template,
		bool $everyList,
		array $listIds,
		callable $canAccess,
		?bool $learnItems = null,
		?bool $updateItems = null,
		?array $updateSkipFields = null,
	): void {
		$this->assertTemplate($template);
		if ($updateSkipFields !== null) {
			$unknown = array_diff($updateSkipFields, TemplateUpdateService::FIELDS);
			if ($unknown !== []) {
				throw new \InvalidArgumentException('Unknown item field: ' . implode(', ', $unknown));
			}
		}
		$houseId = (int)$template->getHouseId();
		$active = $this->activeAttachableLists($houseId);
		$wanted = array_values(array_unique(array_map('intval', $listIds)));
		foreach ($wanted as $id) {
			if (!isset($active[$id])) {
				throw new \InvalidArgumentException('Not a checklist or inventory in this house: ' . $id);
			}
			if (!self::fits($template, $active[$id])) {
				throw new \InvalidArgumentException('A private template attaches only to lists private to the same person');
			}
			if (!$canAccess($id)) {
				throw new ForbiddenException('No access to list ' . $id);
			}
		}
		$kept = array_filter(
			$this->attachments->findListIdsForTemplate((int)$template->getId()),
			static fn (int $id): bool => !isset($active[$id]) || !$canAccess($id),
		);
		$this->attachments->setListsForTemplate($houseId, (int)$template->getId(), [...$kept, ...$wanted]);

		$changed = false;
		if ($template->isEveryList() !== $everyList) {
			$template->setEveryList($everyList);
			$changed = true;
		}
		$learn = $learnItems ?? $template->learnsItems();
		$update = $updateItems ?? $template->updatesItems();
		if ($updateItems === true) {
			$learn = true;
		} elseif (!$learn) {
			$update = false;
		}
		if ($template->learnsItems() !== $learn) {
			$template->setLearnItems($learn);
			$changed = true;
		}
		if ($template->updatesItems() !== $update) {
			$template->setUpdateItems($update);
			$changed = true;
		}
		if ($updateSkipFields !== null) {
			$skip = array_values(array_unique($updateSkipFields));
			sort($skip);
			if ($skip !== $template->updateSkipFieldList()) {
				$template->setUpdateSkipFields($skip === [] ? null : json_encode($skip, JSON_THROW_ON_ERROR));
				$changed = true;
			}
		}
		if ($changed) {
			$template->setUpdatedAt(time());
			$this->listMapper->update($template);
		}
	}

	/**
	 * Items of the active templates attached to a list that the caller can
	 * access, one row per name. Names match ignoring case and runs of
	 * whitespace; the row is the copy from an explicitly attached template
	 * over one from an every-list template, then the most recently edited, and
	 * names every template the name is in.
	 *
	 * @param callable(int $listId): bool $canAccess
	 * @return list<array{item: ChecklistItem, templates: list<array{id: int, name: string}>}>
	 */
	public function suggestions(Checklist $list, callable $canAccess): array {
		$this->assertAttachable($list);
		$active = $this->templatesFor($list);
		$explicit = array_flip($this->attachments->findTemplateIdsForList((int)$list->getId()));

		/** @var array<string, array{item: ChecklistItem, explicit: bool, templates: list<array{id: int, name: string}>}> $rows */
		$rows = [];
		foreach ($active as $id => $template) {
			$isExplicit = isset($explicit[$id]);
			if ((!$isExplicit && !$template->isEveryList()) || !$canAccess($id)) {
				continue;
			}
			$source = ['id' => $id, 'name' => $template->getName()];
			foreach ($this->itemMapper->findByList($id) as $item) {
				$key = self::nameKey($item->getName());
				if (!isset($rows[$key])) {
					$rows[$key] = ['item' => $item, 'explicit' => $isExplicit, 'templates' => [$source]];
					continue;
				}
				if (!in_array($source, $rows[$key]['templates'], true)) {
					$rows[$key]['templates'][] = $source;
				}
				$wins = $isExplicit === $rows[$key]['explicit']
					? $item->getUpdatedAt() > $rows[$key]['item']->getUpdatedAt()
					: $isExplicit;
				if ($wins) {
					$rows[$key]['item'] = $item;
					$rows[$key]['explicit'] = $isExplicit;
				}
			}
		}
		return array_values(array_map(
			static fn (array $row): array => ['item' => $row['item'], 'templates' => $row['templates']],
			$rows,
		));
	}

	/**
	 * The template a new item on a list is added to, or null when none learns
	 * it.
	 *
	 * Nothing learns a name that any template attached to the list already
	 * has, so an entry tuned by hand is never doubled or overwritten. Otherwise
	 * the item goes to one template only, so it is not copied into several: an
	 * explicitly attached template over an every-list one, then the first in
	 * the house's template order. Templates the caller cannot access are
	 * skipped as a destination, the same way they give no suggestions.
	 *
	 * @param callable(int $listId): bool $canAccess
	 */
	public function learningTemplate(Checklist $list, string $itemName, callable $canAccess): ?Checklist {
		if ($list->getKind() === Checklist::KIND_TEMPLATE) {
			return null;
		}
		$active = $this->templatesFor($list);
		$explicit = array_flip($this->attachments->findTemplateIdsForList((int)$list->getId()));
		$attached = array_filter(
			$active,
			static fn (Checklist $t, int $id): bool => isset($explicit[$id]) || $t->isEveryList(),
			ARRAY_FILTER_USE_BOTH,
		);
		// A house template never learns from a private list: its items would
		// show the private list's item names to the whole house.
		$learners = array_filter(
			$attached,
			static fn (Checklist $t, int $id): bool => $t->learnsItems() && $canAccess($id) && StockLinkService::sameOwner($t, $list),
			ARRAY_FILTER_USE_BOTH,
		);
		if ($learners === []) {
			return null;
		}

		$key = self::nameKey($itemName);
		foreach (array_keys($attached) as $id) {
			foreach ($this->itemMapper->findByList($id) as $item) {
				if (self::nameKey($item->getName()) === $key) {
					return null;
				}
			}
		}

		foreach ($learners as $id => $template) {
			if (isset($explicit[$id])) {
				return $template;
			}
		}
		return reset($learners);
	}

	/**
	 * The template entry that a person's edit to an item on a list keeps up to
	 * date, with its template, or null when none does.
	 *
	 * Only one entry takes the edit, so a name in several templates is not
	 * changed in all of them: among the active templates attached to the list
	 * that keep their items up to date and that the person can edit, an
	 * explicitly attached template over an every-list one, then the most
	 * recently edited entry.
	 *
	 * @param callable(Checklist $template): bool $canEdit
	 * @return array{template: Checklist, item: ChecklistItem}|null
	 */
	public function updatingEntry(Checklist $list, string $itemName, callable $canEdit): ?array {
		$best = null;
		foreach ($this->templateEntries($list, $itemName) as $entry) {
			if (!$entry['template']->updatesItems() || !$canEdit($entry['template'])) {
				continue;
			}
			$wins = $best === null || ($entry['explicit'] === $best['explicit']
				? $entry['item']->getUpdatedAt() > $best['item']->getUpdatedAt()
				: $entry['explicit']);
			if ($wins) {
				$best = $entry;
			}
		}
		return $best === null ? null : ['template' => $best['template'], 'item' => $best['item']];
	}

	/**
	 * Each active template attached to a list that has an item of this name,
	 * with that item: the most recently edited one when the template has the
	 * name more than once. Edits flow from the list into these entries, so a
	 * template private to someone else, or a house template on a private list,
	 * is left out.
	 *
	 * @return list<array{template: Checklist, item: ChecklistItem, explicit: bool}>
	 */
	public function templateEntries(Checklist $list, string $itemName): array {
		if ($list->getKind() === Checklist::KIND_TEMPLATE) {
			return [];
		}
		$explicit = array_flip($this->attachments->findTemplateIdsForList((int)$list->getId()));
		$key = self::nameKey($itemName);
		$entries = [];
		foreach ($this->activeTemplates((int)$list->getHouseId()) as $id => $template) {
			$isExplicit = isset($explicit[$id]);
			if ((!$isExplicit && !$template->isEveryList()) || !StockLinkService::sameOwner($template, $list)) {
				continue;
			}
			$found = null;
			foreach ($this->itemMapper->findByList($id) as $item) {
				if (self::nameKey($item->getName()) === $key && ($found === null || $item->getUpdatedAt() > $found->getUpdatedAt())) {
					$found = $item;
				}
			}
			if ($found !== null) {
				$entries[] = ['template' => $template, 'item' => $found, 'explicit' => $isExplicit];
			}
		}
		return $entries;
	}

	/**
	 * Whether any active template in the house keeps its items up to date, so
	 * an edit can skip the work of looking for one when none does.
	 */
	public function anyUpdatesItems(int $houseId): bool {
		foreach ($this->activeTemplates($houseId) as $template) {
			if ($template->updatesItems()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Carry a list's attachments onto its duplicate, where they still fit: a
	 * checklist or inventory keeps its templates, a template keeps its lists,
	 * its every-list switch, its learn-items and update-items switches and the
	 * fields it leaves out of updates. Crossing to or from a template drops
	 * them.
	 */
	public function copyAttachments(Checklist $source, Checklist $copy): void {
		$sourceIsTemplate = $source->getKind() === Checklist::KIND_TEMPLATE;
		$copyIsTemplate = $copy->getKind() === Checklist::KIND_TEMPLATE;
		if ($sourceIsTemplate !== $copyIsTemplate) {
			return;
		}
		$houseId = (int)$copy->getHouseId();
		if ($copyIsTemplate) {
			$lists = $this->activeAttachableLists($houseId);
			$this->attachments->setListsForTemplate(
				$houseId,
				(int)$copy->getId(),
				array_values(array_filter(
					$this->attachments->findListIdsForTemplate((int)$source->getId()),
					static fn (int $id): bool => !isset($lists[$id]) || self::fits($copy, $lists[$id]),
				)),
			);
			$skip = $source->updateSkipFieldList();
			if ($source->isEveryList() || $source->learnsItems() || $source->updatesItems() || $skip !== []) {
				$copy->setEveryList($source->isEveryList());
				$copy->setLearnItems($source->learnsItems());
				$copy->setUpdateItems($source->updatesItems());
				$copy->setUpdateSkipFields($skip === [] ? null : json_encode($skip, JSON_THROW_ON_ERROR));
				$this->listMapper->update($copy);
			}
			return;
		}
		$templates = $this->activeTemplates($houseId);
		$this->attachments->setTemplatesForList(
			$houseId,
			(int)$copy->getId(),
			array_values(array_filter(
				$this->attachments->findTemplateIdsForList((int)$source->getId()),
				static fn (int $id): bool => !isset($templates[$id]) || self::fits($templates[$id], $copy),
			)),
		);
	}

	private static function nameKey(string $name): string {
		return mb_strtolower((string)preg_replace('/\s+/u', ' ', trim($name)));
	}

	/**
	 * Whether a template can serve a list: a house template serves every
	 * list, a private one only lists private to the same person.
	 */
	private static function fits(Checklist $template, Checklist $list): bool {
		return !$template->isPrivate() || StockLinkService::sameOwner($template, $list);
	}

	/**
	 * @return array<int, Checklist> The active templates that can serve the list, by id.
	 */
	private function templatesFor(Checklist $list): array {
		return array_filter(
			$this->activeTemplates((int)$list->getHouseId()),
			static fn (Checklist $t): bool => self::fits($t, $list),
		);
	}

	/**
	 * @return array<int, Checklist> Active templates in the house, by id.
	 */
	private function activeTemplates(int $houseId): array {
		return $this->byId($this->listMapper->findByHouse($houseId, 'custom', Checklist::KIND_TEMPLATE));
	}

	/**
	 * @return array<int, Checklist> Active checklists and inventories in the house, by id.
	 */
	private function activeAttachableLists(int $houseId): array {
		return $this->byId([
			...$this->listMapper->findByHouse($houseId, 'custom', Checklist::KIND_CHECKLIST),
			...$this->listMapper->findByHouse($houseId, 'custom', Checklist::KIND_INVENTORY),
		]);
	}

	/**
	 * @param Checklist[] $lists
	 * @return array<int, Checklist>
	 */
	private function byId(array $lists): array {
		$out = [];
		foreach ($lists as $list) {
			$out[(int)$list->getId()] = $list;
		}
		return $out;
	}

	private function assertAttachable(Checklist $list): void {
		if ($list->getKind() === Checklist::KIND_TEMPLATE) {
			throw new \InvalidArgumentException('Templates do not attach to templates');
		}
	}

	private function assertTemplate(Checklist $list): void {
		if ($list->getKind() !== Checklist::KIND_TEMPLATE) {
			throw new \InvalidArgumentException('Only a template attaches to lists');
		}
	}
}
