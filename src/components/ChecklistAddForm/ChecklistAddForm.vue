<template>
  <FieldCard :label="formLabel" class="checklist-add-card">
    <form class="checklist-add" autocomplete="off" @submit.prevent="submitAdd">
      <div class="checklist-add__primary" :class="{ 'checklist-add__primary--multiple': multiple }">
        <div class="checklist-add__name-wrapper">
          <AutoResizeTextarea
            v-if="multiple"
            v-model="name"
            class="checklist-add__name-textarea"
            :rows="3"
            :label="strings.nameLabel"
            :placeholder="strings.namePlaceholder"
            autocomplete="off"
          />
          <NcTextField
            v-else
            v-model="name"
            class="checklist-add__name"
            :label="strings.nameLabel"
            :placeholder="strings.namePlaceholder"
            autocomplete="off"
          />
          <div
            v-if="showNameChips"
            class="checklist-add__name-chips"
            role="group"
            :aria-label="strings.nameSuggestions"
          >
            <span class="checklist-add__name-chips-label">{{ strings.nameSuggestions }}</span>
            <PantryChip
              v-for="candidate in nameCandidates"
              :key="candidate"
              :variant="candidate === name.trim() ? 'secondary' : 'tertiary'"
              :aria-pressed="candidate === name.trim()"
              @click="name = candidate"
            >
              {{ candidate }}
            </PantryChip>
          </div>
          <div v-if="multiple" class="checklist-add__hint">
            {{ strings.multipleHint }}
          </div>
        </div>
        <NcSelect
          v-if="requireListSelector"
          class="checklist-add__list-select"
          :model-value="selectedListOption"
          :options="listOptions"
          :clearable="false"
          :placeholder="strings.list"
          input-label=""
          @update:model-value="onListSelected"
        >
          <template #option="opt">
            <span class="checklist-add__list-option">
              <span class="checklist-add__list-option-icon" :style="listIconStyle(opt.list)">
                <component :is="checklistIconComponent(opt.list.icon)" :size="14" />
              </span>
              {{ opt.label }}
            </span>
          </template>
          <template #selected-option="opt">
            <span class="checklist-add__list-option">
              <span class="checklist-add__list-option-icon" :style="listIconStyle(opt.list)">
                <component :is="checklistIconComponent(opt.list.icon)" :size="14" />
              </span>
              {{ opt.label }}
            </span>
          </template>
        </NcSelect>
        <NcCheckboxRadioSwitch v-model="multiple" class="checklist-add__multiple-toggle">
          {{ strings.multiple }}
        </NcCheckboxRadioSwitch>
        <NcButton type="submit" variant="primary" :disabled="!canSubmit || adding">
          <template #icon>
            <PlusIcon :size="20" />
          </template>
          {{ strings.add }}
        </NcButton>
      </div>

      <ItemGuessChips
        v-if="guessRows.length > 0"
        :rows="guessRows"
        :categories="guessCategories"
        @drop="dropGuess"
      />

      <ItemFieldChips
        v-model:category-id="categoryId"
        v-model:store-ids="storeIds"
        v-model:label-ids="labelIds"
        v-model:quantity="quantity"
        v-model:prices="prices"
        v-model:custom-field-values="customFieldValues"
        v-model:description="description"
        v-model:delete-on-done="deleteOnDone"
        v-model:rrule="rrule"
        v-model:repeat-from-completion="repeatFromCompletion"
        v-model:image="pendingImage"
        v-model:open-section="openSection"
        v-model:type-picked="userPickedType"
        v-model:stock-mode="stockMode"
        v-model:target="stockTarget"
        v-model:reorder-point="stockReorderPoint"
        v-model:expiry="expiry"
        :house-id="houseId"
        :list-id="effectiveListId"
        :hide-image="multiple"
        :default-currency="defaultCurrency"
      >
        <template #chips-after>
          <PantryChip
            v-if="!multiple"
            :variant="barcode ? 'secondary' : 'tertiary'"
            @click="barcodeDialogOpen = true"
          >
            <template #icon>
              <BarcodeScanIcon :size="14" />
            </template>
            {{ barcode ? strings.barcodeAttached : strings.barcode }}
          </PantryChip>
          <NcButton
            v-if="showDefaultsButton"
            class="checklist-add__defaults"
            variant="tertiary-no-background"
            type="button"
            :aria-label="strings.itemDefaults"
            :title="strings.itemDefaults"
            @click="$emit('open-defaults')"
          >
            <template #icon>
              <TuneVariantIcon :size="18" />
            </template>
          </NcButton>
        </template>
      </ItemFieldChips>

      <!-- Live "reuse existing item" suggestions. Mutually exclusive with an open
         meta tray (they share this vertical slot) — only shown while typing a
         single item name. -->
      <div v-if="suggestionRows.length > 0" class="checklist-add__suggestions">
        <span class="checklist-add__suggestions-header">{{ strings.suggestionsHeader }}</span>
        <ul class="checklist-add__suggestions-list">
          <ChecklistItemRow
            v-for="row in suggestionRows"
            :key="row.key"
            :item="row.item"
            :category="categoryForItem(row.item.categoryId)"
            :stores="storesForItem(row.item.storeIds)"
            :labels="labelsForItem(row.item.labelIds)"
            :house-id="houseId"
            :suggestion-templates="row.templateNames"
            suggestion
            @select="onSuggestionPicked(row)"
          />
        </ul>
      </div>

      <BarcodeLookupDialog
        v-model:open="barcodeDialogOpen"
        :house-id="houseId"
        @resolved="onBarcodeResolved"
      />
    </form>
  </FieldCard>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { extract, token_set_ratio } from 'fuzzball'
