<template>
  <NcDialog
    :name="dialogName"
    :open="open"
    size="normal"
    close-on-click-outside
    @update:open="$emit('update:open', $event)"
  >
    <form :id="formId" class="pantry-form" autocomplete="off" @submit.prevent="submit">
      <NcTextField
        v-model="nameValue"
        :label="strings.nameLabel"
        :placeholder="strings.namePlaceholder"
        autocomplete="off"
      />
      <NcTextField
        v-model="descriptionValue"
        :label="strings.descriptionLabel"
        :placeholder="strings.descriptionPlaceholder"
        autocomplete="off"
      />
      <div>
        <label class="pantry-icon-picker__label">{{ strings.iconLabel }}</label>
        <div class="pantry-icon-picker__grid">
          <button
            v-for="opt in CHECKLIST_ICONS"
            :key="opt.key"
            type="button"
            class="pantry-icon-picker__button"
            :class="{ 'pantry-icon-picker__button--active': iconValue === opt.key }"
            :title="opt.label"
            :style="iconValue === opt.key && colorValue ? activeIconStyle : undefined"
            @click="iconValue = opt.key"
          >
            <component :is="opt.component" :size="20" />
          </button>
        </div>
      </div>
      <div>
        <label class="pantry-icon-picker__label">{{ strings.colorLabel }}</label>
        <div class="pantry-color-picker__grid">
          <button
            type="button"
            class="pantry-color-picker__swatch pantry-color-picker__swatch--none"
            :class="{ 'pantry-color-picker__swatch--active': !colorValue }"
            :title="strings.noColor"
            @click="colorValue = ''"
          >
            <CloseIcon :size="14" />
          </button>
          <button
            v-for="c in checklistColorOptions"
            :key="c"
            type="button"
            class="pantry-color-picker__swatch"
            :class="{ 'pantry-color-picker__swatch--active': colorValue === c }"
            :style="{ background: c }"
            :title="c"
            @click="colorValue = colorValue === c ? '' : c"
          />
        </div>
      </div>
      <div v-if="list && list.itemDefaults">
        <label class="pantry-icon-picker__label">{{ strings.itemDefaultsLabel }}</label>
        <NcButton type="button" @click="$emit('open-item-defaults')">
          <template #icon>
            <TuneIcon :size="20" />
          </template>
          {{ strings.itemDefaultsButton }}
        </NcButton>
        <p class="pantry-access-hint">
          {{
            kind === 'checklist' ? strings.itemDefaultsHint : strings.noRecurrenceItemDefaultsHint
          }}
        </p>
      </div>
      <template v-if="houseId !== null">
        <TemplateListsField
          v-if="kind === 'template'"
          :model-value="templateLists"
          :house-id="houseId"
          @update:model-value="changeTemplateLists"
        />
        <ListTemplatesField
          v-else
          :model-value="templateIds"
          :house-id="houseId"
          :every-list-template-ids="everyListTemplateIds"
          @update:model-value="changeTemplateIds"
        />
      </template>
      <div v-if="showPrivacy">
        <NcCheckboxRadioSwitch v-model="privateValue" type="switch">
          {{ strings.privateLabel }}
        </NcCheckboxRadioSwitch>
        <p class="pantry-access-hint">{{ privacyHint }}</p>
      </div>
      <div v-if="list && showPrivacy">
        <label class="pantry-icon-picker__label">{{ strings.handOverLabel }}</label>
        <NcSelect
          v-model="newOwner"
          class="pantry-access-select"
          :options="handOverOptions"
          :placeholder="strings.handOverPlaceholder"
          label="label"
          autocomplete="off"
        />
        <p class="pantry-access-hint">
          {{ list.isPrivate ? strings.handOverPrivateHint : strings.handOverHouseHint }}
        </p>
      </div>
      <div v-if="showAccess">
        <label class="pantry-icon-picker__label">{{ strings.accessLabel }}</label>
        <NcSelect
          class="pantry-access-select"
          :model-value="selectedAccessRoles"
          :options="accessRoleOptions"
          :multiple="true"
          :close-on-select="false"
          :placeholder="strings.accessEveryone"
          label="label"
          autocomplete="off"
          @update:model-value="(opts: AccessOption[]) => changeAccess(opts)"
        />
        <p class="pantry-access-hint">{{ strings.accessHint }}</p>
      </div>
      <ShareEditor
        v-if="list"
        :house-id="list.houseId"
        entity-type="checklist"
        :entity-id="list.id"
        :can-manage="canManageShares"
      />
    </form>
    <template #actions>
      <NcButton @click="$emit('update:open', false)">{{ strings.cancel }}</NcButton>
      <NcButton :form="formId" type="submit" variant="primary" :disabled="!nameValue.trim()">
        {{ list ? strings.save : strings.create }}
      </NcButton>
    </template>
  </NcDialog>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import CloseIcon from '@icons/Close.vue'
