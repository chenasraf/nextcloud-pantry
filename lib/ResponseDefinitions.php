<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Pantry;

/**
 * @psalm-type PantryHouse = array{
 *     id: int,
 *     name: string,
 *     description: string|null,
 *     ownerUid: string,
 *     createdAt: int,
 *     updatedAt: int,
 *     trashRetentionDays: int,
 *     recurrenceTime: int,
 *     fieldReminderTime: int,
 *     timezone: string,
 *     role: string,
 *     isAdmin: bool,
 *     permissions: array<string, bool>,
 * }
 *
 * @psalm-type PantryMember = array{
 *     id: int,
 *     houseId: int,
 *     userId: string,
 *     displayName: string,
 *     role: string,
 *     roleIds: list<int>,
 *     joinedAt: int,
 * }
 *
 * @psalm-type PantryRole = array{
 *     id: int,
 *     houseId: int,
 *     name: string,
 *     roleType: string,
 *     canViewLists: bool,
 *     canCreateLists: bool,
 *     canEditLists: bool,
 *     canDeleteLists: bool,
 *     canAddItems: bool,
 *     canDeleteItems: bool,
 *     canCopyItems: bool,
 *     canMoveItems: bool,
 *     canCheckItems: bool,
 *     canViewPhotos: bool,
 *     canUploadPhotos: bool,
 *     canUpdatePhotos: bool,
 *     canDeletePhotos: bool,
 *     canMovePhotos: bool,
 *     canViewNotes: bool,
 *     canCreateNotes: bool,
 *     canUpdateNotes: bool,
 *     canDeleteNotes: bool,
 * }
 *
 * @psalm-type PantryChecklistColor = '#f44336'|'#e91e63'|'#9c27b0'|'#673ab7'|'#3f51b5'|'#2196f3'|'#03a9f4'|'#00bcd4'|'#009688'|'#4caf50'|'#8bc34a'|'#cddc39'|'#ffeb3b'|'#ffc107'|'#ff9800'|'#ff5722'
 *
 * @psalm-type PantryChecklistIcon = 'clipboard-check'|'clipboard-list'|'format-list-checks'|'cart'|'basket'|'star'|'heart'|'home'|'calendar'|'bell'|'flag'|'bookmark'|'pin'|'map-marker'|'briefcase'|'wrench'|'silverware'|'coffee'|'gift'|'book'|'school'|'palette'|'camera'|'music'|'gamepad'|'run'|'dumbbell'|'pill'|'paw'|'flower'|'tree'|'broom'|'lightbulb'|'package'|'car'|'bike'|'beach'|'tag'
 *
 * @psalm-type PantryItemDefaultMode = 'none'|'fixed'|'remember'
 *
 * @psalm-type PantryItemDefaultField = array{
 *     fieldId: int,
 *     mode: PantryItemDefaultMode,
 *     value?: array{valueText: string|null}|array{valueNumber: float|null}|array{valueBool: bool}|array{valueDate: int|null}|array{valueOptionId: int|null}|array{offsetDays: int|null},
 * }
 *
 * @psalm-type PantryItemDefaults = array{
 *     recurrence: array{mode: PantryItemDefaultMode, value?: array{kind: 'none'|'once'|'recurring', rrule: string|null, repeatFromCompletion: bool}},
 *     stores: array{mode: PantryItemDefaultMode, value?: list<int>},
 *     category: array{mode: PantryItemDefaultMode, value?: int},
 *     labels: array{mode: PantryItemDefaultMode, value?: list<int>},
 *     quantity: array{mode: 'none'|'fixed', value?: string},
 *     fields: list<PantryItemDefaultField>,
 * }
 *
 * @psalm-type PantryInventoryItemDefaults = array{
 *     stores: array{mode: PantryItemDefaultMode, value?: list<int>},
 *     category: array{mode: PantryItemDefaultMode, value?: int},
 *     labels: array{mode: PantryItemDefaultMode, value?: list<int>},
 *     quantity: array{mode: 'none'|'fixed', value?: string},
 *     stockMode: array{mode: PantryItemDefaultMode, value?: 'count'|'level'},
 *     target: array{mode: 'none'|'fixed', value?: string},
 *     reorderPoint: array{mode: 'none'|'fixed', value?: string},
 *     shelfLifeDays: array{mode: 'none'|'fixed', value?: int},
 *     fields: list<PantryItemDefaultField>,
 * }
 *
 * @psalm-type PantryHouseDetail = array{
 *     id: int,
 *     name: string,
 *     description: string|null,
 *     ownerUid: string,
 *     createdAt: int,
 *     updatedAt: int,
 *     trashRetentionDays: int,
 *     recurrenceTime: int,
 *     fieldReminderTime: int,
 *     timezone: string,
 *     role: string,
 *     isAdmin: bool,
 *     permissions: array<string, bool>,
 *     lists: list<PantryListSummary>,
 * }
 *
 * @psalm-type PantryList = array{
 *     id: int,
 *     houseId: int,
 *     kind: 'checklist',
 *     name: string,
 *     description: string|null,
 *     icon: PantryChecklistIcon,
 *     color: PantryChecklistColor|null,
 *     sortOrder: int,
 *     itemDefaults: PantryItemDefaults,
 *     fillFromDefaults: bool,
 *     deleteOnDoneDefault: bool,
 *     defaultRecurrenceMode: 'remember'|'none'|'once'|'recurring',
 *     defaultRecurrenceKind: 'none'|'once'|'recurring',
 *     defaultRrule: string|null,
 *     defaultRepeatFromCompletion: bool,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     archivedAt: int|null,
 *     lastCompletedAt: int|null,
 *     canEdit: bool,
 *     sharedOnly: bool,
 *     isPrivate: bool,
 *     ownerUid: string|null,
 * }
 *
 * @psalm-type PantryTemplate = array{
 *     id: int,
 *     houseId: int,
 *     kind: 'template',
 *     name: string,
 *     description: string|null,
 *     icon: PantryChecklistIcon,
 *     color: PantryChecklistColor|null,
 *     sortOrder: int,
 *     itemDefaults: PantryItemDefaults,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     archivedAt: int|null,
 *     canEdit: bool,
 *     sharedOnly: bool,
 *     isPrivate: bool,
 *     ownerUid: string|null,
 * }
 *
 * @psalm-type PantryInventory = array{
 *     id: int,
 *     houseId: int,
 *     kind: 'inventory',
 *     name: string,
 *     description: string|null,
 *     icon: PantryChecklistIcon,
 *     color: PantryChecklistColor|null,
 *     sortOrder: int,
 *     itemDefaults: PantryInventoryItemDefaults,
 *     fillFromDefaults: bool,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     archivedAt: int|null,
 *     canEdit: bool,
 *     sharedOnly: bool,
 *     isPrivate: bool,
 *     ownerUid: string|null,
 *     needsRestock: int,
 *     expiryLeadDays: int,
 *     stockSummary: bool,
 *     restockChecklistId: int|null,
 * }
 *
 * @psalm-type PantryListSummary = array{
 *     id: int,
 *     kind: 'checklist'|'template'|'inventory',
 *     name: string,
 *     icon: PantryChecklistIcon,
 *     color: PantryChecklistColor|null,
 *     sortOrder: int,
 *     isPrivate: bool,
 * }
 *
 * @psalm-type PantryItemPrice = array{
 *     storeId: int|null,
 *     priceType: string|null,
 *     priceMin: float|null,
 *     priceMax: float|null,
 *     priceCurrency: string|null,
 * }
 *
 * @psalm-type PantryFieldOption = array{
 *     id: int,
 *     label: string,
 *     sortOrder: int,
 *     valueCount: int,
 * }
 *
 * @psalm-type PantryFieldDefinition = array{
 *     id: int,
 *     houseId: int,
 *     listId: int|null,
 *     name: string,
 *     type: 'text'|'number'|'checkbox'|'date'|'select',
 *     sortOrder: int,
 *     hint: string|null,
 *     multiline: bool,
 *     defaultText: string|null,
 *     defaultNumber: float|null,
 *     defaultBool: bool,
 *     defaultOptionId: int|null,
 *     dateMode: 'absolute'|'relative'|null,
 *     defaultOffsetDays: int|null,
 *     notifyDefault: bool,
 *     leadDays: int,
 *     overridePolicy: 'field-only'|'item-override'|null,
 *     stopWhenDone: bool,
 *     options: list<PantryFieldOption>,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryFieldValue = array{
 *     fieldId: int,
 *     valueText: string|null,
 *     valueNumber: float|null,
 *     valueBool: bool,
 *     valueDate: int|null,
 *     valueOptionId: int|null,
 *     offsetDays: int|null,
 *     notifyOverride: bool,
 *     notifyEnabled: bool,
 *     notifyLeadDays: int|null,
 * }
 *
 * @psalm-type PantryListItem = array{
 *     id: int,
 *     listId: int,
 *     name: string,
 *     description: string|null,
 *     categoryId: int|null,
 *     labelIds: list<int>,
 *     storeIds: list<int>,
 *     quantity: string|null,
 *     done: bool,
 *     doneAt: int|null,
 *     doneBy: string|null,
 *     rrule: string|null,
 *     repeatFromCompletion: bool,
 *     deleteOnDone: bool,
 *     nextDueAt: int|null,
 *     imageFileId: int|null,
 *     imageUploadedBy: string|null,
 *     addedBy: string|null,
 *     barcode: string|null,
 *     prices: list<PantryItemPrice>,
 *     customFields: list<PantryFieldValue>,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     archivedAt: int|null,
 *     quantityPinned: bool,
 *     restock: list<PantryRestockEntry>|null,
 *     restocks?: list<PantryStockLinkSource>,
 *     restockSync?: list<PantryRestockSyncEvent>,
 *     restocked?: list<PantryRestockEntry>,
 *     restockUndone?: list<PantryRestockEntry>,
 * }
 *
 * @psalm-type PantryStockLinkRow = array{
 *     itemId: int,
 *     name: string,
 *     quantity: string|null,
 *     listId: int,
 *     listName: string,
 *     listColor: string|null,
 *     state: 'open'|'checked'|'archived'|'trashed',
 * }
 *
 * @psalm-type PantryStockLinkSource = array{
 *     itemId: int,
 *     name: string,
 *     listId: int,
 *     listName: string,
 * }
 *
 * What a member's tick of a checklist item put back into one inventory item:
 * the amount `added` to a count item, or the `previousLevel` of a level item
 * it took to Full. On a checked item as `restock` until it is unchecked; in
 * the response of the tick as `restocked`, of the member's uncheck that took
 * it back out as `restockUndone`.
 *
 * @psalm-type PantryRestockEntry = array{
 *     itemId: int,
 *     listId: int,
 *     itemName: string,
 *     listName: string,
 *     added: string|null,
 *     previousLevel: string|null,
 * }
 *
 * What Shopping Mode's check or uncheck did to stock. A trip's checks land
 * when it is finished, so these are empty.
 *
 * @psalm-type PantryShoppingCheckResult = array{
 *     success: true,
 *     restock: list<PantryRestockEntry>|null,
 *     restocked: list<PantryRestockEntry>,
 *     restockUndone: list<PantryRestockEntry>,
 *     restockSync: list<PantryRestockSyncEvent>,
 * }
 *
 * What a restock sync did to a checklist item, in the response of the write
 * that caused it: `added` a new item, `revived` a checked or archived one,
 * `changed` an open one's quantity, left a `pinned` quantity as set by hand,
 * or `recovered`: ticked it off as no longer needed.
 *
 * @psalm-type PantryRestockSyncEvent = array{
 *     event: 'added'|'revived'|'changed'|'pinned'|'recovered',
 *     itemId: int,
 *     rowId: int,
 *     rowName: string,
 *     quantity: string|null,
 *     listId: int,
 *     listName: string,
 * }
 *
 * @psalm-type PantryTemplateItem = array{
 *     id: int,
 *     listId: int,
 *     name: string,
 *     description: string|null,
 *     categoryId: int|null,
 *     labelIds: list<int>,
 *     storeIds: list<int>,
 *     quantity: string|null,
 *     rrule: string|null,
 *     repeatFromCompletion: bool,
 *     deleteOnDone: bool,
 *     imageFileId: int|null,
 *     imageUploadedBy: string|null,
 *     addedBy: string|null,
 *     barcode: string|null,
 *     prices: list<PantryItemPrice>,
 *     customFields: list<PantryFieldValue>,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     archivedAt: int|null,
 *     stockMode: 'count'|'level'|null,
 *     target: string|null,
 *     reorderPoint: string|null,
 *     shelfLifeDays: int|null,
 * }
 *
 * @psalm-type PantryInventoryItem = array{
 *     id: int,
 *     listId: int,
 *     name: string,
 *     description: string|null,
 *     categoryId: int|null,
 *     labelIds: list<int>,
 *     storeIds: list<int>,
 *     quantity: string|null,
 *     imageFileId: int|null,
 *     imageUploadedBy: string|null,
 *     addedBy: string|null,
 *     barcode: string|null,
 *     prices: list<PantryItemPrice>,
 *     customFields: list<PantryFieldValue>,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     archivedAt: int|null,
 *     stockMode: 'count'|'level',
 *     stockLevel: 'full'|'low'|'out',
 *     target: string|null,
 *     reorderPoint: string|null,
 *     stockStatus: 'ok'|'low'|'out'|'uncounted',
 *     shortfall: string|null,
 *     expiresAt: int|null,
 *     shelfLifeDays: int|null,
 *     expiryStatus: 'none'|'ok'|'expiring'|'expired',
 *     autoLink: bool,
 *     stockLink: PantryStockLinkRow|null,
 *     linkCandidates: list<PantryStockLinkRow>,
 *     restockSync?: list<PantryRestockSyncEvent>,
 * }
 *
 * @psalm-type PantryListTemplates = array{
 *     templateIds: list<int>,
 *     everyListTemplateIds: list<int>,
 * }
 *
 * @psalm-type PantryTemplateLists = array{
 *     everyList: bool,
 *     listIds: list<int>,
 *     learnItems: bool,
 *     updateItems: bool,
 *     updateSkipFields: list<string>,
 * }
 *
 * @psalm-type PantryTemplateSource = array{
 *     id: int,
 *     name: string,
 * }
 *
 * @psalm-type PantryTemplateItemUpdate = array{
 *     template: PantryTemplateSource,
 *     item: PantryTemplateItem,
 *     fields: list<'quantity'|'category'|'description'|'stores'|'prices'|'labels'|'barcode'|'image'|'customFields'|'recurrence'|'stock'>,
 * }
 *
 * @psalm-type PantryTemplateSuggestion = array{
 *     item: PantryTemplateItem,
 *     templates: list<PantryTemplateSource>,
 * }
 *
 * @psalm-type PantryListSuggestions = array{
 *     archived: list<PantryListItem>,
 *     templates: list<PantryTemplateSuggestion>,
 * }
 *
 * @psalm-type PantryDrawResult = array{
 *     item: PantryListItem,
 *     reused: bool,
 * }
 *
 * @psalm-type PantryInventoryDrawResult = array{
 *     item: PantryInventoryItem,
 *     reused: bool,
 * }
 *
 * @psalm-type PantryInventorySuggestions = array{
 *     archived: list<PantryInventoryItem>,
 *     templates: list<PantryTemplateSuggestion>,
 * }
 *
 * @psalm-type PantryCategoryIcon = 'tag'|'food'|'fruit'|'vegetable'|'bakery'|'dairy'|'meat'|'fish'|'snacks'|'cookie'|'drinks'|'coffee'|'frozen'|'household'|'pets'|'baby'|'home'|'leaf'|'pizza'|'clipboard-check'|'clipboard-list'|'format-list-checks'|'cart'|'basket'|'star'|'heart'|'calendar'|'bell'|'flag'|'bookmark'|'pin'|'map-marker'|'briefcase'|'wrench'|'silverware'|'gift'|'book'|'school'|'palette'|'camera'|'music'|'gamepad'|'run'|'dumbbell'|'pill'|'paw'|'flower'|'tree'|'broom'|'lightbulb'|'package'|'car'|'bike'|'beach'
 *
 * @psalm-type PantryCategoryColor = '#ef4444'|'#f97316'|'#eab308'|'#22c55e'|'#14b8a6'|'#0ea5e9'|'#6366f1'|'#a855f7'|'#ec4899'|'#78716c'
 *
 * @psalm-type PantryLabelIcon = 'tag'|'tag-multiple'|'tag-heart'|'tag-plus'|'label'|'label-multiple'|'star'|'heart'|'fire'|'flash'|'lightning-bolt'|'priority-high'|'priority-low'|'alert'|'alert-circle'|'information'|'check-circle'|'close-circle'|'clock'|'calendar'|'bell'|'flag'|'bookmark'|'pin'|'map-marker'|'gift'|'sale'|'percent'|'currency-usd'|'cart'|'basket'|'truck'|'ticket'|'barcode'|'seal'|'leaf'|'sprout'|'recycle'|'snowflake'|'water'|'food-apple'|'silverware'|'cup'|'pill'|'medical-bag'|'paw'|'baby'|'home'|'briefcase'|'school'|'palette'|'music'|'camera'|'gamepad'|'run'|'dumbbell'|'wrench'|'new-box'|'sticker'|'thumb-up'|'eye'|'lock'|'key'|'shield'|'diamond'|'crown'|'rocket'|'bug'|'puzzle'|'feather'|'bullhorn'|'creation'|'star-shooting'
 *
 * @psalm-type PantryLabelColor = '#ef4444'|'#f97316'|'#f59e0b'|'#eab308'|'#84cc16'|'#22c55e'|'#10b981'|'#14b8a6'|'#06b6d4'|'#0ea5e9'|'#3b82f6'|'#6366f1'|'#8b5cf6'|'#a855f7'|'#d946ef'|'#ec4899'|'#f43f5e'|'#78716c'
 *
 * @psalm-type PantryLabel = array{
 *     id: int,
 *     houseId: int,
 *     listId: int|null,
 *     name: string,
 *     icon: PantryLabelIcon,
 *     color: PantryLabelColor,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryNoteColor = '#f44336'|'#e91e63'|'#9c27b0'|'#673ab7'|'#3f51b5'|'#2196f3'|'#03a9f4'|'#00bcd4'|'#009688'|'#4caf50'|'#8bc34a'|'#cddc39'|'#ffeb3b'|'#ffc107'|'#ff9800'|'#ff5722'
 *
 * @psalm-type PantryCategory = array{
 *     id: int,
 *     houseId: int,
 *     listId: int|null,
 *     name: string,
 *     icon: PantryCategoryIcon,
 *     color: PantryCategoryColor,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryStoreIcon = 'store'|'storefront'|'market'|'supermarket'|'convenience'|'cart'|'basket'|'shopping'|'online'|'warehouse'|'pharmacy'|'health'|'bakery'|'butcher'|'seafood'|'produce'|'garden'|'florist'|'hardware'|'tools'|'wrench'|'electronics'|'phone'|'clothing'|'shoes'|'furniture'|'homegoods'|'home'|'books'|'toys'|'pets'|'liquor'|'coffee'|'gas'|'gift'|'jewelry'|'sports'|'beauty'|'office'|'baby'|'deli'
 *
 * @psalm-type PantryStoreColor = '#e11d48'|'#ea580c'|'#ca8a04'|'#16a34a'|'#0891b2'|'#2563eb'|'#7c3aed'|'#c026d3'|'#db2777'|'#57534e'
 *
 * @psalm-type PantryStoreOpeningHours = list<array{day: int<1, 7>, start: string, end: string}>
 *
 * @psalm-type PantryStore = array{
 *     id: int,
 *     houseId: int,
 *     name: string,
 *     icon: PantryStoreIcon,
 *     color: PantryStoreColor,
 *     brand: string|null,
 *     location: string|null,
 *     openingHours: PantryStoreOpeningHours|null,
 *     contact: string|null,
 *     responsible: string|null,
 *     notes: string|null,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryStoreCategoryOrder = array{
 *     storeId: int,
 *     categoryIds: list<int>,
 * }
 *
 * @psalm-type PantryShoppingSessionStore = array{
 *     storeId: int,
 *     position: int,
 *     billedTotal: float|null,
 *     billedCurrency: string|null,
 * }
 *
 * @psalm-type PantryShoppingSession = array{
 *     id: int,
 *     houseId: int,
 *     userId: string,
 *     activeStoreId: int|null,
 *     lastSeenAt: int,
 *     closedAt: int|null,
 *     abortedAt: int|null,
 *     undoneAt: int|null,
 *     includeUnassigned: bool,
 *     isPrivate: bool,
 *     allStores: bool,
 *     billedTotal: float|null,
 *     billedCurrency: string|null,
 *     live: bool,
 *     createdAt: int,
 *     updatedAt: int,
 *     listIds: list<int>,
 *     stores: list<PantryShoppingSessionStore>,
 *     memberIds: list<string>,
 * }
 *
 * @psalm-type PantryShoppingEstimate = list<array{
 *     currency: string,
 *     min: float,
 *     max: float,
 * }>
 *
 * @psalm-type PantryShoppingReviewStore = array{
 *     storeId: int|null,
 *     items: list<PantryListItem>,
 *     estimate: PantryShoppingEstimate,
 *     noPriceCount: int,
 *     billedTotal: float|null,
 *     billedCurrency: string|null,
 * }
 *
 * @psalm-type PantryShoppingReview = array{
 *     stores: list<PantryShoppingReviewStore>,
 *     grandTotal: PantryShoppingEstimate,
 *     uncheckedCount: int,
 * }
 *
 * @psalm-type PantryShoppingReminder = array{
 *     id: int,
 *     houseId: int,
 *     text: string,
 *     showOn: string,
 *     position: int,
 *     enabled: bool,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryTaskList = array{
 *     id: int,
 *     name: string,
 *     color: string|null,
 *     shared: bool,
 * }
 *
 * @psalm-type PantryTaskSync = array{
 *     enabled: bool,
 *     taskList: PantryTaskList|null,
 *     scope: 'all'|'scheduled'|null,
 *     unlinkedItemIds: list<int>,
 * }
 *
 * @psalm-type PantryShoppingUndo = array{
 *     session: PantryShoppingSession,
 *     reverted: list<int>,
 *     skipped: list<array{itemId: int, itemName: string|null, reason: 'changed'|'gone'}>,
 * }
 *
 * @psalm-type PantryShoppingPresenceEntry = array{
 *     userId: string,
 *     sessionId: int,
 *     activeStoreId: int|null,
 *     lastSeenAt: int,
 *     memberIds: list<string>,
 * }
 *
 * @psalm-type PantryShoppingHistoryRow = array{
 *     id: int,
 *     userId: string,
 *     memberIds: list<string>,
 *     createdAt: int,
 *     closedAt: int|null,
 *     abortedAt: int|null,
 *     undoneAt: int|null,
 *     stores: list<string>,
 *     itemCount: int,
 *     grandTotal: list<array{currency: string, amount: float}>,
 * }
 *
 * @psalm-type PantryShare = array{
 *     id: int,
 *     houseId: int,
 *     entityType: string,
 *     entityId: int,
 *     sharedWithUid: string,
 *     permission: string,
 *     createdBy: string,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryBarcodeNames = array{
 *     productName: string|null,
 *     genericName: string|null,
 *     brands: list<string>,
 * }
 *
 * @psalm-type PantryBarcode = array{
 *     ean: string,
 *     name: string,
 *     brand: string|null,
 *     category: string|null,
 *     imageUrl: string|null,
 *     provider: string,
 *     names: PantryBarcodeNames|null,
 * }
 *
 * @psalm-type PantryHouseBarcodeName = array{
 *     name: string,
 *     categoryId: int|null,
 * }
 *
 * @psalm-type PantrySuccess = array{success: true}
 *
 * @psalm-type PantryBatchResult = array{
 *     success: true,
 *     items: list<PantryListItem>,
 *     skipped: list<int>,
 * }
 *
 * @psalm-type PantryBatchCopyResult = array{
 *     success: true,
 *     items: list<PantryListItem>,
 *     skipped: list<int>,
 *     reused: list<int>,
 * }
 *
 * @psalm-type PantryUserPrefs = array{
 *     lastHouseId: int|null,
 *     firstDayOfWeek: int,
 *     tapRowToComplete: bool,
 *     rowClickAction: string,
 *     reuseExistingItems: string,
 *     suggestArchivedItems: bool,
 *     shopAllStores: bool,
 *     barcodeFillName: bool,
 *     barcodeFillCategory: bool,
 *     barcodeFillImage: bool,
 *     smartInput: bool,
 *     language: string,
 * }
 *
 * @psalm-type PantryLanguage = array{
 *     code: string,
 *     name: string,
 * }
 *
 * @psalm-type PantryLanguageList = array{
 *     languages: list<PantryLanguage>,
 * }
 *
 * @psalm-type PantryHousePrefs = array{
 *     imageFolder: string,
 *     photoSort: string,
 *     photoFoldersFirst: bool,
 *     noteSort: string,
 *     checklistItemSort: string,
 *     checklistSort: string,
 *     categorySort: string,
 *     labelSort: string,
 *     storeSort: string,
 *     showAddedBy: bool,
 *     lastCurrency: string,
 *     fillFromItemDefaults: 'list'|'always'|'never',
 *     notifyPhoto: bool,
 *     notifyNoteCreate: bool,
 *     notifyNoteEdit: bool,
 *     notifyItemAdd: bool,
 *     notifyItemRecur: bool,
 *     notifyItemDone: bool,
 *     notifyStockSummary: bool,
 * }
 *
 * @psalm-type PantryListPrefs = array{
 *     itemSort: string,
 * }
 *
 * @psalm-type PantryPhotoFolder = array{
 *     id: int,
 *     houseId: int,
 *     name: string,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 *     canEdit: bool,
 * }
 *
 * @psalm-type PantryNote = array{
 *     id: int,
 *     houseId: int,
 *     title: string,
 *     content: string|null,
 *     color: PantryNoteColor|null,
 *     createdBy: string,
 *     sortOrder: int,
 *     isPinned: bool,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     syncFileId: int|null,
 *     syncOwnerUid: string|null,
 *     syncPath: string|null,
 *     syncPathHost: string|null,
 *     syncAt: int|null,
 *     canEdit: bool,
 * }
 *
 * @psalm-type PantryPhoto = array{
 *     id: int,
 *     houseId: int,
 *     folderId: int|null,
 *     fileId: int,
 *     caption: string|null,
 *     uploadedBy: string,
 *     sortOrder: int,
 *     createdAt: int,
 *     updatedAt: int,
 *     deletedAt: int|null,
 *     fileLinked: bool,
 *     canEdit: bool,
 * }
 *
 * @psalm-type PantryItemCategoryMemory = array{
 *     nameKey: string,
 *     categoryId: int,
 *     uses: int,
 *     rejections: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryItemQuantityMemory = array{
 *     listId: int,
 *     nameKey: string,
 *     quantity: string|null,
 *     updatedAt: int,
 * }
 *
 * @psalm-type PantryItemMemory = array{
 *     categories: list<PantryItemCategoryMemory>,
 *     quantities: list<PantryItemQuantityMemory>,
 *     serverTime: int,
 * }
 */
class ResponseDefinitions {
}
