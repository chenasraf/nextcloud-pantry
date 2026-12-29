<template>
  <div ref="gridWrapRef" class="pantry-lists">
    <PageToolbar
      :title="trashMode ? strings.trashTitle : archiveMode ? strings.archiveTitle : strings.title"
      :actions="toolbarActions"
    />

    <div class="pantry-lists__body">
      <div v-if="loading" class="pantry-center">
        <NcLoadingIcon :size="36" />
      </div>

      <template v-else-if="trashMode">
        <NcEmptyContent
          v-if="deletedLists.length === 0"
          :name="strings.trashEmptyTitle"
          :description="strings.trashEmptyBody"
        >
          <template #icon>
            <TrashCanIcon />
          </template>
        </NcEmptyContent>
        <template v-else>
          <div class="pantry-lists__trash-bar">
            <NcButton variant="error" @click="confirmingEmptyTrash = true">
              <template #icon><TrashCanIcon :size="20" /></template>
              {{ strings.emptyTrashAction }}
            </NcButton>
          </div>
          <ul class="pantry-lists__grid">
            <li v-for="list in deletedLists" :key="'t-' + list.id" class="pantry-list-card-wrap">
              <router-link
                :to="{
                  name: detailRoute,
                  params: { houseId: String(houseIdNum), listId: String(list.id) },
                }"
                class="pantry-list-card pantry-list-card--trash"
              >
                <span class="pantry-list-card__icon-wrap" :style="iconWrapStyle(list.color)">
                  <component
                    :is="checklistIconComponent(list.icon)"
                    :size="28"
                    class="pantry-list-card__icon"
                  />
                </span>
                <div class="pantry-list-card__body">
                  <h3>
                    {{ list.name }}
                    <PrivateListBadge v-if="list.isPrivate" :size="14" />
                  </h3>
                  <p v-if="list.description">{{ list.description }}</p>
                </div>
              </router-link>
              <NcActions class="pantry-list-card__actions" :aria-label="strings.listMenu">
                <NcActionButton close-after-click @click="onRestoreList(list)">
                  <template #icon><RestoreIcon :size="20" /></template>
                  {{ strings.restore }}
                </NcActionButton>
                <NcActionButton close-after-click @click="confirmDelete(list)">
                  <template #icon><DeleteIcon :size="20" /></template>
                  {{ strings.deletePermanently }}
                </NcActionButton>
              </NcActions>
            </li>
          </ul>
        </template>
      </template>

      <template v-else-if="archiveMode">
        <NcEmptyContent
          v-if="archivedLists.length === 0"
          :name="strings.archiveEmptyTitle"
          :description="strings.archiveEmptyBody"
        >
          <template #icon>
            <ArchiveOutlineIcon />
          </template>
        </NcEmptyContent>
        <ul v-else class="pantry-lists__grid">
          <li v-for="list in archivedLists" :key="'a-' + list.id" class="pantry-list-card-wrap">
            <router-link
              :to="{
                name: detailRoute,
                params: { houseId: String(houseIdNum), listId: String(list.id) },
              }"
              class="pantry-list-card pantry-list-card--archive"
            >
              <span class="pantry-list-card__icon-wrap" :style="iconWrapStyle(list.color)">
                <component
                  :is="checklistIconComponent(list.icon)"
                  :size="28"
                  class="pantry-list-card__icon"
                />
              </span>
              <div class="pantry-list-card__body">
                <h3>
                  {{ list.name }}
                  <PrivateListBadge v-if="list.isPrivate" :size="14" />
                </h3>
                <p v-if="list.description">{{ list.description }}</p>
              </div>
            </router-link>
            <NcActions
              v-if="list.canEdit ?? can.canEditLists"
              class="pantry-list-card__actions"
              :aria-label="strings.listMenu"
            >
              <NcActionButton close-after-click @click="onUnarchiveList(list)">
                <template #icon><ArchiveArrowUpOutlineIcon :size="20" /></template>
                {{ strings.unarchive }}
              </NcActionButton>
            </NcActions>
          </li>
        </ul>
      </template>

      <NcEmptyContent
        v-else-if="lists.length === 0"
        :name="strings.emptyTitle"
        :description="strings.emptyBody"
      >
        <template #icon>
          <ClipboardCheckIcon v-if="isChecklist" />
          <CupboardIcon v-else-if="kind === 'inventory'" />
          <ClipboardTextMultipleIcon v-else />
        </template>
        <template #action>
          <NcButton v-if="can.canCreateLists" variant="primary" @click="showCreate = true">
            {{ strings.newList }}
          </NcButton>
        </template>
      </NcEmptyContent>

      <ul v-else class="pantry-lists__grid">
        <li v-if="allRoute" class="pantry-list-card-wrap pantry-list-card-wrap--meta">
          <router-link
            :to="{ name: allRoute, params: { houseId: String(houseIdNum) } }"
            class="pantry-list-card pantry-list-card--meta"
          >
            <span class="pantry-list-card__icon-wrap pantry-list-card__icon-wrap--meta">
              <ViewListIcon :size="28" class="pantry-list-card__icon" />
            </span>
            <div class="pantry-list-card__body">
              <h3>{{ strings.allListsTitle }}</h3>
              <p>{{ strings.allListsBody }}</p>
            </div>
          </router-link>
        </li>
        <template v-for="item in gridItems" :key="item.key">
          <li
            v-if="item.type === 'placeholder'"
            class="pantry-list-card-placeholder"
            @dragover.prevent
            @drop.prevent.stop="onPlaceholderDrop"
          />
          <li
            v-else
            class="pantry-list-card-wrap"
            :class="{ 'pantry-list-card-wrap--dragging': draggingListId === item.list.id }"
            :data-drag-id="item.list.id"
            :draggable="isCustomSort ? 'true' : 'false'"
            @dragstart="onCardDragStart(item.list.id, $event)"
            @dragend="onCardDragEnd"
            @dragover.prevent="onCardDragOver(item.list.id, $event)"
          >
            <router-link
              :to="{
                name: detailRoute,
                params: { houseId: String(houseIdNum), listId: String(item.list.id) },
              }"
              class="pantry-list-card"
            >
              <span class="pantry-list-card__icon-wrap" :style="iconWrapStyle(item.list.color)">
                <component
                  :is="checklistIconComponent(item.list.icon)"
                  :size="28"
                  class="pantry-list-card__icon"
                />
              </span>
              <div class="pantry-list-card__body">
                <h3>
                  {{ item.list.name }}
                  <PrivateListBadge v-if="item.list.isPrivate" :size="14" />
                </h3>
                <p v-if="item.list.description">{{ item.list.description }}</p>
                <p v-if="item.list.lastCompletedAt" class="pantry-list-card__completed">
                  {{ strings.completed }}
                  <span class="pantry-list-card__completed-sep" aria-hidden="true">·</span>
                  <NcDateTime :timestamp="item.list.lastCompletedAt * 1000" />
                </p>
              </div>
            </router-link>
            <NcActions
              v-if="
                (item.list.canEdit ?? can.canEditLists) || can.canDeleteLists || can.canCopyItems
              "
              class="pantry-list-card__actions"
              :aria-label="strings.listMenu"
            >
              <NcActionButton
                v-if="item.list.canEdit ?? can.canEditLists"
                close-after-click
                @click="startEdit(item.list)"
              >
                <template #icon><PencilIcon :size="20" /></template>
                {{ strings.edit }}
              </NcActionButton>
              <NcActionButton
                v-if="can.canCreateLists"
                close-after-click
                @click="startDuplicate(item.list)"
              >
                <template #icon><ContentCopyIcon :size="20" /></template>
                {{ strings.duplicate }}
              </NcActionButton>
              <NcActionButton
                v-if="can.canCopyItems"
                close-after-click
                @click="applying = item.list"
              >
                <template #icon><PlaylistPlusIcon :size="20" /></template>
                {{ kind === 'template' ? strings.applyToList : strings.applyTemplate }}
              </NcActionButton>
              <NcActionButton
                v-if="item.list.canEdit ?? can.canEditLists"
                close-after-click
                @click="onArchiveList(item.list)"
              >
                <template #icon><ArchiveArrowDownOutlineIcon :size="20" /></template>
                {{ strings.archive }}
              </NcActionButton>
              <NcActionButton
                v-if="can.canDeleteLists"
                close-after-click
                @click="confirmDelete(item.list)"
              >
                <template #icon><DeleteIcon :size="20" /></template>
                {{ strings.remove }}
              </NcActionButton>
            </NcActions>
          </li>
        </template>
      </ul>
    </div>

    <ChecklistFormDialog
      :open="showCreate"
      :kind="kind"
      @update:open="showCreate = $event"
      @save="submitCreate"
    />

    <ChecklistFormDialog
      :open="!!editing"
      :list="editing"
      :kind="kind"
      @update:open="(v) => !v && (editing = null)"
      @save="submitEdit"
      @open-item-defaults="openItemDefaults"
    />

    <ItemDefaultsDialog
      :open="!!editingDefaults"
      :list="editingDefaults"
      @update:open="(v) => !v && (editingDefaults = null)"
      @saved="onItemDefaultsSaved"
    />

    <ChecklistDuplicateDialog
      :open="!!duplicating"
      :list="duplicating"
      :kind="kind"
      :submitting="duplicatingInFlight"
      @update:open="(v) => !v && (duplicating = null)"
      @duplicate="submitDuplicate"
    />

    <ApplyTemplateDialog
      :open="!!applying"
      :house-id="houseIdNum"
      :template="kind === 'template' ? applying : null"
      :target="kind === 'template' ? null : applying"
      @update:open="(v) => !v && (applying = null)"
    />

    <NcDialog
      v-if="deleting"
      :name="deleteDialogTitle"
      :open="!!deleting"
      close-on-click-outside
      @update:open="(v) => !v && (deleting = null)"
    >
      <p>{{ deleteConfirmBody }}</p>
      <template #actions>
        <NcButton @click="deleting = null">{{ strings.cancel }}</NcButton>
        <NcButton variant="error" @click="submitDelete">{{ deleteDialogAction }}</NcButton>
      </template>
    </NcDialog>

    <NcDialog
      v-if="confirmingEmptyTrash"
      :name="strings.emptyTrashTitle"
      :open="confirmingEmptyTrash"
      close-on-click-outside
      @update:open="(v) => !v && (confirmingEmptyTrash = false)"
    >
      <p>{{ strings.emptyTrashBody }}</p>
      <template #actions>
        <NcButton @click="confirmingEmptyTrash = false">{{ strings.cancel }}</NcButton>
        <NcButton variant="error" @click="submitEmptyTrash">{{
          strings.emptyTrashAction
        }}</NcButton>
      </template>
    </NcDialog>

    <CategoryManagerDialog
      :open="showCategoryManager"
      :house-id="houseIdNum"
      @update:open="showCategoryManager = $event"
    />

    <LabelManagerDialog
      :open="showLabelManager"
      :house-id="houseIdNum"
      @update:open="showLabelManager = $event"
    />

    <StoreManagerDialog
      :open="showStoreManager"
      :house-id="houseIdNum"
      @update:open="showStoreManager = $event"
    />

    <CustomFieldManagerDialog
      :open="showCustomFieldManager"
      :house-id="houseIdNum"
      @update:open="showCustomFieldManager = $event"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { t } from '@nextcloud/l10n'
