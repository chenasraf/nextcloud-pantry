<template>
  <NcAppNavigation>
    <template #list>
      <template v-if="currentHouseId !== null">
        <li class="pantry-nav__house-label" :title="house?.name">
          {{ house?.name ?? '' }}
        </li>

        <NcAppNavigationItem
          v-if="perms.canViewLists"
          :name="strings.lists"
          :to="{ name: 'lists', params: { houseId: String(currentHouseId) } }"
          :active="route.name === 'lists'"
          :allow-collapse="true"
          :open="listsExpanded"
          @update:open="listsExpanded = $event"
        >
          <template #icon>
            <ClipboardCheckIcon :size="20" />
          </template>
          <NcAppNavigationItem
            :name="strings.allLists"
            :to="{ name: 'all-lists', params: { houseId: String(currentHouseId) } }"
            :active="route.name === 'all-lists'"
          >
            <template #icon>
              <span class="pantry-nav__list-icon pantry-nav__list-icon--meta">
                <ViewListIcon :size="16" />
              </span>
            </template>
          </NcAppNavigationItem>
          <li v-if="checklists.length > 0" class="pantry-nav__separator" role="separator"></li>
          <NcAppNavigationItem
            v-for="list in checklists"
            :key="list.id"
            :name="list.name"
            :to="{
              name: 'list-detail',
              params: { houseId: String(currentHouseId), listId: String(list.id) },
            }"
            :active="route.name === 'list-detail' && currentListId === list.id"
          >
            <template #icon>
              <span class="pantry-nav__list-icon" :style="iconWrapStyle(list.color)">
                <component :is="checklistIconComponent(list.icon)" :size="16" />
                <span v-if="list.isPrivate" class="pantry-nav__private">
                  <PrivateListBadge :size="10" />
                </span>
              </span>
            </template>
          </NcAppNavigationItem>
          <li class="pantry-nav__separator" role="separator"></li>
          <NcAppNavigationItem
            :name="strings.pastTrips"
            :to="{ name: 'shopping-history', params: { houseId: String(currentHouseId) } }"
            :active="route.name === 'shopping-history'"
          >
            <template #icon>
              <span class="pantry-nav__list-icon pantry-nav__list-icon--meta">
                <HistoryIcon :size="16" />
              </span>
            </template>
          </NcAppNavigationItem>
        </NcAppNavigationItem>

        <NcAppNavigationItem
          v-if="perms.canViewLists"
          :name="strings.inventories"
          :to="{ name: 'inventories', params: { houseId: String(currentHouseId) } }"
          :active="route.name === 'inventories'"
          :allow-collapse="true"
          :open="inventoriesExpanded"
          @update:open="inventoriesExpanded = $event"
        >
          <template #icon>
            <CupboardIcon :size="20" />
          </template>
          <NcAppNavigationItem
            :name="strings.allInventories"
            :to="{ name: 'all-inventories', params: { houseId: String(currentHouseId) } }"
            :active="route.name === 'all-inventories'"
          >
            <template #icon>
              <span class="pantry-nav__list-icon pantry-nav__list-icon--meta">
                <ViewListIcon :size="16" />
              </span>
            </template>
          </NcAppNavigationItem>
          <li v-if="inventories.length > 0" class="pantry-nav__separator" role="separator"></li>
          <NcAppNavigationItem
            v-for="list in inventories"
            :key="list.id"
            :name="list.name"
            :to="{
              name: 'inventory-detail',
              params: { houseId: String(currentHouseId), listId: String(list.id) },
            }"
            :active="route.name === 'inventory-detail' && currentListId === list.id"
          >
            <template #icon>
              <span class="pantry-nav__list-icon" :style="iconWrapStyle(list.color)">
                <component :is="checklistIconComponent(list.icon)" :size="16" />
                <span v-if="list.isPrivate" class="pantry-nav__private">
                  <PrivateListBadge :size="10" />
                </span>
              </span>
            </template>
            <template v-if="list.needsRestock" #counter>
              <NcCounterBubble
                :count="list.needsRestock"
                :title="strings.needsRestock(list.needsRestock)"
              />
            </template>
          </NcAppNavigationItem>
        </NcAppNavigationItem>

        <NcAppNavigationItem
          v-if="perms.canViewLists"
          :name="strings.templates"
          :to="{ name: 'templates', params: { houseId: String(currentHouseId) } }"
          :active="route.name === 'templates'"
          :allow-collapse="true"
          :open="templatesExpanded"
          @update:open="templatesExpanded = $event"
        >
          <template #icon>
            <ClipboardTextMultipleIcon :size="20" />
          </template>
          <NcAppNavigationItem
            v-for="list in templates"
            :key="list.id"
            :name="list.name"
            :to="{
              name: 'template-detail',
              params: { houseId: String(currentHouseId), listId: String(list.id) },
            }"
            :active="route.name === 'template-detail' && currentListId === list.id"
          >
            <template #icon>
              <span class="pantry-nav__list-icon" :style="iconWrapStyle(list.color)">
                <component :is="checklistIconComponent(list.icon)" :size="16" />
                <span v-if="list.isPrivate" class="pantry-nav__private">
                  <PrivateListBadge :size="10" />
                </span>
              </span>
            </template>
          </NcAppNavigationItem>
        </NcAppNavigationItem>

        <NcAppNavigationItem
          v-if="perms.canViewPhotos"
          :name="strings.photos"
          :to="{ name: 'photos', params: { houseId: String(currentHouseId) } }"
          :active="isNavActive(['photos', 'photo-'])"
        >
          <template #icon>
            <ImageIcon :size="20" />
          </template>
        </NcAppNavigationItem>

        <NcAppNavigationItem
          v-if="perms.canViewNotes"
          :name="strings.notes"
          :to="{ name: 'notes', params: { houseId: String(currentHouseId) } }"
          :active="isNavActive(['notes', 'note-'])"
        >
          <template #icon>
            <NoteIcon :size="20" />
          </template>
        </NcAppNavigationItem>
      </template>

      <li v-if="currentHouseId === null" class="pantry-nav__welcome">
        {{ strings.welcomeHint }}
      </li>
    </template>

    <template #footer>
      <ul class="pantry-nav__footer-list">
        <NcAppNavigationItem :name="strings.documentation" :href="docsUrl">
          <template #icon>
            <BookOpenPageVariantIcon :size="20" />
          </template>
        </NcAppNavigationItem>
        <NcAppNavigationItem :name="strings.companionApps" :href="companionAppsUrl">
          <template #icon>
            <CellphoneLinkIcon :size="20" />
          </template>
        </NcAppNavigationItem>
        <NcAppNavigationItem
          v-if="currentHouseId !== null"
          :name="strings.settings"
          @click="openSettings"
        >
          <template #icon>
            <CogIcon :size="20" />
          </template>
        </NcAppNavigationItem>
        <NcAppNavigationItem
          v-if="currentHouseId !== null && canAdmin"
          :name="strings.manageHouse"
          :to="{ name: 'house-manage', params: { houseId: String(currentHouseId) } }"
          :active="route.name === 'house-manage'"
        >
          <template #icon>
            <HomeCityIcon :size="20" />
          </template>
        </NcAppNavigationItem>
      </ul>
      <div class="pantry-switcher">
        <button
          ref="triggerRef"
          type="button"
          class="pantry-switcher__trigger"
          :aria-expanded="menuOpen"
          aria-haspopup="menu"
          @click="toggleMenu"
        >
          <HomeIcon :size="20" class="pantry-switcher__icon" />
          <span class="pantry-switcher__label">
            {{ house?.name ?? strings.pickHouse }}
          </span>
          <ChevronUpIcon v-if="menuOpen" :size="18" />
          <ChevronDownIcon v-else :size="18" />
        </button>

        <ul v-if="menuOpen" class="pantry-switcher__menu" role="menu">
          <li
            v-for="h in houses"
            :key="h.id"
            role="menuitem"
            class="pantry-switcher__item"
            :class="{ 'pantry-switcher__item--active': h.id === currentHouseId }"
            @click="pickHouse(h.id)"
          >
            <HomeIcon :size="18" />
            <span class="pantry-switcher__item-name">{{ h.name }}</span>
            <CheckIcon v-if="h.id === currentHouseId" :size="16" />
          </li>

          <li v-if="houses.length > 0" class="pantry-switcher__separator" role="separator"></li>

          <li
            role="menuitem"
            class="pantry-switcher__item pantry-switcher__item--action"
            @click="openCreate"
          >
            <PlusIcon :size="18" />
            <span>{{ strings.createHouse }}</span>
          </li>
        </ul>
      </div>
    </template>
  </NcAppNavigation>

  <SettingsDialog
    v-model:open="showSettings"
    :house-id="currentHouseId"
    :is-owner="isOwner"
    @left="onLeftHouse"
  />

  <NcDialog
    v-if="showCreate"
    :name="strings.createDialogTitle"
    :open="showCreate"
    close-on-click-outside
    @update:open="showCreate = $event"
  >
    <form
      id="pantry-create-house-form"
      class="pantry-create-form"
      autocomplete="off"
      @submit.prevent="submitCreate"
    >
      <NcTextField
        v-model="newName"
        :label="strings.nameLabel"
        :placeholder="strings.namePlaceholder"
        autocomplete="off"
      />
      <NcTextField
        v-model="newDescription"
        :label="strings.descriptionLabel"
        :placeholder="strings.descriptionPlaceholder"
        autocomplete="off"
      />
      <p v-if="createError" class="pantry-create-form__error">{{ createError }}</p>
    </form>
    <template #actions>
      <NcButton @click="showCreate = false">{{ strings.cancel }}</NcButton>
      <NcButton
        form="pantry-create-house-form"
        type="submit"
        variant="primary"
        :disabled="creating || !newName.trim()"
      >
        {{ creating ? strings.creating : strings.create }}
      </NcButton>
    </template>
  </NcDialog>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { t, n } from '@nextcloud/l10n'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import HomeIcon from '@icons/Home.vue'
