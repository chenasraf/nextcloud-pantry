<template>
  <span class="pantry-private-badge" :title="strings.title" :aria-label="strings.title" role="img">
    <LockIcon :size="size" />
  </span>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import LockIcon from '@icons/Lock.vue'

withDefaults(defineProps<{ size?: number }>(), { size: 16 })

const strings = {
  title: t('pantry', 'Private: only its owner and the people they share it with can see it'),
}
</script>

<style scoped lang="scss">
.pantry-private-badge {
  display: inline-flex;
  align-items: center;
  color: var(--color-text-maxcontrast);
  vertical-align: middle;
}
</style>
