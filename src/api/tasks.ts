import { ocs } from '@/axios'
import type { TaskList, TaskSync, TaskSyncScope } from './types'

export async function listTaskLists(): Promise<TaskList[]> {
  const resp = await ocs.get<TaskList[]>('/tasks/lists')
  return resp.data ?? []
}

export async function getTaskSync(houseId: number, listId: number): Promise<TaskSync> {
  const resp = await ocs.get<TaskSync>(`/houses/${houseId}/lists/${listId}/tasks-sync`)
  return resp.data
}

/**
 * Turn on or change the current account's Tasks sync for a checklist.
 * A null `taskListId` creates a new task list named `newTaskListName`.
 */
export async function enableTaskSync(
  houseId: number,
  listId: number,
  input: { taskListId: number | null; newTaskListName?: string; scope: TaskSyncScope },
): Promise<TaskSync> {
  const resp = await ocs.put<TaskSync>(`/houses/${houseId}/lists/${listId}/tasks-sync`, input)
  return resp.data
}

/**
 * Sync an item the current account unlinked (by deleting its task in Tasks)
 * back into their task list.
 */
export async function relinkTaskItem(
  houseId: number,
  listId: number,
  itemId: number,
): Promise<TaskSync> {
  const resp = await ocs.post<TaskSync>(
    `/houses/${houseId}/lists/${listId}/items/${itemId}/tasks-sync`,
  )
  return resp.data
}

/**
 * Turn off the current account's Tasks sync for a checklist. The synced tasks
 * are removed, or with `keepTasks` left in Tasks as the account's own.
 */
export async function disableTaskSync(
  houseId: number,
  listId: number,
  keepTasks = false,
): Promise<TaskSync> {
  const resp = await ocs.delete<TaskSync>(`/houses/${houseId}/lists/${listId}/tasks-sync`, {
    params: { keepTasks },
  })
  return resp.data
}
