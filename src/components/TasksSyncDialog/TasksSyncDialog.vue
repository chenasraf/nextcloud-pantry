<template>
  <NcDialog
    :name="strings.title"
    :open="open"
    size="normal"
    close-on-click-outside
    @update:open="(v) => !v && close()"
  >
    <div v-if="loading" class="tasks-sync__loading">
      <NcLoadingIcon :size="32" />
    </div>
    <form
      v-else-if="turningOff"
      :id="offFormId"
      class="tasks-sync"
      autocomplete="off"
      @submit.prevent="turnOff"
    >
      <fieldset class="tasks-sync__scope">
        <legend>{{ strings.offQuestion }}</legend>
        <NcCheckboxRadioSwitch v-model="keepTasks" :value="false" :name="offName" type="radio">
          {{ strings.removeTasks }}
        </NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch v-model="keepTasks" :value="true" :name="offName" type="radio">
          {{ strings.keepTasks }}
        </NcCheckboxRadioSwitch>
      </fieldset>
      <p class="tasks-sync__hint">
        {{ keepTasks ? strings.keepTasksHint : strings.removeTasksHint }}
      </p>
    </form>
    <form v-else :id="formId" class="tasks-sync" autocomplete="off" @submit.prevent="save">
      <p class="tasks-sync__hint">{{ strings.hint }}</p>
      <NcNoteCard v-if="current?.enabled && !current.taskList" type="warning">
        {{ strings.taskListGone }}
      </NcNoteCard>
      <NcSelect
        v-model="selection"
        :options="options"
        :clearable="false"
        :input-label="strings.taskListLabel"
        label="label"
        :calculate-position="ncSelectCalculatePosition"
      />
      <NcTextField
        v-if="selection.taskListId === null"
        v-model="newName"
        :label="strings.newNameLabel"
        autocomplete="off"
      />
      <fieldset class="tasks-sync__scope">
        <legend>{{ strings.scopeLabel }}</legend>
        <NcCheckboxRadioSwitch v-model="scope" value="all" :name="scopeName" type="radio">
          {{ strings.scopeAll }}
        </NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch v-model="scope" value="scheduled" :name="scopeName" type="radio">
          {{ strings.scopeScheduled }}
        </NcCheckboxRadioSwitch>
      </fieldset>
    </form>
    <template v-if="turningOff" #actions>
      <NcButton :disabled="busy" @click="turningOff = false">{{ strings.back }}</NcButton>
      <NcButton :form="offFormId" type="submit" variant="error" :disabled="busy">
        <template v-if="busy" #icon><NcLoadingIcon :size="20" /></template>
        {{ strings.turnOff }}
      </NcButton>
    </template>
    <template v-else #actions>
      <NcButton
        v-if="current?.enabled"
        variant="error"
        :disabled="busy"
        class="tasks-sync__off"
        @click="turningOff = true"
      >
        {{ strings.turnOff }}
      </NcButton>
      <NcButton :disabled="busy" @click="close">{{ strings.cancel }}</NcButton>
      <NcButton
        :form="formId"
        type="submit"
        variant="primary"
        :disabled="loading || busy || (selection.taskListId === null && !newName.trim())"
      >
        <template v-if="busy" #icon><NcLoadingIcon :size="20" /></template>
        {{ current?.enabled ? strings.save : strings.turnOn }}
      </NcButton>
    </template>
  </NcDialog>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { disableTaskSync, enableTaskSync, getTaskSync, listTaskLists } from '@/api/tasks'
import type { Checklist, TaskList, TaskSync, TaskSyncScope } from '@/api/types'
import { ncSelectCalculatePosition } from '@/utils/ncSelectPosition'

interface TaskListOption {
  taskListId: number | null
  label: string
}

const props = defineProps<{
  open: boolean
  houseId: number
  list: Checklist
}>()

const emit = defineEmits<{
  'update:open': [value: boolean]
  changed: [sync: TaskSync]
}>()

