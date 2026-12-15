<template>
  <li
    class="checklist-row"
    :class="{
      'checklist-row--done': item.done,
      'checklist-row--dragging': isDragging,
      'checklist-row--selecting': selectionMode,
      'checklist-row--selected': selectionMode && selected,
      'checklist-row--suggestion': suggestion,
      'checklist-row--clickable': rowClickable,
    }"
    :data-drag-id="item.id"
    :data-drag-group="reorderGroupKey"
    @dragover.prevent="onDragOver"
    @click="onRowClick"
  >
    <div v-if="selectionMode" class="checklist-row__select" @click.stop>
      <NcCheckboxRadioSwitch
        :model-value="selected"
        :aria-label="strings.selectItem"
        @update:model-value="$emit('toggle-select', item.id)"
      />
    </div>
    <span
      v-if="reorderEnabled && !suggestion"
      class="checklist-row__handle"
      :aria-label="strings.dragToReorder"
      draggable="true"
      @click.stop
      @dragstart="onDragStart"
      @dragend="onDragEnd"
    >
      <DragVerticalIcon :size="20" />
    </span>
    <div class="checklist-row__body">
      <div
        v-if="isChecklist && !suggestion && !selectionMode"
        class="checklist-row__check"
        @click.stop
      >
        <NcCheckboxRadioSwitch
          :model-value="item.done"
          :disabled="!canCheck"
          :aria-label="item.name"
          @update:model-value="$emit('toggle', item.id)"
        />
      </div>
      <StockStatusIcon
        v-if="stock && !suggestion && !selectionMode"
        class="checklist-row__stock-status"
        :tone="stock.tone"
        :label="stock.iconLabel"
      />
      <button
        v-if="item.imageFileId"
        type="button"
        class="checklist-row__thumb"
        :aria-label="strings.viewImage"
        @click.stop.prevent="$emit('preview', item)"
      >
        <img :src="thumbUrl" :alt="item.name" />
      </button>
      <div class="checklist-row__content">
        <span class="checklist-row__label">
          <span
            v-if="restocksText"
            class="checklist-row__restocks"
            :title="restocksText"
            :aria-label="restocksText"
            role="img"
            data-testid="restocks-marker"
          >
            <PackageVariantClosedIcon :size="16" />
          </span>
          <span class="checklist-row__name">{{ item.name }}</span>
        </span>
        <span
          v-if="systemDone"
          class="checklist-row__no-longer-needed"
          data-testid="no-longer-needed"
        >
          {{ strings.noLongerNeeded }}
        </span>
        <span v-if="restockLine" class="checklist-row__restock-line" data-testid="restock-line">
          {{ restockLine }}
        </span>
        <div class="checklist-row__meta">
          <PantryChip
            v-if="suggestion && suggestionTemplates?.length"
            class="checklist-row__archived"
            size="sm"
            :interactive="false"
            :aria-label="strings.fromTemplates(suggestionTemplates.join(', '))"
          >
            <template #icon>
              <ClipboardTextMultipleIcon :size="14" />
            </template>
            {{ suggestionTemplates.join(', ') }}
          </PantryChip>
          <PantryChip
            v-if="suggestion && item.archivedAt"
            class="checklist-row__archived"
            size="sm"
            :interactive="false"
            :aria-label="strings.archivedItem"
          >
            <template #icon>
              <ArchiveOutlineIcon :size="14" />
            </template>
            {{ strings.archived }}
          </PantryChip>
          <PantryChip
            v-if="pinned"
            class="checklist-row__pinned"
            variant="primary"
            size="sm"
            :interactive="canEditItem"
            :title="strings.pinnedTooltip"
            :aria-label="pinnedLabel"
            data-testid="pinned-quantity"
            @click.stop="canEditItem && $emit('unpin', item)"
          >
            <template #icon>
              <PinIcon :size="14" />
            </template>
            {{ pinnedText }}
            <template v-if="canEditItem" #trailing>
              <CloseIcon :size="14" />
            </template>
          </PantryChip>
          <PantryChip
            v-else-if="item.quantity && !stock && !(buyStepper && !narrow)"
            class="checklist-row__quantity"
            size="sm"
            :interactive="false"
          >
            &times; {{ item.quantity }}
          </PantryChip>
          <template v-if="stock">
            <PantryChip
              v-if="narrow && stock.amountText"
              class="checklist-row__stock-amount"
              size="sm"
              :interactive="false"
            >
              {{ stock.amountText }}
            </PantryChip>
            <PantryChip
              v-if="stock.stockStatus === 'low' || stock.stockStatus === 'out'"
              class="checklist-row__stock-chip"
              :class="`checklist-row__stock-chip--${stock.stockTone}`"
              size="sm"
              :interactive="false"
            >
              {{ stock.statusText }}
            </PantryChip>
            <PantryChip
              v-if="stock.expiryText"
              class="checklist-row__stock-chip checklist-row__expiry-chip"
              :class="`checklist-row__stock-chip--${stock.expiryTone}`"
              size="sm"
              :interactive="false"
            >
              {{ stock.expiryText }}
            </PantryChip>
            <PantryChip
              v-if="renewOffer"
              class="checklist-row__renew"
              variant="primary"
              size="sm"
              :interactive="canEditItem"
              data-testid="renew-expiry"
              @click.stop="canEditItem && $emit('renew', item)"
            >
              <template #icon>
                <CalendarRefreshIcon :size="14" />
              </template>
              {{ renewText }}
            </PantryChip>
            <PantryChip
              v-if="stock.stockStatus === 'uncounted'"
              class="checklist-row__stock-chip"
              size="sm"
              :interactive="canEditItem"
              :title="stock.uncountedHint"
              :aria-label="stock.uncountedHint"
              data-testid="uncounted-chip"
              @click.stop="canEditItem && $emit('edit', item)"
            >
              {{ stock.statusText }}
            </PantryChip>
            <template v-if="narrow && !suggestion">
              <PantryChip
                v-if="linkState === 'linked'"
                class="checklist-row__link-chip"
                :color="item.stockLink?.listColor || undefined"
                size="sm"
                :interactive="false"
                :title="linkTooltip"
                :aria-label="linkTooltip"
                data-testid="stock-link-chip"
              >
                <template #icon>
                  <LinkVariantIcon :size="14" />
                </template>
                {{ item.stockLink?.listName }}
              </PantryChip>
              <PantryChip
                v-else-if="linkState === 'pick'"
                class="checklist-row__stock-chip checklist-row__stock-chip--warning"
                size="sm"
                :interactive="false"
                data-testid="stock-link-chip"
              >
                <template #icon>
                  <AlertCircleOutlineIcon :size="14" />
                </template>
                {{ pickChipText }}
              </PantryChip>
              <PantryChip
                v-else-if="
                  linkState === 'off' && (stock.tone === 'warning' || stock.tone === 'error')
                "
                size="sm"
                :interactive="false"
                data-testid="stock-link-chip"
              >
                <template #icon>
                  <LinkOffIcon :size="14" />
                </template>
                {{ strings.notAdded }}
              </PantryChip>
            </template>
          </template>
          <PantryChip v-if="priceText" class="checklist-row__price" size="sm" :interactive="false">
            {{ priceText }}
          </PantryChip>
          <PantryChip
            v-if="item.description"
            class="checklist-row__description"
            size="sm"
            :interactive="false"
            :title="item.description"
            :aria-label="strings.hasDescription"
          >
            <template #icon>
              <TextBoxOutlineIcon :size="14" />
            </template>
          </PantryChip>
          <PantryChip
            v-if="isChecklist && item.rrule && !compact"
            class="checklist-row__recurrence"
            size="sm"
            :interactive="false"
            :title="recurrenceTooltip"
          >
            <template #icon>
              <RepeatIcon :size="14" />
            </template>
            {{ formatRrule(item.rrule) }}
          </PantryChip>
          <PantryChip
            v-if="list"
            class="checklist-row__list"
            :color="list.color || undefined"
            size="sm"
            :interactive="false"
          >
            <template #icon>
              <component :is="checklistIconComponent(list.icon)" :size="14" />
            </template>
            {{ list.name }}
          </PantryChip>
          <PantryChip
            v-if="category && !hideCategory"
            class="checklist-row__category"
            :color="category.color || undefined"
            size="sm"
            :interactive="false"
          >
            <template #icon>
              <component :is="categoryIconComponent(category.icon)" :size="14" />
            </template>
            {{ category.name }}
          </PantryChip>
          <PantryChip
            v-if="singleStore"
            class="checklist-row__store"
            :color="singleStore.color || undefined"
            size="sm"
            :aria-label="storeLabel(singleStore.name)"
            @click="onStoreChip"
          >
            <template #icon>
              <component :is="storeIconComponent(singleStore.icon)" :size="14" />
            </template>
            {{ singleStore.name }}
          </PantryChip>
          <PantryChip
            v-else-if="!hideStore && stores.length > 1"
            class="checklist-row__store"
            size="sm"
            :aria-label="storesLabel(stores.length)"
            @click="onStoreChip"
          >
            <template #icon>
              <component :is="entityIcon.store" :size="14" />
            </template>
            {{ storesCount(stores.length) }}
          </PantryChip>
          <PantryChip
            v-for="label in labels"
            :key="'label-' + label.id"
            :color="label.color || undefined"
            size="sm"
            :interactive="false"
          >
            <template #icon>
              <component :is="labelIconComponent(label.icon)" :size="14" />
            </template>
            {{ label.name }}
          </PantryChip>
        </div>
        <StockGauge
          v-if="stock && stock.gauge !== null && !suggestion"
          :fill="stock.gauge"
          :tick="stock.tick"
          :tone="stock.tone"
          :segments="item.stockMode === 'level'"
        />
      </div>
    </div>
    <StockLinkButton
      v-if="
        stock && !narrow && !selectionMode && !suggestion && !compact && !trashMode && !archiveMode
      "
      :item="item"
      :house-id="houseId"
      :disabled="!canEditItem"
      @link="$emit('link', item, $event)"
      @unlink="$emit('unlink', item)"
      @auto-link="$emit('auto-link', item, $event)"
    />
    <StockControl
      v-if="stock && !selectionMode && !suggestion && !compact && !trashMode && !archiveMode"
      :item="item"
      :narrow="narrow"
      :disabled="!canEditItem"
      @update="$emit('stock', item, $event)"
    />
    <AmountStepper
      v-if="buyStepper"
      :amount="narrow ? null : item.quantity"
      :bare="narrow"
      :can-decrease="canStepDown(item.quantity ?? '')"
      :decrease-label="strings.buyLess"
      :increase-label="strings.buyMore"
      @step="stepBuy"
    />
    <div v-if="showAddedBy && !selectionMode && !suggestion" class="checklist-row__added-by">
      <NcAvatar
        v-if="item.addedBy"
        :user="item.addedBy"
        :size="24"
        :show-user-status="false"
        :tooltip-message="addedByTooltip"
      />
    </div>
    <div
      v-if="!selectionMode && !suggestion && !compact"
      class="checklist-row__actions"
      @click.stop
    >
      <NcButton
        v-if="rowClickAction !== 'view'"
        variant="tertiary"
        :aria-label="strings.viewItem"
        @click="$emit('view', item)"
      >
        <template #icon>
          <EyeIcon :size="18" />
        </template>
      </NcButton>
      <NcButton
        v-if="canEditItem && rowClickAction !== 'edit'"
        variant="tertiary"
        :aria-label="strings.editItem"
        @click="$emit('edit', item)"
      >
        <template #icon>
          <PencilIcon :size="18" />
        </template>
      </NcButton>
      <NcActions :aria-label="strings.itemActions">
        <NcActionButton v-if="canMoveItem" close-after-click @click="$emit('move', item)">
          <template #icon>
            <ArrowRightIcon :size="20" />
          </template>
          {{ strings.moveItem }}
        </NcActionButton>
        <NcActionButton v-if="canCopyItem" close-after-click @click="$emit('copy', item)">
          <template #icon>
            <ContentCopyIcon :size="20" />
          </template>
          {{ strings.copyItem }}
        </NcActionButton>
        <NcActionButton
          v-if="tasksRelinkable"
          close-after-click
          @click="$emit('sync-to-tasks', item)"
        >
          <template #icon>
            <CalendarSyncOutlineIcon :size="20" />
          </template>
          {{ strings.syncToTasks }}
        </NcActionButton>
        <NcActionButton
          v-if="trashMode && canDeleteItem"
          close-after-click
          @click="$emit('restore', item.id)"
        >
          <template #icon>
            <DeleteRestoreIcon :size="20" />
          </template>
          {{ strings.restoreItem }}
        </NcActionButton>
        <NcActionButton
          v-if="!trashMode && !archiveMode && canEditItem"
          close-after-click
          @click="$emit('archive', item.id)"
        >
          <template #icon>
            <ArchiveArrowDownOutlineIcon :size="20" />
          </template>
          {{ strings.archiveItem }}
        </NcActionButton>
        <NcActionButton
          v-if="archiveMode && canEditItem"
          close-after-click
          @click="$emit('unarchive', item.id)"
        >
          <template #icon>
            <ArchiveArrowUpOutlineIcon :size="20" />
          </template>
          {{ strings.unarchiveItem }}
        </NcActionButton>
        <NcActionButton v-if="canDeleteItem" close-after-click @click="$emit('remove', item.id)">
          <template #icon>
            <DeleteIcon :size="20" />
          </template>
          {{ trashMode || archiveMode ? strings.deletePermanently : strings.removeItem }}
        </NcActionButton>
      </NcActions>
    </div>
    <div v-if="sessionRemovable" class="checklist-row__session-remove" @click.stop>
      <NcButton
        variant="tertiary"
        :aria-label="strings.removeFromTrip"
        :title="strings.removeFromTrip"
        @click="$emit('session-remove', item.id)"
      >
        <template #icon>
          <CloseIcon :size="18" />
        </template>
      </NcButton>
    </div>
    <div v-if="sessionRestorable" class="checklist-row__session-remove" @click.stop>
      <NcButton
        variant="tertiary"
        :aria-label="strings.restoreToTrip"
        :title="strings.restoreToTrip"
        @click="$emit('session-restore', item.id)"
      >
        <template #icon>
          <DeleteRestoreIcon :size="18" />
        </template>
      </NcButton>
    </div>
    <!-- Mounted only while open: every row would otherwise carry its own dialog. -->
    <StorePickDialog
      v-if="showStorePick"
      :open="showStorePick"
      :name="item.name"
      :stores="stores"
      @update:open="showStorePick = $event"
      @pick="$emit('view-store', $event)"
    />
  </li>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import DragVerticalIcon from '@icons/DragVertical.vue'