import ClipboardCheckIcon from '@icons/ClipboardCheck.vue'
import ClipboardTextMultipleIcon from '@icons/ClipboardTextMultiple.vue'
import CupboardIcon from '@icons/Cupboard.vue'
import ViewListIcon from '@icons/ViewList.vue'
import HistoryIcon from '@icons/History.vue'
import ImageIcon from '@icons/Image.vue'
import NoteIcon from '@icons/Note.vue'
import BookOpenPageVariantIcon from '@icons/BookOpenPageVariant.vue'
import CellphoneLinkIcon from '@icons/CellphoneLink.vue'
import CogIcon from '@icons/Cog.vue'
import HomeCityIcon from '@icons/HomeCity.vue'
import ChevronUpIcon from '@icons/ChevronUp.vue'
import ChevronDownIcon from '@icons/ChevronDown.vue'
import CheckIcon from '@icons/Check.vue'
import PlusIcon from '@icons/Plus.vue'
import { useHouses } from '@/composables/useHouses'
import { NO_CAPS } from '@/composables/useCurrentHouse'
import type { Capabilities } from '@/api/types'
import { useChecklists } from '@/composables/useChecklist'
import { PrivateListBadge } from '@/components/PrivateListBadge'
import { allListsStrings, listKindStrings } from '@/composables/useListKind'
import { checklistIconComponent, contrastColor } from '@/components/ChecklistIconPicker'