import { t } from '@nextcloud/l10n'
import { showWarning } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PlusIcon from '@icons/Plus.vue'
import BarcodeScanIcon from '@icons/BarcodeScan.vue'
import TuneVariantIcon from '@icons/TuneVariant.vue'
import { AutoResizeTextarea } from '@/components/AutoResizeTextarea'
import ItemFieldChips, { type ItemFieldSection } from '@/components/ItemFieldChips'
import ItemGuessChips from '@/components/ItemGuessChips'
import { newItemExpiry, type ExpiryDraft } from '@/components/InventoryStock/expiryDraft'
import PantryChip from '@/components/PantryChip'
import FieldCard from '@/components/FieldCard'
import BarcodeLookupDialog from '@/components/BarcodeLookupDialog'
import { ChecklistItemRow } from '@/components/ChecklistItemRow'
import { type BarcodeResult, type HouseBarcodeName } from '@/api/barcode'
import { barcodeNameCandidates } from '@/utils/barcodeName'
import { useCategories } from '@/composables/useCategories'
import { useStores } from '@/composables/useStores'
import { useLabels } from '@/composables/useLabels'
import { useCustomFields } from '@/composables/useCustomFields'
import { useSuggestArchivedItems } from '@/composables/useSuggestArchivedItems'
import { useBarcodeFill } from '@/composables/useBarcodeFill'
import { useItemGuesses } from '@/composables/useItemGuesses'
import { listApi } from '@/api/lists'
import { useListKind } from '@/composables/useListKind'
import { checklistIconComponent } from '@/components/ChecklistIconPicker/checklistIcons'
import { contrastColor } from '@/components/ChecklistIconPicker/checklistColors'
import { DEFAULT_CURRENCY } from '@/utils/currencies'
import { configSignature, rememberPatch, startValues, withRemembered } from '@/utils/itemDefaults'
import { itemNameKey } from '@/utils/string'
import { nameKey } from '@/utils/nameKey'
import type { ItemInput } from '@/api/lists'
import type { PendingImage } from '@/utils/filesImage'
import type {
  Checklist,
  ChecklistItem,
  Category,
  Store,
  Label,
  ItemPrice,
  ItemCustomFieldValue,
  ItemDefaults,
  ItemDefaultsPatch,
  ListSuggestions,
  RecurrenceKind,
  StockMode,
} from '@/api/types'

