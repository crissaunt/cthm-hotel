<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { errorMessage } from '@/lib/api'
import { bookingsChanged, openNewBooking } from '@/lib/booking-form'
import { workingProperty } from '@/lib/properties'
import { addDays, isWeekend, readInventory, type InventoryGrid, type InventoryNight } from '@/lib/inventory'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'

// The inventory view of the hotel: how many rooms of each type are left to sell, night by night, and at what price.
// Room Plan is the room-by-room view of the same stays. Every figure comes from the server, which counts the way the
// booking check does: out-of-order rooms and active room blocks are not for sale.

const VIEWS = [7, 14, 30] as const

const grid = ref<InventoryGrid | null>(null)
const loading = ref(false)
const error = ref('')
// Empty until the first answer, which opens the calendar on the hotel's business date.
const start = ref('')
const days = ref<number>(14)
const roomTypeFilter = ref('all')

const dates = computed(() => grid.value?.dates ?? [])
const businessDate = computed(() => grid.value?.business_date ?? '')
const roomTypes = computed(() =>
  (grid.value?.room_types ?? []).filter((type) => roomTypeFilter.value === 'all' || String(type.id) === roomTypeFilter.value),
)
const columns = computed(() => ({ gridTemplateColumns: `14rem repeat(${dates.value.length || days.value}, minmax(4.25rem, 1fr))` }))

function longDate(date: string): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

const rangeLabel = computed(() => {
  const first = dates.value[0]
  const last = dates.value.at(-1)
  return first && last ? `${longDate(first)} – ${longDate(last)}` : ''
})

function dayParts(date: string) {
  const parsed = new Date(`${date}T00:00:00Z`)
  return {
    weekday: parsed.toLocaleDateString('en-GB', { weekday: 'short', timeZone: 'UTC' }),
    day: parsed.getUTCDate(),
    month: parsed.toLocaleDateString('en-GB', { month: 'short', timeZone: 'UTC' }),
  }
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: grid.value?.currency ?? 'PHP', maximumFractionDigits: 0 }).format(amount)
}

function freeClass(free: number): string {
  if (free < 0) return 'bg-rose-600 text-white'
  if (free === 0) return 'bg-rose-50 text-rose-700'
  if (free === 1) return 'bg-amber-50 text-amber-900'
  return 'bg-emerald-50 text-emerald-900'
}

function freeTitle(night: InventoryNight, typeName: string): string {
  const parts = [`${night.sold} sold`]
  if (night.blocked) parts.push(`${night.blocked} blocked`)
  if (night.unassigned) parts.push(`${night.unassigned} with no room number yet`)
  const head = night.free < 0 ? `${typeName}: overbooked by ${-night.free}` : `${typeName}: ${night.free} left to sell`
  return `${head} (${parts.join(', ')}).${night.free > 0 ? ' Click to start a booking for this night.' : ''}`
}

function occupancyClass(pct: number | null): string {
  if (pct === null) return 'text-muted'
  if (pct >= 100) return 'font-semibold text-rose-700'
  if (pct >= 85) return 'font-semibold text-amber-800'
  return 'text-ink'
}

function hasAny(nights: InventoryNight[], key: 'blocked' | 'unassigned'): boolean {
  return nights.some((night) => night[key] > 0)
}

// A free night starts a booking for that room type, one night from that day.
function book(roomTypeId: number, date: string, free: number) {
  if (free <= 0 || (businessDate.value && date < businessDate.value)) return
  openNewBooking({ roomTypeId: String(roomTypeId), checkIn: date })
}

let requestId = 0

// Each call gets an id, so an older answer that arrives late cannot overwrite a newer one.
async function load() {
  if (workingProperty.id === null) return
  const id = ++requestId
  loading.value = true
  error.value = ''
  try {
    await readInventory(workingProperty.id, start.value || null, days.value, (next) => {
      if (id !== requestId) return
      grid.value = next
      start.value = next.from
      loading.value = false
    })
  } catch (e) {
    if (id !== requestId) return
    error.value = errorMessage(e)
  } finally {
    if (id === requestId) loading.value = false
  }
}

function shift(by: number) {
  const from = start.value || businessDate.value
  // Nothing has loaded yet, so there is no date to move from: try the first load again.
  if (!from) {
    void load()
    return
  }
  start.value = addDays(from, by)
}

function goToBusinessDate() {
  start.value = businessDate.value
}

watch([start, days], ([value], [previous]) => {
  // A cleared date picker goes back to the business date; the first answer only fills the date in.
  if (!value) {
    start.value = businessDate.value
    return
  }
  if (previous === '' && grid.value?.from === value) return
  void load()
})
watch(bookingsChanged, () => void load())
watch(
  () => workingProperty.id,
  () => {
    start.value = ''
    grid.value = null
    void load()
  },
)
onMounted(load)
</script>

