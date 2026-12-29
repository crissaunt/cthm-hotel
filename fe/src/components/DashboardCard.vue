<script setup lang="ts">
import Spinner from '@/components/Spinner.vue'

/** A titled card of a dashboard. It shows a spinner or the error until the request it depends on has answered. */
defineProps<{ title: string; note?: string; state?: 'loading' | 'error' | 'ready'; error?: string }>()
</script>

<template>
  <section class="min-w-0 rounded-xl border border-brand-line bg-white p-5" :aria-busy="state === 'loading'">
    <div class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 class="text-lg font-semibold text-ink">{{ title }}</h2>
        <p v-if="note" class="text-xs text-muted">{{ note }}</p>
      </div>
      <slot name="action" />
    </div>
    <div v-if="state === 'loading'" class="flex justify-center py-8"><Spinner /></div>
    <p v-else-if="state === 'error'" class="mt-4 text-sm text-rose-800">{{ error }}</p>
    <slot v-else />
  </section>
</template>