const props = withDefaults(
  defineProps<{
    houseId: number
    adding: boolean
    /**
     * The values new items on the list in focus start with. In the meta "All
     * lists" view each target list's own defaults apply instead.
     */
    itemDefaults?: ItemDefaults | null
    requireListSelector?: boolean
    availableLists?: Checklist[]
    /**
     * Active items eligible to be surfaced as live reuse suggestions. In the meta
     * "All lists" view this spans every list; the form narrows them to the
     * currently-picked target list. Empty disables suggestions (e.g. no check
     * permission).
     */
    reuseCandidates?: ChecklistItem[]
    /** The list id in single-list mode, used to scope reuse suggestions. */
    currentListId?: number | null
    /** Currency preselected for new prices (house's last-used). */
    defaultCurrency?: string
    /** Offer a shortcut to the list's item defaults at the end of the chip row. */
    showDefaultsButton?: boolean
  }>(),
  {
    itemDefaults: null,
    requireListSelector: false,
    availableLists: () => [],
    reuseCandidates: () => [],
    currentListId: null,
    defaultCurrency: DEFAULT_CURRENCY,
    showDefaultsButton: false,
  },
)

const emit = defineEmits<{
  add: [input: ItemInput, pendingImage: PendingImage | null, targetListId: number | null]
  /** Values for the target list's "remember last" defaults, from the item just added. */
  'remember-defaults': [patch: ItemDefaultsPatch, listId: number]
  'reuse-existing': [item: ChecklistItem]
  /** A suggested item from one of the target list's templates was picked. */
  'pick-template-item': [item: ChecklistItem, targetListId: number]
  'open-defaults': []
}>()

const { kind } = useListKind()
const isInventory = computed(() => kind.value === 'inventory')

const name = ref('')
const multiple = ref(false)
const description = ref('')
const quantity = ref('')
const prices = ref<ItemPrice[]>([])
const customFieldValues = ref<ItemCustomFieldValue[]>([])
const categoryId = ref<number | null>(null)
const storeIds = ref<number[]>([])
const labelIds = ref<number[]>([])
const targetListId = ref<number | null>(null)
const rrule = ref<string | null>(null)
const repeatFromCompletion = ref(false)
const deleteOnDone = ref(false)
const stockMode = ref<StockMode>('count')
const stockTarget = ref('')
const stockReorderPoint = ref('')
const expiry = ref<ExpiryDraft>({ mode: 'none', expiresAt: null, shelfLifeDays: null })
const openSection = ref<ItemFieldSection | null>(null)
const barcode = ref<string | null>(null)
const barcodeDialogOpen = ref(false)

interface ListOption {
  value: number
  label: string
  list: Checklist
}

const listOptions = computed<ListOption[]>(() =>
  props.availableLists.map((l) => ({ value: l.id, label: l.name, list: l })),
)

const selectedListOption = computed<ListOption | null>(
  () => listOptions.value.find((o) => o.value === targetListId.value) ?? null,
)

// The list the new item lands on: the picked target in meta "All lists" mode,
// otherwise the list in focus. Drives category scoping and reuse suggestions.
const effectiveListId = computed<number | null>(() =>
  props.requireListSelector ? targetListId.value : props.currentListId,
)

function onListSelected(option: ListOption | null) {
  targetListId.value = option?.value ?? null
}

function listIconStyle(list: Checklist) {
  if (!list.color) return undefined
  return { background: list.color, color: contrastColor(list.color) }
}

const pendingImage = ref<PendingImage | null>(null)
const userPickedType = ref(false)

