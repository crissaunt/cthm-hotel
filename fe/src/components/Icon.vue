<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import type { IconName } from '@fortawesome/fontawesome-svg-core'

defineProps<{ name: IconName }>()
</script>

<template>
  <FontAwesomeIcon :icon="name" fixed-width  />
</template>
