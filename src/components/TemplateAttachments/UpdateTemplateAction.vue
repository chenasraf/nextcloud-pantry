<template>
  <NcButton v-if="updates.length > 0" variant="tertiary" @click="openDialog">
    {{ strings.action }}
  </NcButton>

  <NcDialog
    v-if="updates.length > 0"
    :name="strings.title"
    :open="open"
    size="normal"
    close-on-click-outside
    @update:open="open = $event"
  >
    <div class="pantry-update-template">
      <p class="pantry-update-template__hint">{{ strings.hint }}</p>

      <fieldset v-if="updates.length > 1" class="pantry-update-template__templates">
        <legend class="pantry-update-template__label">{{ strings.templateLabel }}</legend>
        <NcCheckboxRadioSwitch
          v-for="u in updates"
          :key="u.template.id"
          v-model="templateId"
          :value="u.template.id"
          name="pantry-update-template-target"
          type="radio"
        >
          {{ u.template.name }}
        </NcCheckboxRadioSwitch>
      </fieldset>

      <p v-if="chosen && chosen.fields.length === 0" class="pantry-update-template__empty">
        {{ strings.nothingToChange }}
      </p>
      <ul v-else-if="chosen" class="pantry-update-template__fields">
        <li v-for="field in chosen.fields" :key="field">
          <NcCheckboxRadioSwitch
            :model-value="picked.includes(field)"
            @update:model-value="(on: boolean) => setPicked(field, on)"
          >
            {{ templateUpdateFieldLabel(field) }}
          </NcCheckboxRadioSwitch>
          <div class="pantry-update-template__change">
            <span class="pantry-update-template__before">{{ describe(field, chosen.item) }}</span>
            <span aria-hidden="true">→</span>
            <span class="pantry-update-template__after">{{ describe(field, item) }}</span>
          </div>
        </li>
      </ul>
    </div>

    <template #actions>
      <NcButton @click="open = false">{{ strings.cancel }}</NcButton>
      <NcButton
        variant="primary"
        :disabled="!chosen || picked.length === 0 || applying"
        @click="apply"
      >
        {{ strings.apply }}
      </NcButton>
    </template>
  </NcDialog>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { listApi } from '@/api/lists'
import type { ChecklistItem, ListKind, TemplateItemUpdate, TemplateUpdateField } from '@/api/types'
import { useCategories } from '@/composables/useCategories'
import { useStores } from '@/composables/useStores'
import { useLabels } from '@/composables/useLabels'
import { formatPrice } from '@/utils/price'
import { formatRrule } from '@/utils/rrule'
import { templateUpdateFieldLabel } from './templateUpdateFields'

const props = defineProps<{
  /** The item as last saved: the template takes the saved values, not unsaved edits. */
  item: ChecklistItem
  houseId: number
  kind: ListKind
}>()

const updates = ref<TemplateItemUpdate[]>([])
const open = ref(false)
const templateId = ref<number | null>(null)
const picked = ref<TemplateUpdateField[]>([])
const applying = ref(false)

const categories = useCategories(props.houseId)
const stores = useStores(props.houseId)
const labels = useLabels(props.houseId)

const chosen = computed(() => updates.value.find((u) => u.template.id === templateId.value))

async function load() {
  try {
    updates.value = await listApi(props.kind).getTemplateItemUpdates(
      props.houseId,
      props.item.listId,
      props.item.id,
    )
  } catch {
    // The action is a shortcut: without a preview it stays hidden.
    updates.value = []
  }
}

watch(
  () => [props.item.id, props.item.updatedAt],
  () => void load(),
  { immediate: true },
)

// Every differing field starts ticked; picking another template starts over.
watch(chosen, (u) => (picked.value = u ? [...u.fields] : []))

function openDialog() {
  templateId.value = updates.value[0]?.template.id ?? null
  picked.value = chosen.value ? [...chosen.value.fields] : []
  void categories.load()
  void stores.load()
  void labels.load()
  open.value = true
}

function setPicked(field: TemplateUpdateField, on: boolean) {
  const rest = picked.value.filter((f) => f !== field)
  picked.value = on ? [...rest, field] : rest
}