import RepeatIcon from '@icons/Repeat.vue'
import TextBoxOutlineIcon from '@icons/TextBoxOutline.vue'
import PencilIcon from '@icons/Pencil.vue'
import EyeIcon from '@icons/Eye.vue'
import CloseIcon from '@icons/Close.vue'
import DeleteIcon from '@icons/Delete.vue'
import DeleteRestoreIcon from '@icons/DeleteRestore.vue'
import ArchiveArrowDownOutlineIcon from '@icons/ArchiveArrowDownOutline.vue'
import ArchiveArrowUpOutlineIcon from '@icons/ArchiveArrowUpOutline.vue'
import ArchiveOutlineIcon from '@icons/ArchiveOutline.vue'
import ClipboardTextMultipleIcon from '@icons/ClipboardTextMultiple.vue'
import ArrowRightIcon from '@icons/ArrowRight.vue'
import ContentCopyIcon from '@icons/ContentCopy.vue'
import PackageVariantClosedIcon from '@icons/PackageVariantClosed.vue'
import PinIcon from '@icons/Pin.vue'
import CalendarRefreshIcon from '@icons/CalendarRefresh.vue'
import CalendarSyncOutlineIcon from '@icons/CalendarSyncOutline.vue'
import LinkVariantIcon from '@icons/LinkVariant.vue'
import LinkOffIcon from '@icons/LinkOff.vue'
import AlertCircleOutlineIcon from '@icons/AlertCircleOutline.vue'
import StockLinkButton from '@/components/StockLink/StockLinkButton.vue'
import {
  restockedText,
  restocksTooltip,
  stockLinkState,
  stockLinkTooltip,
} from '@/components/StockLink/stockLink'
import { categoryIconComponent } from '@/components/CategoryPicker'
import { storeIconComponent } from '@/components/StoreMultiPicker/storeIcons'
import { checklistIconComponent } from '@/components/ChecklistIconPicker/checklistIcons'
import PantryChip from '@/components/PantryChip'
import StorePickDialog from '@/components/StoreManager/StorePickDialog.vue'
import { entityIcon } from '@/utils/entityIcons'
import { itemImagePreviewUrl } from '@/api/images'
import { formatRrule, formatNextRecurrence } from '@/utils/rrule'
import { formatPrice, resolveItemPrice } from '@/utils/price'
import { useHouseMembers } from '@/composables/useHouseMembers'
import { useCurrentHouse } from '@/composables/useCurrentHouse'
import { labelIconComponent } from '@/components/LabelPicker/labelIcons'
import type {
  ChecklistItem,
  Category,
  Checklist,
  Store,
  Label,
  StockLevel,
  StockLinkRow,
} from '@/api/types'
import type { RowClickAction } from '@/api/prefs'
import { useListKind } from '@/composables/useListKind'
import { useNarrow } from '@/composables/useNarrow'
import StockControl from '@/components/InventoryStock/StockControl.vue'
import { AmountStepper } from '@/components/AmountStepper'
import { canStepDown, stepQuantity } from '@/utils/quantity'
import StockGauge from '@/components/InventoryStock/StockGauge.vue'
import StockStatusIcon from '@/components/InventoryStock/StockStatusIcon.vue'
import {
  expiryChipText,
  stockStatusText,
  uncountedHint,
  uncountedReason,
} from '@/components/InventoryStock/stockStrings'
import { formatShortDate } from '@/utils/datetime'
import {
  DEFAULT_EXPIRY_LEAD_DAYS,
  evaluateStock,
  expiryInput,
  expiryStatus,
  firstNumber,
  formatNumber,
  fullAmount,
  gaugeFill,
  gaugeTick,
  itemTone,
  stockInput,
  stockTone,
  todayEpoch,
} from '@/utils/stock'

