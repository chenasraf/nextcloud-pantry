<template>
  <section class="shop-putaway">
    <button type="button" class="shop-putaway__toggle" :aria-expanded="open" @click="open = !open">
      <ChevronDownIcon
        :size="18"
        class="shop-putaway__chevron"
        :class="{ 'shop-putaway__chevron--collapsed': !open }"
      />
      <CupboardIcon :size="18" class="shop-putaway__head-icon" />
      <span class="shop-putaway__title">{{ strings.title }}</span>
      <span class="shop-putaway__summary">
        <span
          v-for="group in groups"
          :key="group.listId"
          class="shop-putaway__pill"
          :data-summary="group.listId"
        >
          {{ group.name }}
          <span class="shop-putaway__pill-count">{{ group.rows.length }}</span>
        </span>
        <span v-if="unplaced.length > 0" class="shop-putaway__pill shop-putaway__pill--none">
          {{ notPutAwayCount(unplaced.length) }}
        </span>
      </span>
    </button>

    <div v-if="open" class="shop-putaway__body">
      <div
        v-for="group in groups"
        :key="group.listId"
        class="shop-putaway__group"
        :data-list="group.listId"
      >
        <h5 class="shop-putaway__group-head">{{ group.name }}</h5>
        <ul class="shop-putaway__rows">
          <li
            v-for="row in group.rows"
            :key="row.item.id"
            class="shop-putaway__row"
            :data-item="row.item.id"
          >
            <span class="shop-putaway__item-name">{{ row.item.name }}</span>
            <span v-if="row.item.quantity" class="shop-putaway__bought">
              {{ row.item.quantity }}
            </span>
            <span class="shop-putaway__controls">
              <input
                v-if="row.storage.amount !== null || isEditing(row)"
                :ref="(el) => onAmountRef(row, el)"
                type="number"
                min="0"
                step="any"
                class="shop-putaway__amount"
                :value="row.storage.amount ?? ''"
                :placeholder="strings.fill"
                :aria-label="amountLabel(row.item, group.listId)"
                @change="onAmount(row, $event)"
                @blur="editing = null"
              />
              <button
                v-else
                type="button"
                class="shop-putaway__fill"
                :title="strings.fillHint"
                :aria-label="amountLabel(row.item, group.listId)"
                @click="editing = rowKey(row)"
              >
                {{ strings.fill }}
              </button>
              <NcActions
                class="shop-putaway__actions"
                :aria-label="itemActionsLabel(row.item)"
                force-menu
              >
                <template v-if="freeInventories(row.item).length > 0">
                  <NcActionCaption :name="strings.moveTo" />
                  <NcActionButton
                    v-for="option in freeInventories(row.item)"
                    :key="'move-' + option.listId"
                    close-after-click
                    :data-move="option.listId"
                    @click="moveStorage(row, option.listId)"
                  >
                    <template #icon><ArrowRightIcon :size="20" /></template>
                    {{ option.label }}
                  </NcActionButton>
                  <NcActionCaption :name="strings.splitWith" />
                  <NcActionButton
                    v-for="option in freeInventories(row.item)"
                    :key="'split-' + option.listId"
                    close-after-click
                    :data-split="option.listId"
                    @click="addStorage(row.item, option.listId)"
                  >
                    <template #icon><CallSplitIcon :size="20" /></template>
                    {{ option.label }}
                  </NcActionButton>
                  <NcActionSeparator />
                </template>
                <NcActionButton close-after-click data-remove @click="removeStorage(row)">
                  <template #icon><CloseIcon :size="20" /></template>
                  {{ strings.remove }}
                </NcActionButton>
              </NcActions>
            </span>
          </li>
        </ul>
      </div>

      <div v-if="unplaced.length > 0" class="shop-putaway__group shop-putaway__group--none">
        <h5 class="shop-putaway__group-head">{{ strings.notPutAway }}</h5>
        <div class="shop-putaway__chips">
          <NcActions
            v-for="item in unplaced"
            :key="item.id"
            class="shop-putaway__chip"
            :data-unplaced="item.id"
            :menu-name="item.name"
            :aria-label="placeLabel(item)"
            force-name
          >
            <template #icon><PlusIcon :size="18" /></template>
            <NcActionCaption :name="strings.putIn" />
            <NcActionButton
              v-for="option in freeInventories(item)"
              :key="option.listId"
              close-after-click
              :data-place="option.listId"
              @click="addStorage(item, option.listId)"
            >
              {{ option.label }}
            </NcActionButton>
          </NcActions>
        </div>
      </div>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import CupboardIcon from '@icons/Cupboard.vue'
