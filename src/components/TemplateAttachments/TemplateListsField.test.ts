import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'

import { nextcloudL10nMock } from '@/test-utils'
import type { TemplateLists } from '@/api/types'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
vi.mock('@/composables/useChecklist', () => ({
  useAllKindLists: () => ({ lists: ref([]), load: vi.fn() }),
}))
vi.mock('@nextcloud/vue/components/NcSelect', () => ({
  default: { name: 'NcSelect', template: '<div />' },
}))
// A radio reports its own value when picked; a checkbox reports its state.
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

import TemplateListsField from './TemplateListsField.vue'

function lists(overrides: Partial<TemplateLists> = {}): TemplateLists {
  return {
    everyList: false,
    listIds: [],
    learnItems: false,
    updateItems: false,
    updateSkipFields: [],
    ...overrides,
  }
}

function mountField(value: TemplateLists) {
  const updates: TemplateLists[] = []
  const wrapper = mount(TemplateListsField, {
    props: {
      houseId: 1,
      modelValue: value,
      'onUpdate:modelValue': (v: TemplateLists) => {
        updates.push(v)
        void wrapper.setProps({ modelValue: v })
      },
    },
  })
  return { wrapper, updates }
}

const checkedMode = (wrapper: ReturnType<typeof mount>) =>
  wrapper
    .findAll('.nc-radio')
    .findIndex((r) => (r.find('input').element as HTMLInputElement).checked)

describe('TemplateListsField', () => {
  it('shows a learning template as adding new items and a plain one as off', () => {
    expect(checkedMode(mountField(lists({ learnItems: true })).wrapper)).toBe(1)
    expect(checkedMode(mountField(lists()).wrapper)).toBe(0)
  })

  it('maps the update option onto learning and updates, and back to off', async () => {
    const { wrapper, updates } = mountField(lists())

    await wrapper.findAll('.nc-radio')[2].find('input').trigger('change')
    expect(updates.at(-1)).toMatchObject({ learnItems: true, updateItems: true })

    await wrapper.findAll('.nc-radio')[0].find('input').trigger('change')
    expect(updates.at(-1)).toMatchObject({ learnItems: false, updateItems: false })
  })

  it('shows the details only for the update option, all kept by default', () => {
    expect(
      mountField(lists({ learnItems: true }))
        .wrapper.find('details')
        .exists(),
    ).toBe(false)

    const { wrapper } = mountField(lists({ learnItems: true, updateItems: true }))
    const boxes = wrapper.findAll('details .nc-checkbox input')
    expect(boxes).toHaveLength(11)
    expect(boxes.every((b) => (b.element as HTMLInputElement).checked)).toBe(true)
  })

  it('writes unticked details to the fields left out', async () => {
    const { wrapper, updates } = mountField(lists({ learnItems: true, updateItems: true }))
    const boxes = wrapper.findAll('details .nc-checkbox input')

    ;(boxes[0].element as HTMLInputElement).checked = false
    await boxes[0].trigger('change')
    ;(boxes[7].element as HTMLInputElement).checked = false
    await boxes[7].trigger('change')

    expect(updates.at(-1)?.updateSkipFields).toEqual(['quantity', 'image'])
  })
})
