import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'

import { nextcloudL10nMock } from '@/test-utils'
import type { ChecklistItem, TemplateItemUpdate } from '@/api/types'

const getTemplateItemUpdates = vi.fn()
const updateTemplateItem = vi.fn()

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@/api/lists', () => ({
  listApi: () => ({ getTemplateItemUpdates, updateTemplateItem }),
}))
vi.mock('@/composables/useCategories', () => ({
  useCategories: () => ({ items: ref([{ id: 7, name: 'Dairy' }]), load: vi.fn() }),
}))
vi.mock('@/composables/useStores', () => ({
  useStores: () => ({ items: ref([]), load: vi.fn() }),
}))
vi.mock('@/composables/useLabels', () => ({
  useLabels: () => ({ items: ref([]), load: vi.fn() }),
}))
vi.mock('@nextcloud/vue/components/NcDialog', () => ({
  default: {
    name: 'NcDialog',
    template: '<div v-if="open" class="nc-dialog"><slot /><slot name="actions" /></div>',
    props: ['name', 'open', 'size', 'closeOnClickOutside'],
  },
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({
  default: {
    name: 'NcButton',
    template:
      '<button class="nc-button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
    props: ['variant', 'disabled'],
    emits: ['click'],
  },
}))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({
  default: {
    name: 'NcCheckboxRadioSwitch',
    template: `<label :class="type === 'radio' ? 'nc-radio' : 'nc-checkbox'">
      <input
        :type="type === 'radio' ? 'radio' : 'checkbox'"
        :checked="type === 'radio' ? modelValue === value : modelValue"
        @change="$emit('update:modelValue', type === 'radio' ? value : $event.target.checked)"
      /><slot /></label>`,
    props: ['modelValue', 'value', 'type', 'name'],
    emits: ['update:modelValue'],
  },
}))

import UpdateTemplateAction from './UpdateTemplateAction.vue'

function item(overrides: Partial<ChecklistItem> = {}): ChecklistItem {
  return {
    id: 3,
    listId: 7,
    name: 'Milk',
    quantity: '4',
    description: null,
    categoryId: 7,
    updatedAt: 100,
    ...overrides,
  } as ChecklistItem
}

function update(
  id: number,
  name: string,
  fields: TemplateItemUpdate['fields'],
  templateItem: Partial<ChecklistItem> = {},
): TemplateItemUpdate {
  return {
    template: { id, name },
    item: item({ id: 50 + id, listId: id, ...templateItem }),
    fields,
  }
}

async function mountAction() {
  const wrapper = mount(UpdateTemplateAction, {
    props: { item: item(), houseId: 1, kind: 'checklist' },
  })
  await flushPromises()
  return wrapper
}

const button = (wrapper: Awaited<ReturnType<typeof mountAction>>, label: string) =>
  wrapper.findAll('button').find((b) => b.text() === label)!

describe('UpdateTemplateAction', () => {
  beforeEach(() => {
    getTemplateItemUpdates.mockReset()
    updateTemplateItem.mockReset().mockResolvedValue({})
  })

  it('is hidden when no template the caller can edit has the name', async () => {
    getTemplateItemUpdates.mockResolvedValue([])

    expect((await mountAction()).find('button').exists()).toBe(false)
  })

  it('shows each differing field from template to item, all ticked', async () => {
    getTemplateItemUpdates.mockResolvedValue([
      update(10, 'Weekly', ['quantity', 'category'], { quantity: '10', categoryId: null }),
    ])
    const wrapper = await mountAction()

    await button(wrapper, 'Update template').trigger('click')

    expect(wrapper.text()).toContain('10')
    expect(wrapper.text()).toContain('Dairy')
    const boxes = wrapper.findAll('.nc-checkbox input')
    expect(boxes.map((b) => (b.element as HTMLInputElement).checked)).toEqual([true, true])
    expect(wrapper.find('.nc-radio').exists()).toBe(false)
  })

  it('applies only the ticked fields to the chosen template', async () => {
    getTemplateItemUpdates.mockResolvedValue([
      update(10, 'Weekly', ['quantity']),
      update(11, 'Party', ['quantity', 'description']),
    ])
    const wrapper = await mountAction()
    await button(wrapper, 'Update template').trigger('click')

    await wrapper.findAll('.nc-radio input')[1].trigger('change')
    const boxes = wrapper.findAll('.nc-checkbox input')
    ;(boxes[0].element as HTMLInputElement).checked = false
    await boxes[0].trigger('change')
    await button(wrapper, 'Update').trigger('click')
    await flushPromises()

    expect(updateTemplateItem).toHaveBeenCalledWith(1, 7, 3, 11, ['description'])
  })

  it('says when the template already matches', async () => {
    getTemplateItemUpdates.mockResolvedValue([update(10, 'Weekly', [])])
    const wrapper = await mountAction()

    await button(wrapper, 'Update template').trigger('click')

    expect(wrapper.text()).toContain('This template already has the same details.')
    expect(button(wrapper, 'Update').attributes('disabled')).toBeDefined()
  })
})
