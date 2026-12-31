import { afterEach, describe, expect, it, vi, beforeEach } from 'vitest'
import type { Checklist, ChecklistItem } from '@/api/types'

const mockApi = vi.hoisted(() => ({
  listLists: vi.fn(),
  createList: vi.fn(),
  setPrivacy: vi.fn(),
  setOwner: vi.fn(),
  updateList: vi.fn(),
  deleteList: vi.fn(),
  reorderLists: vi.fn(),
  getList: vi.fn(),
  listItems: vi.fn(),
  listDeletedLists: vi.fn(),
  restoreList: vi.fn(),
  permanentlyDeleteList: vi.fn(),
  emptyListsTrash: vi.fn(),
  listArchivedLists: vi.fn(),
  archiveList: vi.fn(),
  unarchiveList: vi.fn(),
  addItem: vi.fn(),
  updateItem: vi.fn(),
  copyItem: vi.fn(),
  toggleItem: vi.fn(),
  deleteItem: vi.fn(),
  restoreItem: vi.fn(),
  reorderItems: vi.fn(),
  uploadItemImage: vi.fn(),
  clearItemImage: vi.fn(),
  batchMoveItems: vi.fn(),
  batchCopyItems: vi.fn(),
  batchDeleteItems: vi.fn(),
  batchSetCategory: vi.fn(),
  batchUncheckItems: vi.fn(),
  listAllItems: vi.fn(),
  duplicateAs: vi.fn(),
  drawItem: vi.fn(),
}))

const apiKinds = vi.hoisted(() => [] as string[])

vi.mock('@/api/lists', () => ({
  ...mockApi,
  listApi: (kind: string) => {
    apiKinds.push(kind)
    return mockApi
  },
}))

const { announceRestock, announceRestockSync } = vi.hoisted(() => ({
  announceRestock: vi.fn(),
  announceRestockSync: vi.fn(),
}))
vi.mock('@/components/StockLink/restockToasts', () => ({ announceRestock, announceRestockSync }))

const mockCategoriesApi = vi.hoisted(() => ({ listCategories: vi.fn() }))
vi.mock('@/api/categories', () => mockCategoriesApi)
vi.mock('@/api/prefs', () => ({ getCategorySort: async () => ({ sort: 'name_asc' }) }))

import { ALL_LISTS_ID, STOCK_WRITE_DELAY, useChecklists, useChecklistItems } from './useChecklist'
import { useCategories } from './useCategories'
import { addDays, todayEpoch } from '@/utils/stock'

/** A stock step, waited out until its held-back write is saved. */
async function step(
  c: ReturnType<typeof useChecklistItems>,
  itemId: number,
  patch: Parameters<ReturnType<typeof useChecklistItems>['updateStock']>[1],
): Promise<void> {
  const saved = c.updateStock(itemId, patch)
  await vi.advanceTimersByTimeAsync(STOCK_WRITE_DELAY)
  await saved
}

function makeList(overrides: Partial<Checklist> = {}): Checklist {
  return {
    id: 1,
    houseId: 1,
    name: 'Groceries',
    description: null,
    icon: 'clipboard-list',
    color: null,
    sortOrder: 0,
    deleteOnDoneDefault: false,
    defaultRecurrenceMode: 'remember',
    defaultRecurrenceKind: 'none',
    defaultRrule: null,
    defaultRepeatFromCompletion: false,
    createdAt: 0,
    updatedAt: 0,
    deletedAt: null,
    archivedAt: null,
    lastCompletedAt: null,
    ...overrides,
  }
}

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

// Each test uses a unique houseId so module-level shared state doesn't leak
// between tests. That is also what the production sharing guarantees — same
// houseId → same state, different houseId → independent state.
let houseCounter = 100

