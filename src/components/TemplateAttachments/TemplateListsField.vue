<template>
  <div>
    <label class="pantry-attach__label">{{ strings.label }}</label>
    <NcCheckboxRadioSwitch v-model="everyList">
      {{ strings.everyList }}
    </NcCheckboxRadioSwitch>
    <NcSelect
      v-if="!everyList"
      class="pantry-attach__select"
      :model-value="selected"
      :options="options"
      :multiple="true"
      :close-on-select="false"
      :placeholder="strings.placeholder"
      label="label"
      autocomplete="off"
      @update:model-value="(opts: Option[]) => setListIds(opts.map((o) => o.id))"
    />
    <p class="pantry-attach__hint">{{ strings.hint }}</p>

    <fieldset class="pantry-attach__learning">
      <legend class="pantry-attach__label">{{ strings.learningLabel }}</legend>
      <NcCheckboxRadioSwitch
        v-for="mode in LEARN_MODES"
        :key="mode"
        v-model="learnMode"
        :value="mode"
        name="pantry-template-learning"
        type="radio"
      >
        {{ strings.modes[mode] }}
      </NcCheckboxRadioSwitch>
      <p class="pantry-attach__hint">{{ strings.modeHints[learnMode] }}</p>

      <details v-if="learnMode === 'update'" class="pantry-attach__fields">
        <summary>{{ strings.fieldsLabel }}</summary>
        <NcCheckboxRadioSwitch
          v-for="field in FIELDS"
          :key="field"
          :model-value="!model.updateSkipFields.includes(field)"
          @update:model-value="(on: boolean) => setFieldKept(field, on)"
        >
          {{ strings.fields[field] }}
        </NcCheckboxRadioSwitch>
      </details>
    </fieldset>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import type { TemplateLists, TemplateUpdateField } from '@/api/types'
import { useAllKindLists } from '@/composables/useChecklist'
import { listKindStrings } from '@/composables/useListKind'

const props = defineProps<{ houseId: number }>()

const model = defineModel<TemplateLists>({ required: true })

interface Option {
  id: number
  label: string
}

type LearnMode = 'off' | 'learn' | 'update'

const LEARN_MODES: LearnMode[] = ['off', 'learn', 'update']

const FIELDS: TemplateUpdateField[] = [
  'quantity',
  'category',
  'description',
  'stores',
  'prices',
  'labels',
  'barcode',
  'image',
  'customFields',
  'recurrence',
  'stock',
]

const allLists = useAllKindLists(props.houseId)
onMounted(() => void allLists.load())

// Templates never attach to templates. Each option names its kind, since a
// checklist and an inventory can share a name.
const options = computed<Option[]>(() =>
  allLists.lists.value
    .filter((l) => l.kind !== 'template')
    .map((l) => ({
      id: l.id,
      // TRANSLATORS: Option in a list picker. {list} is the list's name, {kind} is "Checklist" or "Inventory".
      label: t('pantry', '{list} ({kind})', {
        list: l.name,
        kind: listKindStrings(l.kind ?? 'checklist').name,
      }),
    })),
)

const selected = computed(() => options.value.filter((o) => model.value.listIds.includes(o.id)))

const everyList = computed({
  get: () => model.value.everyList,
  set: (value: boolean) => (model.value = { ...model.value, everyList: value }),
})

const learnMode = computed<LearnMode>({
  get: () => (model.value.updateItems ? 'update' : model.value.learnItems ? 'learn' : 'off'),
  set: (mode: LearnMode) =>
    (model.value = {
      ...model.value,
      learnItems: mode !== 'off',
      updateItems: mode === 'update',
    }),
})

function setFieldKept(field: TemplateUpdateField, kept: boolean) {
  const skip = model.value.updateSkipFields.filter((f) => f !== field)
  model.value = { ...model.value, updateSkipFields: kept ? skip : [...skip, field] }
}

function setListIds(listIds: number[]) {
  model.value = { ...model.value, listIds }
}

const strings = {
  // TRANSLATORS: Section label in the template settings: the checklists and inventories whose add box suggests this template's items.
  label: t('pantry', 'Suggest in:'),
  // TRANSLATORS: Switch in the template settings that attaches the template to every checklist and inventory in the house.
  everyList: t('pantry', 'Every list'),
  placeholder: t('pantry', 'No lists'),
  hint: t(
    'pantry',
    'Typing a new item on these lists suggests matching items from this template. Selecting "Every list" includes lists made later.',
  ),
  // TRANSLATORS: Section label in the template settings: how the template learns from the items on its lists.
  learningLabel: t('pantry', 'Learn from these lists:'),
  modes: {
    // TRANSLATORS: Option in the template settings: the template does not learn from its lists.
    off: t('pantry', 'Off'),
    learn: t('pantry', 'Add new items'),
    update: t('pantry', 'Add new items and keep them up to date'),
  } satisfies Record<LearnMode, string>,
  modeHints: {
    off: t('pantry', 'Items added or changed on these lists never change this template.'),
    learn: t(
      'pantry',
      'An item added on these lists is copied into this template, unless a template attached to that list already has an item with the same name.',
    ),
    update: t(
      'pantry',
      'New items are copied into this template, and changes to an item on these lists update its copy here. Each list still remembers its own amounts. A cleared detail or an image the template already has is never overwritten.',
    ),
  } satisfies Record<LearnMode, string>,
  // TRANSLATORS: Expandable section in the template settings listing the item details that updates may change.
  fieldsLabel: t('pantry', 'Details to keep up to date'),
  fields: {
    // TRANSLATORS: Noun, an item detail a template can keep up to date: the item's amount.
    quantity: t('pantry', 'Quantity'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date.
    category: t('pantry', 'Category'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date.
    description: t('pantry', 'Description'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date: the shops the item is bought at.
    stores: t('pantry', 'Stores'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date: the item's price at each store.
    prices: t('pantry', 'Prices'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date.
    labels: t('pantry', 'Labels'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date.
    barcode: t('pantry', 'Barcode'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date: the item's picture.
    image: t('pantry', 'Image'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date.
    customFields: t('pantry', 'Custom fields'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date: how often the item repeats.
    recurrence: t('pantry', 'Recurrence'),
    // TRANSLATORS: Noun, an item detail a template can keep up to date: how an inventory item is stocked (target, reorder point, shelf life).
    stock: t('pantry', 'Stock'),
  } satisfies Record<TemplateUpdateField, string>,
}
</script>

<style scoped lang="scss">
.pantry-attach__label {
  display: block;
  margin-bottom: 0.25rem;
  font-weight: 600;
}

.pantry-attach__select {
  width: 100%;
}

.pantry-attach__hint {
  margin-top: 0.25rem;
  color: var(--color-text-maxcontrast);
  font-size: 0.875rem;
}

.pantry-attach__learning {
  margin-top: 0.75rem;
}

.pantry-attach__fields {
  margin-top: 0.5rem;

  summary {
    cursor: pointer;
  }
}
</style>