// Loaded by the chips; read here for reuse-suggestion rows and barcode matching.
const { items: categories, categoriesForList } = useCategories(props.houseId)
const { items: stores } = useStores(props.houseId)
const { items: labels } = useLabels(props.houseId)
const { items: fieldDefs } = useCustomFields(props.houseId)

const activeDefaults = computed<ItemDefaults | null>(() =>
  props.requireListSelector
    ? (props.availableLists.find((l) => l.id === targetListId.value)?.itemDefaults ?? null)
    : props.itemDefaults,
)

/** Start a fresh item on the target list's defaults. */
function applyDefaults(defaults: ItemDefaults | null = activeDefaults.value) {
  const start = startValues(defaults, fieldDefs.value, effectiveListId.value)
  categoryId.value = start.categoryId
  storeIds.value = start.storeIds
  labelIds.value = start.labelIds
  quantity.value = start.quantity
  deleteOnDone.value = start.recurrence.kind === 'once'
  rrule.value = start.recurrence.rrule
  repeatFromCompletion.value = start.recurrence.repeatFromCompletion
  customFieldValues.value = start.customFieldValues
  stockMode.value = start.stock.stockMode
  stockTarget.value = start.stock.target
  stockReorderPoint.value = start.stock.reorderPoint
  const shelfLifeDays = start.stock.shelfLifeDays
  expiry.value = { mode: shelfLifeDays ? 'days' : 'none', expiresAt: null, shelfLifeDays }
}

// Keyed on the configured defaults rather than the defaults object: a
// remember write-back landing while the next item is being composed must not
// overwrite chips that were already changed.
watch(
  [fieldDefs, effectiveListId, () => configSignature(activeDefaults.value)],
  () => applyDefaults(),
  { immediate: true },
)

watch(multiple, (on) => {
  if (on) pendingImage.value = null
})

/** The recurrence the composed item carries, in the list default's own terms. */
const currentRecurrenceKind = computed<RecurrenceKind>(() =>
  deleteOnDone.value ? 'once' : rrule.value ? 'recurring' : 'none',
)

// ----- Barcode -----
//
// A resolved barcode prefills the draft: name, a category, and the product
// image — each one only if the user leaves it enabled. The name the house
// already gave the product wins over the database's.

const { barcodeFill } = useBarcodeFill()

// The other names a scan offers, as chips under the name field. They stay only
// while the name is one of them, so typing a name of your own hides them.
const nameCandidates = ref<string[]>([])
const showNameChips = computed(
  () =>
    !multiple.value &&
    nameCandidates.value.length > 1 &&
    nameCandidates.value.includes(name.value.trim()),
)

function onBarcodeResolved(
  ean: string,
  result: BarcodeResult | null,
  house: HouseBarcodeName | null = null,
) {
  if (!result && !house) {
    // Unknown barcode: leave the form untouched (cleared or with whatever the
    // user had already typed) and just let them know.
    showWarning(t('pantry', 'No product found for barcode {ean}.', { ean }))
    return
  }
  barcode.value = ean
  nameCandidates.value = []
  if (barcodeFill.name) {
    const candidates = barcodeNameCandidates(
      house?.name ?? null,
      result?.name ?? null,
      result?.names ?? null,
    )
    if (candidates.length > 0) {
      name.value = candidates[0]!
      nameCandidates.value = candidates
    }
  }
  if (barcodeFill.category && categoryId.value == null) {
    const matched =
      houseCategory(house?.categoryId ?? null) ?? matchCategory(result?.category ?? null)
    if (matched) {
      categoryId.value = matched.id
    }
  }
  if (barcodeFill.image && result?.imageUrl && !multiple.value) {
    void prefillImageFromUrl(result.imageUrl)
  }
}

/** The house's category for the product, when the target list offers it. */
function houseCategory(id: number | null): Category | null {
  if (id == null) return null
  return categoriesForList(effectiveListId.value).find((c) => c.id === id) ?? null
}

/**
 * Fuzzy-match a provider category hint (e.g. "Beverages") against the house's
 * own categories, reusing the fuzzball scorer used for reuse suggestions.
 */
