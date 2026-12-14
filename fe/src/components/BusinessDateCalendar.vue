<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '@/components/Icon.vue'

const props = defineProps<{ date: string }>()

const weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
const shownMonth = ref(props.date.slice(0, 7))

watch(
  () => props.date,
  (date) => (shownMonth.value = date.slice(0, 7)),
)

const monthStart = computed(() => {
  const [year = 1970, month = 1] = shownMonth.value.split('-').map(Number)
  return { year, month: month - 1 }
})

const monthLabel = computed(() =>
  new Date(Date.UTC(monthStart.value.year, monthStart.value.month, 1)).toLocaleDateString('en-US', {
    month: 'long',
    year: 'numeric',
    timeZone: 'UTC',
  }),
)

// Each cell is an ISO date, or null for the blank cells before the 1st and after the last day.
const cells = computed<(string | null)[]>(() => {
  const { year, month } = monthStart.value
  const leadingBlanks = new Date(Date.UTC(year, month, 1)).getUTCDay()
  const daysInMonth = new Date(Date.UTC(year, month + 1, 0)).getUTCDate()
  const days: (string | null)[] = Array.from({ length: leadingBlanks }, () => null)
  for (let day = 1; day <= daysInMonth; day++) {
    days.push(new Date(Date.UTC(year, month, day)).toISOString().slice(0, 10))
  }
  while (days.length % 7 !== 0) days.push(null)
  return days
})

function shiftMonth(delta: number) {
  const { year, month } = monthStart.value
  shownMonth.value = new Date(Date.UTC(year, month + delta, 1)).toISOString().slice(0, 7)
}

function dayNumber(iso: string): number {
  return Number(iso.slice(8, 10))
}

const emit = defineEmits<{ close: [] }>()
</script>

<template>
  <div
    role="dialog"
    aria-label="Business date calendar"
    class="absolute right-0 top-full z-50 mt-2 w-72 rounded-sm bg-white p-4 text-ink shadow-lg ring-1 ring-brand-line"
    @keydown.esc="emit('close')"
  >
    <div class="flex items-center justify-between">
      <button
        type="button"
        aria-label="Previous month"
        class="flex h-8 w-8 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="shiftMonth(-1)"
      >
        <Icon name="chevron-left" />
      </button>
      <p class="text-sm font-semibold">{{ monthLabel }}</p>
      <button
        type="button"
        aria-label="Next month"
        class="flex h-8 w-8 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="shiftMonth(1)"
      >
        <Icon name="chevron-right" />
      </button>
    </div>

    <div class="mt-3 grid grid-cols-7 gap-1 text-center text-xs text-muted">
      <span v-for="weekday in weekdays" :key="weekday">{{ weekday }}</span>
    </div>
    <div class="mt-1 grid grid-cols-7 gap-1 text-center text-sm">
      <template v-for="(cell, index) in cells" :key="index">
        <span v-if="cell === null" />
        <span
          v-else
          class="flex h-8 items-center justify-center rounded-xs"
          :class="cell === props.date ? 'bg-brand font-semibold text-white' : 'text-ink'"
          :aria-current="cell === props.date ? 'date' : undefined"
        >
          {{ dayNumber(cell) }}
        </span>
      </template>
    </div>

    <div class="mt-4 flex items-center justify-between gap-2 border-t border-brand-line pt-3 text-sm">
      <button type="button" class="text-brand hover:underline" @click="shownMonth = props.date.slice(0, 7)">Current business date</button>
      <RouterLink to="/front-desk/night-audit" class="text-brand hover:underline" @click="emit('close')">Night audit →</RouterLink>
    </div>
    <p class="mt-2 text-xs text-muted">The business date moves forward only when night audit closes the day.</p>
  </div>
</template>