import { showInfo, showUndo, showError } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import PageToolbar, { type ToolbarAction } from '@/components/PageToolbar'
import { PrivateListBadge } from '@/components/PrivateListBadge'
import { CategoryManagerDialog } from '@/components/CategoryManager'
import { LabelManagerDialog } from '@/components/LabelManager'
import { StoreManagerDialog } from '@/components/StoreManager'
import { CustomFieldManagerDialog } from '@/components/CustomFieldManager'
import { ChecklistDuplicateDialog } from '@/components/ChecklistDuplicateDialog'
import { ApplyTemplateDialog } from '@/components/ApplyTemplateDialog'
import PlaylistPlusIcon from '@icons/PlaylistPlus.vue'
import PlusIcon from '@icons/Plus.vue'
import CartIcon from '@icons/Cart.vue'
import FormatListBulletedTypeIcon from '@icons/FormatListBulletedType.vue'
import ClipboardCheckIcon from '@icons/ClipboardCheck.vue'
import ClipboardTextMultipleIcon from '@icons/ClipboardTextMultiple.vue'
import CupboardIcon from '@icons/Cupboard.vue'
import PencilIcon from '@icons/Pencil.vue'
import ContentCopyIcon from '@icons/ContentCopy.vue'
import DeleteIcon from '@icons/Delete.vue'
import SortIcon from '@icons/Sort.vue'
import TrashCanIcon from '@icons/TrashCan.vue'
import RestoreIcon from '@icons/Restore.vue'
import ArchiveOutlineIcon from '@icons/ArchiveOutline.vue'
import ArchiveArrowDownOutlineIcon from '@icons/ArchiveArrowDownOutline.vue'
import ArchiveArrowUpOutlineIcon from '@icons/ArchiveArrowUpOutline.vue'
import ViewListIcon from '@icons/ViewList.vue'
import type { Checklist, ListKind } from '@/api/types'
import type { ChecklistSort } from '@/api/prefs'
import { getChecklistSort, setChecklistSort } from '@/api/prefs'
import { useChecklists } from '@/composables/useChecklist'
import { useCurrentHouse } from '@/composables/useCurrentHouse'
import {
  LIST_KIND_ROUTES,
  allListsStrings,
  listKindStrings,
  provideListKind,
} from '@/composables/useListKind'
import { useTouchReorder } from '@/composables/useTouchReorder'
import {
  checklistIconComponent,
  ChecklistFormDialog,
  contrastColor,
  type ChecklistFormData,
} from '@/components/ChecklistIconPicker'
import ItemDefaultsDialog from '@/components/ItemDefaultsDialog'
import { entityIcon } from '@/utils/entityIcons'