describe('useChecklists', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    houseCounter++
  })

  describe('load', () => {
    it('loads lists', async () => {
      const lists = [makeList({ id: 1 }), makeList({ id: 2 })]
      mockApi.listLists.mockResolvedValue(lists)

      const c = useChecklists(houseCounter)
      await c.load()

      expect(c.lists.value).toEqual(lists)
      expect(c.loading.value).toBe(false)
      expect(c.error.value).toBeNull()
    })

    it('sets error on failure', async () => {
      mockApi.listLists.mockRejectedValue(new Error('fail'))

      const c = useChecklists(houseCounter)
      await c.load()

      expect(c.error.value).toBe('fail')
    })

    it('deduplicates concurrent calls for the same house', async () => {
      mockApi.listLists.mockResolvedValue([makeList({ id: 1 })])

      const c = useChecklists(houseCounter)
      const [a, b] = await Promise.all([c.load(), c.load()])

      expect(a).toEqual(b)
      expect(mockApi.listLists).toHaveBeenCalledTimes(1)
    })
  })

  describe('create', () => {
    it('creates and appends to list', async () => {
      mockApi.listLists.mockResolvedValue([])
      const newList = makeList({ id: 10 })
      mockApi.createList.mockResolvedValue(newList)

      const c = useChecklists(houseCounter)
      await c.load()
      const result = await c.create('New', 'desc', 'cart')

      expect(mockApi.createList).toHaveBeenCalledWith(
        houseCounter,
        'New',
        'desc',
        'cart',
        undefined,
        false,
      )
      expect(result).toEqual(newList)
      expect(c.lists.value).toHaveLength(1)
    })

    it('creates a private list', async () => {
      const houseCounter = 105
      mockApi.listLists.mockResolvedValue([])
      mockApi.createList.mockResolvedValue(makeList({ id: 9, isPrivate: true }))

      const c = useChecklists(houseCounter)
      await c.load()
      await c.create('Mine', null, null, null, undefined, true)

      expect(mockApi.createList).toHaveBeenCalledWith(houseCounter, 'Mine', null, null, null, true)
    })
  })

  describe('setPrivacy', () => {
    it('swaps in the list the server returns', async () => {
      const houseCounter = 106
      mockApi.listLists.mockResolvedValue([makeList({ id: 3 })])
      mockApi.setPrivacy.mockResolvedValue(makeList({ id: 3, isPrivate: true, ownerUid: 'alice' }))

      const c = useChecklists(houseCounter)
      await c.load()
      await c.setPrivacy(3, true)

      expect(mockApi.setPrivacy).toHaveBeenCalledWith(houseCounter, 3, true)
      expect(c.lists.value[0].isPrivate).toBe(true)
    })
  })

  describe('setOwner', () => {
    it('drops a list handed to someone else', async () => {
      const houseCounter = 107
      mockApi.listLists.mockResolvedValue([makeList({ id: 3 }), makeList({ id: 4 })])
      mockApi.setOwner.mockResolvedValue(makeList({ id: 3, isPrivate: true, ownerUid: 'bob' }))

      const c = useChecklists(houseCounter)
      await c.load()
      await c.setOwner(3, 'bob')

      expect(mockApi.setOwner).toHaveBeenCalledWith(houseCounter, 3, 'bob')
      expect(c.lists.value.map((l) => l.id)).toEqual([4])
    })
  })

  describe('duplicateFrom', () => {
    it('adds the copy to the lists of its own kind', async () => {
      const copy = makeList({ id: 9, kind: 'inventory', name: 'Shelf' })
      mockApi.duplicateAs.mockResolvedValue(copy)

      const inventories = useChecklists(houseCounter, 'inventory')
      const created = await inventories.duplicateFrom(3, 'Shelf')

      expect(mockApi.duplicateAs).toHaveBeenCalledWith(houseCounter, 3, 'Shelf', true)
      expect(created).toEqual(copy)
      expect(inventories.lists.value).toEqual([copy])
      expect(useChecklists(houseCounter).lists.value).toEqual([])
    })

    it('refetches loaded categories so the copy finds its scoped ones', async () => {
      mockCategoriesApi.listCategories.mockResolvedValueOnce([])
      const categories = useCategories(houseCounter)
      await categories.load()

      const scoped = { id: 40, houseId: houseCounter, listId: 9, name: 'Tools' }
      mockCategoriesApi.listCategories.mockResolvedValueOnce([scoped])
      mockApi.duplicateAs.mockResolvedValue(makeList({ id: 9, kind: 'inventory' }))

      await useChecklists(houseCounter, 'inventory').duplicateFrom(3, 'Shelf')

      expect(categories.findById(40)).toEqual(scoped)
    })
  })

  describe('update', () => {
    it('replaces the updated list in state', async () => {
      const original = makeList({ id: 1, name: 'Old' })
      const updated = makeList({ id: 1, name: 'New' })
      mockApi.listLists.mockResolvedValue([original])
      mockApi.updateList.mockResolvedValue(updated)

      const c = useChecklists(houseCounter)
      await c.load()
      await c.update(1, { name: 'New' })

      expect(c.lists.value[0].name).toBe('New')
    })
  })

  describe('remove', () => {
    it('removes list from state', async () => {
      mockApi.listLists.mockResolvedValue([makeList({ id: 1 }), makeList({ id: 2 })])
      mockApi.deleteList.mockResolvedValue(undefined)

      const c = useChecklists(houseCounter)
      await c.load()
      await c.remove(1)

      expect(c.lists.value).toHaveLength(1)
      expect(c.lists.value[0].id).toBe(2)
    })
  })

  describe('reorder', () => {
    it('optimistically updates sortOrder and re-sorts', async () => {
      mockApi.listLists.mockResolvedValue([
        makeList({ id: 1, sortOrder: 0 }),
        makeList({ id: 2, sortOrder: 1 }),
      ])
      mockApi.reorderLists.mockResolvedValue(undefined)

      const c = useChecklists(houseCounter)
      await c.load()
      await c.reorder([
        { id: 2, sortOrder: 0 },
        { id: 1, sortOrder: 1 },
      ])

      expect(c.lists.value[0].id).toBe(2)
      expect(c.lists.value[1].id).toBe(1)
      expect(mockApi.reorderLists).toHaveBeenCalledWith(houseCounter, [
        { id: 2, sortOrder: 0 },
        { id: 1, sortOrder: 1 },
      ])
    })
  })

  describe('sortBy', () => {
    it('defaults to custom', () => {
      const c = useChecklists(houseCounter)
      expect(c.sortBy.value).toBe('custom')
    })

    it('passes sort to listLists when load() is given a sort', async () => {
      mockApi.listLists.mockResolvedValue([])

      const c = useChecklists(houseCounter)
      await c.load('name_asc')

      expect(mockApi.listLists).toHaveBeenCalledWith(houseCounter, 'name_asc')
    })
  })

  describe('shared state', () => {
    it('two callers for the same house share the same lists ref', async () => {
      const lists = [makeList({ id: 1 }), makeList({ id: 2 })]
      mockApi.listLists.mockResolvedValue(lists)

      const houseId = houseCounter
      const a = useChecklists(houseId)
      const b = useChecklists(houseId)

      await a.load()

      // Both consumers see the loaded lists even though only `a` triggered load.
      expect(a.lists.value).toEqual(lists)
      expect(b.lists.value).toEqual(lists)
      // And they reference the exact same ref instance.
      expect(a.lists).toBe(b.lists)
    })

    it('propagates create across consumers for the same house', async () => {
      mockApi.listLists.mockResolvedValue([])
      const newList = makeList({ id: 10, name: 'Shared' })
      mockApi.createList.mockResolvedValue(newList)

      const houseId = houseCounter
      const a = useChecklists(houseId)
      const b = useChecklists(houseId)

      await a.load()
      await a.create('Shared')

      expect(b.lists.value).toHaveLength(1)
      expect(b.lists.value[0].id).toBe(10)
    })

    it('different house ids have independent state', async () => {
      mockApi.listLists.mockImplementation((id: number) =>
        Promise.resolve([makeList({ id: id * 100 })]),
      )

      const a = useChecklists(houseCounter)
      houseCounter++
      const b = useChecklists(houseCounter)

      await a.load()
      await b.load()

      expect(a.lists.value).not.toEqual(b.lists.value)
      expect(a.lists.value[0].id).not.toBe(b.lists.value[0].id)
    })

    it('keeps each kind of list apart within a house', async () => {
      const templates = [makeList({ id: 5, kind: 'template' })]
      mockApi.listLists.mockResolvedValue(templates)
      apiKinds.length = 0

      const checklists = useChecklists(houseCounter)
      const templateLists = useChecklists(houseCounter, 'template')
      await templateLists.load()

      expect(apiKinds).toEqual(['checklist', 'template'])
      expect(templateLists.lists.value).toEqual(templates)
      expect(checklists.lists.value).toEqual([])
      expect(checklists.lists).not.toBe(templateLists.lists)
    })
  })

  describe('trash', () => {
    it('loadDeleted populates deletedLists', async () => {
      const deleted = [makeList({ id: 9, deletedAt: 123 })]
      mockApi.listDeletedLists.mockResolvedValue(deleted)

      const c = useChecklists(houseCounter)
      await c.loadDeleted()

      expect(c.deletedLists.value).toEqual(deleted)
    })

    it('restore moves list from deletedLists back to lists', async () => {
      const restored = makeList({ id: 9, deletedAt: null })
      mockApi.listDeletedLists.mockResolvedValue([makeList({ id: 9, deletedAt: 123 })])
      mockApi.restoreList.mockResolvedValue(restored)

      const c = useChecklists(houseCounter)
      await c.loadDeleted()
      await c.restore(9)

      expect(c.deletedLists.value).toHaveLength(0)
      expect(c.lists.value).toContainEqual(restored)
    })

    it('removePermanently drops the list from both arrays', async () => {
      mockApi.listLists.mockResolvedValue([makeList({ id: 9 })])
      mockApi.listDeletedLists.mockResolvedValue([makeList({ id: 9, deletedAt: 123 })])
      mockApi.permanentlyDeleteList.mockResolvedValue(undefined)

      const c = useChecklists(houseCounter)
      await c.load(true)
      await c.loadDeleted()
      await c.removePermanently(9)

      expect(c.deletedLists.value).toHaveLength(0)
      expect(c.lists.value).toHaveLength(0)
      expect(mockApi.permanentlyDeleteList).toHaveBeenCalledWith(houseCounter, 9)
    })

    it('emptyTrash clears deletedLists', async () => {
      mockApi.listDeletedLists.mockResolvedValue([makeList({ id: 1 }), makeList({ id: 2 })])
      mockApi.emptyListsTrash.mockResolvedValue(undefined)

      const c = useChecklists(houseCounter)
      await c.loadDeleted()
      await c.emptyTrash()

      expect(c.deletedLists.value).toHaveLength(0)
      expect(mockApi.emptyListsTrash).toHaveBeenCalledWith(houseCounter)
    })

    it('soft-delete via remove drops from active lists', async () => {
      mockApi.listLists.mockResolvedValue([makeList({ id: 1 }), makeList({ id: 2 })])
      mockApi.deleteList.mockResolvedValue(undefined)

      const c = useChecklists(houseCounter)
      await c.load(true)
      await c.remove(1)

      expect(c.lists.value.map((l) => l.id)).toEqual([2])
    })
  })

  describe('archive', () => {
    it('loadArchived populates archivedLists', async () => {
      const archived = [makeList({ id: 9, archivedAt: 123 })]
      mockApi.listArchivedLists.mockResolvedValue(archived)

      const c = useChecklists(houseCounter)
      await c.loadArchived()

      expect(c.archivedLists.value).toEqual(archived)
    })

    it('archive moves list from active lists into archivedLists', async () => {
      const archived = makeList({ id: 1, archivedAt: 123 })
      mockApi.listLists.mockResolvedValue([makeList({ id: 1 }), makeList({ id: 2 })])
      mockApi.archiveList.mockResolvedValue(archived)

      const c = useChecklists(houseCounter)
      await c.load(true)
      await c.archive(1)

      expect(c.lists.value.map((l) => l.id)).toEqual([2])
      expect(c.archivedLists.value).toContainEqual(archived)
      expect(mockApi.archiveList).toHaveBeenCalledWith(houseCounter, 1)
    })

    it('unarchive moves list from archivedLists back to lists', async () => {
      const restored = makeList({ id: 9, archivedAt: null })
      mockApi.listArchivedLists.mockResolvedValue([makeList({ id: 9, archivedAt: 123 })])
      mockApi.unarchiveList.mockResolvedValue(restored)

      const c = useChecklists(houseCounter)
      await c.loadArchived()
      await c.unarchive(9)

      expect(c.archivedLists.value).toHaveLength(0)
      expect(c.lists.value).toContainEqual(restored)
    })
  })
})