import TuneIcon from '@icons/TuneVariant.vue'
import { showError } from '@nextcloud/dialogs'
import type { Checklist, ListKind, TemplateLists } from '@/api/types'
import { listApi } from '@/api/lists'
import { listKindStrings } from '@/composables/useListKind'
import { ListTemplatesField, TemplateListsField } from '@/components/TemplateAttachments'
import type { ChecklistFormData } from './checklistForm'
import { CHECKLIST_ICONS, DEFAULT_CHECKLIST_ICON_KEY } from './checklistIcons'
import { checklistColorOptions, contrastColor } from './checklistColors'
import { useCurrentHouse } from '@/composables/useCurrentHouse'
import { useRoles } from '@/composables/useRoles'
import { useHouseMembers } from '@/composables/useHouseMembers'
import { getListRoles, setListRoles } from '@/api/roles'
import { ShareEditor } from '@/components/ShareEditor'
import { getCurrentUserId } from '@/utils/currentUser'

const props = defineProps<{
  open: boolean
  list?: Checklist | null
  /** The kind being created or edited; falls back to the list's own. */
  kind?: ListKind
}>()

const kind = computed<ListKind>(() => props.kind ?? props.list?.kind ?? 'checklist')

const emit = defineEmits<{
  'update:open': [value: boolean]
  save: [data: ChecklistFormData]
  'open-item-defaults': []
}>()

const formId = 'pantry-checklist-form-dialog'
const nameValue = ref('')
const descriptionValue = ref('')
const iconValue = ref(DEFAULT_CHECKLIST_ICON_KEY)
const colorValue = ref('')

const { isAdmin, houseId } = useCurrentHouse()

// -------- Privacy --------
// Anyone creating a list may make it private. Afterwards only an admin can take
// a house list private, and only the owner can give a private list back.
const privateValue = ref(false)
const isListOwner = computed(
  () => !!props.list?.isPrivate && props.list.ownerUid === getCurrentUserId(),
)
const showPrivacy = computed(() => {
  if (!props.list) return true
  return props.list.isPrivate ? isListOwner.value : isAdmin.value
})
const privacyHint = computed(() => {
  if (props.list && !props.list.isPrivate && privateValue.value) {
    return strings.privateTakeoverHint
  }
  return strings.privateHint
})
// The owner of a private list, or an admin on a house list, can hand it to a
// member as that member's private list.
interface MemberOption {
  id: string
  label: string
}
const membersApi = computed(() => (houseId.value !== null ? useHouseMembers(houseId.value) : null))
const handOverOptions = computed<MemberOption[]>(
  () =>
    membersApi.value?.members.value
      .filter((m) => m.userId !== props.list?.ownerUid)
      .map((m) => ({ id: m.userId, label: m.displayName })) ?? [],
)
const newOwner = ref<MemberOption | null>(null)

const canManageShares = computed(() => (props.list?.isPrivate ? isListOwner.value : isAdmin.value))