const CategoryEntityIcon = entityIcon.category
const LabelEntityIcon = entityIcon.label
const StoreEntityIcon = entityIcon.store

function iconWrapStyle(color: string | null) {
  if (!color) return undefined
  return { background: color, color: contrastColor(color) }
}

const props = withDefaults(defineProps<{ houseId: string; kind?: ListKind }>(), {
  kind: 'checklist',
})
const router = useRouter()

const kindRef = computed(() => props.kind)
provideListKind(kindRef)
const isChecklist = computed(() => props.kind === 'checklist')
const detailRoute = LIST_KIND_ROUTES[props.kind].detail
const allRoute = LIST_KIND_ROUTES[props.kind].all

const houseIdNum = computed(() => Number(props.houseId))
const {
  lists,
  deletedLists,
  archivedLists,
  loading,
  load,
  loadDeleted,
  loadArchived,
  create,
  update,
  setPrivacy,
  setOwner,
  replace,
  remove,
  restore,
  removePermanently,
  emptyTrash,
  archive,
  unarchive,
  duplicate,
  reorder,
  sortBy,
  viewMode,
  trashMode,
  archiveMode,
} = useChecklists(houseIdNum.value, props.kind)

const { can } = useCurrentHouse()

const isActiveView = computed(() => viewMode.value === 'active')