function matchCategory(hint: string | null): Category | null {
  // Only auto-assign a category the target list actually offers (its own scoped
  // categories plus globals) so a barcode never pulls in another list's category.
  const candidates = categoriesForList(effectiveListId.value)
  if (!hint || candidates.length === 0) return null
  const results = extract(hint, candidates, {
    processor: (c: Category) => c.name,
    scorer: token_set_ratio,
    limit: 1,
    cutoff: 65,
  })
  return results.length > 0 ? (results[0]![0] as Category) : null
}

/**
 * Download the product image from its URL and stage it as the pending item
 * image. Best-effort: a CORS failure or non-image response is silently ignored.
 */
async function prefillImageFromUrl(url: string) {
  try {
    const resp = await fetch(url)
    if (!resp.ok) return
    const blob = await resp.blob()
    if (!blob.type.startsWith('image/')) return
    const ext = blob.type.split('/')[1] || 'jpg'
    pendingImage.value = new File([blob], `barcode-product.${ext}`, { type: blob.type })
  } catch {
    // Ignore — image prefill is a bonus, never a blocker.
  }
}

const itemNames = computed(() =>
  multiple.value
    ? name.value
        .split('\n')
        .map((l) => l.trim())
        .filter((l) => l.length > 0)
    : name.value.trim().length > 0
      ? [name.value.trim()]
      : [],
)

const formLabel = computed(() => (multiple.value ? strings.addItems : strings.addItem))

const canSubmit = computed(() => {
  if (itemNames.value.length === 0) return false
  if (props.requireListSelector && targetListId.value === null) return false
  return true
})

// ----- Reuse suggestions -----
//
// While the user types a single item name (and no meta tray is open), surface
// existing items on the target list that fuzzily match. Tapping one emits
// `reuse-existing`; the parent confirms and reuses it.

// Candidates on the list the new item would be added to: the picked target in
// meta mode, otherwise the list in focus.
const reuseTargetListId = effectiveListId

// Archived items on the target list (when the pref is on) and the items of the
// templates attached to it join the active items as candidates. They are
// fetched lazily — the first time the user searches a given list — and cached
// per list and pref so repeat searches don't refetch. Templates draw from no
// templates, so a template only looks up its own archived items.
const { suggestArchivedItems } = useSuggestArchivedItems()
const fetchedByKey = ref<Map<string, ListSuggestions>>(new Map())
const fetching = new Set<string>()

function suggestionsKey(listId: number): string {
  return `${listId}:${suggestArchivedItems.value}`
}

async function ensureSuggestionsLoaded(listId: number): Promise<void> {
  const key = suggestionsKey(listId)
  if (fetchedByKey.value.has(key) || fetching.has(key)) return
  const resource = listApi(kind.value)
  const archived = suggestArchivedItems.value
  if (kind.value === 'template' && !archived) return
  fetching.add(key)
  try {
    const loaded: ListSuggestions =
      kind.value === 'template'
        ? { archived: await resource.listArchivedItems(props.houseId, listId), templates: [] }
        : await resource.listSuggestions(props.houseId, listId, archived)
    fetchedByKey.value = new Map(fetchedByKey.value).set(key, loaded)
  } catch {
    // Leave it unloaded so the next search retries.
  } finally {
    fetching.delete(key)
  }
}

// The list being actively searched (single-item name typed, no meta tray open),
// or null when suggestions are suppressed. Drives the lazy fetch.
const searchListId = computed<number | null>(() => {
  if (multiple.value || openSection.value !== null) return null
  if (!name.value.trim()) return null
  const listId = reuseTargetListId.value
  return listId != null && listId > 0 ? listId : null
})

watch(
  [searchListId, suggestArchivedItems],
  ([listId]) => {
    if (listId != null) void ensureSuggestionsLoaded(listId)
  },
  { immediate: true },
)