const { can } = useCurrentHouse()

const props = withDefaults(
  defineProps<{
    item: ChecklistItem
    category: Category | null
    /** Hide the category chip (used when category headers already group rows). */
    hideCategory?: boolean
    /** Hide the store chips (used when store headers already group rows). */
    hideStore?: boolean
    /**
     * The store context the price chip resolves against: the store's own price,
     * falling back to the store-less price. Undefined/null (flat and category
     * views) shows the store-less price only.
     */
    priceStoreId?: number | null
    /** Stores attached to this item, resolved to entities by the parent. */
    stores?: Store[]
    /** Labels attached to this item, resolved to entities by the parent. */
    labels?: Label[]
    list?: Checklist | null
    houseId: number
    reorderEnabled?: boolean
    /**
     * Identifies the reorder group this rendered row belongs to, when the same
     * item can appear in several groups (store sort duplicates a multi-store
     * item under each store). Emitted with drag-start / reorder-over and set as
     * `data-drag-group` so a drag can be constrained to its own group. Undefined
     * for flat custom sort and category sort (an item has one category).
     */
    reorderGroupKey?: string
    trashMode?: boolean
    archiveMode?: boolean
    /**
     * What a click on the row body does: 'done' marks the item done (the whole
     * row becomes the checkbox hit target), 'view' / 'edit' open the item,
     * 'none' does nothing. Whichever action is chosen is dropped from the
     * right-side icon buttons, since the row itself already performs it.
     */
    rowClickAction?: RowClickAction
    showAddedBy?: boolean
    /**
     * Whether the parent list accepts writes for the current user. False for a
     * view-only shared list, which bounds every item action to read-only. When
     * true (the default), the granular role capabilities apply as usual.
     */
    listWritable?: boolean
    /** Multi-select mode: shows a selection checkbox and taps toggle selection. */
    selectionMode?: boolean
    /** Whether this row is currently selected (only meaningful in selection mode). */
    selected?: boolean
    /**
     * Renders the row as a checkbox-less reuse suggestion: no checkbox, drag
     * handle, added-by avatar or actions — just the name and meta chips, with the
     * whole row a single tap target that emits `select`.
     */
    suggestion?: boolean
    /** On a suggestion from the list's templates: the names of those templates. */
    suggestionTemplates?: string[]
    /** Inventory items: the date a raise by hand offers to renew the expiry date to. */
    renewOffer?: number | null
    /**
     * Hides the per-row actions (view / edit / move / archive / delete). Used
     * where those operations do not belong, e.g. the shopping view, while
     * keeping the check control, image, and meta chips.
     */
    compact?: boolean
    /**
     * Shows a single "remove from this trip" button that emits `session-remove`.
     * Used in shopping mode to drop an item from the current session only,
     * without deleting the checklist item. Independent of `compact`.
     */
    sessionRemovable?: boolean
    /**
     * Shows a single "restore to this trip" button that emits `session-restore`.
     * The counterpart to `sessionRemovable`, used in the shopping view's Removed
     * section to bring a skipped item back onto the current trip.
     */
    sessionRestorable?: boolean
    /**
     * Shows a stepper on an unchecked row whose quantity holds a number, emitting
     * `quantity` with the stepped amount. Used in shopping mode to record buying
     * more or less than was asked for before checking the item off.
     */
    quantityStepper?: boolean
    /**
     * The current account took this item out of their Tasks by deleting its
     * task; offers "Sync to Tasks", which emits `sync-to-tasks`.
     */
    tasksRelinkable?: boolean
  }>(),
  {
    hideCategory: false,
    hideStore: false,
    stores: () => [],
    labels: () => [],
    list: null,
    reorderEnabled: false,
    trashMode: false,
    archiveMode: false,
    rowClickAction: 'none',
    showAddedBy: false,
    listWritable: true,
    selectionMode: false,
    selected: false,
    suggestion: false,
    suggestionTemplates: undefined,
    compact: false,
    sessionRemovable: false,
    sessionRestorable: false,
    quantityStepper: false,
    tasksRelinkable: false,
  },
)