import ChevronDownIcon from '@icons/ChevronDown.vue'
import ArrowRightIcon from '@icons/ArrowRight.vue'
import CallSplitIcon from '@icons/CallSplit.vue'
import CloseIcon from '@icons/Close.vue'
import PlusIcon from '@icons/Plus.vue'
import { useChecklists } from '@/composables/useChecklist'
import { amountLeft, type PutAwayDraft } from './putAway'
import type { ChecklistItem, PutAwayStorage } from '@/api/types'

const props = defineProps<{
  houseId: number
  /** The items ticked on the trip. */
  items: ChecklistItem[]
}>()

const draft = defineModel<PutAwayDraft>({ required: true })

const { lists: inventories, load: loadInventories } = useChecklists(props.houseId, 'inventory')
onMounted(() => void loadInventories())

// Items mostly start where they usually go, so the section opens only for
// those who want it open, remembered per house.
const openStorageKey = `pantry:putaway-open:${props.houseId}`
const open = ref(loadOpen())

function loadOpen(): boolean {
  try {
    return window.localStorage.getItem(openStorageKey) === 'true'
  } catch {
    return false
  }
}

watch(open, (value) => {
  try {
    window.localStorage.setItem(openStorageKey, String(value))
  } catch {
    // Storage can be unavailable (private mode, blocked site data).
  }
})

interface InventoryOption {
  listId: number
  label: string
}

/** One item's share in one inventory. */
interface Row {
  item: ChecklistItem
  storage: PutAwayStorage
  index: number
}

interface Group {
  listId: number
  name: string
  rows: Row[]
}

function storagesOf(item: ChecklistItem): PutAwayStorage[] {
  return draft.value[item.id] ?? []
}

function setStorages(item: ChecklistItem, storages: PutAwayStorage[]) {
  draft.value = { ...draft.value, [item.id]: storages }
}

function inventoryName(listId: number): string {
  return inventories.value.find((l) => l.id === listId)?.name ?? strings.unknownInventory
}

/** Items grouped by the inventory they go to, in the inventories' order. */
const groups = computed<Group[]>(() => {
  const byList = new Map<number, Row[]>()
  for (const item of props.items) {
    storagesOf(item).forEach((storage, index) => {
      const rows = byList.get(storage.listId) ?? []
      rows.push({ item, storage, index })
      byList.set(storage.listId, rows)
    })
  }
  const order = inventories.value.map((l) => l.id)
  return [...byList.keys()]
    .sort((a, b) => rank(order, a) - rank(order, b))
    .map((listId) => ({ listId, name: inventoryName(listId), rows: byList.get(listId)! }))
})

function rank(order: number[], listId: number): number {
  const i = order.indexOf(listId)
  return i === -1 ? order.length : i
}

const unplaced = computed(() => props.items.filter((item) => storagesOf(item).length === 0))

function freeInventories(item: ChecklistItem): InventoryOption[] {
  const used = new Set(storagesOf(item).map((s) => s.listId))
  return inventories.value
    .filter((l) => !used.has(l.id))
    .map((l) => ({ listId: l.id, label: l.name }))
}

/** A new storage takes what is left to put away, or the whole purchase again. */
function addStorage(item: ChecklistItem, listId: number) {
  const storages = storagesOf(item)
  const left = amountLeft(item, storages)
  setStorages(item, [...storages, { listId, amount: left > 0 ? left : amountLeft(item, []) }])
}

function moveStorage(row: Row, listId: number) {
  setStorages(
    row.item,
    storagesOf(row.item).map((s, i) => (i === row.index ? { ...s, listId } : s)),
  )
}

function removeStorage(row: Row) {
  setStorages(
    row.item,
    storagesOf(row.item).filter((_, i) => i !== row.index),
  )
}

// "Fill" stands in for the empty amount; clicking it swaps in the input.
const editing = ref<string | null>(null)

function rowKey(row: Row): string {
  return `${row.item.id}:${row.storage.listId}`
}

function isEditing(row: Row): boolean {
  return editing.value === rowKey(row)
}

function onAmountRef(row: Row, el: unknown) {
  if (el instanceof HTMLInputElement && isEditing(row) && document.activeElement !== el) {
    void nextTick(() => el.focus())
  }
}

/** An emptied field fills the item to its target; a typed 0 drops the storage. */
function onAmount(row: Row, event: Event) {
  const raw = (event.target as HTMLInputElement).value.trim().replace(',', '.')
  const amount = raw === '' ? null : Number(raw)
  if (amount !== null && (!Number.isFinite(amount) || amount < 0)) return
  editing.value = null
  if (amount === 0) {
    removeStorage(row)
    return
  }
  setStorages(
    row.item,
    storagesOf(row.item).map((s, i) => (i === row.index ? { ...s, amount } : s)),
  )
}

