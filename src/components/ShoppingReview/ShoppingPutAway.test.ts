import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, ref } from 'vue'

import { createIconMock, nextcloudL10nMock } from '@/test-utils'
import type { Checklist, ChecklistItem, PutAwayStorage } from '@/api/types'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
vi.mock('@icons/Cupboard.vue', () => createIconMock('CupboardIcon'))
vi.mock('@icons/Close.vue', () => createIconMock('CloseIcon'))
vi.mock('@icons/ChevronDown.vue', () => createIconMock('ChevronDownIcon'))
vi.mock('@icons/ArrowRight.vue', () => createIconMock('ArrowRightIcon'))
vi.mock('@icons/CallSplit.vue', () => createIconMock('CallSplitIcon'))
vi.mock('@icons/Plus.vue', () => createIconMock('PlusIcon'))
vi.mock('@/composables/useChecklist', () => ({
  useChecklists: () => ({
    lists: ref([
      { id: 20, name: 'Congel' },
      { id: 21, name: 'Frigo' },
      { id: 22, name: 'Placard' },
    ] as Checklist[]),
    load: vi.fn(),
  }),
}))
vi.mock('@nextcloud/vue/components/NcActions', () => ({
  default: defineComponent({
    template: '<div class="nc-actions"><slot name="icon" /><slot /></div>',
  }),
}))
vi.mock('@nextcloud/vue/components/NcActionButton', () => ({
  default: defineComponent({
    emits: ['click'],
    template: '<button class="nc-action" @click="$emit(\'click\')"><slot /></button>',
  }),
}))
vi.mock('@nextcloud/vue/components/NcActionCaption', () => ({
  default: defineComponent({ props: ['name'], template: '<span>{{ name }}</span>' }),
}))
vi.mock('@nextcloud/vue/components/NcActionSeparator', () => ({
  default: defineComponent({ template: '<hr />' }),
}))

import ShoppingPutAway from './ShoppingPutAway.vue'

const nuggets = { id: 10, name: 'Nuggets', quantity: '10' } as unknown as ChecklistItem

function mountWith(storages: PutAwayStorage[]) {
  const wrapper = mount(ShoppingPutAway, {
    props: {
      houseId: 1,
      items: [nuggets],
      modelValue: { 10: storages },
      'onUpdate:modelValue': (value: Record<number, PutAwayStorage[]>) =>
        wrapper.setProps({ modelValue: value }),
    },
  })
  return wrapper
}

async function mountOpen(storages: PutAwayStorage[]) {
  const wrapper = mountWith(storages)
  await wrapper.find('.shop-putaway__toggle').trigger('click')
  return wrapper
}

function draftOf(wrapper: ReturnType<typeof mountWith>): PutAwayStorage[] {
  return (wrapper.props('modelValue') as Record<number, PutAwayStorage[]>)[10]
}

/** The amount is committed on change, as when the field loses focus. */
async function typeAmount(wrapper: ReturnType<typeof mountWith>, listId: number, value: string) {
  const input = wrapper.find(`[data-list="${listId}"] input`)
  ;(input.element as HTMLInputElement).value = value
  await input.trigger('change')
}

describe('ShoppingPutAway', () => {
  beforeEach(() => window.localStorage.clear())

  it('starts collapsed, summarising where things go', () => {
    const wrapper = mountWith([{ listId: 20, amount: 10 }])

    expect(wrapper.find('.shop-putaway__body').exists()).toBe(false)
    expect(wrapper.find('[data-summary="20"]').text()).toContain('Congel')
    expect(wrapper.find('[data-summary="20"]').text()).toContain('1')
  })

  it('remembers being opened', async () => {
    await mountOpen([{ listId: 20, amount: 10 }])

    const again = mountWith([{ listId: 20, amount: 10 }])
    expect(again.find('.shop-putaway__body').exists()).toBe(true)
  })

  it('groups the item under the storage it goes to, with its amount', async () => {
    const wrapper = await mountOpen([{ listId: 20, amount: 10 }])

    const group = wrapper.find('[data-list="20"]')
    expect(group.text()).toContain('Congel')
    expect(group.text()).toContain('Nuggets')
    expect((group.find('input').element as HTMLInputElement).value).toBe('10')
  })

  it('moves the item to another storage, keeping its amount', async () => {
    const wrapper = await mountOpen([{ listId: 20, amount: 10 }])

    await wrapper.find('[data-move="22"]').trigger('click')
    expect(draftOf(wrapper)).toEqual([{ listId: 22, amount: 10 }])
  })

  it('splits the purchase by adding a storage with what is left', async () => {
    const wrapper = await mountOpen([{ listId: 20, amount: 6 }])

    // Congel is taken, so only the others are offered.
    expect(wrapper.findAll('[data-split]').map((b) => b.text())).toEqual(['Frigo', 'Placard'])
    await wrapper.find('[data-split="21"]').trigger('click')

    expect(draftOf(wrapper)).toEqual([
      { listId: 20, amount: 6 },
      { listId: 21, amount: 4 },
    ])
  })

  it('changes an amount, and an emptied amount fills to the target', async () => {
    const wrapper = await mountOpen([{ listId: 20, amount: 10 }])

    await typeAmount(wrapper, 20, '7.5')
    expect(draftOf(wrapper)).toEqual([{ listId: 20, amount: 7.5 }])

    await typeAmount(wrapper, 20, '')
    expect(draftOf(wrapper)).toEqual([{ listId: 20, amount: null }])
    expect(wrapper.find('[data-list="20"] .shop-putaway__fill').exists()).toBe(true)
  })

  it('opens an amount field from Fill', async () => {
    const wrapper = await mountOpen([{ listId: 20, amount: null }])

    await wrapper.find('[data-list="20"] .shop-putaway__fill').trigger('click')
    expect(wrapper.find('[data-list="20"] input').exists()).toBe(true)
  })

  it('drops a storage that is removed or set to 0', async () => {
    const wrapper = await mountOpen([
      { listId: 20, amount: 6 },
      { listId: 21, amount: 4 },
    ])

    await wrapper.find('[data-list="20"] [data-remove]').trigger('click')
    expect(draftOf(wrapper)).toEqual([{ listId: 21, amount: 4 }])

    await typeAmount(wrapper, 21, '0')
    expect(draftOf(wrapper)).toEqual([])
    expect(wrapper.find('[data-unplaced="10"]').exists()).toBe(true)
  })

  it('puts away an item that is not put away anywhere', async () => {
    const wrapper = await mountOpen([])

    await wrapper.find('[data-unplaced="10"] [data-place="21"]').trigger('click')
    expect(draftOf(wrapper)).toEqual([{ listId: 21, amount: 10 }])
  })
})