describe('useChecklistItems', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  describe('load', () => {
    it('loads items', async () => {
      const items = [makeItem({ id: 1 }), makeItem({ id: 2 })]
      mockApi.listItems.mockResolvedValue(items)

      const c = useChecklistItems(1, 10)
      await c.load()

      expect(c.items.value).toEqual(items)
      expect(c.loading.value).toBe(false)
    })

    it('sets error on failure', async () => {
      mockApi.listItems.mockRejectedValue(new Error('fail'))

      const c = useChecklistItems(1, 10)
      await c.load()

      expect(c.error.value).toBe('fail')
    })
  })

  describe('add', () => {
    it('adds and appends to items', async () => {
      mockApi.listItems.mockResolvedValue([])
      const newItem = makeItem({ id: 10 })
      mockApi.addItem.mockResolvedValue(newItem)

      const c = useChecklistItems(1, 10)
      await c.load()
      const result = await c.add({ name: 'Eggs' })

      expect(mockApi.addItem).toHaveBeenCalledWith(1, 10, { name: 'Eggs' })
      expect(result).toEqual(newItem)
      expect(c.items.value).toHaveLength(1)
    })
  })

  describe('update', () => {
    it('updates item in list', async () => {
      const original = makeItem({ id: 1, name: 'Old' })
      const updated = makeItem({ id: 1, name: 'New' })
      mockApi.listItems.mockResolvedValue([original])
      mockApi.updateItem.mockResolvedValue(updated)

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.update(1, { name: 'New' })

      expect(c.items.value[0].name).toBe('New')
    })
  })

  describe('copy', () => {
    it('appends the created copy to local state when target is the current list', async () => {
      const existing = makeItem({ id: 1, name: 'Milk' })
      const created = makeItem({ id: 2, name: 'Milk' })
      mockApi.listItems.mockResolvedValue([existing])
      mockApi.copyItem.mockResolvedValue(created)

      const c = useChecklistItems(1, 10)
      await c.load()
      const result = await c.copy(1, 10)

      expect(mockApi.copyItem).toHaveBeenCalledWith(1, 10, 1, 10)
      expect(result).toEqual(created)
      expect(c.items.value.map((i) => i.id)).toEqual([1, 2])
    })

    it('does not append when the target is a different list', async () => {
      const existing = makeItem({ id: 1, name: 'Milk' })
      const created = makeItem({ id: 2, listId: 99, name: 'Milk' })
      mockApi.listItems.mockResolvedValue([existing])
      mockApi.copyItem.mockResolvedValue(created)

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.copy(1, 99)

      expect(mockApi.copyItem).toHaveBeenCalledWith(1, 10, 1, 99)
      // The copy belongs to a different view, so the current list state is untouched.
      expect(c.items.value.map((i) => i.id)).toEqual([1])
    })
  })

  describe('toggle', () => {
    it('optimistically flips done then updates from server', async () => {
      const item = makeItem({ id: 1, done: false })
      const toggled = makeItem({ id: 1, done: true, doneAt: 1000, doneBy: 'admin' })
      mockApi.listItems.mockResolvedValue([item])
      mockApi.toggleItem.mockResolvedValue(toggled)

      const c = useChecklistItems(1, 10)
      await c.load()

      // During toggle, done should flip optimistically
      const togglePromise = c.toggle(1)
      expect(c.items.value[0].done).toBe(true)

      await togglePromise
      expect(c.items.value[0].doneBy).toBe('admin')
    })

    it('rolls back on failure', async () => {
      const item = makeItem({ id: 1, done: false })
      mockApi.listItems.mockResolvedValue([item])
      mockApi.toggleItem.mockRejectedValue(new Error('fail'))

      const c = useChecklistItems(1, 10)
      await c.load()

      await expect(c.toggle(1)).rejects.toThrow('fail')
      expect(c.items.value[0].done).toBe(false)
    })

    it('removes a "Once" item from local state when marked done', async () => {
      const once = makeItem({ id: 1, done: false, deleteOnDone: true })
      const other = makeItem({ id: 2, done: false })
      mockApi.listItems.mockResolvedValue([once, other])
      // Backend returns the (now-deleted) item flagged as done.
      mockApi.toggleItem.mockResolvedValue({ ...once, done: true })

      const c = useChecklistItems(1, 10)
      await c.load()

      // Optimistic removal — the row is gone immediately.
      const togglePromise = c.toggle(1)
      expect(c.items.value.map((i) => i.id)).toEqual([2])

      await togglePromise
      // And it stays gone after the server confirms.
      expect(c.items.value.map((i) => i.id)).toEqual([2])
    })

    it('restores a "Once" item on server failure when marking done', async () => {
      const once = makeItem({ id: 1, done: false, deleteOnDone: true })
      mockApi.listItems.mockResolvedValue([once])
      mockApi.toggleItem.mockRejectedValue(new Error('fail'))

      const c = useChecklistItems(1, 10)
      await c.load()

      await expect(c.toggle(1)).rejects.toThrow('fail')
      expect(c.items.value.map((i) => i.id)).toEqual([1])
      expect(c.items.value[0].done).toBe(false)
    })

    it('does not delete a "Once" item when unchecking (done → not done)', async () => {
      const once = makeItem({ id: 1, done: true, deleteOnDone: true })
      mockApi.listItems.mockResolvedValue([once])
      mockApi.toggleItem.mockResolvedValue({ ...once, done: false })

      const c = useChecklistItems(1, 10)
      await c.load()

      await c.toggle(1)
      expect(c.items.value.map((i) => i.id)).toEqual([1])
      expect(c.items.value[0].done).toBe(false)
    })
  })

  describe('remove', () => {
    it('removes item from list', async () => {
      mockApi.listItems.mockResolvedValue([makeItem({ id: 1 }), makeItem({ id: 2 })])
      mockApi.deleteItem.mockResolvedValue(undefined)

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.remove(1)

      expect(c.items.value).toHaveLength(1)
      expect(c.items.value[0].id).toBe(2)
    })
  })

  describe('reorderItems', () => {
    it('updates sort orders locally and sorts', async () => {
      mockApi.listItems.mockResolvedValue([
        makeItem({ id: 1, sortOrder: 0 }),
        makeItem({ id: 2, sortOrder: 1 }),
      ])
      mockApi.reorderItems.mockResolvedValue(undefined)

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.reorderItems([
        { id: 2, sortOrder: 0 },
        { id: 1, sortOrder: 1 },
      ])

      expect(c.items.value[0].id).toBe(2)
      expect(c.items.value[1].id).toBe(1)
      expect(mockApi.reorderItems).toHaveBeenCalledWith(1, 10, [
        { id: 2, sortOrder: 0 },
        { id: 1, sortOrder: 1 },
      ])
    })
  })

  describe('batch actions', () => {
    it('moveMany drops moved rows from a single-list view', async () => {
      mockApi.listItems.mockResolvedValue([
        makeItem({ id: 1 }),
        makeItem({ id: 2 }),
        makeItem({ id: 3 }),
      ])
      mockApi.batchMoveItems.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 1, listId: 99 }), makeItem({ id: 2, listId: 99 })],
        skipped: [],
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      const result = await c.moveMany([1, 2], 99)

      expect(mockApi.batchMoveItems).toHaveBeenCalledWith(1, [1, 2], 99)
      expect(c.items.value.map((i) => i.id)).toEqual([3])
      expect(result.items).toHaveLength(2)
    })

    it('moveMany keeps skipped rows in the view', async () => {
      mockApi.listItems.mockResolvedValue([makeItem({ id: 1 }), makeItem({ id: 2 })])
      mockApi.batchMoveItems.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 1, listId: 99 })],
        skipped: [2],
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.moveMany([1, 2], 99)

      // Item 2 was skipped (no access) so it stays put; item 1 left the view.
      expect(c.items.value.map((i) => i.id)).toEqual([2])
    })

    it('moveMany drops rows moved to another kind from the all-lists view', async () => {
      mockApi.listAllItems.mockResolvedValue([makeItem({ id: 1 }), makeItem({ id: 2 })])
      mockApi.batchMoveItems.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 1, listId: 99 })],
        skipped: [],
      })

      const c = useChecklistItems(1, ALL_LISTS_ID)
      await c.load()
      await c.moveMany([1], 99, 'template')

      expect(c.items.value.map((i) => i.id)).toEqual([2])
    })

    it('copyMany leaves the view alone when copying into another kind', async () => {
      mockApi.listAllItems.mockResolvedValue([makeItem({ id: 1 })])
      mockApi.batchCopyItems.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 5, listId: 99 })],
        skipped: [],
      })

      const c = useChecklistItems(1, ALL_LISTS_ID)
      await c.load()
      await c.copyMany([1], 99, 'inventory')

      expect(c.items.value.map((i) => i.id)).toEqual([1])
    })

    it('draw appends a new copy to the view', async () => {
      mockApi.listItems.mockResolvedValue([makeItem({ id: 1 })])
      mockApi.drawItem.mockResolvedValue({
        item: makeItem({ id: 9, name: 'Bread' }),
        reused: false,
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      const result = await c.draw(30)

      expect(mockApi.drawItem).toHaveBeenCalledWith(1, 10, 30)
      expect(result.reused).toBe(false)
      expect(c.items.value.map((i) => i.id)).toEqual([1, 9])
    })

    it('draw swaps in a reused item already in view', async () => {
      mockApi.listItems.mockResolvedValue([makeItem({ id: 1, done: true })])
      mockApi.drawItem.mockResolvedValue({ item: makeItem({ id: 1, done: false }), reused: true })

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.draw(30)

      expect(c.items.value).toHaveLength(1)
      expect(c.items.value[0].done).toBe(false)
    })

    it('loads the all-inventories view through the inventory resource', async () => {
      mockApi.listAllItems.mockResolvedValue([
        makeItem({ id: 1, listId: 7 }),
        makeItem({ id: 2, listId: 8 }),
      ])
      apiKinds.length = 0

      const c = useChecklistItems(1, ALL_LISTS_ID, 'inventory')
      await c.load('name_asc')

      expect(apiKinds).toEqual(['inventory'])
      expect(mockApi.listAllItems).toHaveBeenCalledWith(1, 'name_asc')
      expect(c.items.value.map((i) => i.listId)).toEqual([7, 8])
    })

    it('draw targets the picked list in the all-lists view', async () => {
      mockApi.listAllItems.mockResolvedValue([])
      mockApi.drawItem.mockResolvedValue({ item: makeItem({ id: 9, listId: 12 }), reused: false })

      const c = useChecklistItems(1, ALL_LISTS_ID)
      await c.load()
      await c.draw(30, 12)

      expect(mockApi.drawItem).toHaveBeenCalledWith(1, 12, 30)
    })

    it('copyMany appends copies when targeting the current list', async () => {
      mockApi.listItems.mockResolvedValue([makeItem({ id: 1 })])
      mockApi.batchCopyItems.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 5, name: 'Milk' })],
        skipped: [],
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.copyMany([1], 10)

      expect(mockApi.batchCopyItems).toHaveBeenCalledWith(1, [1], 10)
      expect(c.items.value.map((i) => i.id)).toEqual([1, 5])
    })

    it('copyMany swaps in reused items instead of showing them twice', async () => {
      mockApi.listItems.mockResolvedValue([makeItem({ id: 1, done: true })])
      mockApi.batchCopyItems.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 1, done: false }), makeItem({ id: 5, name: 'Milk' })],
        skipped: [],
        reused: [1],
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.copyMany([30, 31], 10)

      expect(c.items.value.map((i) => i.id)).toEqual([1, 5])
      expect(c.items.value[0].done).toBe(false)
    })

    it('copyMany does not append when targeting another list', async () => {
      mockApi.listItems.mockResolvedValue([makeItem({ id: 1 })])
      mockApi.batchCopyItems.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 5, listId: 99 })],
        skipped: [],
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.copyMany([1], 99)

      expect(c.items.value.map((i) => i.id)).toEqual([1])
    })

    it('removeMany drops processed rows and keeps skipped ones', async () => {
      mockApi.listItems.mockResolvedValue([
        makeItem({ id: 1 }),
        makeItem({ id: 2 }),
        makeItem({ id: 3 }),
      ])
      mockApi.batchDeleteItems.mockResolvedValue({ success: true, items: [], skipped: [3] })

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.removeMany([1, 2, 3])

      expect(mockApi.batchDeleteItems).toHaveBeenCalledWith(1, [1, 2, 3], false)
      expect(c.items.value.map((i) => i.id)).toEqual([3])
    })

    it('setCategoryMany swaps in the updated rows', async () => {
      mockApi.listItems.mockResolvedValue([
        makeItem({ id: 1, categoryId: null }),
        makeItem({ id: 2, categoryId: null }),
      ])
      mockApi.batchSetCategory.mockResolvedValue({
        success: true,
        items: [makeItem({ id: 1, categoryId: 7 }), makeItem({ id: 2, categoryId: 7 })],
        skipped: [],
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.setCategoryMany([1, 2], 7)

      expect(mockApi.batchSetCategory).toHaveBeenCalledWith(1, [1, 2], 7)
      expect(c.items.value.every((i) => i.categoryId === 7)).toBe(true)
    })

    it('uncheckMany swaps in the now-unchecked rows', async () => {
      mockApi.listItems.mockResolvedValue([
        makeItem({ id: 1, done: true, doneAt: 100, doneBy: 'bob' }),
        makeItem({ id: 2, done: true, doneAt: 100, doneBy: 'bob' }),
        makeItem({ id: 3, done: false }),
      ])
      mockApi.batchUncheckItems.mockResolvedValue({
        success: true,
        items: [
          makeItem({ id: 1, done: false, doneAt: null, doneBy: null }),
          makeItem({ id: 2, done: false, doneAt: null, doneBy: null }),
        ],
        skipped: [],
      })

      const c = useChecklistItems(1, 10)
      await c.load()
      const result = await c.uncheckMany([1, 2])

      expect(mockApi.batchUncheckItems).toHaveBeenCalledWith(1, [1, 2])
      expect(result.skipped).toEqual([])
      expect(c.items.value.every((i) => !i.done)).toBe(true)
      expect(c.items.value.find((i) => i.id === 1)?.doneAt).toBeNull()
    })

    it('undoRemoveMany restores each snapshot', async () => {
      mockApi.listItems.mockResolvedValue([])
      mockApi.restoreItem.mockImplementation((_h: number, _l: number, id: number) =>
        Promise.resolve(makeItem({ id })),
      )

      const c = useChecklistItems(1, 10)
      await c.load()
      await c.undoRemoveMany([makeItem({ id: 1 }), makeItem({ id: 2 })])

      expect(mockApi.restoreItem).toHaveBeenCalledTimes(2)
      expect(c.items.value.map((i) => i.id)).toEqual([1, 2])
    })
  })

  describe('sortBy', () => {
    it('defaults to custom', () => {
      const c = useChecklistItems(1, 10)
      expect(c.sortBy.value).toBe('custom')
    })

    it('passes sortBy value to listItems', async () => {
      mockApi.listItems.mockResolvedValue([])

      const c = useChecklistItems(1, 10)
      c.sortBy.value = 'newest'
      await c.load()

      expect(mockApi.listItems).toHaveBeenCalledWith(1, 10, 'newest')
    })

    it('uses sort argument when provided to load()', async () => {
      mockApi.listItems.mockResolvedValue([])

      const c = useChecklistItems(1, 10)
      c.sortBy.value = 'custom'
      await c.load('name_asc')

      expect(mockApi.listItems).toHaveBeenCalledWith(1, 10, 'name_asc')
    })

    it('uses default custom sort when no argument given', async () => {
      mockApi.listItems.mockResolvedValue([])

      const c = useChecklistItems(1, 10)
      await c.load()

      expect(mockApi.listItems).toHaveBeenCalledWith(1, 10, 'custom')
    })
  })
})

