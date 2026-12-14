<script setup lang="ts">
defineProps<{ message: string; tone?: 'error' | 'success' }>()
</script>

<template>
  <p
    v-if="message"
    class="mb-4 rounded-xs p-3 text-sm"
    :class="tone === 'success' ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700'"
  >
    {{ message }}
  </p>
</template>