const strings = {
  // TRANSLATORS: Dialog title. "Tasks" is the Nextcloud Tasks app.
  title: t('pantry', 'Sync with Tasks'),
  hint: t(
    'pantry',
    'Items on this list show up in Nextcloud Tasks and any to-do app connected to your account. Only you see them; other members can turn this on for themselves.',
  ),
  taskListGone: t(
    'pantry',
    'The task list this list synced into is gone or can no longer be changed. Pick another one.',
  ),
  taskListLabel: t('pantry', 'Task list'),
  // TRANSLATORS: Option at the top of the task list picker that creates a new Nextcloud Tasks list.
  newTaskList: t('pantry', 'New task list'),
  newNameLabel: t('pantry', 'Name of the new task list'),
  scopeLabel: t('pantry', 'Items to sync:'),
  scopeAll: t('pantry', 'All items'),
  scopeScheduled: t('pantry', 'Only scheduled items'),
  // TRANSLATORS: Button that starts syncing this list to Nextcloud Tasks.
  turnOn: t('pantry', 'Turn on'),
  save: t('pantry', 'Save'),
  cancel: t('pantry', 'Cancel'),
  // TRANSLATORS: Button that stops syncing this list to Nextcloud Tasks.
  turnOff: t('pantry', 'Turn off'),
  back: t('pantry', 'Back'),
  offQuestion: t('pantry', 'What should happen to the synced tasks?'),
  removeTasks: t('pantry', 'Remove the synced tasks'),
  keepTasks: t('pantry', 'Keep them as normal tasks'),
  removeTasksHint: t(
    'pantry',
    'The tasks are removed from Tasks. A task list Pantry created is removed too once it is empty.',
  ),
  keepTasksHint: t(
    'pantry',
    'The tasks stay in Tasks as your own. Changes in Pantry no longer reach them, and changes to them no longer reach Pantry.',
  ),
  turnedOn: t('pantry', 'Tasks sync is on'),
  turnedOff: t('pantry', 'Tasks sync is off'),
  loadFailed: t('pantry', 'Could not load your task lists'),
  saveFailed: t('pantry', 'Could not update Tasks sync'),
}

const formId = 'pantry-tasks-sync-dialog'
const scopeName = 'pantry-tasks-sync-scope'
const offFormId = 'pantry-tasks-sync-off'
const offName = 'pantry-tasks-sync-keep'

const loading = ref(false)
const busy = ref(false)
const turningOff = ref(false)
const keepTasks = ref(false)
const current = ref<TaskSync | null>(null)
const taskLists = ref<TaskList[]>([])
const newName = ref('')
const scope = ref<TaskSyncScope>('all')

const newOption = computed<TaskListOption>(() => ({
  taskListId: null,
  label: strings.newTaskList,
}))

const options = computed<TaskListOption[]>(() => [
  newOption.value,
  ...taskLists.value.map((tl) => ({ taskListId: tl.id, label: tl.name })),
])

const selection = ref<TaskListOption>(newOption.value)

watch(
  () => props.open,
  async (open) => {
    if (!open) return
    turningOff.value = false
    keepTasks.value = false
    loading.value = true
    newName.value = props.list.name
    try {
      const [sync, lists] = await Promise.all([
        getTaskSync(props.houseId, props.list.id),
        listTaskLists(),
      ])
      current.value = sync
      taskLists.value = lists
      scope.value = sync.scope ?? 'all'
      const syncedId = sync.taskList?.id
      selection.value =
        options.value.find((o) => o.taskListId !== null && o.taskListId === syncedId) ??
        newOption.value
    } catch {
      showError(strings.loadFailed)
      close()
    } finally {
      loading.value = false
    }
  },
  { immediate: true },
)

function close() {
  emit('update:open', false)
}

async function save() {
  if (busy.value) return
  busy.value = true
  try {
    const sync = await enableTaskSync(props.houseId, props.list.id, {
      taskListId: selection.value.taskListId,
      newTaskListName: selection.value.taskListId === null ? newName.value.trim() : undefined,
      scope: scope.value,
    })
    emit('changed', sync)
    showSuccess(strings.turnedOn)
    close()
  } catch {
    showError(strings.saveFailed)
  } finally {
    busy.value = false
  }
}

async function turnOff() {
  if (busy.value) return
  busy.value = true
  try {
    const sync = await disableTaskSync(props.houseId, props.list.id, keepTasks.value)
    emit('changed', sync)
    showSuccess(strings.turnedOff)
    close()
  } catch {
    showError(strings.saveFailed)
  } finally {
    busy.value = false
  }
}
</script>

<style scoped lang="scss">
.tasks-sync {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 0.5rem 0;

  &__hint {
    color: var(--color-text-maxcontrast);
  }

  &__loading {
    display: flex;
    justify-content: center;
    padding: 2rem 0;
  }

  &__scope {
    display: flex;
    flex-direction: column;
    border: 0;
    margin: 0;
    padding: 0;

    legend {
      margin-bottom: 0.25rem;
      font-weight: 600;
    }
  }

  &__off {
    margin-inline-end: auto;
  }
}
</style>
