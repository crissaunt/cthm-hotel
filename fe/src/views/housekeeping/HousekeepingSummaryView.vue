<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { api, errorMessage } from '@/lib/api'
import { hkUrl, roomStatuses, shortDate, statusStyles, type HousekeepingSummary } from '@/lib/housekeeping'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const summary = ref<HousekeepingSummary | null>(null)
const date = ref('')
const error = ref('')

async function load() {
  try {
    const { data } = await api.get<{ data: HousekeepingSummary }>(hkUrl('summary'), { params: { date: date.value || undefined } })
    summary.value = data.data
    date.value = data.data.date
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
watch(date, (value, previous) => {
  if (previous && value && value !== summary.value?.date) load()
})

const totalRooms = computed(() => Object.values(summary.value?.rooms ?? {}).reduce((sum, count) => sum + count, 0))

const tiles = computed<{ label: string; value: number; icon: IconName; tone?: string }[]>(() => {
  const s = summary.value
  if (!s) return []
  return [
    { label: 'Departures', value: s.departures, icon: 'right-from-bracket' },
    { label: 'Arrivals', value: s.arrivals, icon: 'right-to-bracket' },
    { label: 'Rooms cleaned', value: s.tasks.done, icon: 'broom' },
    { label: 'Tasks open', value: s.tasks.open, icon: 'list-check' },
    { label: 'Overdue now', value: s.tasks.overdue, icon: 'triangle-exclamation', tone: s.tasks.overdue ? 'text-rose-700' : undefined },
    { label: 'Not taken', value: s.tasks.unassigned, icon: 'users' },
    { label: 'Inspections passed', value: s.inspections.passed, icon: 'clipboard-check' },
    { label: 'Inspections failed', value: s.inspections.failed, icon: 'xmark', tone: s.inspections.failed ? 'text-rose-700' : undefined },
    { label: 'Maintenance open', value: s.maintenance_open, icon: 'screwdriver-wrench' },
    { label: 'Lost & found logged', value: s.lost_and_found_logged, icon: 'box-open' },
  ]
})

function print() {
  window.print()
}
</script>

<template>
  <Alert :message="error" />

  <section class="flex flex-wrap items-end justify-between gap-4">
    <div>
      <h1 class="font-display text-3xl font-semibold tracking-tight text-ink">Daily Summary</h1>
      <p class="mt-1 text-sm text-muted">The housekeeping day{{ summary ? ` for ${shortDate(summary.date)}` : '' }}: rooms, cleans per housekeeper, inspections and open issues.</p>
    </div>
    <div class="flex items-center gap-2 print:hidden">
      <input v-model="date" type="date" aria-label="Date" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line" />
      <button type="button" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line hover:ring-brand" @click="print"><Icon name="print" /> Print</button>
    </div>
  </section>

  <template v-if="summary">
    <section class="mt-6 rounded-sm bg-white p-5 ring-1 ring-brand-line">
      <h2 class="flex items-center gap-2 font-semibold text-ink"><Icon name="broom" class="text-brand" /> Rooms right now</h2>
      <div v-if="totalRooms" class="mt-4 flex h-3 overflow-hidden rounded-full bg-gray-100">
        <div
          v-for="status in roomStatuses"
          :key="status"
          :class="statusStyles[status]?.dot"
          :style="{ width: `${((summary.rooms[status] ?? 0) / totalRooms) * 100}%` }"
        />
      </div>
      <ul class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
        <li v-for="status in roomStatuses" :key="status" class="flex items-center justify-between rounded-xs bg-gray-50 px-3 py-2 text-sm">
          <span class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-full" :class="statusStyles[status]?.dot" />{{ status }}</span>
          <span class="font-semibold">{{ summary.rooms[status] ?? 0 }}</span>
        </li>
      </ul>
    </section>

    <section class="mt-6 grid grid-cols-2 gap-3 md:grid-cols-5">
      <div v-for="tile in tiles" :key="tile.label" class="rounded-sm bg-white p-4 ring-1 ring-brand-line">
        <p class="flex items-center justify-between text-xs text-muted">{{ tile.label }} <Icon :name="tile.icon" class="text-brand" /></p>
        <p class="mt-2 text-2xl font-semibold" :class="tile.tone ?? 'text-ink'">{{ tile.value }}</p>
      </div>
    </section>

    <section class="mt-6 overflow-x-auto rounded-sm bg-white ring-1 ring-brand-line">
      <h2 class="px-5 pt-5 font-semibold text-ink">Cleans per housekeeper</h2>
      <table class="mt-3 w-full text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-5 py-3 font-medium">Housekeeper</th>
            <th scope="col" class="px-5 py-3 text-right font-medium">Rooms done</th>
            <th scope="col" class="px-5 py-3 text-right font-medium">Finished late</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!summary.by_housekeeper.length"><td colspan="3" class="px-5 py-6 text-center text-muted">No rooms finished on this day.</td></tr>
          <tr v-for="row in summary.by_housekeeper" :key="row.name" class="border-b border-brand-line last:border-0">
            <td class="px-5 py-3 font-medium text-ink">{{ row.name }}</td>
            <td class="px-5 py-3 text-right">{{ row.done }}</td>
            <td class="px-5 py-3 text-right" :class="row.late ? 'text-rose-700' : ''">{{ row.late }}</td>
          </tr>
        </tbody>
      </table>
    </section>

    <p class="mt-4 text-xs text-muted">Tasks created on this day: {{ summary.tasks.created }}. Lost &amp; found items in storage: {{ summary.lost_and_found_in_storage }}. Open counts are as of now.</p>
  </template>
</template>