async function apply() {
  const target = chosen.value
  if (!target) return
  applying.value = true
  try {
    await listApi(props.kind).updateTemplateItem(
      props.houseId,
      props.item.listId,
      props.item.id,
      target.template.id,
      picked.value,
    )
    showSuccess(t('pantry', 'Updated "{template}"', { template: target.template.name }))
    open.value = false
    await load()
  } catch (e) {
    showError((e as Error).message)
  } finally {
    applying.value = false
  }
}

const EMPTY = '—'

function names(ids: number[] | undefined, all: { id: number; name: string }[]): string {
  const found = (ids ?? []).map((id) => all.find((x) => x.id === id)?.name).filter(Boolean)
  return found.length > 0 ? found.join(', ') : EMPTY
}

/** One field of an item, as a short line of text. */
function describe(field: TemplateUpdateField, item: ChecklistItem): string {
  switch (field) {
    case 'quantity':
      return item.quantity || EMPTY
    case 'category':
      return categories.items.value.find((c) => c.id === item.categoryId)?.name ?? EMPTY
    case 'description':
      return item.description?.trim() || EMPTY
    case 'stores':
      return names(item.storeIds, stores.items.value)
    case 'labels':
      return names(item.labelIds, labels.items.value)
    case 'prices': {
      const prices = (item.prices ?? [])
        .map((p) => {
          const price = formatPrice(p)
          if (!price) return null
          const store = stores.items.value.find((s) => s.id === p.storeId)?.name
          return store ? `${store}: ${price}` : price
        })
        .filter(Boolean)
      return prices.length > 0 ? prices.join(', ') : EMPTY
    }
    case 'barcode':
      return item.barcode || EMPTY
    case 'image':
      return item.imageFileId ? strings.hasImage : strings.noImage
    case 'customFields': {
      const set = (item.customFields ?? []).filter(
        (v) =>
          (v.valueText ?? '') !== '' ||
          v.valueNumber !== null ||
          v.valueBool ||
          v.valueDate !== null ||
          v.valueOptionId !== null,
      ).length
      return set > 0 ? n('pantry', '%n value', '%n values', set) : EMPTY
    }
    case 'recurrence':
      if (item.deleteOnDone) return strings.oneTime
      return item.rrule ? formatRrule(item.rrule) : EMPTY
    case 'stock': {
      const parts = [
        item.target ? t('pantry', 'Target: {value}', { value: item.target }) : null,
        item.reorderPoint
          ? t('pantry', 'Reorder point: {value}', { value: item.reorderPoint })
          : null,
        item.shelfLifeDays
          ? n('pantry', 'Keeps %n day', 'Keeps %n days', item.shelfLifeDays)
          : null,
      ].filter(Boolean)
      return parts.length > 0 ? parts.join(', ') : EMPTY
    }
  }
}

const strings = {
  // TRANSLATORS: Button in the item editor that copies this item's details onto the matching item of a template.
  action: t('pantry', 'Update template'),
  // TRANSLATORS: Title of the dialog that copies a list item's details onto the matching item of a template.
  title: t('pantry', 'Update template'),
  hint: t(
    'pantry',
    "Copy this item's saved details onto the template's item of the same name. An empty detail clears the template's.",
  ),
  // TRANSLATORS: Label above the templates to choose from, each holding an item with this name.
  templateLabel: t('pantry', 'Template:'),
  nothingToChange: t('pantry', 'This template already has the same details.'),
  // TRANSLATORS: Shown in place of an image, in a before/after comparison of an item's details.
  hasImage: t('pantry', 'Has an image'),
  // TRANSLATORS: Shown in place of an image, in a before/after comparison of an item's details.
  noImage: t('pantry', 'No image'),
  // TRANSLATORS: An item that is removed once it is checked off, instead of repeating.
  oneTime: t('pantry', 'One-time'),
  cancel: t('pantry', 'Cancel'),
  // TRANSLATORS: Verb, button that writes the chosen details onto the template's item.
  apply: t('pantry', 'Update'),
}
</script>

<style scoped lang="scss">
.pantry-update-template {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.pantry-update-template__hint,
.pantry-update-template__empty {
  color: var(--color-text-maxcontrast);
}

.pantry-update-template__label {
  font-weight: 600;
}

.pantry-update-template__fields {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  list-style: none;
}

.pantry-update-template__change {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  padding-inline-start: 2.25rem;
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}

.pantry-update-template__before {
  color: var(--color-text-maxcontrast);
  text-decoration: line-through;
}
</style>
