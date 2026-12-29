<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { errorMessage } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import type { DayReportRow } from '@/lib/day-reports'
import { shortDate } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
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
// True once the lists on screen are the ones for the chosen report and date.
const loaded = ref(false)
const arrivals = ref<DayReportRow[]>([])
const departures = ref<DayReportRow[]>([])
const noShows = ref<DayReportRow[]>([])
const cancellations = ref<DayReportRow[]>([])
const inHouse = ref<DayReportRow[]>([])

const startLoad = newestLoad()

async function load() {
  const isNewest = startLoad()
  error.value = ''
  loaded.value = false
  arrivals.value = departures.value = noShows.value = cancellations.value = inHouse.value = []
  if (workingProperty.id === null || tab.value === 'room-count') {
    loading.value = false
    return
  }
  loading.value = true
  try {
    await readPage<{ data: DayReportResponse }>(`/properties/${workingProperty.id}/reports/${endpoints[tab.value]}`, ({ data }) => {
      if (!isNewest()) return
      date.value = data.date
      arrivals.value = data.arrivals ?? []
      departures.value = data.departures ?? []
      noShows.value = data.no_shows ?? []
      cancellations.value = data.cancellations ?? []
      inHouse.value = data.guests ?? []
      loaded.value = true
      loading.value = false
    }, date.value ? { date: date.value } : {})
  } catch (e) {
    if (isNewest()) error.value = errorMessage(e)
  } finally {
    if (isNewest()) loading.value = false
  }
}

watch(tab, load)
watch(
  () => workingProperty.id,
  () => {
    // Each hotel has its own business date.
    date.value = ''
    load()
  },
)
onMounted(load)

/** What an empty list says: "none" only after the server answered. */
const emptyText = (none: string) => (loaded.value ? none : loading.value ? 'Loading…' : 'Not loaded.')

const propertyName = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.property_name ?? '')
const printReport = () => window.print()
</script>

<template>
  <section class="space-y-6">
    <header class="print:hidden flex flex-wrap items-end justify-between gap-4">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Reports</h1>
          <PageTutorialButton lesson="fd-reports" />
        </div>
        <p class="mt-1 text-sm text-muted">Day lists for the date you choose. The date starts at the business date.</p>
      </div>
      <div v-if="tab !== 'room-count'" class="flex flex-wrap items-end gap-3">
      <label class="block text-sm font-medium text-ink">
        Date
        <input data-tour="fd.rep.date"
          v-model="date"
          type="date"
          aria-label="Report date"
          class="mt-1 block rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
          @change="load"
        />
      </label>
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
        :disabled="!loaded"
        @click="printReport"
      >
        <Icon name="print" /> Print
      </button>
      </div>
    </header>
    <p v-if="tab !== 'room-count' && loaded" class="hidden text-sm font-semibold text-ink print:block">{{ propertyName }} · {{ shortDate(date) }}</p>

    <nav data-tour="fd.rep.tabs" aria-label="Reports" class="print:hidden flex flex-wrap gap-2">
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

    <div v-if="error" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800 print:hidden" role="alert">
      <p><span class="font-semibold">The report did not load.</span> {{ error }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-2 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
    </div>

    <template v-if="tab === 'arrivals'">
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">Arrivals</h2>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.arrivals" :rows="arrivals" :empty="emptyText('No arrivals on this date.')" />
        </div>
      </section>
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">Departures</h2>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.departures" :rows="departures" :empty="emptyText('No departures on this date.')" />
        </div>
      </section>
    </template>

    <template v-else-if="tab === 'no-shows'">
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">No-shows</h2>
        <p class="mt-1 text-sm text-muted">Bookings marked no-show for an arrival on this date.</p>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.noshows" :rows="noShows" :empty="emptyText('No no-shows for this arrival date.')" />
        </div>
      </section>
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 class="text-lg font-semibold text-ink">Cancellations</h2>
        <p class="mt-1 text-sm text-muted">Bookings cancelled on this date.</p>
        <div class="mt-4">
          <DayReportTable data-tour="fd.rep.cancellations" :rows="cancellations" show-reason :empty="emptyText('No cancellations recorded on this date.')" />
        </div>
      </section>
    </template>

    <section v-else-if="tab === 'in-house'" class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <h2 class="text-lg font-semibold text-ink">Guests in the hotel</h2>
      <p class="mt-1 text-sm text-muted">Everyone who has a room on the night of this date. Confirmed means the guest has not arrived yet.</p>
      <div class="mt-4">
        <DayReportTable data-tour="fd.rep.inhouse" :rows="inHouse" :empty="emptyText('No guests in the hotel on this night.')" />
      </div>
    </section>

    <RoomCountReportView v-else />

  </section>
</template>