async function toggleTrash() {
  viewMode.value = trashMode.value ? 'active' : 'trash'
  await refresh()
}

async function toggleArchive() {
  viewMode.value = archiveMode.value ? 'active' : 'archive'
  await refresh()
}

async function refresh() {
  if (trashMode.value) {
    await loadDeleted()
  } else if (archiveMode.value) {
    await loadArchived()
  } else {
    await load(true)
  }
}

async function onArchiveList(list: Checklist) {
  await archive(list.id)
  showUndo(
    strings.listArchived,
    () => {
      void unarchive(list.id).catch(() => showError(strings.unarchiveFailed))
    },
    { timeout: 6000 },
  )
}

async function onUnarchiveList(list: Checklist) {
  await unarchive(list.id)
  showInfo(strings.listUnarchived)
}

const confirmingEmptyTrash = ref(false)

async function submitEmptyTrash() {
  confirmingEmptyTrash.value = false
  await emptyTrash()
  showInfo(strings.trashEmptiedToast)
}

async function onRestoreList(list: Checklist) {
  await restore(list.id)
  showInfo(strings.listRestored)
}

// ----- Sort -----

const currentSort = ref<ChecklistSort>('custom')
const isCustomSort = computed(() => currentSort.value === 'custom')

const sortOptions: { value: ChecklistSort; label: string }[] = [
  { value: 'name_asc', label: t('pantry', 'Name A–Z') },
  { value: 'name_desc', label: t('pantry', 'Name Z–A') },
  { value: 'custom', label: t('pantry', 'Custom') },
]