// A checklist with no remembered amount for an item starts from its template's.
// An inventory's amount is how much is on hand, which a template never knows.
const amountFromTemplates = computed(() => kind.value === 'checklist')

// Lines typed with Multiple guess amounts too, so they load the templates even
// though the Suggestions panel stays closed.
const guessListId = computed<number | null>(() => {
  if (!amountFromTemplates.value || itemNames.value.length === 0) return null
  const listId = effectiveListId.value
  return listId != null && listId > 0 ? listId : null
})

watch(
  guessListId,
  (listId) => {
    if (listId != null) void ensureSuggestionsLoaded(listId)
  },
  { immediate: true },
)

const templateQuantities = computed<ReadonlyMap<string, string>>(() => {
  const quantities = new Map<string, string>()
  const listId = guessListId.value
  if (listId == null) return quantities
  for (const s of fetchedByKey.value.get(suggestionsKey(listId))?.templates ?? []) {
    const key = nameKey(s.item.name)
    const amount = s.item.quantity?.trim()
    if (amount && !quantities.has(key)) quantities.set(key, amount)
  }
  return quantities
})

const {
  rows: guessRows,
  categories: guessCategories,
  drop: dropGuess,
  resolve: resolveGuess,
  reset: resetGuesses,
} = useItemGuesses({
  houseId: props.houseId,
  lines: itemNames,
  listId: effectiveListId,
  formCategoryId: categoryId,
  formQuantity: quantity,
  templateQuantities,
})

/** One row in the Suggestions panel: an item of the list, or of its templates. */
interface SuggestionRow {
  key: string
  item: ChecklistItem
  /** Set on a template row: the names of the templates it comes from. */
  templateNames?: string[]
}

const SUGGESTION_LIMIT = 6

const suggestionRows = computed<SuggestionRow[]>(() => {
  // Never in bulk mode, only while typing a name, and never while a meta tray
  // occupies the same slot.
  if (multiple.value || openSection.value !== null) return []
  const query = name.value.trim()
  if (!query) return []
  const listId = reuseTargetListId.value
  if (listId == null || listId <= 0) return []
  const fetched = fetchedByKey.value.get(suggestionsKey(listId))
  const active = props.reuseCandidates.filter((i) => i.listId === listId)
  // Drop archived items that have since become active (e.g. just reused) so
  // they aren't offered twice.
  const activeIds = new Set(active.map((i) => i.id))
  const archived = suggestArchivedItems.value
    ? (fetched?.archived ?? []).filter((i) => i.listId === listId && !activeIds.has(i.id))
    : []
  // A template item the list already has (active or archived) is never offered
  // over the list's own copy.
  const ownNames = new Set([...active, ...archived].map((i) => itemNameKey(i.name)))
  const templates = (fetched?.templates ?? []).filter(
    (s) => !ownNames.has(itemNameKey(s.item.name)),
  )

  // The list's own matches rank first — active, then archived — then template
  // matches, under one shared limit.
  const rows: SuggestionRow[] = []
  const take = <T,>(
    candidates: T[],
    itemOf: (c: T) => ChecklistItem,
    toRow: (c: T) => SuggestionRow,
  ) => {
    const room = SUGGESTION_LIMIT - rows.length
    if (room <= 0 || candidates.length === 0) return
    // token_set_ratio is the fuzzball scorer that reproduces the intended
    // ranking (e.g. "Organic milk" surfaces "Milk" as the top match). Cutoff 60
    // lets weak single-word overlaps through; results come back best-first.
    const results = extract(query, candidates, {
      processor: (c: T) => itemOf(c).name,
      scorer: token_set_ratio,
      limit: room,
      cutoff: 60,
    })
    rows.push(...results.map((r) => toRow(r[0] as T)))
  }
  const ownRow = (i: ChecklistItem): SuggestionRow => ({ key: `item-${i.id}`, item: i })
  take(active, (i) => i, ownRow)
  take(archived, (i) => i, ownRow)
  take(
    templates,
    (s) => s.item,
    (s) => ({
      key: `template-${s.item.id}`,
      item: s.item,
      templateNames: s.templates.map((tpl) => tpl.name),
    }),
  )
  return rows
})