<template>
  <Alert class="rounded-lg!" :message="grid ? error : ''" />
  <p role="status" class="sr-only">{{ loading ? 'Loading the booking calendar' : '' }}</p>

  <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Booking Calendar</h1>
          <PageTutorialButton lesson="fd-calendar" />
        </div>
        <p class="mt-1 text-sm text-muted">
          Rooms left to sell and the price of each rate plan, per room type and night. To see who is in which room, use
          <RouterLink to="/front-desk/tape-chart" class="text-brand underline-offset-2 hover:underline">Room Plan</RouterLink>.
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button data-tour="fd.cal.prev"
          type="button"
          :aria-label="`Previous ${days} days`"
          class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-ink ring-1 ring-brand-line hover:bg-gray-100"
          @click="shift(-days)"
        >
          <Icon name="chevron-left" />
        </button>
        <button data-tour="fd.cal.today"
          type="button"
          :disabled="!businessDate"
          class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:opacity-50"
          @click="goToBusinessDate"
        >
          <Icon name="calendar-day" /> Today
        </button>
        <input data-tour="fd.cal.start"
          v-model="start"
          type="date"
          aria-label="First night shown"
          class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
        <button data-tour="fd.cal.next"
          type="button"
          :aria-label="`Next ${days} days`"
          class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-ink ring-1 ring-brand-line hover:bg-gray-100"
          @click="shift(days)"
        >
          <Icon name="chevron-right" />
        </button>
        <div data-tour="fd.cal.days" class="inline-flex rounded-lg bg-gray-100 p-1 text-sm" role="group" aria-label="Nights shown">
          <button :data-tour="`fd.cal.days.${view}`"
            v-for="view in VIEWS"
            :key="view"
            type="button"
            :aria-pressed="days === view"
            class="rounded-lg px-3 py-1.5"
            :class="days === view ? 'bg-white font-medium text-brand shadow-sm' : 'text-muted hover:text-ink'"
            @click="days = view"
          >
            {{ view }} days
          </button>
        </div>
      </div>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-3">
      <select data-tour="fd.cal.type"
        v-model="roomTypeFilter"
        aria-label="Room type"
        class="min-w-56 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">All room types</option>
        <option v-for="type in grid?.room_types ?? []" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
      </select>
      <p data-tour="fd.cal.range" class="text-sm font-medium text-ink">{{ rangeLabel }}</p>
      <Spinner v-if="loading && grid" size="sm" />
    </div>

    <div v-if="!grid" class="py-14 text-center text-sm">
      <Spinner v-if="!error" />
      <p v-else class="text-rose-800">{{ error }}</p>
    </div>

    <div v-else class="mt-5 overflow-x-auto rounded-xl ring-1 ring-brand-line" :aria-busy="loading">
      <div data-tour="fd.cal.grid" class="min-w-max text-xs" role="table" aria-label="Rooms left to sell by room type and night">
        <!-- Dates -->
        <div data-tour="fd.cal.dates" class="grid border-b border-brand-line bg-gray-50" :style="columns" role="row">
          <div class="sticky left-0 z-10 bg-gray-50 px-3 py-2 font-medium text-muted" role="columnheader">Night of</div>
          <div
            v-for="date in dates"
            :key="date"
            role="columnheader"
            class="border-l border-brand-line px-1 py-1.5 text-center"
            :class="[date === businessDate ? 'bg-emerald-100 text-emerald-900' : isWeekend(date) ? 'bg-brand-soft/60 text-brand' : 'text-muted']"
          >
            <p class="font-medium">{{ dayParts(date).weekday }}</p>
            <p class="text-sm font-semibold text-ink">{{ dayParts(date).day }}</p>
            <p>{{ dayParts(date).month }}</p>
          </div>
        </div>

        <!-- Whole hotel -->
        <div data-tour="fd.cal.occupancy" class="grid border-b border-brand-line bg-white" :style="columns" role="row">
          <div class="sticky left-0 z-10 bg-white px-3 py-2 font-semibold text-ink" role="rowheader">Occupancy</div>
          <div
            v-for="total in grid.totals"
            :key="total.date"
            role="cell"
            class="border-l border-brand-line px-1 py-2 text-center text-sm"
            :class="occupancyClass(total.occupancy_pct)"
            :title="`${total.sold} of ${total.rooms} rooms sold`"
          >
            {{ total.occupancy_pct === null ? '—' : `${Math.round(total.occupancy_pct)}%` }}
          </div>
        </div>
        <div data-tour="fd.cal.left" class="grid border-b-4 border-brand-line bg-white" :style="columns" role="row">
          <div class="sticky left-0 z-10 bg-white px-3 py-2 text-muted" role="rowheader">Rooms left, all types</div>
          <div
            v-for="total in grid.totals"
            :key="total.date"
            role="cell"
            class="border-l border-brand-line px-1 py-2 text-center text-sm"
            :class="total.free < 0 ? 'font-semibold text-rose-700' : 'text-ink'"
          >
            {{ total.free }}
          </div>
        </div>

        <!-- One block per room type -->
        <template v-for="type in roomTypes" :key="type.id">
          <div data-tour="fd.cal.type-row" class="grid border-b border-brand-line bg-gray-50" :style="columns" role="row">
            <div class="sticky left-0 z-10 bg-gray-50 px-3 py-2" role="rowheader">
              <p class="text-sm font-semibold text-ink">{{ type.name }}</p>
              <p class="text-muted">
                {{ type.rooms }} room{{ type.rooms === 1 ? '' : 's' }} to sell<template v-if="type.out_of_order"> · {{ type.out_of_order }} out of order</template>
              </p>
            </div>
            <button data-tour="fd.cal.free"
              v-for="night in type.nights"
              :key="night.date"
              type="button"
              role="cell"
              class="m-0.5 flex flex-col items-center justify-center rounded-lg text-base font-semibold enabled:hover:ring-2 enabled:hover:ring-brand/40 disabled:cursor-default"
              :class="freeClass(night.free)"
              :disabled="night.free <= 0 || night.date < businessDate"
              :title="freeTitle(night, type.name)"
              @click="book(type.id, night.date, night.free)"
            >
              {{ night.free }}
              <span class="text-xs font-medium">{{ night.free < 0 ? 'over' : 'left' }}</span>
            </button>
          </div>

          <div class="grid border-b border-brand-line" :style="columns" role="row">
            <div data-tour="fd.cal.sold" class="sticky left-0 z-10 bg-white py-1.5 pl-6 pr-3 text-muted" role="rowheader">Sold</div>
            <div v-for="night in type.nights" :key="night.date" role="cell" class="border-l border-brand-line px-1 py-1.5 text-center text-ink">
              {{ night.sold }}
            </div>
          </div>
          <div v-if="hasAny(type.nights, 'blocked')" class="grid border-b border-brand-line" :style="columns" role="row">
            <div data-tour="fd.cal.blocked" class="sticky left-0 z-10 bg-white py-1.5 pl-6 pr-3 text-muted" role="rowheader">Blocked</div>
            <div v-for="night in type.nights" :key="night.date" role="cell" class="border-l border-brand-line px-1 py-1.5 text-center text-ink">
              {{ night.blocked || '' }}
            </div>
          </div>
          <div v-if="hasAny(type.nights, 'unassigned')" class="grid border-b border-brand-line" :style="columns" role="row">
            <div data-tour="fd.cal.unassigned" class="sticky left-0 z-10 bg-white py-1.5 pl-6 pr-3 text-muted" role="rowheader" title="Sold, but no room number given yet. Assign rooms on Room Plan.">
              No room number yet
            </div>
            <div
              v-for="night in type.nights"
              :key="night.date"
              role="cell"
              class="border-l border-brand-line px-1 py-1.5 text-center"
              :class="night.unassigned ? 'font-semibold text-amber-800' : 'text-muted'"
            >
              {{ night.unassigned || '' }}
            </div>
          </div>

          <div data-tour="fd.cal.rate" v-for="rate in type.rates" :key="rate.plan_id ?? 'base'" class="grid border-b border-brand-line bg-sky-50/40" :style="columns" role="row">
            <div class="sticky left-0 z-10 flex items-center gap-2 truncate bg-sky-50 py-1.5 pl-6 pr-3 text-ink" role="rowheader" :title="rate.name">
              <span class="truncate">{{ rate.name }}</span>
              <span v-if="rate.is_default && rate.plan_id !== null" class="rounded-full bg-white px-1.5 text-xs text-brand ring-1 ring-brand-line">Default</span>
            </div>
            <div
              v-for="night in rate.nights"
              :key="night.date"
              role="cell"
              class="border-l border-brand-line px-1 py-1.5 text-center text-ink"
              :class="[night.season ? 'font-semibold text-brand' : '', night.closed ? 'bg-red-50' : '']"
              :title="[rate.name, night.season, ...(night.restrictions ?? [])].filter(Boolean).join(' · ')"
            >
              {{ money(night.rate) }}
              <span v-if="night.closed" class="block font-semibold text-red-800">Closed</span>
              <span v-else-if="night.restrictions?.length" class="block text-amber-800"><Icon name="lock" /></span>
              <span v-if="night.restrictions?.length" class="sr-only">{{ night.restrictions.join(' ') }}</span>
            </div>
          </div>
        </template>

        <p v-if="!roomTypes.length" class="px-6 py-12 text-center text-sm text-muted">No room types yet. Add them under Hotel configuration → Rooms.</p>
      </div>
    </div>

    <div data-tour="fd.cal.legend" class="mt-4 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs text-muted">
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-emerald-100 ring-1 ring-emerald-300" /> Rooms left</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-amber-100 ring-1 ring-amber-300" /> Last room</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-rose-100 ring-1 ring-rose-300" /> Sold out</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-rose-600" /> Overbooked</span>
      <span><span class="font-semibold text-red-800">Closed</span>: not for sale on that rate plan</span>
      <span class="inline-flex items-center gap-1"><Icon name="lock" class="text-amber-800" /> Has an arrival, departure or length-of-stay rule. Point at the price to read it.</span>
      <span>Prices are per night before tax, for a one-night stay at the room's standard number of guests. A price in colour has a season applied.</span>
    </div>
  </section>
</template>
