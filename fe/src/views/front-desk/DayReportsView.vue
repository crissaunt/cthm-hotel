<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { onMounted, ref, watch } from 'vue'
import { errorMessage } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import type { DayReportRow } from '@/lib/day-reports'
import Alert from '@/components/Alert.vue'
import DayReportTable from '@/components/DayReportTable.vue'
import RoomCountReportView from '@/views/front-desk/RoomCountReportView.vue'

type TabKey = 'arrivals' | 'no-shows' | 'in-house' | 'room-count'

const tabs: { key: TabKey; label: string }[] = [
  { key: 'arrivals', label: 'Arrivals & departures' },
  { key: 'no-shows', label: 'No-shows & cancellations' },
  { key: 'in-house', label: 'In house' },
  { key: 'room-count', label: 'Room count & sales' },
]

const endpoints: Record<Exclude<TabKey, 'room-count'>, string> = {
  arrivals: 'arrivals-departures',
  'no-shows': 'no-shows-cancellations',
  'in-house': 'in-house',
}

// What each endpoint returns. Each tab uses only its own lists.
interface DayReportResponse {
  date: string
  arrivals?: DayReportRow[]
  departures?: DayReportRow[]
  no_shows?: DayReportRow[]
  cancellations?: DayReportRow[]
  guests?: DayReportRow[]
}

const tab = ref<TabKey>('arrivals')
// Empty means the business date. The date input is only changed by the user, so a reload does not repeat itself.
const date = ref('')
const error = ref('')
const loading = ref(false)
const arrivals = ref<DayReportRow[]>([])
const departures = ref<DayReportRow[]>([])
const noShows = ref<DayReportRow[]>([])
const cancellations = ref<DayReportRow[]>([])
const inHouse = ref<DayReportRow[]>([])

const startLoad = newestLoad()

async function load() {
  const isNewest = startLoad()
  if (workingProperty.id === null || tab.value === 'room-count') return
  loading.value = true
  error.value = ''
  try {
    await readPage<{ data: DayReportResponse }>(`/properties/${workingProperty.id}/reports/${endpoints[tab.value]}`, ({ data }) => {
      if (!isNewest()) return
      date.value = data.date
      arrivals.value = data.arrivals ?? []
      departures.value = data.departures ?? []
      noShows.value = data.no_shows ?? []
      cancellations.value = data.cancellations ?? []
      inHouse.value = data.guests ?? []
      loading.value = false
    }, date.value ? { date: date.value } : {})
  } catch (e) {
    if (isNewest()) error.value = errorMessage(e)
  } finally {
    if (isNewest()) loading.value = false
  }
}

watch(tab, load)
watch(() => workingProperty.id, load)
onMounted(load)
</script>

<template>
  <section class="space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Reports</h1>
          <PageTutorialButton lesson="fd-reports" />
        </div>
        <p class="mt-1 text-sm text-muted">Day lists for the date you choose. The date starts at the business date.</p>
      </div>
      <label v-if="tab !== 'room-count'" class="block text-sm font-medium text-ink">
        Date
        <input data-tour="fd.rep.date"
          v-model="date"
          type="date"
          aria-label="Report date"
          class="mt-1 block rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
          @change="load"
        />
      </label>
    </header>

    <nav data-tour="fd.rep.tabs" aria-label="Reports" class="flex flex-wrap gap-2">
      <button :data-tour="`fd.rep.tab.${item.key}`"
        v-for="item in tabs"
        :key="item.key"
        type="button"
        class="rounded-lg px-3 py-2 text-sm ring-1 ring-brand-line"
        :class="tab === item.key ? 'bg-brand text-white ring-brand' : 'bg-white text-ink hover:bg-gray-100'"
        :aria-current="tab === item.key ? 'page' : undefined"
        @click="tab = item.key"
      >
        {{ item.label }}
      </button>
    </nav>

    <Alert class="rounded-lg!" :message="error" />

    <template v-if="tab === 'arrivals'">
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">Arrivals</h2>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.arrivals" :rows="arrivals" empty="No arrivals on this date." />
        </div>
      </section>
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">Departures</h2>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.departures" :rows="departures" empty="No departures on this date." />
        </div>
      </section>
    </template>

    <template v-else-if="tab === 'no-shows'">
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">No-shows</h2>
        <p class="mt-1 text-sm text-muted">Bookings marked no-show for an arrival on this date.</p>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.noshows" :rows="noShows" empty="No no-shows for this arrival date." />
        </div>
      </section>
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">Cancellations</h2>
        <p class="mt-1 text-sm text-muted">Bookings cancelled on this date.</p>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.cancellations" :rows="cancellations" show-reason empty="No cancellations recorded on this date." />
        </div>
      </section>
    </template>

    <section v-else-if="tab === 'in-house'" class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <h2 class="text-lg font-semibold text-ink">Guests in the hotel</h2>
      <p class="mt-1 text-sm text-muted">Guests who take a room on the night of this date.</p>
      <div class="mt-4">
        <DayReportTable data-tour="fd.rep.inhouse" :rows="inHouse" empty="No guests in the hotel on this night." />
      </div>
    </section>

    <RoomCountReportView v-else />

    <p v-if="loading" class="text-sm text-muted">Loading…</p>
  </section>
</template>