// Write affordances require both the list to be writable (a view-only shared
// list disables all of them) and the specific role capability.
const { kind, isChecklist } = useListKind()
const narrow = useNarrow()

/** What the row shows about an inventory item's stock; null on other kinds. */
const stock = computed(() => {
  if (kind.value !== 'inventory') return null
  const input = stockInput(props.item)
  const result = props.item.stockStatus
    ? { stockStatus: props.item.stockStatus, shortfall: props.item.shortfall ?? null }
    : evaluateStock(input)
  const today = todayEpoch()
  const expiry =
    props.item.expiryStatus ??
    expiryStatus(expiryInput(props.item), DEFAULT_EXPIRY_LEAD_DAYS, today)
  // While expiry asks for the row, it asks for the full replacement, so the
  // stock chip no longer names an amount.
  const expiryAsks = expiry === 'expiring' || expiry === 'expired'
  const missing = uncountedReason(input.target)
  const statusText = stockStatusText(
    result.stockStatus,
    expiryAsks ? null : result.shortfall,
    missing,
  )
  const expiryText = expiryChipText(
    expiry,
    props.item.expiresAt ?? null,
    today,
    expiryAsks ? fullAmount(input) : null,
  )
  const onHand = (input.quantity ?? '').trim() === '' ? 0 : firstNumber(input.quantity)
  const target = (input.target ?? '').trim()
  const amountText =
    input.stockMode !== 'level' && onHand !== null && firstNumber(target) !== null
      ? // TRANSLATORS: Amount chip on an inventory item, on hand over target, e.g. "4 / 12 eggs".
        t('pantry', '{onHand} / {target}', { onHand: formatNumber(onHand), target })
      : null
  const chips = [result.stockStatus === 'ok' ? null : statusText, expiryText].filter(Boolean)
  return {
    ...result,
    tone: itemTone(result.stockStatus, expiry),
    stockTone: stockTone(result.stockStatus),
    expiryTone: expiry === 'expired' ? 'error' : expiry === 'expiring' ? 'warning' : 'muted',
    statusText,
    uncountedHint: result.stockStatus === 'uncounted' ? uncountedHint(missing) : undefined,
    expiryText,
    iconLabel: chips.length > 0 ? chips.join(', ') : statusText,
    amountText,
    gauge: gaugeFill({ ...input, ...result }),
    tick: gaugeTick(input),
  }
})

