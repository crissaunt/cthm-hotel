<script setup lang="ts">
import { computed } from 'vue'

/** The status of a booking, group or room block as a coloured label. A status not listed here shows in grey. */
const props = defineProps<{ status: string }>()

const tones: Record<string, string> = {
  Confirmed: 'bg-sky-50 text-sky-800 ring-sky-200',
  'Checked In': 'bg-green-50 text-green-800 ring-green-200',
  Requested: 'bg-amber-50 text-amber-800 ring-amber-200',
  Held: 'bg-amber-50 text-amber-800 ring-amber-200',
  'Pending Payment': 'bg-amber-50 text-amber-800 ring-amber-200',
  Quoted: 'bg-amber-50 text-amber-800 ring-amber-200',
  Quotation: 'bg-amber-50 text-amber-800 ring-amber-200',
  Waitlist: 'bg-amber-50 text-amber-800 ring-amber-200',
  Active: 'bg-amber-50 text-amber-800 ring-amber-200',
  'No Show': 'bg-red-50 text-red-700 ring-red-200',
  Cancelled: 'bg-red-50 text-red-700 ring-red-200',
}
const tone = computed(() => tones[props.status] ?? 'bg-gray-50 text-gray-700 ring-gray-200')
</script>

<template>
  <span class="inline-block rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1" :class="tone">{{ status }}</span>
</template>