// -------- Access (admin-only, edit mode, house lists) --------
const showAccess = computed(
  () => !!props.list && !props.list.isPrivate && !privateValue.value && isAdmin.value,
)
interface AccessOption {
  id: number
  label: string
}
// Resolve the roles composable only when the house id changes — calling
// useRoles() triggers a fetch, so it must NOT live inside the options getter
// (that would re-fetch on every reactive read and loop endlessly).
const rolesApi = computed(() => (houseId.value !== null ? useRoles(houseId.value) : null))
const accessRoleOptions = computed<AccessOption[]>(
  () => rolesApi.value?.roles.value.map((r) => ({ id: r.id, label: r.name })) ?? [],
)
const selectedAccessRoles = ref<AccessOption[]>([])

async function loadListAccess() {
  if (!props.list) {
    selectedAccessRoles.value = []
    return
  }
  const ids = await getListRoles(props.list.houseId, props.list.id)
  selectedAccessRoles.value = accessRoleOptions.value.filter((o) => ids.includes(o.id))
}

async function changeAccess(options: AccessOption[]) {
  if (!props.list) return
  selectedAccessRoles.value = options
  await setListRoles(
    props.list.houseId,
    props.list.id,
    options.map((o) => o.id),
  )
}

// -------- Attached templates --------
// Editing saves each change as it is made, like access; creating keeps the
// picks until the list exists (see ChecklistFormData.attachments).
const templateIds = ref<number[]>([])
const everyListTemplateIds = ref<number[]>([])
const emptyTemplateLists = (): TemplateLists => ({
  everyList: false,
  listIds: [],
  learnItems: false,
  updateItems: false,
  updateSkipFields: [],
})
const templateLists = ref<TemplateLists>(emptyTemplateLists())

async function loadAttachments(list: Checklist) {
  const resource = listApi(kind.value)
  if (kind.value === 'template') {
    templateLists.value = await resource.getTemplateLists(list.houseId, list.id)
  } else {
    const attached = await resource.getAttachedTemplates(list.houseId, list.id)
    templateIds.value = attached.templateIds
    everyListTemplateIds.value = attached.everyListTemplateIds
  }
}

async function changeTemplateIds(ids: number[]) {
  templateIds.value = ids
  if (!props.list) return
  try {
    const saved = await listApi(kind.value).setAttachedTemplates(
      props.list.houseId,
      props.list.id,
      ids,
    )
    templateIds.value = saved.templateIds
  } catch (e) {
    showError((e as Error).message)
  }
}

async function changeTemplateLists(value: TemplateLists) {
  templateLists.value = value
  if (!props.list) return
  try {
    templateLists.value = await listApi('template').setTemplateLists(
      props.list.houseId,
      props.list.id,
      value,
    )
  } catch (e) {
    showError((e as Error).message)
  }
}

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen) {
      templateIds.value = []
      everyListTemplateIds.value = []
      templateLists.value = emptyTemplateLists()
      if (props.list) {
        nameValue.value = props.list.name
        descriptionValue.value = props.list.description ?? ''
        iconValue.value = props.list.icon ?? DEFAULT_CHECKLIST_ICON_KEY
        colorValue.value = props.list.color ?? ''
        privateValue.value = !!props.list.isPrivate
        newOwner.value = null
        if (isAdmin.value && !props.list.isPrivate) void loadListAccess()
        void loadAttachments(props.list).catch(() => {})
      } else {
        nameValue.value = ''
        descriptionValue.value = ''
        iconValue.value = DEFAULT_CHECKLIST_ICON_KEY
        colorValue.value = ''
        privateValue.value = false
      }
    }
  },
  { immediate: true },
)

const dialogName = computed(() => {
  const kindStrings = listKindStrings(kind.value)
  return props.list ? kindStrings.editTitle : kindStrings.createTitle
})

const activeIconStyle = computed(() =>
  colorValue.value
    ? { background: colorValue.value, color: contrastColor(colorValue.value) }
    : undefined,
)

function submit() {
  const name = nameValue.value.trim()
  if (!name) return
  emit('save', {
    name,
    description: descriptionValue.value.trim(),
    icon: iconValue.value,
    color: colorValue.value,
    isPrivate: privateValue.value,
    newOwnerUid: newOwner.value?.id ?? null,
    ...(props.list
      ? {}
      : {
          attachments:
            kind.value === 'template'
              ? { templateLists: templateLists.value }
              : { templateIds: templateIds.value },
        }),
  })
}