async function loadSortPref() {
  const prefs = await getChecklistSort(houseIdNum.value)
  currentSort.value = prefs.sort
  sortBy.value = prefs.sort
}

async function changeSort(value: ChecklistSort) {
  currentSort.value = value
  sortBy.value = value
  await setChecklistSort(houseIdNum.value, value)
  await load(value)
}

onMounted(async () => {
  await loadSortPref()
  await load(true)
})
watch(
  () => props.houseId,
  async () => {
    await loadSortPref()
    await load(true)
  },
)

function startShopping() {
  void router.push({
    name: 'shopping-start',
    params: { houseId: String(houseIdNum.value) },
    query: { lists: 'all' },
  })
}

const showCategoryManager = ref(false)
const showLabelManager = ref(false)
const showCustomFieldManager = ref(false)
const showStoreManager = ref(false)

const showCreate = ref(false)

async function submitCreate(data: ChecklistFormData) {
  const list = await create(
    data.name,
    data.description || null,
    data.icon,
    data.color || null,
    data.attachments,
    data.isPrivate,
  )
  showCreate.value = false
  await router.push({
    name: detailRoute,
    params: { houseId: String(houseIdNum.value), listId: String(list.id) },
  })
}

const editing = ref<Checklist | null>(null)

function startEdit(list: Checklist) {
  editing.value = list
}

async function submitEdit(data: ChecklistFormData) {
  const target = editing.value
  if (!target) return
  await update(target.id, {
    name: data.name,
    description: data.description,
    icon: data.icon,
    color: data.color || null,
  })
  try {
    if (data.newOwnerUid) {
      await setOwner(target.id, data.newOwnerUid)
    } else if (data.isPrivate !== !!target.isPrivate) {
      await setPrivacy(target.id, data.isPrivate)
    }
  } catch (e) {
    showError((e as Error).message)
  }
  editing.value = null
}

const editingDefaults = ref<Checklist | null>(null)

function openItemDefaults() {
  editingDefaults.value = editing.value
  editing.value = null
}

function onItemDefaultsSaved(updated: Checklist) {
  replace(updated)
}

const duplicating = ref<Checklist | null>(null)
const duplicatingInFlight = ref(false)
const applying = ref<Checklist | null>(null)

function startDuplicate(list: Checklist) {
  duplicating.value = list
}

async function submitDuplicate(data: { name: string; resetDone: boolean; kind: ListKind }) {
  const target = duplicating.value
  if (!target) return
  const asKind = data.kind
  duplicatingInFlight.value = true
  try {
    // The copy opens in its own kind's section.
    const created =
      asKind === props.kind
        ? await duplicate(target.id, data.name, data.resetDone)
        : await useChecklists(houseIdNum.value, asKind).duplicateFrom(target.id, data.name)
    duplicating.value = null
    await router.push({
      name: LIST_KIND_ROUTES[asKind].detail,
      params: { houseId: String(houseIdNum.value), listId: String(created.id) },
    })
  } catch {
    showError(strings.duplicateFailed)
  } finally {
    duplicatingInFlight.value = false
  }
}

const deleting = ref<Checklist | null>(null)
const deleteConfirmBody = computed(() => {
  const name = deleting.value?.name ?? ''
  if (trashMode.value) {
    return t(
      'pantry',
      'Permanently delete {name}? Every item in this list will also be erased. This cannot be undone.',
      { name },
    )
  }
  return t('pantry', 'Move {name} to the trash? You can restore it later.', { name })
})
const deleteDialogTitle = computed(() =>
  trashMode.value ? strings.deletePermanentlyDialogTitle : strings.deleteDialogTitle,
)
const deleteDialogAction = computed(() =>
  trashMode.value ? strings.deletePermanently : strings.remove,
)

function confirmDelete(list: Checklist) {
  deleting.value = list
}

