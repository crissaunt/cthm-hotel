<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'

interface Stay {
  id: number
  ref: string
  guest: string
  room: string
  arrival: string
  departure: string
  status: string
}

interface DayLists {
  date: string
  arrivals: Stay[]
  departures: Stay[]
}

const route = useRoute()
const open = ref(false)
const day = ref<DayLists | null>(null)
const failed = ref(false)
const root = ref<HTMLElement | null>(null)

// Overdue on the business date: guests who should have arrived before it, and guests still here after their departure day.
const lateArrivals = computed(() => (day.value ? day.value.arrivals.filter((stay) => stay.arrival < day.value!.date) : []))
const lateDepartures = computed(() =>
  day.value ? day.value.departures.filter((stay) => stay.status === 'Checked In' && stay.departure < day.value!.date) : [],
)
const count = computed(() => lateArrivals.value.length + lateDepartures.value.length)

function short(date: string): string {
  return new Date(`${date}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
}

async function load() {
  if (workingProperty.id === null) return
  try {
    await readPage<{ data: DayLists }>(`/properties/${workingProperty.id}/in-house`, (body) => {
      day.value = body.data
    })
    failed.value = false
  } catch {
    failed.value = true
  }
}

function toggle() {
  open.value = !open.value
  if (open.value) load()
}

function onDocumentClick(event: MouseEvent) {
  if (open.value && root.value && !root.value.contains(event.target as Node)) open.value = false
}

watch(() => workingProperty.id, load)
watch(() => route.fullPath, () => {
  open.value = false
  load()
})
onMounted(() => {
  load()
  document.addEventListener('click', onDocumentClick)
})
onUnmounted(() => document.removeEventListener('click', onDocumentClick))
</script>

<template>
  <div ref="root" class="relative" @keydown.esc="open = false">
    <button
      type="button"
      data-tour="fd.bell"
      class="relative flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted transition hover:bg-gray-100 hover:text-ink"
      :title="count ? `${count} overdue` : 'Notifications'"
      :aria-label="count ? `Notifications, ${count} overdue` : 'Notifications'"
      :aria-expanded="open"
      aria-haspopup="dialog"
      @click="toggle"
    >
      <Icon name="bell" />
      <span
        v-if="count"
        class="absolute right-0 top-0 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-xs font-semibold text-white"
        data-test="bell-count"
      >
        {{ count > 99 ? '99+' : count }}
      </span>
    </button>

    <div
      v-if="open"
      role="dialog"
      aria-label="Notifications"
      data-tour="fd.bell.panel"
      class="absolute right-0 z-50 mt-2 w-80 rounded-xl bg-white p-4 text-sm text-ink shadow-lg ring-1 ring-brand-line"
    >
      <p class="font-semibold">Needs attention today</p>
      <p v-if="failed" class="mt-3 text-muted">Notifications could not be loaded.</p>
      <p v-else-if="!count" class="mt-3 text-muted">Nothing overdue. All arrivals and departures are on time.</p>

      <template v-if="lateArrivals.length">
        <p class="mt-3 text-xs font-semibold uppercase tracking-wide text-muted">Overdue arrivals</p>
        <ul class="mt-1 divide-y divide-brand-line">
          <li v-for="stay in lateArrivals" :key="stay.id">
            <RouterLink to="/front-desk/in-house" class="flex items-center justify-between gap-3 py-2 hover:text-brand">
              <span><Icon name="right-to-bracket" class="mr-1 text-rose-600" /> {{ stay.guest }}</span>
              <span class="text-xs text-rose-700">{{ stay.room }} · due {{ short(stay.arrival) }}</span>
            </RouterLink>
          </li>
        </ul>
      </template>

      <template v-if="lateDepartures.length">
        <p class="mt-3 text-xs font-semibold uppercase tracking-wide text-muted">Overdue departures</p>
        <ul class="mt-1 divide-y divide-brand-line">
          <li v-for="stay in lateDepartures" :key="stay.id">
            <RouterLink to="/front-desk/in-house" class="flex items-center justify-between gap-3 py-2 hover:text-brand">
              <span><Icon name="right-from-bracket" class="mr-1 text-rose-600" /> {{ stay.guest }}</span>
              <span class="text-xs text-rose-700">{{ stay.room }} · due out {{ short(stay.departure) }}</span>
            </RouterLink>
          </li>
        </ul>
      </template>
    </div>
  </div>
</template>