const strings = {
  nameLabel: t('pantry', 'Name'),
  namePlaceholder: t('pantry', 'e.g. Weekly groceries'),
  descriptionLabel: t('pantry', 'Description (optional)'),
  descriptionPlaceholder: t('pantry', 'A short description'),
  iconLabel: t('pantry', 'Icon:'),
  colorLabel: t('pantry', 'Color:'),
  noColor: t('pantry', 'Default (no color)'),
  // TRANSLATORS: Section label in the list settings, for the values new items on the list start with.
  itemDefaultsLabel: t('pantry', 'Item defaults:'),
  itemDefaultsButton: t('pantry', 'Edit item defaults'),
  itemDefaultsHint: t(
    'pantry',
    'Pre-fill the recurrence, stores, category, labels, quantity and custom fields of new items.',
  ),
  noRecurrenceItemDefaultsHint: t(
    'pantry',
    'Pre-fill the stores, category, labels, quantity and custom fields of new items.',
  ),
  // TRANSLATORS: Switch in the list settings that keeps a list to its owner and the people they share it with
  privateLabel: t('pantry', 'Private'),
  privateHint: t(
    'pantry',
    'Only you and the people you share it with can see it. House admins cannot see it either.',
  ),
  privateTakeoverHint: t(
    'pantry',
    'The list becomes yours. Everyone else loses access unless you share it with them.',
  ),
  handOverLabel: t('pantry', 'Give to:'),
  handOverPlaceholder: t('pantry', 'Choose a member'),
  handOverPrivateHint: t(
    'pantry',
    'They become the owner. You lose access unless they share it with you.',
  ),
  handOverHouseHint: t(
    'pantry',
    'The list becomes private to them. Everyone else, you included, loses access unless they share it.',
  ),
  accessLabel: t('pantry', 'Access:'),
  accessEveryone: t('pantry', 'Everyone'),
  accessHint: t(
    'pantry',
    'Leave empty to let every role access this list. Select roles to restrict access to their members (admins always have access).',
  ),
  cancel: t('pantry', 'Cancel'),
  create: t('pantry', 'Create'),
  save: t('pantry', 'Save'),
}
</script>

<style scoped lang="scss">
.pantry-form {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 0.5rem 0;
}

.pantry-access-hint {
  margin: 0.35rem 0 0;
  font-size: 0.85em;
  color: var(--color-text-maxcontrast);
}

// Match the full-width sharing picker below it.
.pantry-access-select {
  width: 100%;
}

.pantry-icon-picker {
  &__label {
    display: block;
    font-weight: 600;
    font-size: 0.85rem;
    margin-bottom: 0.35rem;
  }

  &__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(42px, 1fr));
    gap: 0.35rem;
  }

  &__button {
    aspect-ratio: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 2px solid transparent;
    border-radius: var(--border-radius, 4px);
    background: var(--color-background-dark);
    color: var(--color-main-text);
    cursor: pointer;
    transition:
      border-color 0.15s,
      background 0.15s;

    &:hover {
      background: var(--color-background-hover);
    }

    &--active {
      border-color: var(--color-primary-element);
      background: var(--color-primary-element-light);
    }
  }
}

.pantry-color-picker {
  &__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(28px, 1fr));
    gap: 0.4rem;
  }

  &__swatch {
    aspect-ratio: 1;
    border: 2px solid transparent;
    border-radius: 50%;
    cursor: pointer;
    padding: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform 0.1s ease;

    &:hover {
      transform: scale(1.1);
    }

    &--active {
      border-color: var(--color-main-text);
      box-shadow: 0 0 0 2px var(--color-main-background);
    }

    &--none {
      background: var(--color-background-dark);
      color: var(--color-text-maxcontrast);
      border: 1px dashed var(--color-border);

      &.pantry-color-picker__swatch--active {
        border-style: solid;
        border-color: var(--color-main-text);
      }
    }
  }
}
</style>