async function submitDelete() {
  const target = deleting.value
  if (!target) return
  if (trashMode.value) {
    await removePermanently(target.id)
    deleting.value = null
    showInfo(strings.listPermanentlyDeleted)
    return
  }
  const id = target.id
  await remove(id)
  deleting.value = null
  showUndo(
    strings.listMovedToTrash,
    () => {
      void restore(id).catch(() => showError(strings.restoreFailed))
    },
    { timeout: 6000 },
  )
}

// ----- Reorder (custom sort only) -----

type GridItem =
  { type: 'list'; key: string; list: Checklist } | { type: 'placeholder'; key: string }

const draggingListId = ref<number | null>(null)
const dropIndex = ref<number | null>(null)
const gridWrapRef = ref<HTMLElement | null>(null)

function buildGridItems(): GridItem[] {
  if (draggingListId.value === null || dropIndex.value === null) {
    return lists.value.map((l) => ({ type: 'list' as const, key: 'l-' + l.id, list: l }))
  }
  const without = lists.value.filter((l) => l.id !== draggingListId.value)
  const clamped = Math.max(0, Math.min(dropIndex.value, without.length))
  const items: GridItem[] = without.map((l) => ({
    type: 'list' as const,
    key: 'l-' + l.id,
    list: l,
  }))
  items.splice(clamped, 0, { type: 'placeholder', key: 'drop-placeholder' })
  return items
}

const gridItems = computed(() => buildGridItems())

function onCardDragStart(listId: number, e: DragEvent) {
  if (!isCustomSort.value || !e.dataTransfer) return
  draggingListId.value = listId
  dropIndex.value = null
  e.dataTransfer.effectAllowed = 'move'
  e.dataTransfer.setData('application/x-pantry-list', String(listId))
}

function onCardDragEnd() {
  draggingListId.value = null
  dropIndex.value = null
}

function computeDropIndex(hoveredListId: number, clientX: number, target: HTMLElement | null) {
  const dragId = draggingListId.value
  if (dragId === null || dragId === hoveredListId) return
  const without = lists.value.filter((l) => l.id !== dragId)
  const idx = without.findIndex((l) => l.id === hoveredListId)
  if (idx === -1) return
  if (target) {
    const rect = target.getBoundingClientRect()
    const past = clientX > rect.left + rect.width / 2
    dropIndex.value = past ? idx + 1 : idx
  } else {
    dropIndex.value = idx
  }
}

function onCardDragOver(hoveredListId: number, e: DragEvent) {
  if (!isCustomSort.value) return
  if (!e.dataTransfer?.types.includes('application/x-pantry-list')) return
  computeDropIndex(hoveredListId, e.clientX, e.currentTarget as HTMLElement | null)
}

function onPlaceholderDrop() {
  commitReorder()
}

async function commitReorder() {
  const dragId = draggingListId.value
  const idx = dropIndex.value
  draggingListId.value = null
  dropIndex.value = null

  if (dragId === null || idx === null) return

  const dragged = lists.value.find((l) => l.id === dragId)
  if (!dragged) return

  const without = lists.value.filter((l) => l.id !== dragId)
  const clampedIndex = Math.min(idx, without.length)
  const reordered = [...without]
  reordered.splice(clampedIndex, 0, dragged)

  const items = reordered.map((l, i) => ({ id: l.id, sortOrder: i }))
  await reorder(items)
}

function onDropCapture() {
  commitReorder()
}
function onDragEndCapture() {
  draggingListId.value = null
  dropIndex.value = null
}
onMounted(() => {
  gridWrapRef.value?.addEventListener('drop', onDropCapture, true)
  gridWrapRef.value?.addEventListener('dragend', onDragEndCapture, true)
})
onBeforeUnmount(() => {
  gridWrapRef.value?.removeEventListener('drop', onDropCapture, true)
  gridWrapRef.value?.removeEventListener('dragend', onDragEndCapture, true)
})

useTouchReorder(
  gridWrapRef,
  {
    onDragStart(id) {
      draggingListId.value = id
      dropIndex.value = null
    },
    onReorderOver(hoveredId, clientX) {
      const el =
        gridWrapRef.value?.querySelector<HTMLElement>(`[data-drag-id="${hoveredId}"]`) ?? null
      computeDropIndex(hoveredId, clientX, el)
    },
    onDrop: commitReorder,
    onCancel() {
      draggingListId.value = null
      dropIndex.value = null
    },
  },
  isCustomSort,
)