const linkState = computed(() => (stock.value ? stockLinkState(props.item) : null))
const linkTooltip = computed(() => stockLinkTooltip(props.item))
const pickChipText = computed(() =>
  n(
    'pantry',
    'Not linked · %n match, pick one',
    'Not linked · %n matches, pick one',
    props.item.linkCandidates?.length ?? 0,
  ),
)
const restocksText = computed(() =>
  isChecklist.value && props.item.restocks?.length ? restocksTooltip(props.item.restocks) : null,
)
/** A quantity a member set on a row that restocks inventory items, which stock leaves alone. */
const pinned = computed(
  () =>
    isChecklist.value &&
    !props.item.done &&
    !!props.item.quantityPinned &&
    !!props.item.restocks?.length,
)
const pinnedText = computed(() =>
  props.item.quantity
    ? // TRANSLATORS: Chip on a checklist item whose quantity a member set by hand, e.g. "× 2 dozen · set by hand".
      t(
        'pantry',
        '× {quantity} · set by hand',
        { quantity: props.item.quantity },
        { escape: false },
      )
    : // TRANSLATORS: Chip on a checklist item whose quantity a member cleared by hand, so stock leaves it empty.
      t('pantry', 'Set by hand'),
)
const pinnedLabel = computed(() =>
  canEditItem.value ? `${pinnedText.value}. ${strings.pinnedTooltip}` : pinnedText.value,
)
const renewText = computed(() =>
  props.renewOffer
    ? // TRANSLATORS: Chip offering to move an inventory item's expiry date to that of stock just added, e.g. "Renew expiry → Oct 30".
      t(
        'pantry',
        'Renew expiry → {date}',
        { date: formatShortDate(props.renewOffer) },
        { escape: false },
      )
    : '',
)
/** What the member's tick put back into stock, which unchecking takes back out. */
const restockLine = computed(() => {
  if (!isChecklist.value || !props.item.done || !props.item.restock?.length) return null
  const restock = restockedText(props.item.restock)
  return restock !== null
    ? // TRANSLATORS: Line under a checked-off item that restocked inventory items. {restock} is e.g. "Restocked Eggs (Kitchen) +8".
      t('pantry', '{restock} · uncheck to undo', { restock }, { escape: false })
    : null
})
/** Ticked off because nothing it restocks needs it any more, rather than by a member. */
const systemDone = computed(
  () => isChecklist.value && props.item.done && !props.item.doneBy && !!props.item.restocks?.length,
)

