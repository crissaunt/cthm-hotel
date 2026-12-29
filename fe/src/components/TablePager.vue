<script setup lang="ts">
import { computed } from 'vue'
import Icon from '@/components/Icon.vue'

/** The foot of a table: which rows are showing, and buttons for each page. */
const props = defineProps<{ label: string; total: number; pageSize: number }>()
const page = defineModel<number>('page', { required: true })

const pageCount = computed(() => Math.max(1, Math.ceil(props.total / props.pageSize)))
const firstShown = computed(() => (page.value - 1) * props.pageSize + 1)
const lastShown = computed(() => Math.min(page.value * props.pageSize, props.total))

// The first page, the last page and the pages around this one. Null stands for the pages left out between them.
const pageNumbers = computed<(number | null)[]>(() => {
  const shown = Array.from({ length: pageCount.value }, (_, i) => i + 1).filter(
    (n) => pageCount.value <= 7 || n === 1 || n === pageCount.value || Math.abs(n - page.value) <= 1,
  )
  return shown.flatMap((n, i) => (i > 0 && n - (shown[i - 1] ?? 0) > 1 ? [null, n] : [n]))
})
</script>

<template>
  <nav
    :aria-label="label"
    class="flex flex-wrap items-center justify-between gap-3 border-t border-brand-line text-sm"
  >
    <p class="tabular-nums text-muted">Showing {{ firstShown }} to {{ lastShown }} of {{ total }}</p>
    <div class="flex flex-wrap items-center gap-1">
      <button
        type="button"
        class="inline-flex h-9 items-center gap-2 rounded-lg px-3 text-brand hover:bg-gray-100 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-transparent"
        :disabled="page <= 1"
        @click="page--"
      >
        <Icon name="chevron-left" />
        Previous
      </button>
      <template v-for="(number, index) in pageNumbers" :key="number ?? `gap-${index}`">
        <span v-if="number === null" class="px-1 text-muted" aria-hidden="true">…</span>
        <button
          v-else
          type="button"
          class="h-9 min-w-9 rounded-lg px-2 tabular-nums"
          :class="number === page ? 'bg-brand font-semibold text-white' : 'text-ink hover:bg-gray-100 hover:text-brand'"
          :aria-label="`Page ${number}`"
          :aria-current="number === page ? 'page' : undefined"
          @click="page = number"
        >
          {{ number }}
        </button>
      </template>
      <button
        type="button"
        class="inline-flex h-9 items-center gap-2 rounded-lg px-3 text-brand hover:bg-gray-100 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-transparent"
        :disabled="page >= pageCount"
        @click="page++"
      >
        Next
        <Icon name="chevron-right" />
      </button>
    </div>
  </nav>
</template>