const strings = {
  ...listKindStrings(props.kind),
  // TRANSLATORS: Button that opens Shopping Mode to shop the house's lists.
  shop: t('pantry', 'Start shopping'),
  manageCategories: t('pantry', 'Manage categories'),
  manageCustomFields: t('pantry', 'Manage custom fields'),
  manageLabels: t('pantry', 'Manage labels'),
  // TRANSLATORS: Noun (plural), shops where items are bought. Toolbar button opening the store manager.
  manageStores: t('pantry', 'Manage stores'),
  cancel: t('pantry', 'Cancel'),
  // TRANSLATORS: Verb, menu button that opens a list for editing.
  edit: t('pantry', 'Edit'),
  // TRANSLATORS: Verb, menu button that creates a copy of a list.
  duplicate: t('pantry', 'Duplicate'),
  // TRANSLATORS: Menu entry on a template: copy its items into a checklist or inventory.
  applyToList: t('pantry', 'Apply to list'),
  // TRANSLATORS: Menu entry on a checklist or inventory: copy a template's items into it.
  applyTemplate: t('pantry', 'Apply template'),
  // TRANSLATORS: Prefix before a relative time on a list card, e.g. "Completed · 3 days ago". The whole list was checked off then.
  completed: t('pantry', 'Completed'),
  // TRANSLATORS: Verb, menu button that moves a list to the trash.
  remove: t('pantry', 'Remove'),
  deletePermanently: t('pantry', 'Delete permanently'),
  // TRANSLATORS: Verb, menu button that restores a list from the trash.
  restore: t('pantry', 'Restore'),
  // TRANSLATORS: Verb, menu button that archives a list.
  archive: t('pantry', 'Archive'),
  // TRANSLATORS: Verb, menu button that restores a list from the archive.
  unarchive: t('pantry', 'Unarchive'),
  allListsTitle: allListsStrings(props.kind).title,
  allListsBody: allListsStrings(props.kind).body,
  sortLabel: t('pantry', 'Sort order'),
  // TRANSLATORS: Noun, label of the toggle button that shows deleted lists.
  trashLabel: t('pantry', 'Trash'),
  // TRANSLATORS: Noun, label of the toggle button that shows archived lists.
  archiveLabel: t('pantry', 'Archive'),
  trashEmptyTitle: t('pantry', 'Trash is empty'),
  emptyTrashAction: t('pantry', 'Empty trash'),
  emptyTrashTitle: t('pantry', 'Empty trash?'),
  trashEmptiedToast: t('pantry', 'Trash emptied'),
  restoreFailed: t('pantry', 'Could not restore from trash'),
  unarchiveFailed: t('pantry', 'Could not restore from the archive'),
}

const sortMenuName = computed(() => {
  const label = sortOptions.find((o) => o.value === currentSort.value)?.label ?? ''
  // TRANSLATORS: {value} is the active sort option name, e.g. 'Name A–Z'.
  return t('pantry', 'Sort by: {value}', { value: label })
})