function onSuggestionPicked(row: SuggestionRow) {
  const listId = reuseTargetListId.value
  if (row.templateNames) {
    if (listId != null) emit('pick-template-item', row.item, listId)
  } else {
    emit('reuse-existing', row.item)
  }
}

function categoryForItem(id: number | null): Category | null {
  return id == null ? null : (categories.value.find((c) => c.id === id) ?? null)
}

function storesForItem(ids: number[] | null | undefined): Store[] {
  if (!ids || ids.length === 0) return []
  return ids.map((id) => stores.value.find((s) => s.id === id)).filter((s): s is Store => s != null)
}

function labelsForItem(ids: number[] | null | undefined): Label[] {
  if (!ids || ids.length === 0) return []
  return ids.map((id) => labels.value.find((l) => l.id === id)).filter((l): l is Label => l != null)
}

// The parent clears the name (and keeps focus) after a confirmed reuse.
function clearName() {
  name.value = ''
}

defineExpose({ clearName })

// ----- Submit -----

function submitAdd() {
  const names = itemNames.value
  if (names.length === 0) return
  if (props.requireListSelector && targetListId.value === null) return
  const once = deleteOnDone.value
  const usedRrule = once ? null : rrule.value
  const usedFromCompletion = once ? false : repeatFromCompletion.value
  names.forEach((itemName, index) => {
    const { suggestionRejected, ...resolved } = resolveGuess(itemName)
    emit(
      'add',
      {
        name: resolved.name,
        description: description.value.trim() || null,
        quantity: resolved.quantity,
        categoryId: resolved.categoryId,
        ...(suggestionRejected ? { suggestionRejected } : {}),
        storeIds: storeIds.value,
        labelIds: labelIds.value,
        prices: prices.value,
        customFields: customFieldValues.value,
        rrule: usedRrule,
        repeatFromCompletion: usedFromCompletion,
        deleteOnDone: once,
        // A barcode identifies a single product, so only the first line of a
        // bulk add carries it.
        barcode: index === 0 ? barcode.value : null,
        ...(isInventory.value
          ? {
              stockMode: stockMode.value,
              target: stockTarget.value.trim(),
              reorderPoint: stockReorderPoint.value.trim(),
            }
          : {}),
        ...(isInventory.value || kind.value === 'template'
          ? newItemExpiry(expiry.value, kind.value === 'template')
          : {}),
      },
      index === 0 ? pendingImage.value : null,
      targetListId.value,
    )
  })
  const defaults = activeDefaults.value
  const remembered = rememberPatch(
    defaults,
    {
      categoryId: categoryId.value,
      storeIds: storeIds.value,
      labelIds: labelIds.value,
      recurrence: {
        kind: currentRecurrenceKind.value,
        rrule: usedRrule,
        repeatFromCompletion: usedFromCompletion,
      },
      customFieldValues: customFieldValues.value,
      stockMode: isInventory.value ? stockMode.value : undefined,
    },
    fieldDefs.value,
  )
  const listId = effectiveListId.value
  if (listId != null && Object.keys(remembered).length > 0) {
    emit('remember-defaults', remembered, listId)
  }
  // Reset form — keep the chosen list so users can add multiple items in a row.
  name.value = ''
  description.value = ''
  // Drop the amounts; the next item's default currency comes from the house's
  // remembered currency (updated after the add).
  prices.value = []
  barcode.value = null
  nameCandidates.value = []
  // Seed from what was just remembered rather than waiting for the write-back,
  // so a run of matching items needs picking a value only once.
  applyDefaults(defaults ? withRemembered(defaults, remembered) : null)
  userPickedType.value = false
  pendingImage.value = null
  openSection.value = null
  resetGuesses()
}