const canCheck = computed(() => isChecklist.value && props.listWritable && can.value.canCheckItems)
// Items that are never checked off open instead of toggling.
const clickAction = computed<RowClickAction>(() =>
  !isChecklist.value && props.rowClickAction === 'done' ? 'view' : props.rowClickAction,
)
const canEditItem = computed(() => props.listWritable && can.value.canEditLists)
const canMoveItem = computed(() => props.listWritable && can.value.canMoveItems)
const canCopyItem = computed(() => props.listWritable && can.value.canCopyItems)
const canDeleteItem = computed(() => props.listWritable && can.value.canDeleteItems)

const buyStepper = computed(
  () =>
    props.quantityStepper &&
    isChecklist.value &&
    !props.item.done &&
    canEditItem.value &&
    firstNumber(props.item.quantity ?? '') !== null,
)

function stepBuy(direction: number) {
  emit('quantity', props.item, stepQuantity(props.item.quantity ?? '', direction))
}

const emit = defineEmits<{
  toggle: [id: number]
  view: [item: ChecklistItem]
  'view-store': [store: Store]
  edit: [item: ChecklistItem]
  move: [item: ChecklistItem]
  copy: [item: ChecklistItem]
  remove: [id: number]
  'session-remove': [id: number]
  'session-restore': [id: number]
  restore: [id: number]
  archive: [id: number]
  unarchive: [id: number]
  preview: [item: ChecklistItem]
  select: [item: ChecklistItem]
  'toggle-select': [id: number]
  stock: [item: ChecklistItem, patch: { quantity: string } | { stockLevel: StockLevel }]
  quantity: [item: ChecklistItem, quantity: string]
  link: [item: ChecklistItem, row: StockLinkRow]
  unlink: [item: ChecklistItem]
  'auto-link': [item: ChecklistItem, on: boolean]
  unpin: [item: ChecklistItem]
  renew: [item: ChecklistItem]
  'sync-to-tasks': [item: ChecklistItem]
  'drag-start': [itemId: number, groupKey?: string]
  'reorder-over': [itemId: number, event: MouseEvent, groupKey?: string]
}>()

const isDragging = ref(false)

// A tap on the row body drives the configured action. The checkbox, actions,
// image thumb, drag handle and store chips stop propagation so they keep their
// own behavior.
function onRowClick() {
  if (props.suggestion) {
    emit('select', props.item)
    return
  }
  if (props.selectionMode) {
    emit('toggle-select', props.item.id)
    return
  }
  if (props.compact) return
  if (clickAction.value === 'view') {
    emit('view', props.item)
  } else if (clickAction.value === 'edit' && canEditItem.value) {
    emit('edit', props.item)
  } else if (clickAction.value === 'done' && canCheck.value) {
    emit('toggle', props.item.id)
  }
}

// The row body is a click target whenever its action does something: opening
// the item (view / edit) or toggling done. 'none' leaves the body inert.
const rowClickable = computed(
  () =>
    !props.suggestion &&
    !props.selectionMode &&
    !props.compact &&
    (clickAction.value === 'view' ||
      (clickAction.value === 'edit' && canEditItem.value) ||
      (clickAction.value === 'done' && canCheck.value)),
)

const singleStore = computed<Store | null>(() =>
  !props.hideStore && props.stores.length === 1 ? props.stores[0]! : null,
)

const showStorePick = ref(false)

// Keep the store chip's click from bubbling to the row's own click handler.
function onStoreChip(e: MouseEvent) {
  e.stopPropagation()
  if (singleStore.value) {
    emit('view-store', singleStore.value)
  } else {
    showStorePick.value = true
  }
}