const toolbarActions = computed<ToolbarAction[]>(() => {
  const actions: ToolbarAction[] = []

  if (isActiveView.value) {
    actions.push({
      key: 'sort',
      type: 'menu',
      label: sortMenuName.value,
      caption: strings.sortLabel,
      icon: SortIcon,
      priority: 5,
      options: sortOptions.map((opt) => ({
        key: opt.value,
        label: opt.label,
        active: currentSort.value === opt.value,
        onClick: () => changeSort(opt.value),
      })),
    })
  }

  actions.push(
    {
      key: 'archive',
      label: strings.archiveLabel,
      icon: ArchiveOutlineIcon,
      variant: archiveMode.value ? 'primary' : 'tertiary',
      pressed: archiveMode.value,
      priority: 2,
      onClick: toggleArchive,
    },
    {
      key: 'trash',
      label: strings.trashLabel,
      icon: TrashCanIcon,
      variant: trashMode.value ? 'primary' : 'tertiary',
      pressed: trashMode.value,
      priority: 3,
      onClick: toggleTrash,
    },
  )

  if (isActiveView.value && can.value.canEditLists) {
    actions.push(
      {
        key: 'manage-categories',
        label: strings.manageCategories,
        icon: CategoryEntityIcon,
        alwaysCollapsed: true,
        onClick: () => {
          showCategoryManager.value = true
        },
      },
      {
        key: 'manage-labels',
        label: strings.manageLabels,
        icon: LabelEntityIcon,
        alwaysCollapsed: true,
        onClick: () => {
          showLabelManager.value = true
        },
      },
      {
        key: 'manage-stores',
        label: strings.manageStores,
        icon: StoreEntityIcon,
        alwaysCollapsed: true,
        onClick: () => {
          showStoreManager.value = true
        },
      },
    )
  }

  if (isActiveView.value && can.value.canEditFields) {
    actions.push({
      key: 'manage-custom-fields',
      label: strings.manageCustomFields,
      icon: FormatListBulletedTypeIcon,
      alwaysCollapsed: true,
      onClick: () => {
        showCustomFieldManager.value = true
      },
    })
  }

  if (isActiveView.value && isChecklist.value && lists.value.length > 0) {
    actions.push({
      key: 'shop',
      label: strings.shop,
      icon: CartIcon,
      variant: 'primary',
      priority: 4,
      onClick: startShopping,
    })
  }

  if (isActiveView.value && can.value.canCreateLists) {
    actions.push({
      key: 'new-list',
      label: strings.newList,
      icon: PlusIcon,
      variant: 'primary',
      priority: 6,
      onClick: () => {
        showCreate.value = true
      },
    })
  }

  return actions
})
</script>

<style scoped lang="scss">
.pantry-lists {
  &__body {
    max-width: 1100px;
    margin: 0 auto;
  }

  &__grid {
    list-style: none;
    padding: 0;
    margin: 0;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
    gap: 1rem;
  }

  &__trash-bar {
    display: flex;
    justify-content: flex-end;
    padding: 0.5rem 0 0.75rem;
  }
}

.pantry-list-card-wrap {
  position: relative;
  transition:
    opacity 0.15s ease,
    transform 0.15s ease;

  &__actions,
  .pantry-list-card__actions {
    position: absolute;
    top: 0.5rem;
    inset-inline-end: 0.5rem;
    z-index: 1;
  }

  &--dragging {
    opacity: 0.35;
  }
}

.pantry-list-card-placeholder {
  min-height: 80px;
  border: 3px dashed var(--color-primary-element);
  border-radius: var(--border-radius-large, 12px);
  background: rgba(var(--color-primary-element-rgb, 0, 120, 212), 0.08);
  list-style: none;
}

.pantry-list-card {
  display: flex;
  gap: 0.75rem;
  padding: 1rem;
  padding-inline-end: 3rem;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large, 12px);
  background: var(--color-main-background);
  color: inherit;
  text-decoration: none;
  transition: background-color 0.15s ease;

  &--meta {
    border-style: dashed;
    background: var(--color-background-hover);
    padding-inline-end: 1rem;
  }

  &:hover,
  &:focus-visible {
    background: var(--color-background-hover);
  }

  &__icon-wrap {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    width: 44px;
    height: 44px;
    border-radius: 12px;
    background: var(--color-background-dark);
    color: var(--color-primary-element);

    &--meta {
      background: var(--color-primary-element);
      color: var(--color-primary-element-text);
    }
  }

  &__icon {
    color: inherit;
  }

  &__body {
    flex: 1;
    min-width: 0;

    h3 {
      margin: 0 0 4px 0;
      font-size: 1.05rem;
    }

    p {
      margin: 0;
      color: var(--color-text-maxcontrast);
      font-size: 0.9rem;
    }

    .pantry-list-card__completed {
      margin-top: 4px;
      font-size: 0.8rem;
    }
  }

  &__completed-sep {
    margin: 0 0.25em;
  }
}

.pantry-center {
  display: flex;
  justify-content: center;
  padding: 2rem;
}

.pantry-sort-active {
  font-weight: 600;
}
</style>
