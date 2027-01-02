import { mount, flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { createIconMock, nextcloudL10nMock } from '@/test-utils'
import type { ItemInput } from '@/api/lists'
import type { ChecklistItem, ItemDefaultMode, ItemDefaults, RecurrenceKind } from '@/api/types'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
vi.mock('@nextcloud/dialogs', () => ({
  showWarning: vi.fn(),
  showError: vi.fn(),
}))
vi.mock('@/components/ImageSourceMenu', () => ({
  default: { name: 'ImageSourceMenu', template: '<div />', props: ['label', 'variant'] },
}))
vi.mock('@/components/ItemCustomFieldsEditor', () => ({
  default: {
    name: 'ItemCustomFieldsEditor',
    template: '<div class="mock-custom-fields-editor" />',
    props: ['modelValue', 'houseId', 'listId'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@icons/Plus.vue', () => createIconMock('PlusIcon'))
vi.mock('@icons/TagOutline.vue', () => createIconMock('TagOutlineIcon'))
vi.mock('@icons/ScaleBalance.vue', () => createIconMock('ScaleBalanceIcon'))
vi.mock('@icons/Text.vue', () => createIconMock('TextIcon'))
vi.mock('@icons/Pin.vue', () => createIconMock('PinIcon'))
vi.mock('@icons/Delete.vue', () => createIconMock('DeleteIcon'))
vi.mock('@icons/Repeat.vue', () => createIconMock('RepeatIcon'))
vi.mock('@icons/Image.vue', () => createIconMock('ImageIcon'))
vi.mock('@icons/ImagePlus.vue', () => createIconMock('ImagePlusIcon'))
vi.mock('@icons/Upload.vue', () => createIconMock('UploadIcon'))
vi.mock('@icons/BarcodeScan.vue', () => createIconMock('BarcodeScanIcon'))

// Stub the barcode dialog so the add-form test doesn't pull in NcDialog (and
// its CSS asset, which Vitest can't parse).
vi.mock('@/components/BarcodeLookupDialog', () => ({
  default: {
    name: 'BarcodeLookupDialog',
    template: '<div class="barcode-dialog-stub"></div>',
    props: ['open', 'houseId'],
    emits: ['update:open', 'resolved'],
  },
}))

vi.mock('@nextcloud/vue/components/NcButton', () => ({
  default: {
    name: 'NcButton',
    template:
      '<button class="nc-button" :type="type" :disabled="disabled" :aria-label="ariaLabel"><slot name="icon" /><slot /></button>',
    props: ['variant', 'type', 'disabled', 'ariaLabel'],
  },
}))
vi.mock('@nextcloud/vue/components/NcSelect', () => ({
  default: {
    name: 'NcSelect',
    template: '<div class="nc-select"></div>',
    props: ['modelValue', 'options', 'clearable', 'placeholder', 'inputLabel'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({
  default: {
    name: 'NcCheckboxRadioSwitch',
    template:
      '<label class="nc-checkbox"><input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', !modelValue)" /><slot /></label>',
    props: ['modelValue'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@nextcloud/vue/components/NcTextField', () => ({
  default: {
    name: 'NcTextField',
    template:
      '<input class="nc-text-field" :value="modelValue" :placeholder="placeholder" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    props: ['modelValue', 'label', 'placeholder', 'autocomplete'],
    emits: ['update:modelValue'],
  },
}))
// NcDateTimePickerNative eagerly imports a .css asset Node's ESM loader rejects.
vi.mock('@nextcloud/vue/components/NcDateTimePickerNative', () => ({
  default: {
    name: 'NcDateTimePickerNative',
    template: '<input class="nc-date-time-picker-native" type="date" />',
    props: ['modelValue', 'type', 'label'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/PantryChip', () => ({
  default: {
    name: 'PantryChip',
    template:
      '<button class="pantry-chip" :data-variant="variant" type="button" @click="$emit(\'click\')"><slot name="icon" /><slot /></button>',
    props: ['variant'],
    emits: ['click'],
  },
}))
vi.mock('@/components/AutoResizeTextarea', () => ({
  AutoResizeTextarea: {
    name: 'AutoResizeTextarea',
    template:
      '<textarea class="nc-text-area" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    props: ['modelValue', 'label', 'placeholder', 'autocomplete'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/RecurrenceEditor', () => ({
  default: {
    name: 'RecurrenceEditor',
    template: '<div class="mock-recurrence-editor" />',
    props: ['modelValue', 'open', 'fromCompletion'],
    emits: ['update:modelValue', 'update:open', 'update:fromCompletion'],
  },
  RecurrenceForm: {
    name: 'RecurrenceForm',
    template: '<div class="mock-recurrence-form" />',
    props: ['modelValue', 'fromCompletion'],
    emits: ['update:modelValue', 'update:fromCompletion'],
  },
}))
vi.mock('@/components/CategoryChipList', () => ({
  default: {
    name: 'CategoryChipList',
    template: '<div class="mock-category-chip-list" />',
    props: ['modelValue', 'houseId'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/StoreChipList', () => ({
  default: {
    name: 'StoreChipList',
    template: '<div class="mock-store-chip-list" />',
    props: ['modelValue', 'houseId'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/LabelChipList', () => ({
  default: {
    name: 'LabelChipList',
    template: '<div class="mock-label-chip-list" />',
    props: ['modelValue', 'houseId', 'listId'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/QuantityInput', () => ({
  default: {
    name: 'QuantityInput',
    template:
      '<input class="mock-quantity-input" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    props: ['modelValue'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/ItemTypeSelector', () => ({
  default: {
    name: 'ItemTypeSelector',
    template:
      '<div class="mock-item-type-selector" :data-delete-on-done="deleteOnDone" :data-rrule="rrule || \'\'">' +
      '<button class="mock-staple" type="button" @click="$emit(\'select-staple\')">staple</button>' +
      '<button class="mock-one-time" type="button" @click="$emit(\'select-one-time\')">one-time</button>' +
      '<button class="mock-recurring" type="button" @click="$emit(\'select-recurring\')">recurring</button>' +
      '</div>',
    props: ['deleteOnDone', 'rrule'],
    emits: ['select-staple', 'select-one-time', 'select-recurring'],
  },
}))
vi.mock('@/components/CategoryPicker/categoryIcons', () => ({
  categoryIconComponent: () => ({ name: 'StubCategoryIcon', template: '<span />' }),
}))
vi.mock('@/components/LabelPicker/labelIcons', () => ({
  labelIconComponent: () => ({ name: 'StubLabelIcon', template: '<span />' }),
}))
const categoryMocks = vi.hoisted(() => ({ categories: [] as { id: number; name: string }[] }))
vi.mock('@/composables/useCategories', () => ({
  useCategories: () => ({
    items: { value: categoryMocks.categories },
    load: vi.fn().mockResolvedValue(undefined),
    categoriesForList: () => categoryMocks.categories,
  }),
}))
vi.mock('@/composables/useStores', () => ({
  useStores: () => ({
    items: { value: [] },
    load: vi.fn().mockResolvedValue(undefined),
  }),
}))
vi.mock('@/composables/useCustomFields', async () => {
  const { ref } = await import('vue')
  const items = ref([])
  return {
    useCustomFields: () => ({ items, load: vi.fn().mockResolvedValue(undefined) }),
  }
})
vi.mock('@/composables/useLabels', () => ({
  useLabels: () => ({
    items: { value: [] },
    load: vi.fn().mockResolvedValue(undefined),
    labelsForList: () => [],
  }),
}))
const archivedMocks = vi.hoisted(() => ({
  suggestArchivedItems: null as unknown as { value: boolean },
  listSuggestions: vi.fn().mockResolvedValue({ archived: [], templates: [] }),
}))
vi.mock('@/composables/useSuggestArchivedItems', async () => {
  const { ref } = await import('vue')
  archivedMocks.suggestArchivedItems = ref(false)
  return {
    useSuggestArchivedItems: () => ({
      suggestArchivedItems: archivedMocks.suggestArchivedItems,
      set: vi.fn().mockResolvedValue(undefined),
    }),
  }
})
vi.mock('@/api/lists', () => ({
  listApi: () => ({ listSuggestions: archivedMocks.listSuggestions }),
}))
const barcodeFillMocks = vi.hoisted(() => ({
  barcodeFill: null as unknown as { name: boolean; category: boolean; image: boolean },
}))
vi.mock('@/composables/useBarcodeFill', async () => {
  const { reactive } = await import('vue')
  barcodeFillMocks.barcodeFill = reactive({ name: true, category: true, image: true })
  return {
    useBarcodeFill: () => ({
      barcodeFill: barcodeFillMocks.barcodeFill,
      set: vi.fn().mockResolvedValue(undefined),
    }),
  }
})
const smartInputMocks = vi.hoisted(() => ({
  smartInput: null as unknown as { value: boolean },
  index: null as unknown as { value: import('@/utils/itemMemory').MemoryIndex },
}))
vi.mock('@/composables/useSmartInput', async () => {
  const { ref } = await import('vue')
  smartInputMocks.smartInput = ref(true)
  return {
    useSmartInput: () => ({ smartInput: smartInputMocks.smartInput, set: vi.fn() }),
  }
})
vi.mock('@/composables/useItemMemory', async () => {
  const { shallowRef } = await import('vue')
  const { emptyMemoryIndex } = await import('@/utils/itemMemory')
  smartInputMocks.index = shallowRef(emptyMemoryIndex())
  return {
    useItemMemory: () => ({
      index: smartInputMocks.index,
      refresh: vi.fn().mockResolvedValue(undefined),
    }),
  }
})
vi.mock('@/utils/rrule', () => ({
  DEFAULT_RRULE: 'FREQ=WEEKLY;INTERVAL=1',
  formatRrule: (s: string) => `text(${s})`,
}))
vi.mock('@/components/ChecklistItemRow', () => ({
  ChecklistItemRow: {
    name: 'ChecklistItemRow',
    template:
      '<li class="mock-item-row" :data-templates="suggestionTemplates?.join(\',\')" @click="$emit(\'select\', item)">{{ item.name }}</li>',
    props: ['item', 'category', 'stores', 'houseId', 'suggestion', 'suggestionTemplates'],
    emits: ['select'],
  },
}))

import { computed, defineComponent, h } from 'vue'
import { provideListKind } from '@/composables/useListKind'
import { emptyMemoryIndex, mergeMemory } from '@/utils/itemMemory'
import ChecklistAddForm from './ChecklistAddForm.vue'

function makeItem(overrides: Partial<ChecklistItem> = {}): ChecklistItem {
  return {
    id: 1,
    listId: 10,
    name: 'Milk',
    description: null,
    categoryId: null,
    storeIds: [],
    labelIds: [],
    quantity: null,
    done: false,
    doneAt: null,
    doneBy: null,
    rrule: null,
    repeatFromCompletion: false,
    deleteOnDone: false,
    nextDueAt: null,
    imageFileId: null,
    imageUploadedBy: null,
    addedBy: null,
    barcode: null,
    prices: [],
    customFields: [],
    sortOrder: 0,
    createdAt: 0,
    updatedAt: 0,
    deletedAt: null,
    archivedAt: null,
    ...overrides,
  }
}

function makeDefaults(overrides: Partial<ItemDefaults> = {}): ItemDefaults {
  return {
    recurrence: { mode: 'none' },
    stores: { mode: 'none' },
    category: { mode: 'none' },
    labels: { mode: 'none' },
    quantity: { mode: 'none' },
    fields: [],
    ...overrides,
  }
}

function recurrenceDefault(
  mode: ItemDefaultMode,
  kind: RecurrenceKind,
  rrule: string | null = null,
  repeatFromCompletion = false,
): Partial<ItemDefaults> {
  return { recurrence: { mode, value: { kind, rrule, repeatFromCompletion } } }
}

function mountForm(
  props: {
    houseId?: number
    adding?: boolean
    itemDefaults?: ItemDefaults | null
    reuseCandidates?: ChecklistItem[]
    currentListId?: number | null
  } = {},
) {
  return mount(ChecklistAddForm, {
    props: {
      houseId: props.houseId ?? 1,
      adding: props.adding ?? false,
      itemDefaults: props.itemDefaults ?? null,
      reuseCandidates: props.reuseCandidates ?? [],
      currentListId: props.currentListId ?? null,
    },
  })
}

function chipForKey(wrapper: ReturnType<typeof mount>, label: string) {
  return wrapper.findAll('.pantry-chip').find((c) => c.text().includes(label))!
}

describe('ChecklistAddForm', () => {
  it('renders only the name input + add button initially', () => {
    const wrapper = mountForm()
    // Only one text field is visible (the name); no expanded section yet.
    expect(wrapper.findAll('.nc-text-field')).toHaveLength(1)
    expect(wrapper.find('.mock-category-chip-list').exists()).toBe(false)
    expect(wrapper.find('.mock-quantity-input').exists()).toBe(false)
    expect(wrapper.find('.nc-text-area').exists()).toBe(false)
    expect(wrapper.find('.mock-item-type-selector').exists()).toBe(false)
  })

  it('renders one chip per field section', () => {
    const wrapper = mountForm()
    const chips = wrapper.findAll('.pantry-chip')
    expect(chips).toHaveLength(9)
    expect(chips[0].text()).toContain('Category')
    expect(chips[1].text()).toContain('Stores')
    expect(chips[2].text()).toContain('Labels')
    expect(chips[3].text()).toContain('Quantity')
    expect(chips[4].text()).toContain('Price')
    expect(chips[5].text()).toContain('Description')
    expect(chips[6].text()).toContain('Recurrence')
    expect(chips[7].text()).toContain('Image')
    expect(chips[8].text()).toContain('Barcode')
  })

  it('item type chip shows the chosen type text only after explicit selection', async () => {
    const wrapper = mountForm()
    await chipForKey(wrapper, 'Recurrence').trigger('click')
    await wrapper.find('.mock-staple').trigger('click')
    // After picking Staple, the chip's neutral label is replaced.
    expect(chipForKey(wrapper, 'Staple').exists()).toBe(true)
  })

  it("item type chip names the list's one-time default before any explicit pick", () => {
    const wrapper = mountForm({ itemDefaults: makeDefaults(recurrenceDefault('fixed', 'once')) })
    expect(wrapper.findAll('.pantry-chip').some((c) => c.text() === 'One-time')).toBe(true)
  })

  it('item type chip stays neutral when new items carry no recurrence', () => {
    const wrapper = mountForm()
    expect(wrapper.text()).toContain('Recurrence')
  })

  it('submit button is disabled when name is empty', () => {
    const wrapper = mountForm()
    const submitBtn = wrapper.findAll('.nc-button').find((b) => b.attributes('type') === 'submit')!
    expect(submitBtn.attributes('disabled')).toBeDefined()
  })

  it('submit button is disabled when adding prop is true', async () => {
    const wrapper = mountForm({ adding: true })
    await wrapper.find('.nc-text-field').setValue('Milk')
    const submitBtn = wrapper.findAll('.nc-button').find((b) => b.attributes('type') === 'submit')!
    expect(submitBtn.attributes('disabled')).toBeDefined()
  })

  it('emits add event with correct ItemInput and null pendingImage on submit', async () => {
    const wrapper = mountForm()
    await wrapper.find('.nc-text-field').setValue('Milk')

    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('add')).toBeTruthy()
    const [input, pendingImage] = wrapper.emitted('add')![0]
    expect(input).toEqual({
      name: 'Milk',
      description: null,
      quantity: null,
      categoryId: null,
      storeIds: [],
      labelIds: [],
      prices: [],
      customFields: [],
      rrule: null,
      repeatFromCompletion: false,
      deleteOnDone: false,
      barcode: null,
    })
    expect(pendingImage).toBeNull()
  })

  it('toggles section open and closed when chip is clicked', async () => {
    const wrapper = mountForm()
    const qtyChip = chipForKey(wrapper, 'Quantity')
    await qtyChip.trigger('click')
    expect(wrapper.find('.mock-quantity-input').exists()).toBe(true)

    await qtyChip.trigger('click')
    expect(wrapper.find('.mock-quantity-input').exists()).toBe(false)
  })

  it('only one section is open at a time', async () => {
    const wrapper = mountForm()
    await chipForKey(wrapper, 'Quantity').trigger('click')
    expect(wrapper.find('.mock-quantity-input').exists()).toBe(true)

    await chipForKey(wrapper, 'Description').trigger('click')
    expect(wrapper.find('.mock-quantity-input').exists()).toBe(false)
    expect(wrapper.find('.nc-text-area').exists()).toBe(true)
  })

  it('starts an inventory item on the shelf life default and sends what is typed', async () => {
    const Host = defineComponent({
      setup() {
        provideListKind(computed(() => 'inventory' as const))
        return () =>
          h(ChecklistAddForm, {
            houseId: 1,
            adding: false,
            itemDefaults: makeDefaults({ shelfLifeDays: { mode: 'fixed', value: 7 } }),
          })
      },
    })
    const wrapper = mount(Host)
    const form = wrapper.findComponent(ChecklistAddForm)
    await wrapper.find('.nc-text-field').setValue('Milk')
    const chip = chipForKey(wrapper, 'Keeps 7 days')
    expect(chip.exists()).toBe(true)

    await chip.trigger('click')
    await wrapper.find('[data-testid="compose-expiry-days"]').setValue('10')
    await wrapper.find('form').trigger('submit')

    const [input] = form.emitted('add')![0]
    expect(input.shelfLifeDays).toBe(10)
    expect(input.expiresAt).toBeUndefined()
  })

  it('typed quantity is included in the emitted add input', async () => {
    const wrapper = mountForm()
    await wrapper.find('.nc-text-field').setValue('Milk')
    await chipForKey(wrapper, 'Quantity').trigger('click')
    await wrapper.find('.mock-quantity-input').setValue('2 L')

    await wrapper.find('form').trigger('submit')

    const [input] = wrapper.emitted('add')![0]
    expect(input.quantity).toBe('2 L')
  })

  it('typed description is included in the emitted add input', async () => {
    const wrapper = mountForm()
    await wrapper.find('.nc-text-field').setValue('Milk')
    await chipForKey(wrapper, 'Description').trigger('click')
    await wrapper.find('.nc-text-area').setValue('Whole milk preferred')

    await wrapper.find('form').trigger('submit')

    const [input] = wrapper.emitted('add')![0]
    expect(input.description).toBe('Whole milk preferred')
  })

  it('selecting One-time emits deleteOnDone=true and remembers it on submit', async () => {
    const wrapper = mountForm({
      itemDefaults: makeDefaults(recurrenceDefault('remember', 'none')),
      currentListId: 10,
    })
    await wrapper.find('.nc-text-field').setValue('Milk')
    await chipForKey(wrapper, 'Recurrence').trigger('click')
    await wrapper.find('.mock-one-time').trigger('click')

    expect(wrapper.emitted('remember-defaults')).toBeFalsy()

    await wrapper.find('form').trigger('submit')
    const [input] = wrapper.emitted('add')![0]
    expect(input.deleteOnDone).toBe(true)
    expect(wrapper.emitted('remember-defaults')![0]).toEqual([
      { recurrence: { value: { kind: 'once', rrule: null, repeatFromCompletion: false } } },
      10,
    ])
  })

  it('selecting Recurring opens the inline RecurrenceForm and seeds an rrule', async () => {
    const wrapper = mountForm()
    await chipForKey(wrapper, 'Recurrence').trigger('click')
    await wrapper.find('.mock-recurring').trigger('click')
    await flushPromises()

    expect(wrapper.find('.mock-recurrence-form').exists()).toBe(true)
  })

  it("starts a new item on the list's one-time default", async () => {
    const wrapper = mountForm({ itemDefaults: makeDefaults(recurrenceDefault('fixed', 'once')) })
    await wrapper.find('.nc-text-field').setValue('Milk')

    await wrapper.find('form').trigger('submit')
    const [input] = wrapper.emitted('add')![0]
    expect(input.deleteOnDone).toBe(true)
  })

  it("starts a new item on the list's recurring default", async () => {
    const wrapper = mountForm({
      itemDefaults: makeDefaults(
        recurrenceDefault('fixed', 'recurring', 'FREQ=DAILY;INTERVAL=2', true),
      ),
    })
    await wrapper.find('.nc-text-field').setValue('Milk')

    await wrapper.find('form').trigger('submit')
    const [input] = wrapper.emitted('add')![0]
    expect(input.deleteOnDone).toBe(false)
    expect(input.rrule).toBe('FREQ=DAILY;INTERVAL=2')
    expect(input.repeatFromCompletion).toBe(true)
  })

  it('does not report a recurrence that already matches the default', async () => {
    const wrapper = mountForm({
      itemDefaults: makeDefaults(recurrenceDefault('remember', 'once')),
      currentListId: 10,
    })
    await wrapper.find('.nc-text-field').setValue('Milk')
    // Pick One-time again — it already matches the list default, which the chip
    // already names rather than the neutral "Recurrence".
    await chipForKey(wrapper, 'One-time').trigger('click')
    await wrapper.find('.mock-one-time').trigger('click')

    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('remember-defaults')).toBeFalsy()
  })

  it('does not report the recurrence used when the list default is pinned', async () => {
    const wrapper = mountForm({
      itemDefaults: makeDefaults(recurrenceDefault('fixed', 'none')),
      currentListId: 10,
    })
    await wrapper.find('.nc-text-field').setValue('Milk')
    await chipForKey(wrapper, 'Recurrence').trigger('click')
    await wrapper.find('.mock-one-time').trigger('click')

    await wrapper.find('form').trigger('submit')
    expect(wrapper.emitted('remember-defaults')).toBeFalsy()
  })

  describe('item defaults', () => {
    it('starts every new item on the pinned store, category, labels and quantity', async () => {
      const wrapper = mountForm({
        itemDefaults: makeDefaults({
          stores: { mode: 'fixed', value: [3] },
          category: { mode: 'fixed', value: 5 },
          labels: { mode: 'fixed', value: [7] },
          quantity: { mode: 'fixed', value: '2' },
        }),
        currentListId: 10,
      })
      await wrapper.find('.nc-text-field').setValue('Milk')
      await wrapper.find('form').trigger('submit')
      await wrapper.find('.nc-text-field').setValue('Bread')
      await wrapper.find('form').trigger('submit')

      for (const [input] of wrapper.emitted('add')!) {
        expect(input.storeIds).toEqual([3])
        expect(input.categoryId).toBe(5)
        expect(input.labelIds).toEqual([7])
        expect(input.quantity).toBe('2')
      }
      expect(wrapper.emitted('remember-defaults')).toBeFalsy()
    })

    it('goes back to a pinned value after an item used something else', async () => {
      const wrapper = mountForm({
        itemDefaults: makeDefaults({ stores: { mode: 'fixed', value: [3] } }),
        currentListId: 10,
      })
      await chipForKey(wrapper, 'Stores').trigger('click')
      wrapper.findComponent({ name: 'StoreChipList' }).vm.$emit('update:modelValue', [4])
      await wrapper.find('.nc-text-field').setValue('Milk')
      await wrapper.find('form').trigger('submit')
      await wrapper.find('.nc-text-field').setValue('Bread')
      await wrapper.find('form').trigger('submit')

      const adds = wrapper.emitted('add')!
      expect(adds[0]![0].storeIds).toEqual([4])
      expect(adds[1]![0].storeIds).toEqual([3])
    })

    it('remembers the store used and starts the next item on it', async () => {
      const wrapper = mountForm({
        itemDefaults: makeDefaults({ stores: { mode: 'remember', value: [3] } }),
        currentListId: 10,
      })
      await chipForKey(wrapper, 'Stores').trigger('click')
      wrapper.findComponent({ name: 'StoreChipList' }).vm.$emit('update:modelValue', [4])
      await wrapper.find('.nc-text-field').setValue('Milk')
      await wrapper.find('form').trigger('submit')

      expect(wrapper.emitted('remember-defaults')![0]).toEqual([{ stores: { value: [4] } }, 10])
      // The parent stores the write-back on the list.
      await wrapper.setProps({
        itemDefaults: makeDefaults({ stores: { mode: 'remember', value: [4] } }),
      })

      await wrapper.find('.nc-text-field').setValue('Bread')
      await wrapper.find('form').trigger('submit')
      const adds = wrapper.emitted('add')!
      expect(adds[1]![0].storeIds).toEqual([4])
      // Same store again: nothing new to remember.
      expect(wrapper.emitted('remember-defaults')).toHaveLength(1)
    })

    it('leaves fields without a default empty after an add', async () => {
      const wrapper = mountForm({ itemDefaults: makeDefaults(), currentListId: 10 })
      await chipForKey(wrapper, 'Quantity').trigger('click')
      await wrapper.find('.mock-quantity-input').setValue('3')
      await wrapper.find('.nc-text-field').setValue('Milk')
      await wrapper.find('form').trigger('submit')
      await wrapper.find('.nc-text-field').setValue('Bread')
      await wrapper.find('form').trigger('submit')

      const adds = wrapper.emitted('add')!
      expect(adds[0]![0].quantity).toBe('3')
      expect(adds[1]![0].quantity).toBeNull()
    })
  })

  it('toggling Multiple swaps the name input for a textarea and shows a hint', async () => {
    const wrapper = mountForm()
    expect(wrapper.find('.nc-text-field').exists()).toBe(true)
    expect(wrapper.find('.nc-text-area').exists()).toBe(false)

    await wrapper.find('.nc-checkbox input').setValue(true)

    expect(wrapper.find('.nc-text-field').exists()).toBe(false)
    expect(wrapper.find('.nc-text-area').exists()).toBe(true)
    expect(wrapper.text()).toContain('Separate items by new lines')
  })

  it('emits one add event per non-empty line when Multiple is on', async () => {
    const wrapper = mountForm()
    await wrapper.find('.nc-checkbox input').setValue(true)
    await wrapper.find('.nc-text-area').setValue('Milk\nEggs\n\n   \nBread\n')

    await wrapper.find('form').trigger('submit')

    const events = wrapper.emitted('add')!
    expect(events).toHaveLength(3)
    const names = events.map((e) => (e[0] as ItemInput).name)
    expect(names).toEqual(['Milk', 'Eggs', 'Bread'])
  })

  it('submit is disabled in Multiple mode when no non-empty lines are present', async () => {
    const wrapper = mountForm()
    await wrapper.find('.nc-checkbox input').setValue(true)
    await wrapper.find('.nc-text-area').setValue('   \n\n  ')
    const submitBtn = wrapper.findAll('.nc-button').find((b) => b.attributes('type') === 'submit')!
    expect(submitBtn.attributes('disabled')).toBeDefined()
  })

  it('resets the open section and inputs after submit', async () => {
    const wrapper = mountForm()
    await wrapper.find('.nc-text-field').setValue('Milk')
    await chipForKey(wrapper, 'Quantity').trigger('click')
    await wrapper.find('.mock-quantity-input').setValue('2 L')

    await wrapper.find('form').trigger('submit')

    // Section closes
    expect(wrapper.find('.mock-quantity-input').exists()).toBe(false)
    // Name field is cleared
    expect((wrapper.find('.nc-text-field').element as HTMLInputElement).value).toBe('')
  })

  describe('reuse suggestions', () => {
    const candidates = [
      makeItem({ id: 1, name: 'Milk' }),
      makeItem({ id: 2, name: 'Almond Milk' }),
      makeItem({ id: 3, name: 'Milk Chocolate' }),
      makeItem({ id: 4, name: 'Organic Eggs' }),
    ]

    it('shows matching suggestions while typing a single item name, ranked best-first', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      expect(wrapper.find('.checklist-add__suggestions').exists()).toBe(true)
      const rows = wrapper.findAll('.mock-item-row')
      expect(rows.length).toBeGreaterThan(0)
      expect(rows[0].text()).toBe('Milk')
    })

    it('ranks "Organic milk" with Milk as the top match (parity requirement)', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('Organic milk')
      const rows = wrapper.findAll('.mock-item-row')
      expect(rows.length).toBeGreaterThan(0)
      expect(rows[0].text()).toBe('Milk')
    })

    it('shows no suggestions when the query is empty', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('')
      expect(wrapper.find('.checklist-add__suggestions').exists()).toBe(false)
    })

    it('shows no suggestions in Multiple mode', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-checkbox input').setValue(true)
      await wrapper.find('.nc-text-area').setValue('milk')
      expect(wrapper.find('.checklist-add__suggestions').exists()).toBe(false)
    })

    it('hides suggestions while a meta tray is open', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      expect(wrapper.find('.checklist-add__suggestions').exists()).toBe(true)
      await chipForKey(wrapper, 'Quantity').trigger('click')
      expect(wrapper.find('.checklist-add__suggestions').exists()).toBe(false)
    })

    it('does not suggest items from other lists', async () => {
      const wrapper = mountForm({
        reuseCandidates: [makeItem({ id: 9, name: 'Milk', listId: 999 })],
        currentListId: 10,
      })
      await wrapper.find('.nc-text-field').setValue('milk')
      expect(wrapper.find('.checklist-add__suggestions').exists()).toBe(false)
    })

    it('emits reuse-existing with the tapped item', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      await wrapper.find('.mock-item-row').trigger('click')
      expect(wrapper.emitted('reuse-existing')).toBeTruthy()
      expect((wrapper.emitted('reuse-existing')![0][0] as ChecklistItem).name).toBe('Milk')
    })
  })

  describe('archived and template suggestions', () => {
    const candidates = [makeItem({ id: 1, name: 'Milk', listId: 10 })]

    function suggestionsWith(
      archived: ChecklistItem[],
      templates: { item: ChecklistItem; templates: { id: number; name: string }[] }[] = [],
    ) {
      archivedMocks.listSuggestions.mockResolvedValue({ archived, templates })
    }

    function fromTemplate(item: Partial<ChecklistItem>, name = 'Weekly') {
      return { item: makeItem({ listId: 50, ...item }), templates: [{ id: 50, name }] }
    }

    afterEach(() => {
      archivedMocks.suggestArchivedItems.value = false
      archivedMocks.listSuggestions.mockReset()
      archivedMocks.listSuggestions.mockResolvedValue({ archived: [], templates: [] })
    })

    it('asks for archived items only when the pref is on', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      await flushPromises()
      expect(archivedMocks.listSuggestions).toHaveBeenCalledWith(1, 10, false)
      expect(wrapper.findAll('.mock-item-row')).toHaveLength(1)
    })

    it('lazily fetches archived items for the target list and folds them into the matches', async () => {
      archivedMocks.suggestArchivedItems.value = true
      suggestionsWith([makeItem({ id: 20, name: 'Milk Powder', listId: 10, archivedAt: 123 })])
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      await flushPromises()
      expect(archivedMocks.listSuggestions).toHaveBeenCalledWith(1, 10, true)
      const names = wrapper.findAll('.mock-item-row').map((r) => r.text())
      expect(names).toEqual(['Milk', 'Milk Powder'])
    })

    it('fetches only once across repeated searches on the same list', async () => {
      archivedMocks.suggestArchivedItems.value = true
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('mil')
      await flushPromises()
      await wrapper.find('.nc-text-field').setValue('milk')
      await flushPromises()
      expect(archivedMocks.listSuggestions).toHaveBeenCalledTimes(1)
    })

    it('fetches again when the archived-suggestions pref changes', async () => {
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      await flushPromises()
      archivedMocks.suggestArchivedItems.value = true
      await flushPromises()
      expect(archivedMocks.listSuggestions).toHaveBeenLastCalledWith(1, 10, true)
    })

    it('ranks template matches after the list’s own, badged with their template', async () => {
      archivedMocks.suggestArchivedItems.value = true
      suggestionsWith(
        [makeItem({ id: 20, name: 'Milk Powder', listId: 10, archivedAt: 123 })],
        [
          fromTemplate({ id: 30, name: 'Milk' }),
          fromTemplate({ id: 31, name: 'Oat milk' }, 'Party'),
        ],
      )
      const wrapper = mountForm({ reuseCandidates: candidates, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      await flushPromises()
      const rows = wrapper.findAll('.mock-item-row')
      // The template's "Milk" is hidden: the list already has one.
      expect(rows.map((r) => r.text())).toEqual(['Milk', 'Milk Powder', 'Oat milk'])
      expect(rows[2].attributes('data-templates')).toBe('Party')
      expect(rows[0].attributes('data-templates')).toBeUndefined()
    })

    it('shares one limit of six between the list and its templates', async () => {
      suggestionsWith(
        [],
        [1, 2, 3, 4].map((n) => fromTemplate({ id: 30 + n, name: `Milk ${n}` })),
      )
      const own = [1, 2, 3, 4].map((n) => makeItem({ id: n, name: `Milk own ${n}`, listId: 10 }))
      const wrapper = mountForm({ reuseCandidates: own, currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk')
      await flushPromises()
      const rows = wrapper.findAll('.mock-item-row')
      expect(rows).toHaveLength(6)
      expect(rows.filter((r) => r.attributes('data-templates'))).toHaveLength(2)
    })

    it('emits pick-template-item when a template row is tapped', async () => {
      suggestionsWith([], [fromTemplate({ id: 30, name: 'Bread' })])
      const wrapper = mountForm({ reuseCandidates: [], currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('bread')
      await flushPromises()
      await wrapper.find('.mock-item-row').trigger('click')
      expect(wrapper.emitted('reuse-existing')).toBeFalsy()
      const [item, targetListId] = wrapper.emitted('pick-template-item')![0]
      expect((item as ChecklistItem).id).toBe(30)
      expect(targetListId).toBe(10)
    })

    it('emits reuse-existing with the archived item when it is tapped', async () => {
      archivedMocks.suggestArchivedItems.value = true
      suggestionsWith([makeItem({ id: 20, name: 'Milk Powder', listId: 10, archivedAt: 123 })])
      const wrapper = mountForm({ reuseCandidates: [], currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('milk powder')
      await flushPromises()
      await wrapper.find('.mock-item-row').trigger('click')
      const emitted = wrapper.emitted('reuse-existing')
      expect(emitted).toBeTruthy()
      expect((emitted![0][0] as ChecklistItem).archivedAt).toBe(123)
    })
  })

  describe('barcode fill preferences', () => {
    const resolved = {
      ean: '4001724819103',
      name: 'Chocolate Bar',
      brand: null,
      category: 'Snacks',
      imageUrl: 'https://example.test/product.jpg',
      provider: 'openfoodfacts',
      names: null,
    }

    let fetchMock: ReturnType<typeof vi.fn>

    beforeEach(() => {
      categoryMocks.categories = [{ id: 7, name: 'Snacks' }]
      fetchMock = vi.fn().mockResolvedValue({ ok: false })
      vi.stubGlobal('fetch', fetchMock)
    })

    afterEach(() => {
      categoryMocks.categories = []
      Object.assign(barcodeFillMocks.barcodeFill, { name: true, category: true, image: true })
      vi.unstubAllGlobals()
    })

    async function resolveBarcode(wrapper: ReturnType<typeof mountForm>) {
      wrapper
        .findComponent({ name: 'BarcodeLookupDialog' })
        .vm.$emit('resolved', resolved.ean, resolved)
      await flushPromises()
    }

    it('fills name, category and image when every field is enabled', async () => {
      const wrapper = mountForm({ currentListId: 10 })
      await resolveBarcode(wrapper)
      expect((wrapper.find('.nc-text-field').element as HTMLInputElement).value).toBe(
        'Chocolate Bar',
      )
      expect(chipForKey(wrapper, 'Snacks').exists()).toBe(true)
      expect(fetchMock).toHaveBeenCalledWith(resolved.imageUrl)
    })

    it('leaves the typed name untouched when name filling is disabled', async () => {
      barcodeFillMocks.barcodeFill.name = false
      const wrapper = mountForm({ currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('Own wording')
      await resolveBarcode(wrapper)
      expect((wrapper.find('.nc-text-field').element as HTMLInputElement).value).toBe('Own wording')
      // The other details still fill in.
      expect(chipForKey(wrapper, 'Snacks').exists()).toBe(true)
    })

    it('skips the category match when category filling is disabled', async () => {
      barcodeFillMocks.barcodeFill.category = false
      const wrapper = mountForm({ currentListId: 10 })
      await resolveBarcode(wrapper)
      expect(chipForKey(wrapper, 'Snacks')).toBeUndefined()
      expect(chipForKey(wrapper, 'Category').exists()).toBe(true)
    })

    it('never downloads the product image when image filling is disabled', async () => {
      barcodeFillMocks.barcodeFill.image = false
      const wrapper = mountForm({ currentListId: 10 })
      await resolveBarcode(wrapper)
      expect(fetchMock).not.toHaveBeenCalled()
    })

    it('still records the scanned barcode when every detail is disabled', async () => {
      Object.assign(barcodeFillMocks.barcodeFill, { name: false, category: false, image: false })
      const wrapper = mountForm({ currentListId: 10 })
      await resolveBarcode(wrapper)
      expect(chipForKey(wrapper, 'Barcode attached').exists()).toBe(true)
    })

    describe('name suggestions', () => {
      const branded = {
        ...resolved,
        name: 'Resolve OxiClean Original',
        category: null,
        names: { productName: 'Original', genericName: 'Stain remover', brands: ['Resolve'] },
      }

      function nameField(wrapper: ReturnType<typeof mountForm>) {
        return wrapper.find('.nc-text-field').element as HTMLInputElement
      }

      function nameChips(wrapper: ReturnType<typeof mountForm>) {
        return wrapper.findAll('.checklist-add__name-chips .pantry-chip').map((c) => c.text())
      }

      it('fills the branded name and offers the other names as chips', async () => {
        const wrapper = mountForm({ currentListId: 10 })
        wrapper
          .findComponent({ name: 'BarcodeLookupDialog' })
          .vm.$emit('resolved', branded.ean, branded, null)
        await flushPromises()
        expect(nameField(wrapper).value).toBe('Resolve OxiClean Original')
        expect(nameChips(wrapper)).toEqual([
          'Resolve OxiClean Original',
          'Original',
          'Stain remover',
        ])
      })

      it("prefers the house's own name and category", async () => {
        categoryMocks.categories = [
          { id: 7, name: 'Snacks' },
          { id: 8, name: 'Cleaning' },
        ]
        const wrapper = mountForm({ currentListId: 10 })
        wrapper
          .findComponent({ name: 'BarcodeLookupDialog' })
          .vm.$emit('resolved', branded.ean, branded, { name: 'OxiClean', categoryId: 8 })
        await flushPromises()
        expect(nameField(wrapper).value).toBe('OxiClean')
        expect(nameChips(wrapper)[0]).toBe('OxiClean')
        expect(chipForKey(wrapper, 'Cleaning').exists()).toBe(true)
      })

      it('fills from the house when the product database does not know it', async () => {
        const wrapper = mountForm({ currentListId: 10 })
        wrapper
          .findComponent({ name: 'BarcodeLookupDialog' })
          .vm.$emit('resolved', branded.ean, null, { name: 'Homemade jam', categoryId: null })
        await flushPromises()
        expect(nameField(wrapper).value).toBe('Homemade jam')
        expect(nameChips(wrapper)).toEqual([])
      })

      it('swaps the name when a chip is tapped', async () => {
        const wrapper = mountForm({ currentListId: 10 })
        wrapper
          .findComponent({ name: 'BarcodeLookupDialog' })
          .vm.$emit('resolved', branded.ean, branded, null)
        await flushPromises()
        await wrapper.findAll('.checklist-add__name-chips .pantry-chip')[2]!.trigger('click')
        expect(nameField(wrapper).value).toBe('Stain remover')
      })

      it('hides the chips once a name of your own is typed', async () => {
        const wrapper = mountForm({ currentListId: 10 })
        wrapper
          .findComponent({ name: 'BarcodeLookupDialog' })
          .vm.$emit('resolved', branded.ean, branded, null)
        await flushPromises()
        await wrapper.find('.nc-text-field').setValue('Laundry booster')
        expect(nameChips(wrapper)).toEqual([])
      })

      it('offers no chips when name filling is disabled', async () => {
        barcodeFillMocks.barcodeFill.name = false
        const wrapper = mountForm({ currentListId: 10 })
        wrapper
          .findComponent({ name: 'BarcodeLookupDialog' })
          .vm.$emit('resolved', branded.ean, branded, null)
        await flushPromises()
        expect(nameChips(wrapper)).toEqual([])
      })
    })
  })

  describe('smart input', () => {
    beforeEach(() => {
      categoryMocks.categories = [{ id: 2, name: 'Dairy' }]
      smartInputMocks.index.value = mergeMemory(
        emptyMemoryIndex(),
        [{ nameKey: 'milk', categoryId: 2, uses: 3, rejections: 0, updatedAt: 1 }],
        [{ listId: 10, nameKey: 'eggs', quantity: '6', updatedAt: 1 }],
      )
    })

    afterEach(() => {
      categoryMocks.categories = []
      smartInputMocks.index.value = emptyMemoryIndex()
      smartInputMocks.smartInput.value = true
    })

    async function submit(wrapper: ReturnType<typeof mountForm>, text: string) {
      await wrapper.find('.nc-text-field').setValue(text)
      await wrapper.find('form').trigger('submit')
      return wrapper.emitted('add')!.at(-1)![0] as ItemInput
    }

    it('splits the typed amount off the name', async () => {
      const input = await submit(mountForm({ currentListId: 10 }), '2 L milk')

      expect(input.name).toBe('milk')
      expect(input.quantity).toBe('2 L')
    })

    it('adds the remembered category and amount the person kept', async () => {
      const wrapper = mountForm({ currentListId: 10 })

      expect((await submit(wrapper, 'Milk')).categoryId).toBe(2)
      expect((await submit(wrapper, 'Eggs')).quantity).toBe('6')
    })

    it('sends a dropped category as rejected and leaves it off', async () => {
      const wrapper = mountForm({ currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('Milk')
      await chipForKey(wrapper, 'Dairy').trigger('click')

      const input = await submit(wrapper, 'Milk')

      expect(input.categoryId).toBeNull()
      expect(input.suggestionRejected).toEqual({ categoryId: 2 })
    })

    it('keeps the amount in the name once its chip is dropped', async () => {
      const wrapper = mountForm({ currentListId: 10 })
      await wrapper.find('.nc-text-field').setValue('2 L milk')
      await chipForKey(wrapper, '2 L').trigger('click')

      const input = await submit(wrapper, '2 L milk')

      expect(input.name).toBe('2 L milk')
      expect(input.quantity).toBeNull()
      expect(input).not.toHaveProperty('suggestionRejected')
    })

    it("never guesses over the list's default category", async () => {
      const wrapper = mountForm({
        currentListId: 10,
        itemDefaults: makeDefaults({ category: { mode: 'fixed', value: 5 } }),
      })
      await wrapper.find('.nc-text-field').setValue('Milk')

      expect(chipForKey(wrapper, 'Dairy')).toBeUndefined()
      expect((await submit(wrapper, 'Milk')).categoryId).toBe(5)
    })

    it('guesses per line when adding several items', async () => {
      const wrapper = mountForm({ currentListId: 10 })
      await wrapper.find('.nc-checkbox input').setValue(true)
      await wrapper.find('.nc-text-area').setValue('2 L milk\nEggs')
      await wrapper.find('form').trigger('submit')

      const [milk, eggs] = wrapper.emitted('add')!.map((e) => e[0] as ItemInput)
      expect(milk).toMatchObject({ name: 'milk', quantity: '2 L', categoryId: 2 })
      expect(eggs).toMatchObject({ name: 'Eggs', quantity: '6', categoryId: null })
    })

    describe("a template's amount", () => {
      beforeEach(() => {
        archivedMocks.listSuggestions.mockResolvedValue({
          archived: [],
          templates: [
            { item: makeItem({ id: 60, listId: 50, name: 'Milk', quantity: '4' }), templates: [] },
            { item: makeItem({ id: 61, listId: 50, name: 'Eggs', quantity: '12' }), templates: [] },
          ],
        })
      })

      afterEach(() => {
        archivedMocks.listSuggestions.mockReset()
        archivedMocks.listSuggestions.mockResolvedValue({ archived: [], templates: [] })
      })

      async function submitLoaded(wrapper: ReturnType<typeof mountForm>, text: string) {
        await wrapper.find('.nc-text-field').setValue(text)
        await flushPromises()
        return submit(wrapper, text)
      }

      it('is offered for an item the list has no amount for', async () => {
        const wrapper = mountForm({ currentListId: 10 })

        expect((await submitLoaded(wrapper, 'Milk')).quantity).toBe('4')
        expect((await submitLoaded(wrapper, 'Eggs')).quantity).toBe('6')
        expect((await submitLoaded(wrapper, '2 Milk')).quantity).toBe('2')
      })

      it('is offered on every line when adding several items', async () => {
        const wrapper = mountForm({ currentListId: 10 })
        await wrapper.find('.nc-checkbox input').setValue(true)
        await wrapper.find('.nc-text-area').setValue('Milk\nBread')
        await flushPromises()
        await wrapper.find('form').trigger('submit')

        const [milk, bread] = wrapper.emitted('add')!.map((e) => e[0] as ItemInput)
        expect(milk.quantity).toBe('4')
        expect(bread.quantity).toBeNull()
      })

      it('is never offered on an inventory, where the amount is how much is on hand', async () => {
        const Host = defineComponent({
          setup() {
            provideListKind(computed(() => 'inventory' as const))
            return () =>
              h(ChecklistAddForm, {
                houseId: 1,
                adding: false,
                itemDefaults: null,
                currentListId: 10,
              })
          },
        })
        const wrapper = mount(Host)
        await wrapper.find('.nc-text-field').setValue('Milk')
        await flushPromises()
        await wrapper.find('form').trigger('submit')

        const input = wrapper.findComponent(ChecklistAddForm).emitted('add')![0][0] as ItemInput
        expect(input.quantity).toBeNull()
      })
    })

    it('leaves the text alone when smart input is off', async () => {
      smartInputMocks.smartInput.value = false

      const input = await submit(mountForm({ currentListId: 10 }), '2 L milk')

      expect(input).toMatchObject({ name: '2 L milk', quantity: null, categoryId: null })
    })
  })
})