function onDragStart(e: DragEvent) {
  if (!props.reorderEnabled || !e.dataTransfer) return
  isDragging.value = true
  e.dataTransfer.effectAllowed = 'move'
  e.dataTransfer.setData('application/x-pantry-checklist-item', String(props.item.id))
  emit('drag-start', props.item.id, props.reorderGroupKey)
}

function onDragEnd() {
  isDragging.value = false
}

function onDragOver(e: DragEvent) {
  if (!props.reorderEnabled) return
  if (!e.dataTransfer?.types.includes('application/x-pantry-checklist-item')) return
  emit('reorder-over', props.item.id, e, props.reorderGroupKey)
}

const thumbUrl = computed(() =>
  props.item.imageFileId
    ? itemImagePreviewUrl(props.houseId, props.item.imageFileId!, props.item.imageUploadedBy!, 64)
    : '',
)

const { displayNameByUid } = useHouseMembers(props.houseId)
const addedByTooltip = computed(() => {
  const uid = props.item.addedBy
  if (!uid) return ''
  const name = displayNameByUid.value[uid] ?? uid
  return t('pantry', 'Added by {user}', { user: name })
})

// On store-grouped rows, `priceStoreId` is the group's store so the chip shows
// that store's price (store-less fallback). Undefined/null on flat and category
// views resolves the store-less price only.
const priceText = computed(() => {
  const price = resolveItemPrice(props.item.prices, props.priceStoreId ?? null)
  return price ? formatPrice(price) : null
})

const recurrenceTooltip = computed(() => {
  const next = formatNextRecurrence(
    props.item.nextDueAt,
    props.item.repeatFromCompletion,
    props.item.done,
  )
  return next ? t('pantry', 'Next: {next}', { next }) : formatRrule(props.item.rrule!)
})

const strings = {
  dragToReorder: t('pantry', 'Drag to reorder'),
  hasDescription: t('pantry', 'Has a description'),
  // TRANSLATORS: Adjective. Chip marking a reuse suggestion that is currently archived.
  archived: t('pantry', 'Archived'),
  // TRANSLATORS: Accessible label for the chip marking an archived reuse suggestion.
  archivedItem: t('pantry', 'Archived item'),
  fromTemplates: (names: string) =>
    // TRANSLATORS: Accessible label for the chip on a suggestion that comes from templates. {templates} is a comma-separated list of template names.
    t('pantry', 'From templates: {templates}', { templates: names }),
  selectItem: t('pantry', 'Select item'),
  viewImage: t('pantry', 'View image'),
  viewItem: t('pantry', 'View item'),
  itemActions: t('pantry', 'Item actions'),
  editItem: t('pantry', 'Edit item'),
  moveItem: t('pantry', 'Move to list'),
  copyItem: t('pantry', 'Copy to list'),
  // TRANSLATORS: Item menu entry that puts an item back into the account's Nextcloud Tasks after its task was deleted there.
  syncToTasks: t('pantry', 'Sync to Tasks'),
  removeItem: t('pantry', 'Remove item'),
  // TRANSLATORS: Button that removes an item from the current shopping trip
  // only; it stays on the list and is not marked done.
  removeFromTrip: t('pantry', 'Remove from this trip'),
  // TRANSLATORS: Button that brings a previously removed item back onto the
  // current shopping trip.
  restoreToTrip: t('pantry', 'Restore to this trip'),
  deletePermanently: t('pantry', 'Delete permanently'),
  restoreItem: t('pantry', 'Restore'),
  // TRANSLATORS: Verb. Menu action that moves this item to the archive.
  archiveItem: t('pantry', 'Archive item'),
  unarchiveItem: t('pantry', 'Unarchive'),
  // TRANSLATORS: Chip on an inventory item that needs restock but is never added to a shopping list (unlinked, auto-link off).
  notAdded: t('pantry', 'Not added to a shopping list'),
  pinnedTooltip: t('pantry', 'Set by hand. Tap to let stock set it.'),
  // TRANSLATORS: Line under a checklist item that was ticked off because the inventory items it restocks are back in stock.
  noLongerNeeded: t('pantry', 'No longer needed'),
  buyLess: t('pantry', 'Decrease the amount bought'),
  buyMore: t('pantry', 'Increase the amount bought'),
}

function storeLabel(name: string): string {
  // TRANSLATORS: Accessible label for a store chip that opens the store details. The placeholder is the store name.
  return t('pantry', 'View store {name}', { name })
}

function storesCount(count: number): string {
  // TRANSLATORS: Chip on an item sold at several stores, e.g. "3 stores".
  return n('pantry', '%n store', '%n stores', count)
}

function storesLabel(count: number): string {
  // TRANSLATORS: Accessible label for the chip that lists the stores an item is sold at, e.g. "View 3 stores".
  return n('pantry', 'View %n store', 'View %n stores', count)
}
</script>