function iconWrapStyle(color: string | null) {
  if (!color) return undefined
  return { background: color, color: contrastColor(color) }
}
import SettingsDialog from '@/components/SettingsDialog'

const route = useRoute()
const router = useRouter()
const { houses, load, create, findById } = useHouses()

const currentHouseId = computed<number | null>(() => {
  const raw = route.params.houseId
  if (!raw) return null
  const id = Number(Array.isArray(raw) ? raw[0] : raw)
  return Number.isFinite(id) ? id : null
})

const currentListId = computed<number | null>(() => {
  const raw = route.params.listId
  if (!raw) return null
  const id = Number(Array.isArray(raw) ? raw[0] : raw)
  return Number.isFinite(id) ? id : null
})

const house = computed(() =>
  currentHouseId.value !== null ? findById(currentHouseId.value) : undefined,
)

// Effective capabilities for gating sidebar sections. Defaults to all-false
// until the house (with its permissions payload) is loaded.
const perms = computed<Capabilities>(() => house.value?.permissions ?? NO_CAPS)

// Admin status mirrors useCurrentHouse: the resolved role permission, falling
// back to the legacy role string for older payloads.
const canAdmin = computed(
  () =>
    house.value?.isAdmin === true || house.value?.role === 'owner' || house.value?.role === 'admin',
)
const isOwner = computed(() => house.value?.role === 'owner')

