import type { TemplateLists } from '@/api/types'

/** The list attributes {@link ChecklistFormDialog} submits. */
export interface ChecklistFormData {
  name: string
  description: string
  icon: string
  color: string
  /** Whether the list is private to its owner: only they and the people they share it with see it. */
  isPrivate: boolean
  /** The member the list was handed to while editing, or null to keep its owner. */
  newOwnerUid: string | null
  /**
   * Attachments picked while creating a list, saved once it exists: templates
   * for a checklist or inventory, lists for a template. Editing saves them as
   * they change instead.
   */
  attachments?: { templateIds: number[] } | { templateLists: TemplateLists }
}