const strings = {
  // TRANSLATORS: Title above the item compose form, when adding a single item.
  addItem: t('pantry', 'Add item'),
  // TRANSLATORS: Title above the item compose form, when adding several items at once.
  addItems: t('pantry', 'Add items'),
  // TRANSLATORS: Verb. Label of the button that adds the new item to the list.
  add: t('pantry', 'Add'),
  // TRANSLATORS: Label of a toggle that switches the form to adding several items at once.
  multiple: t('pantry', 'Multiple'),
  multipleHint: t('pantry', 'Separate items by new lines'),
  nameLabel: t('pantry', 'Item name'),
  namePlaceholder: t('pantry', 'e.g. Milk'),
  list: t('pantry', 'Pick a list …'),
  // TRANSLATORS: Noun, chip button that opens the barcode lookup dialog to fill in the item from a product barcode.
  barcode: t('pantry', 'Barcode'),
  // TRANSLATORS: State of the barcode chip once a barcode has been attached to the item being added.
  barcodeAttached: t('pantry', 'Barcode attached'),
  // TRANSLATORS: Label before chips under the item name field, each one another name for the scanned product that can be tapped to use it.
  nameSuggestions: t('pantry', 'Suggested names:'),
  // TRANSLATORS: Tooltip of the button that opens the values new items on this list start with.
  itemDefaults: t('pantry', 'Item defaults'),
  // TRANSLATORS: Header above the items that match what the user is typing: ones already on this list, and ones from its templates.
  suggestionsHeader: t('pantry', 'Suggestions'),
}
</script>

<style scoped lang="scss">
.checklist-add-card {
  margin-bottom: 1.5rem;
}

.checklist-add {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;

  &__primary {
    display: flex;
    align-items: center;
    gap: 0.75rem;

    &--multiple {
      align-items: flex-start;
    }
  }

  &__name-wrapper {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
  }

  &__name-textarea {
    width: 100%;
    margin-block-start: -2px;
  }

  &__hint {
    font-size: 0.85em;
    color: var(--color-text-maxcontrast);
  }

  &__name-chips {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.25rem;
  }

  &__name-chips-label {
    font-size: 0.85em;
    color: var(--color-text-maxcontrast);
    margin-inline-end: 0.25rem;
  }

  &__multiple-toggle {
    flex: 0 0 auto;
  }

  &__name {
    flex: 1;
    min-width: 0;

    // NcInputField's own top margin would sit it lower than the row's other controls.
    &.input-field {
      margin-block-start: 0;
    }
  }

  &__list-select {
    // A definite basis keeps the select's size independent of `width`: other
    // apps can load unscoped `.v-select { width: 100% }` rules on every page,
    // which would otherwise stretch it across the row and squash the name field.
    flex: 0 0 260px;

    // NcSelect's uneven default margin sits it lower than the row's other controls.
    &.nc-select.v-select {
      margin-block: 0;
    }
  }

  // Sits at the end of the chip row, apart from the field chips.
  &__defaults {
    margin-inline-start: auto;
  }

  &__list-option {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
  }

  &__list-option-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    border-radius: 6px;
    background: var(--color-background-dark);
    color: var(--color-main-text);
    flex-shrink: 0;
  }

  &__suggestions {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    padding: 0.5rem 0.25rem;
    // Matches the colorless PantryChip border so the panel lifts off the
    // field-card background instead of blending into it.
    border: 1px solid color-mix(in srgb, var(--color-border) 55%, var(--color-border-maxcontrast));
    border-radius: var(--border-radius-large, 8px);
    background: var(--color-background-hover);
  }

  &__suggestions-header {
    padding: 0 0.5rem;
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--color-text-maxcontrast);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }

  &__suggestions-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;

    // Divide the suggestion rows so they read as a compact panel.
    > :not(:last-child) {
      border-bottom: 1px solid var(--color-border);
    }
  }
}
</style>