// Checklists for the sidebar sub-items. The composable shares per-house
// state, so creates/updates/deletes from other views are reflected here.
const listsExpanded = ref(true)
const checklists = computed(() => {
  const id = currentHouseId.value
  if (id === null) return []
  return useChecklists(id).lists.value
})

const inventoriesExpanded = ref(true)
const inventories = computed(() => {
  const id = currentHouseId.value
  if (id === null) return []
  return useChecklists(id, 'inventory').lists.value
})

const templatesExpanded = ref(true)
const templates = computed(() => {
  const id = currentHouseId.value
  if (id === null) return []
  return useChecklists(id, 'template').lists.value
})

watch(
  currentHouseId,
  (id) => {
    if (id === null) return
    void useChecklists(id).load()
    void useChecklists(id, 'inventory').load()
    void useChecklists(id, 'template').load()
  },
  { immediate: true },
)
/**
 * Prefix-based route matcher for sidebar items. An item is active when the
 * current route name equals any of the given prefixes, or starts with one of
 * them (so sub-pages like `list-detail` highlight their parent `lists` item).
 */
function isNavActive(prefixes: string[]): boolean {
  const name = typeof route.name === 'string' ? route.name : ''
  if (!name) return false
  return prefixes.some((p) => name === p || name.startsWith(p))
}

onMounted(() => {
  void load()
})

// -------- Dropup menu --------
const menuOpen = ref(false)
const triggerRef = ref<HTMLButtonElement | null>(null)

function toggleMenu() {
  menuOpen.value = !menuOpen.value
}

function closeMenu() {
  menuOpen.value = false
}

function onDocumentClick(e: MouseEvent) {
  if (!menuOpen.value) return
  const target = e.target as Node | null
  if (triggerRef.value && target && triggerRef.value.parentElement?.contains(target)) return
  closeMenu()
}

onMounted(() => document.addEventListener('click', onDocumentClick))
onUnmounted(() => document.removeEventListener('click', onDocumentClick))

async function pickHouse(id: number) {
  closeMenu()
  if (id === currentHouseId.value) return
  await router.push({ name: 'lists', params: { houseId: String(id) } })
}

// -------- Settings dialog --------
const showSettings = ref(false)

// The nav item renders as <a href="#">; prevent the default so opening the
// settings dialog does not append "#" to the URL.
function openSettings(e?: Event) {
  e?.preventDefault()
  showSettings.value = true
}

async function onLeftHouse() {
  await router.push({ name: 'home' })
}

// -------- Create house dialog --------
const showCreate = ref(false)
const newName = ref('')
const newDescription = ref('')
const creating = ref(false)
const createError = ref<string | null>(null)

function openCreate() {
  closeMenu()
  showCreate.value = true
}

async function submitCreate() {
  const name = newName.value.trim()
  if (!name) return
  creating.value = true
  createError.value = null
  try {
    const h = await create(name, newDescription.value.trim() || null)
    showCreate.value = false
    newName.value = ''
    newDescription.value = ''
    await router.push({ name: 'lists', params: { houseId: String(h.id) } })
  } catch (e) {
    createError.value = (e as Error).message || t('pantry', 'Could not create house.')
  } finally {
    creating.value = false
  }
}

// Close the menu on route change so it does not linger after navigation.
watch(currentHouseId, closeMenu)

// Bound rather than static: vue-tsc turns the `//` of a static attribute value
// into a comment opener, which breaks type checking for the rest of the template.
const docsUrl = 'https://pantry.casraf.dev/docs'
const companionAppsUrl = 'https://pantry.casraf.dev/docs/getting-started/apps'

