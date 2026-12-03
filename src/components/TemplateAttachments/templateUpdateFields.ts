import { t } from '@nextcloud/l10n'
import type { TemplateUpdateField } from '@/api/types'

/** Every item field a template can take from a list item, in the order they are shown. */
export const TEMPLATE_UPDATE_FIELDS: TemplateUpdateField[] = [
  'quantity',
  'category',
  'description',
  'stores',
  'prices',
  'labels',
  'barcode',
  'image',
  'customFields',
  'recurrence',
  'stock',
]

export function templateUpdateFieldLabel(field: TemplateUpdateField): string {
  switch (field) {
    case 'quantity':
      // TRANSLATORS: Noun, an item detail a template can take from a list item: the item's amount.
      return t('pantry', 'Quantity')
    case 'category':
      // TRANSLATORS: Noun, an item detail a template can take from a list item.
      return t('pantry', 'Category')
    case 'description':
      // TRANSLATORS: Noun, an item detail a template can take from a list item.
      return t('pantry', 'Description')
    case 'stores':
      // TRANSLATORS: Noun, an item detail a template can take from a list item: the shops the item is bought at.
      return t('pantry', 'Stores')
    case 'prices':
      // TRANSLATORS: Noun, an item detail a template can take from a list item: the item's price at each store.
      return t('pantry', 'Prices')
    case 'labels':
      // TRANSLATORS: Noun, an item detail a template can take from a list item.
      return t('pantry', 'Labels')
    case 'barcode':
      // TRANSLATORS: Noun, an item detail a template can take from a list item.
      return t('pantry', 'Barcode')
    case 'image':
      // TRANSLATORS: Noun, an item detail a template can take from a list item: the item's picture.
      return t('pantry', 'Image')
    case 'customFields':
      // TRANSLATORS: Noun, an item detail a template can take from a list item.
      return t('pantry', 'Custom fields')
    case 'recurrence':
      // TRANSLATORS: Noun, an item detail a template can take from a list item: how often the item repeats.
      return t('pantry', 'Recurrence')
    case 'stock':
      // TRANSLATORS: Noun, an item detail a template can take from a list item: how an inventory item is stocked (target, reorder point, shelf life).
      return t('pantry', 'Stock')
  }
}