<style scoped lang="scss">
.checklist-row {
  // A flex row of optional leading controls (selection checkbox, drag handle),
  // the item body (checkbox + name-over-chips content), and trailing controls
  // (added-by avatar, actions). The body stacks the meta chips under the name,
  // to the right of the checkbox.
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius, 8px);
  background: var(--color-main-background);

  &--selecting {
    cursor: pointer;
  }

  &--selected {
    background: var(--color-primary-element-light);
    border-color: var(--color-primary-element);
  }

  // Row body opens the item (view / edit) or toggles done on click. A global
  // `div` cursor rule outranks the inherited pointer on every wrapper div, so
  // restate it on the body and its container divs. The thumb, description chip,
  // handle and actions keep their own cursors via their higher-specificity
  // rules.
  &--clickable {
    cursor: pointer;

    .checklist-row__body,
    .checklist-row__check,
    .checklist-row__content,
    .checklist-row__label,
    .checklist-row__meta {
      cursor: pointer;
    }

    &:hover {
      background: var(--color-background-hover);
    }
  }

  // Reuse suggestion: no checkbox/handle/actions — just the name and its meta
  // chips. Transparent so it blends into the surrounding suggestions panel.
  &--suggestion {
    background: transparent;
    border-color: transparent;
    cursor: pointer;

    // The whole row is a single tap target — force every descendant (name, meta
    // chips, icons) to follow the pointer instead of their own cursors.
    :deep(*) {
      cursor: pointer;
    }

    // The panel itself sits on --color-background-hover, so hover uses the
    // darker shade to stay visible against it.
    &:hover,
    &:focus-visible {
      background: var(--color-background-dark);
    }

    // A suggestion is offered for reuse regardless of its done state, so it
    // should read at full strength — the done dimming/strikethrough would only
    // mute it (and its archived marker) for no useful signal here.
    &.checklist-row--done {
      opacity: 1;

      .checklist-row__name {
        text-decoration: none;
      }
    }
  }

  @media (max-width: 600px) {
    gap: 0.5rem;
  }

  &--done {
    opacity: 0.6;

    .checklist-row__name {
      text-decoration: line-through;
    }
  }

  &--dragging {
    opacity: 0.35;
  }

  &__handle {
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--color-text-maxcontrast);
    cursor: grab;
    flex-shrink: 0;

    &:active {
      cursor: grabbing;
    }

    // The icon component renders its own span/svg which reset the cursor.
    :deep(*) {
      cursor: inherit;
      pointer-events: none;
    }
  }

  &__body {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex: 1;
    min-width: 0;
  }

  &__check {
    display: flex;
    align-items: center;
    flex-shrink: 0;
  }

  &__content {
    display: flex;
    flex-direction: column;
    gap: 0.05rem;
    min-width: 0;
    flex: 1;
  }

  :deep(.checkbox-content__icon) {
    margin-block: auto !important;
  }

  &__label {
    display: inline-flex;
    align-items: center;
    gap: 0.6rem;
    min-width: 0;
  }

  // Collapsed when no chips render, so the name-only body keeps its single-line
  // height instead of reserving the column gap.
  &__meta:empty {
    display: none;
  }

  // Neutral (uncolored) display chips share their fill with the row's hover
  // background, so give them an outline to stay distinct. Colored chips already
  // carry a tinted border.
  &__meta :deep(.pantry-chip:not(.pantry-chip--color)) {
    --chip-border: var(--color-border);
  }

  // The archived-suggestion marker keeps the higher-contrast outline (the same
  // one PantryChip uses at rest) so it reads clearly against the suggestion
  // panel instead of blending into the neutral meta chips.
  &__meta :deep(.pantry-chip.checklist-row__archived) {
    --chip-border: color-mix(in srgb, var(--color-border) 55%, var(--color-border-maxcontrast));
  }

  &__thumb {
    width: 40px;
    height: 40px;
    padding: 0;
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius, 6px);
    background: var(--color-background-hover);
    cursor: zoom-in;
    overflow: hidden;
    flex-shrink: 0;

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }

    &:hover,
    &:focus-visible {
      border-color: var(--color-primary-element);
    }
  }

  &__name {
    font-weight: 500;
  }

  &__no-longer-needed {
    font-size: 0.8rem;
    color: var(--color-text-maxcontrast);
  }

  &__restock-line {
    font-size: 0.8rem;
    color: var(--color-success-text, var(--color-success));
  }

  &__meta {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
    color: var(--color-text-maxcontrast);
    font-size: 0.85rem;
  }

  &__actions {
    display: flex;
    align-items: center;
    gap: 0.25rem;
    flex-shrink: 0;
  }

  &__session-remove {
    display: flex;
    align-items: center;
    flex-shrink: 0;
  }

  &__added-by {
    display: flex;
    align-items: center;
    flex-shrink: 0;
  }

  &__select {
    display: flex;
    align-items: center;
    flex-shrink: 0;
  }

  &__description {
    cursor: help;
  }

  &__stock-amount {
    font-variant-numeric: tabular-nums;
  }

  &__restocks {
    display: inline-flex;
    align-items: center;
    color: var(--color-primary-element);
    flex-shrink: 0;
    cursor: help;
  }

  // Saturated status colours, so the chip reads like the status icon beside it.
  &__meta :deep(.pantry-chip.checklist-row__stock-chip--warning) {
    --chip-border: var(--color-element-warning, var(--color-warning));
    color: var(--color-element-warning, var(--color-warning));
  }

  &__meta :deep(.pantry-chip.checklist-row__stock-chip--error) {
    --chip-border: var(--color-element-error, var(--color-error));
    color: var(--color-element-error, var(--color-error));
  }
}
</style>