const strings = {
  lists: listKindStrings('checklist').title,
  allLists: allListsStrings('checklist').title,
  inventories: listKindStrings('inventory').title,
  allInventories: allListsStrings('inventory').title,
  // TRANSLATORS: Tooltip of the counter on an inventory in the navigation.
  needsRestock: (count: number) =>
    n('pantry', '%n item needs restock', '%n items need restock', count),
  templates: listKindStrings('template').title,
  pastTrips: t('pantry', 'Shopping history'),
  // TRANSLATORS: Sidebar item, noun — the pinboard/corkboard view where photos are displayed, not a plank of wood.
  photos: t('pantry', 'Photo board'),
  notes: t('pantry', 'Notes wall'),
  documentation: t('pantry', 'Documentation'),
  // TRANSLATORS: Sidebar link to the page listing the mobile and desktop client apps
  companionApps: t('pantry', 'Get companion apps'),
  settings: t('pantry', 'Personal settings'),
  manageHouse: t('pantry', 'Manage house'),
  pickHouse: t('pantry', 'Pick a house'),
  createHouse: t('pantry', 'New house …'),
  welcomeHint: t('pantry', 'Pick or create a house to get started.'),
  createDialogTitle: t('pantry', 'Create a house'),
  nameLabel: t('pantry', 'Name'),
  namePlaceholder: t('pantry', 'e.g. Home, Beach house'),
  descriptionLabel: t('pantry', 'Description (optional)'),
  descriptionPlaceholder: t('pantry', 'A short description'),
  create: t('pantry', 'Create'),
  creating: t('pantry', 'Creating …'),
  cancel: t('pantry', 'Cancel'),
}
</script>

<style scoped lang="scss">
.pantry-nav__list-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  width: 24px;
  height: 24px;
  margin-inline-start: 8px;
  margin-inline-end: 6px;
  border-radius: 8px;
  background: var(--color-background-dark);
  color: var(--color-main-text);

  &--meta {
    background: var(--color-primary-element);
    color: var(--color-primary-element-text);
  }
}

.pantry-nav__list-icon:has(.pantry-nav__private) {
  position: relative;
}

.pantry-nav__private {
  position: absolute;
  inset-inline-end: -4px;
  bottom: -4px;
  display: inline-flex;
  padding: 1px;
  border-radius: 50%;
  background: var(--color-main-background);

  :deep(.pantry-private-badge) {
    color: var(--color-main-text);
  }
}

.pantry-nav__separator {
  height: 1px;
  background: var(--color-border-maxcontrast, var(--color-border-dark));
  margin: 1px 12px 1px 4px;
  list-style: none;
}

.pantry-nav__house-label {
  padding: 8px 16px 4px;
  font-weight: 600;
  color: var(--color-text-maxcontrast);
  font-size: 0.8rem;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.pantry-nav__welcome {
  padding: 16px;
  color: var(--color-text-maxcontrast);
  font-size: 0.9rem;
  line-height: 1.4;
}

.pantry-nav__footer-list {
  list-style: none;
  padding: 8px 8px 0;
  margin: 0;
  position: relative;
  z-index: 0;
}

.pantry-switcher {
  position: relative;
  z-index: 1;
  padding: 0 8px 8px;
  border-top: 1px solid var(--color-border);

  &__trigger {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px;
    background: transparent;
    color: var(--color-main-text);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large, 12px);
    cursor: pointer;
    font-size: 0.95rem;
    text-align: left;

    &:hover,
    &:focus-visible {
      background: var(--color-background-hover);
    }
  }

  &__icon {
    color: var(--color-primary-element);
    flex-shrink: 0;
  }

  &__label {
    flex: 1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    font-weight: 500;
  }

  &__menu {
    position: absolute;
    bottom: calc(100% + 4px);
    left: 8px;
    right: 8px;
    list-style: none;
    padding: 6px;
    margin: 0;
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large, 12px);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.15);
    max-height: 60vh;
    overflow-y: auto;
    z-index: 20;
  }

  &__item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 10px;
    border-radius: var(--border-radius, 8px);
    cursor: pointer;
    color: var(--color-main-text);
    font-size: 0.9rem;

    &:hover,
    &:focus-visible {
      background: var(--color-background-hover);
    }

    &--active {
      background: var(--color-primary-element-light);
      color: var(--color-primary-element-light-text);
    }

    &--action {
      color: var(--color-primary-element);
      font-weight: 500;
    }
  }

  &__item-name {
    flex: 1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  &__separator {
    height: 1px;
    background: var(--color-border);
    margin: 4px 2px;
  }
}

.pantry-create-form {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 0.5rem 0;

  &__error {
    color: var(--color-error);
    margin: 0;
  }
}
</style>
