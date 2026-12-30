import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

import { createIconMock, nextcloudL10nMock } from '@/test-utils'
import type { ChecklistItem } from '@/api/types'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
vi.mock('@nextcloud/dialogs', () => ({ showInfo: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@icons/Upload.vue', () => createIconMock('UploadIcon'))
vi.mock('@icons/Delete.vue', () => createIconMock('DeleteIcon'))

vi.mock('@nextcloud/vue/components/NcDialog', () => ({
  default: {
    name: 'NcDialog',
    template: '<div class="nc-dialog"><slot /><slot name="actions" /></div>',
    props: ['name', 'open', 'size'],
  },
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({
  default: {
    name: 'NcButton',
    template:
      '<button class="nc-button" :disabled="disabled" :type="type"><slot name="icon" /><slot /></button>',
    props: ['variant', 'form', 'type', 'disabled'],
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
// MarkdownEditor (rendered for the description) imports NcCheckboxRadioSwitch;
// mock it so the real component's CSS import isn't pulled into the test env.
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({
  default: {
    name: 'NcCheckboxRadioSwitch',
    template: '<label class="nc-switch"><slot /></label>',
    props: ['modelValue', 'type'],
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
vi.mock('@/components/ImageSourceMenu', () => ({
  default: { name: 'ImageSourceMenu', template: '<div />', props: ['label', 'variant'] },
}))
vi.mock('@/components/ItemPricesEditor', () => ({
  default: {
    name: 'ItemPricesEditor',
    template: '<div class="mock-prices-editor" />',
    props: ['modelValue', 'houseId', 'defaultCurrency'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/ItemCustomFieldsEditor', () => ({
  default: {
    name: 'ItemCustomFieldsEditor',
    template: '<div class="mock-custom-fields-editor" />',
    props: ['modelValue', 'houseId', 'listId'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/AutoResizeTextarea', () => ({
  AutoResizeTextarea: {
    name: 'AutoResizeTextarea',
    template:
      '<textarea class="nc-text-area" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    props: ['modelValue', 'label', 'placeholder', 'autocomplete'],
    emits: ['update:modelValue'],
    methods: {
      getTextareaEl(): HTMLTextAreaElement | null {
        const el = (this as unknown as { $el: HTMLElement | undefined }).$el
        if (!el) return null
        return el.tagName === 'TEXTAREA'
          ? (el as HTMLTextAreaElement)
          : el.querySelector('textarea')
      },
      resize() {},
    },
  },
}))
vi.mock('@/components/RecurrenceEditor', () => ({
  default: {
    name: 'RecurrenceEditor',
    template: '<div class="mock-recurrence-editor" />',
    props: ['open', 'modelValue', 'fromCompletion'],
  },
  RecurrenceForm: {
    name: 'RecurrenceForm',
    template: '<div class="mock-recurrence-form" />',
    props: ['modelValue', 'fromCompletion'],
    emits: ['update:modelValue', 'update:fromCompletion'],
  },
}))
vi.mock('@/components/QuantityInput', () => ({
  default: {
    name: 'QuantityInput',
    template:
      '<input class="nc-text-field" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    props: ['modelValue'],
    emits: ['update:modelValue'],
  },
}))
vi.mock('@/components/CategoryChipList', () => ({
  default: {
    name: 'CategoryChipList',
    template: '<div class="mock-category-chip-list" />',
    props: ['modelValue', 'houseId', 'listId'],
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
vi.mock('@/components/StockLink/StockLinkCard.vue', () => ({
  default: {
    name: 'StockLinkCard',
    template: '<div class="stock-link-card-stub">{{ restockChecklistName }}</div>',
    props: ['item', 'houseId', 'restockChecklistName', 'disabled'],
    emits: ['link', 'unlink', 'auto-link'],
  },
}))
vi.mock('@/components/TemplateAttachments', () => ({
  UpdateTemplateAction: {
    name: 'UpdateTemplateAction',
    template: '<div class="update-template-stub" />',
    props: ['item', 'houseId', 'kind'],
  },
}))
vi.mock('@/composables/useCustomFields', async () => {
  const { ref } = await import('vue')
  const items = ref([])
  return {
    useCustomFields: () => ({ items, load: vi.fn().mockResolvedValue(undefined) }),
  }
})
vi.mock('@/api/images', () => ({
  itemImagePreviewUrl: (houseId: number, fileId: number, owner: string, size: number) =>
    `/preview/${houseId}/${fileId}/${owner}/${size}`,
}))

import { defineComponent, h, ref } from 'vue'
import ChecklistItemEditDialog from './ChecklistItemEditDialog.vue'
import { provideListKind } from '@/composables/useListKind'

function makeItem(overrides: Partial<ChecklistItem> = {}): ChecklistItem {
  return {
    id: 42,
    listId: 1,
    name: 'Milk',
    description: 'Whole milk',
    categoryId: 3,
    storeIds: [],
    labelIds: [],
    quantity: '2 L',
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

const defaultProps = {
  open: true,
  item: makeItem(),
  houseId: 10,
  saving: false,
}

describe('ChecklistItemEditDialog', () => {
  it('renders edit form with item values pre-filled', () => {
    const wrapper = mount(ChecklistItemEditDialog, { props: defaultProps })
    const textFields = wrapper.findAll('.nc-text-field')
    expect((textFields[0].element as HTMLInputElement).value).toBe('Milk')
    expect((wrapper.find('.nc-text-area').element as HTMLTextAreaElement).value).toBe('Whole milk')
    expect((textFields[1].element as HTMLInputElement).value).toBe('2 L')
  })

  it('save button is disabled when name is empty', async () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: { ...defaultProps, item: makeItem({ name: '' }) },
    })
    const saveButton = wrapper.findAll('.nc-button').find((b) => b.text() === 'Save')!
    expect(saveButton.attributes('disabled')).toBeDefined()
  })

  it('save button is disabled when saving prop is true', () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: { ...defaultProps, saving: true },
    })
    const saveButton = wrapper.findAll('.nc-button').find((b) => b.text() === 'Save')!
    expect(saveButton.attributes('disabled')).toBeDefined()
  })

  it('emits save with patch, null image, and no clear on submit', async () => {
    const wrapper = mount(ChecklistItemEditDialog, { props: defaultProps })
    await wrapper.find('#pantry-edit-item-form').trigger('submit')
    expect(wrapper.emitted('save')).toBeTruthy()
    const [itemId, patch, pendingImage, clearImage] = wrapper.emitted('save')![0] as [
      number,
      Record<string, unknown>,
      File | null,
      boolean,
    ]
    expect(itemId).toBe(42)
    expect(patch.name).toBe('Milk')
    expect(patch.description).toBe('Whole milk')
    expect(patch.quantity).toBe('2 L')
    expect(pendingImage).toBeNull()
    expect(clearImage).toBe(false)
  })

  function barcodeField(wrapper: ReturnType<typeof mount>) {
    return wrapper.find('input[placeholder="e.g. 4006381333931"]')
  }

  it('pre-fills the barcode and emits the edited value on save', async () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: { ...defaultProps, item: makeItem({ barcode: '7290000000001' }) },
    })
    expect((barcodeField(wrapper).element as HTMLInputElement).value).toBe('7290000000001')
    await barcodeField(wrapper).setValue(' 4006381333931 ')
    await wrapper.find('#pantry-edit-item-form').trigger('submit')
    const patch = wrapper.emitted('save')![0][1] as Record<string, unknown>
    expect(patch.barcode).toBe('4006381333931')
  })

  it('emits an empty barcode when the field is cleared', async () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: { ...defaultProps, item: makeItem({ barcode: '7290000000001' }) },
    })
    await barcodeField(wrapper).setValue('')
    await wrapper.find('#pantry-edit-item-form').trigger('submit')
    const patch = wrapper.emitted('save')![0][1] as Record<string, unknown>
    expect(patch.barcode).toBe('')
  })

  it('edits an inventory item through the Stock card instead of Quantity', async () => {
    const saves: unknown[][] = []
    const Host = defineComponent({
      setup() {
        provideListKind(ref('inventory'))
        return () =>
          h(ChecklistItemEditDialog, {
            ...defaultProps,
            item: makeItem({
              name: 'Eggs',
              quantity: '4',
              stockMode: 'count',
              stockLevel: 'full',
              target: '12 eggs',
              reorderPoint: null,
            }),
            onSave: (...args: unknown[]) => saves.push(args),
          })
      },
    })
    const wrapper = mount(Host)

    expect(wrapper.find('.stock-card').exists()).toBe(true)
    const levelButton = wrapper.findAll('.stock-card__mode').find((b) => b.text() === 'Level')!
    await levelButton.trigger('click')
    await wrapper.find('#pantry-edit-item-form').trigger('submit')

    expect(saves[0][1]).toMatchObject({
      quantity: '8 eggs',
      stockMode: 'level',
      stockLevel: 'low',
      target: '12 eggs',
      reorderPoint: '',
    })
  })

  it('sets Keeps N days through the Expiry card, and only what changed', async () => {
    const saves: unknown[][] = []
    const Host = defineComponent({
      setup() {
        provideListKind(ref('inventory'))
        return () =>
          h(ChecklistItemEditDialog, {
            ...defaultProps,
            item: makeItem({
              name: 'Milk',
              quantity: '1',
              stockMode: 'count',
              stockLevel: 'full',
              target: '1',
              reorderPoint: null,
              expiresAt: null,
              shelfLifeDays: null,
            }),
            onSave: (...args: unknown[]) => saves.push(args),
          })
      },
    })
    const wrapper = mount(Host)

    expect(wrapper.find('.expiry-card').exists()).toBe(true)
    await wrapper.find('[data-testid="expiry-mode-days"]').trigger('click')
    await wrapper.find('[data-testid="expiry-days"]').setValue('7')
    expect(wrapper.find('[data-testid="expiry-summary"]').text()).toMatch(
      /^Good until .+\. Each restock renews it to 7 days from that day\.$/,
    )
    await wrapper.find('#pantry-edit-item-form').trigger('submit')

    expect(saves[0][1]).toMatchObject({ shelfLifeDays: 7 })
    expect(saves[0][1]).not.toHaveProperty('expiresAt')
  })

  it('emits update:open false on cancel click', async () => {
    const wrapper = mount(ChecklistItemEditDialog, { props: defaultProps })
    const cancelButton = wrapper.findAll('.nc-button').find((b) => b.text() === 'Cancel')!
    await cancelButton.trigger('click')
    expect(wrapper.emitted('update:open')).toBeTruthy()
    expect(wrapper.emitted('update:open')![0]).toEqual([false])
  })

  it('shows server image preview when item has imageFileId', () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: {
        ...defaultProps,
        item: makeItem({ imageFileId: 99, imageUploadedBy: 'admin' }),
      },
    })
    const img = wrapper.find('.edit-item-form__image-preview')
    expect(img.exists()).toBe(true)
    expect(img.attributes('src')).toBe('/preview/10/99/admin/96')
  })

  it('does not show image preview when no imageFileId', () => {
    const wrapper = mount(ChecklistItemEditDialog, { props: defaultProps })
    expect(wrapper.find('.edit-item-form__image-preview').exists()).toBe(false)
  })

  it('hides image after clicking remove and emits clearImage true on save', async () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: {
        ...defaultProps,
        item: makeItem({ imageFileId: 99, imageUploadedBy: 'admin' }),
      },
    })
    expect(wrapper.find('.edit-item-form__image-preview').exists()).toBe(true)
    const removeButton = wrapper.findAll('.nc-button').find((b) => b.text() === 'Remove image')!
    await removeButton.trigger('click')
    expect(wrapper.find('.edit-item-form__image-preview').exists()).toBe(false)

    await wrapper.find('#pantry-edit-item-form').trigger('submit')
    const [, , pendingImage, clearImage] = wrapper.emitted('save')![0] as [
      number,
      Record<string, unknown>,
      File | null,
      boolean,
    ]
    expect(pendingImage).toBeNull()
    expect(clearImage).toBe(true)
  })

  it('shows description field', () => {
    const wrapper = mount(ChecklistItemEditDialog, { props: defaultProps })
    expect(wrapper.find('.nc-text-area').exists()).toBe(true)
  })

  it('pre-fills item type from item.deleteOnDone and emits it on save', async () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: { ...defaultProps, item: makeItem({ deleteOnDone: true }) },
    })
    const selector = wrapper.find('.mock-item-type-selector')
    expect(selector.attributes('data-delete-on-done')).toBe('true')

    await wrapper.find('#pantry-edit-item-form').trigger('submit')
    const [, patch] = wrapper.emitted('save')![0]
    expect(patch.deleteOnDone).toBe(true)
  })

  it('picks "One-time" and emits updated deleteOnDone on save', async () => {
    const wrapper = mount(ChecklistItemEditDialog, { props: defaultProps })
    await wrapper.find('.mock-one-time').trigger('click')

    await wrapper.find('#pantry-edit-item-form').trigger('submit')
    const [, patch] = wrapper.emitted('save')![0]
    expect(patch.deleteOnDone).toBe(true)
  })

  it('picks "Staple" and clears rrule/deleteOnDone on save', async () => {
    const wrapper = mount(ChecklistItemEditDialog, {
      props: { ...defaultProps, item: makeItem({ deleteOnDone: true }) },
    })
    await wrapper.find('.mock-staple').trigger('click')

    await wrapper.find('#pantry-edit-item-form').trigger('submit')
    const [, patch] = wrapper.emitted('save')![0]
    expect(patch.deleteOnDone).toBe(false)
    expect(patch.rrule).toBeNull()
  })

  describe('Shopping list card', () => {
    const row = {
      itemId: 50,
      name: 'Eggs',
      quantity: null,
      listId: 3,
      listName: 'Groceries',
      listColor: null,
      state: 'open' as const,
    }

    function mountFor(kind: 'inventory' | 'checklist', extra: Partial<ChecklistItem> = {}) {
      const events: unknown[][] = []
      const Host = defineComponent({
        setup() {
          provideListKind(ref(kind))
          return () =>
            h(ChecklistItemEditDialog, {
              ...defaultProps,
              item: makeItem({
                stockMode: 'count',
                stockLevel: 'full',
                target: '12',
                reorderPoint: null,
                autoLink: true,
                stockLink: null,
                linkCandidates: [],
                ...extra,
              }),
              onLink: (...args: unknown[]) => events.push(['link', ...args]),
              onUnlink: (...args: unknown[]) => events.push(['unlink', ...args]),
              onAutoLink: (...args: unknown[]) => events.push(['auto-link', ...args]),
            })
        },
      })
      return { wrapper: mount(Host), events }
    }

    it('shows the card on inventory items only', () => {
      expect(mountFor('inventory').wrapper.find('.stock-link-card-stub').exists()).toBe(true)
      expect(mountFor('checklist').wrapper.find('.stock-link-card-stub').exists()).toBe(false)
    })

    it('passes on what the card changes, with the item', () => {
      const { wrapper, events } = mountFor('inventory', { stockLink: row })
      const card = wrapper.findComponent({ name: 'StockLinkCard' })

      card.vm.$emit('link', row)
      card.vm.$emit('unlink')
      card.vm.$emit('auto-link', true)

      expect(events.map(([name, item, arg]) => [name, (item as ChecklistItem).id, arg])).toEqual([
        ['link', 42, row],
        ['unlink', 42, undefined],
        ['auto-link', 42, true],
      ])
    })
  })
})
