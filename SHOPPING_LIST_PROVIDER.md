# Pantry as a shopping-list provider

Pantry implements the provider side of the cross-app shopping-list contract, v1. The contract itself
(discovery, operations, merging, versioning, security) lives in its own repository:
[nextcloud-shoppinglist-contract](https://github.com/JbIPS/nextcloud-shoppinglist-contract). This
page only covers Pantry's choices.

Context: [#17](https://github.com/chenasraf/nextcloud-pantry/issues/17).

| Piece                   | Where                                                                                                                      |
| ----------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| Capability              | `lib/Capabilities/ShoppingListCapability.php`                                                                              |
| Endpoints               | `lib/Controller/ShoppingListApiController.php` (routes under `/api/shoppinglist/v1/`). Pantry's existing API is unchanged. |
| Permissions and writing | `lib/Service/ShoppingListProviderService.php`                                                                              |
| Field mapping           | `lib/Service/ShoppingListItemAdapter.php`                                                                                  |

**Which lists:** active (not archived, not deleted) **checklists** in every house the user belongs
to. Inventories and templates aren't offered. `household` is always sent, as the house name.

**Write access:** the same rule as Pantry's own add-item route (`PermissionMiddleware` with
`canAddItems`). The user must be a house member and either a house admin, or hold `canAddItems` and
reach the list through one of its roles or through an _edit_ share. A view share isn't enough.

**Field mapping:**

| Contract                                | Pantry item                                      | Example                     |
| --------------------------------------- | ------------------------------------------------ | --------------------------- |
| `name`, else `raw`                      | `name` (≤ 255 chars)                             | `farine`                    |
| `quantity` + `unit`                     | `quantity`, free text (≤ 64 chars)               | `200 g`, `0.25 l`, `pincée` |
| `note`                                  | `description`, first line                        | `bio`                       |
| `source.label`                          | `description`, line `From: <label>` (translated) | `From: Crêpes`              |
| `source.app`, `source.id`, `source.url` | not stored                                       |                             |
| current user                            | `addedBy`                                        |                             |

**Merging:** Pantry doesn't merge yet. Every request item creates a new item, and the response
always has `"merged": false`.

Items are written in one database transaction through `ChecklistService::addItem()`, so Pantry's
stock-link behaviour still applies. Pantry's per-item notifications, activity entries and
item-memory learning **are not** triggered for contract writes, so a 30-ingredient import doesn't
send 30 notifications.