function amountLabel(item: ChecklistItem, listId: number): string {
  return t('pantry', 'Amount of {item} put away in {storage}', {
    item: item.name,
    storage: inventoryName(listId),
  })
}

function itemActionsLabel(item: ChecklistItem): string {
  // TRANSLATORS: Menu button on a bought item in the trip review; the placeholder is the item name
  return t('pantry', 'Where {item} goes', { item: item.name })
}

function placeLabel(item: ChecklistItem): string {
  // TRANSLATORS: Menu button on a bought item that is not put away anywhere; the placeholder is the item name
  return t('pantry', 'Put away {item}', { item: item.name })
}

function notPutAwayCount(count: number): string {
  // TRANSLATORS: Summary in the collapsed "Put away" header, e.g. "3 not put away"
  return n('pantry', '%n not put away', '%n not put away', count)
}

const strings = {
  // TRANSLATORS: Heading of the trip review section where bought items are assigned to inventories (fridge, freezer …).
  title: t('pantry', 'Put away'),
  // TRANSLATORS: Shown instead of an amount when the item fills its inventory item up to its target
  fill: t('pantry', 'Fill'),
  fillHint: t('pantry', 'Fills the item up to its target. Click to enter an amount instead.'),
  // TRANSLATORS: Caption in a menu listing inventories to move a bought item to
  moveTo: t('pantry', 'Move to'),
  // TRANSLATORS: Caption in a menu listing inventories to put part of a bought item in as well
  splitWith: t('pantry', 'Also put some in'),
  // TRANSLATORS: Caption in a menu listing inventories to put a bought item in
  putIn: t('pantry', 'Put in'),
  remove: t('pantry', 'Remove from this storage'),
  notPutAway: t('pantry', 'Not put away'),
  unknownInventory: t('pantry', 'Unknown inventory'),
}
</script>

<style scoped lang="scss">
.shop-putaway {
  margin-top: 1.25rem;

  &__toggle {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.5rem;
    width: 100%;
    margin: 0;
    padding: 0.25rem 0;
    border: none;
    border-bottom: 1px solid var(--color-border);
    border-radius: 0;
    background: none;
    color: var(--color-main-text);
    font-weight: 600;
    text-align: start;
    cursor: pointer;

    &:hover,
    &:focus-visible {
      background: var(--color-background-hover);
    }
  }

  &__chevron {
    display: inline-flex;
    transition: transform 0.15s ease;

    &--collapsed {
      transform: rotate(-90deg);
    }
  }

  &__head-icon {
    display: inline-flex;
    color: var(--color-primary-element);
  }

  &__summary {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
    margin-inline-start: auto;
    font-weight: normal;
  }

  &__pill {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0 0.5rem;
    border-radius: var(--border-radius-pill);
    background: var(--color-background-dark);
    color: var(--color-text-maxcontrast);
    font-size: 0.85rem;
    line-height: 1.6;

    &--none {
      background: var(--color-warning-element-light, var(--color-background-dark));
    }
  }

  &__pill-count {
    color: var(--color-main-text);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }

  &__body {
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
    margin-top: 0.5rem;
  }

  &__group-head {
    margin: 0 0 0.15rem;
    font-size: 0.8rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--color-text-maxcontrast);
  }

  &__rows {
    list-style: none;
    margin: 0;
    padding: 0;
  }

  &__row {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    min-height: var(--default-clickable-area);
  }

  &__item-name {
    flex: 0 1 auto;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__bought {
    flex: 0 0 auto;
    color: var(--color-text-maxcontrast);
    font-variant-numeric: tabular-nums;
  }

  &__controls {
    display: flex;
    align-items: center;
    gap: 0.25rem;
    margin-inline-start: auto;
  }

  &__amount,
  &__fill {
    flex: 0 0 5rem;
    width: 5rem;
    margin: 0;
  }

  &__fill {
    min-height: 0;
    height: var(--default-clickable-area);
    padding: 0 0.5rem;
    border: 1px dashed var(--color-border-dark);
    border-radius: var(--border-radius-element, var(--border-radius-large));
    background: none;
    color: var(--color-text-maxcontrast);
    font-weight: normal;
    text-align: start;
    cursor: text;

    &:hover,
    &:focus-visible {
      border-color: var(--color-primary-element);
      color: var(--color-main-text);
    }
  }

  &__actions {
    flex: 0 0 auto;
  }

  &__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
  }
}
</style>