describe('useChecklistItems restock sync', () => {
  const sync = [
    {
      event: 'added' as const,
      itemId: 1,
      rowId: 50,
      rowName: 'Eggs',
      quantity: '8 eggs',
      listId: 3,
      listName: 'Groceries',
    },
  ]

  beforeEach(() => {
    vi.resetAllMocks()
    houseCounter++
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('tells the member what an edit did to checklist items', async () => {
    mockApi.listItems.mockResolvedValue([makeItem()])
    mockApi.updateItem.mockResolvedValue(makeItem({ restockSync: sync }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    await c.update(1, { name: 'Eggs' })

    expect(announceRestockSync).toHaveBeenCalledWith(sync)
  })

  it('tells the member what a stock step did, even when a later step overtook it', async () => {
    mockApi.listItems.mockResolvedValue([makeItem({ quantity: '4' })])
    let answerFirst: (item: ChecklistItem) => void = () => {}
    mockApi.updateItem
      .mockReturnValueOnce(new Promise((resolve) => (answerFirst = resolve)))
      .mockResolvedValueOnce(makeItem({ quantity: '2' }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    const first = c.updateStock(1, { quantity: '3' })
    await vi.advanceTimersByTimeAsync(STOCK_WRITE_DELAY)
    await step(c, 1, { quantity: '2' })
    answerFirst(makeItem({ quantity: '3', restockSync: sync }))
    await first

    expect(announceRestockSync).toHaveBeenCalledWith(sync)
    expect(c.items.value[0].quantity).toBe('2')
  })

  it('saves a burst of stock steps as one write', async () => {
    mockApi.listItems.mockResolvedValue([makeItem({ quantity: '4' })])
    mockApi.updateItem.mockResolvedValue(makeItem({ quantity: '7', restockSync: sync }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    const steps = [c.updateStock(1, { quantity: '5' }), c.updateStock(1, { quantity: '6' })]
    await vi.advanceTimersByTimeAsync(STOCK_WRITE_DELAY - 1)
    steps.push(c.updateStock(1, { quantity: '7' }))
    await vi.advanceTimersByTimeAsync(STOCK_WRITE_DELAY - 1)

    expect(mockApi.updateItem).not.toHaveBeenCalled()
    expect(c.items.value[0].quantity).toBe('7')

    await vi.advanceTimersByTimeAsync(1)
    await Promise.all(steps)

    expect(mockApi.updateItem).toHaveBeenCalledOnce()
    expect(mockApi.updateItem).toHaveBeenCalledWith(houseCounter, 10, 1, { quantity: '7' })
    expect(announceRestockSync).toHaveBeenCalledOnce()
  })

  it('puts the item back as it was before the burst when the write fails', async () => {
    mockApi.listItems.mockResolvedValue([makeItem({ quantity: '4' })])
    mockApi.updateItem.mockRejectedValue(new Error('offline'))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    const first = c.updateStock(1, { quantity: '5' })
    const last = c.updateStock(1, { quantity: '6' })
    const failed = expect(last).rejects.toThrow('offline')
    await vi.advanceTimersByTimeAsync(STOCK_WRITE_DELAY)

    await expect(first).resolves.toBeUndefined()
    await failed
    expect(c.items.value[0].quantity).toBe('4')
  })

  it('saves held-back stock steps before another edit', async () => {
    mockApi.listItems.mockResolvedValue([makeItem({ quantity: '4' })])
    mockApi.updateItem.mockResolvedValue(makeItem({ quantity: '5' }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    const stepped = c.updateStock(1, { quantity: '5' })
    await c.update(1, { name: 'Eggs' })
    await stepped

    expect(mockApi.updateItem.mock.calls.map((call) => call[3])).toEqual([
      { quantity: '5' },
      { name: 'Eggs' },
    ])
    await vi.advanceTimersByTimeAsync(STOCK_WRITE_DELAY)
    expect(mockApi.updateItem).toHaveBeenCalledTimes(2)
  })

  it('tells the member what adding an item did', async () => {
    mockApi.listItems.mockResolvedValue([])
    mockApi.addItem.mockResolvedValue(makeItem({ restockSync: sync }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    await c.add({ name: 'Eggs' })

    expect(announceRestockSync).toHaveBeenCalledWith(sync)
  })
})

describe('useChecklistItems buying restocks', () => {
  const restocked = [
    {
      itemId: 3,
      listId: 20,
      itemName: 'Eggs',
      listName: 'Kitchen',
      added: '8',
      previousLevel: null,
      replaced: false,
      previousOnHand: null,
      previousExpiresAt: null,
      expiresAt: null,
    },
  ]

  beforeEach(() => {
    vi.resetAllMocks()
    houseCounter++
  })

  it('tells the member what their tick restocked', async () => {
    const toggled = makeItem({ id: 1, done: true, restock: restocked, restocked })
    mockApi.listItems.mockResolvedValue([makeItem({ id: 1 })])
    mockApi.toggleItem.mockResolvedValue(toggled)

    const c = useChecklistItems(houseCounter, 10)
    await c.load()
    await c.toggle(1)

    expect(announceRestock).toHaveBeenCalledWith(toggled)
    expect(c.items.value[0].restock).toEqual(restocked)
  })

  it('tells the member what undoing a tick took back out', async () => {
    const unchecked = makeItem({ id: 1, done: false, restockUndone: restocked })
    mockApi.listItems.mockResolvedValue([makeItem({ id: 1, done: true })])
    mockApi.toggleItem.mockResolvedValue(unchecked)

    const c = useChecklistItems(houseCounter, 10)
    await c.load()
    await c.undoToggle(makeItem({ id: 1, done: true }))

    expect(announceRestock).toHaveBeenCalledWith(unchecked)
  })
})

describe('useChecklistItems renew offer', () => {
  const today = todayEpoch()

  beforeEach(() => {
    vi.resetAllMocks()
    houseCounter++
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  function stocked(overrides: Partial<ChecklistItem> = {}): ChecklistItem {
    return makeItem({
      stockMode: 'count',
      quantity: '4',
      target: '12',
      shelfLifeDays: 7,
      expiresAt: addDays(today, 2),
      ...overrides,
    })
  }

  it('offers to renew the date after a raise onto stock already there', async () => {
    mockApi.listItems.mockResolvedValue([stocked()])
    mockApi.updateItem.mockResolvedValue(stocked({ quantity: '5' }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    await step(c, 1, { quantity: '5' })

    expect(c.renewOffers.value.get(1)).toBe(addDays(today, 7))
  })

  it('renews straight away after a raise from empty', async () => {
    mockApi.listItems.mockResolvedValue([stocked({ quantity: '0' })])
    mockApi.updateItem.mockReturnValue(new Promise(() => {}))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    void c.updateStock(1, { quantity: '1' })

    expect(c.items.value[0].expiresAt).toBe(addDays(today, 7))
    expect(c.renewOffers.value.has(1)).toBe(false)
  })

  it('renews to the offered date as a plain date edit, which ends the offer', async () => {
    mockApi.listItems.mockResolvedValue([stocked()])
    mockApi.updateItem.mockResolvedValue(stocked({ quantity: '5' }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    await step(c, 1, { quantity: '5' })
    await c.renewExpiry(1)

    expect(mockApi.updateItem).toHaveBeenLastCalledWith(houseCounter, 10, 1, {
      expiresAt: addDays(today, 7),
    })
    expect(c.renewOffers.value.has(1)).toBe(false)
  })

  it('drops the offer on any other edit', async () => {
    mockApi.listItems.mockResolvedValue([stocked()])
    mockApi.updateItem.mockResolvedValue(stocked({ quantity: '5' }))

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    await step(c, 1, { quantity: '5' })
    await c.update(1, { name: 'Eggs' })

    expect(c.renewOffers.value.has(1)).toBe(false)
  })

  it('drops the offer on a stock step that does not raise', async () => {
    mockApi.listItems.mockResolvedValue([stocked()])
    mockApi.updateItem.mockResolvedValue(stocked())

    const c = useChecklistItems(houseCounter, 10, 'inventory')
    await c.load()
    await step(c, 1, { quantity: '5' })
    await step(c, 1, { quantity: '4' })

    expect(c.renewOffers.value.has(1)).toBe(false)
  })
})
