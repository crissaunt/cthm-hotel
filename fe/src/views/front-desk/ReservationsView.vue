<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import TablePager from '@/components/TablePager.vue'
import { bookingsChanged } from '@/lib/booking-form'
import ReservationDetailPanel from '@/components/ReservationDetailPanel.vue'
import { BOOKING_FILE_LABELS, isUnconfirmed, type BookingFileState } from '@/lib/reservation-detail'

type Status = 'Confirmed' | 'Pending Payment' | 'Held' | 'Requested'

interface Reservation {
  id: number
  ref: string
  guest: string
  room: string
  room_number: string | null
  room_type: string
  arrival: string
  departure: string
  status: Status
  type: string
  source: string
  total: number
  advance: number
  adults: number
  balance: number | null
  planned_check_in: string | null
  file: BookingFileState | null
}

const reservations = ref<Reservation[]>([])
// The list and the hotel's currency come from separate requests. Until the currency is in, money shows a spinner.
type LoadState = 'loading' | 'ready' | 'error'
const listState = ref<LoadState>('loading')
const loading = ref(false)
const error = ref('')
const currency = ref('PHP')
const currencyReady = ref(false)
const search = ref('')
// Quick views over the loaded list. "incomplete" lists bookings whose file is missing something; it never hides a booking from check-in.
type View = 'all' | 'overdue' | 'today' | 'tomorrow' | 'week' | 'unconfirmed' | 'no-room' | 'incomplete'
const view = ref<View>('all')
// The hotel's business date: "today" for the desk, which only the night audit moves.
const businessDate = ref('')
const checkInFrom = ref('')
const checkInTo = ref('')
// The reservation open in the detail panel. The panel is local state, so the URL does not change.
const selectedId = ref<number | null>(null)

const route = useRoute()

const hasFilters = computed(
  () =>
    Boolean(search.value.trim()) ||
    view.value !== 'all' ||
    Boolean(checkInFrom.value) ||
    Boolean(checkInTo.value),
)

const emptyText = computed(() =>
  hasFilters.value ? 'No reservations match these filters.' : 'No reservations yet. They appear here once bookings are made.',
)

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
}

function addDays(iso: string, days: number): string {
  const date = new Date(`${iso}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + days)
  return date.toISOString().slice(0, 10)
}

function daysBetween(from: string, to: string): number {
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000)
}

function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' })
}

function longDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
}

function plural(count: number, word: string): string {
  return `${count} ${word}${count === 1 ? '' : 's'}`
}

// Until the business date is in, nothing counts as overdue or today.
function isOverdue(row: Reservation): boolean {
  return Boolean(businessDate.value) && row.arrival < businessDate.value
}

function inView(row: Reservation, which: View): boolean {
  const today = businessDate.value
  switch (which) {
    case 'overdue':
      return isOverdue(row)
    case 'today':
      return Boolean(today) && row.arrival === today
    case 'tomorrow':
      return Boolean(today) && row.arrival === addDays(today, 1)
    case 'week':
      return Boolean(today) && row.arrival >= today && row.arrival < addDays(today, 7)
    case 'unconfirmed':
      return isUnconfirmed(row.status)
    case 'no-room':
      return row.room_number === null
    case 'incomplete':
      return row.file !== null && !row.file.complete
    default:
      return true
  }
}

const views: { key: View; label: string; tone?: 'warn' | 'danger' }[] = [
  { key: 'all', label: 'All' },
  { key: 'today', label: 'Arriving today' },
  { key: 'tomorrow', label: 'Tomorrow' },
  { key: 'week', label: 'Next 7 days' },
  { key: 'overdue', label: 'Overdue', tone: 'danger' },
  { key: 'unconfirmed', label: 'Not confirmed', tone: 'warn' },
  { key: 'no-room', label: 'Needs a room', tone: 'warn' },
  { key: 'incomplete', label: 'File incomplete', tone: 'warn' },
]

const viewCounts = computed(() => {
  const counts = {} as Record<View, number>
  for (const item of views) counts[item.key] = reservations.value.filter((row) => inView(row, item.key)).length
  return counts
})

const shown = computed(() => reservations.value.filter((row) => inView(row, view.value)))

// The server sends the whole list; the table shows it ten bookings at a time.
const PAGE_SIZE = 10
const page = ref(1)
const pageCount = computed(() => Math.max(1, Math.ceil(shown.value.length / PAGE_SIZE)))
const pageRows = computed(() => shown.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE))

// A new search or filter starts on the first page. A list that shrinks keeps the page in range.
watch([search, view, checkInFrom, checkInTo, () => workingProperty.id], () => {
  page.value = 1
})
watch(pageCount, (count) => {
  if (page.value > count) page.value = count
})

// The rows of this page under a heading for each arrival date. A heading repeats at the top of a page that continues a date.
const pageGroups = computed(() => {
  const groups: { date: string; rows: Reservation[] }[] = []
  for (const row of pageRows.value) {
    const last = groups[groups.length - 1]
    if (last && last.date === row.arrival) last.rows.push(row)
    else groups.push({ date: row.arrival, rows: [row] })
  }
  return groups
})

const arrivalsByDate = computed(() => {
  const counts = new Map<string, number>()
  for (const row of shown.value) counts.set(row.arrival, (counts.get(row.arrival) ?? 0) + 1)
  return counts
})

function dateHeading(date: string): { label: string; tone: 'danger' | 'today' | 'plain' } {
  const today = businessDate.value
  if (!today) return { label: longDate(date), tone: 'plain' }
  const offset = daysBetween(today, date)
  if (offset < 0) return { label: `Overdue · was due ${offset === -1 ? 'yesterday' : `${-offset} days ago`}`, tone: 'danger' }
  if (offset === 0) return { label: 'Today', tone: 'today' }
  if (offset === 1) return { label: 'Tomorrow', tone: 'plain' }
  return { label: `In ${offset} days`, tone: 'plain' }
}

function nights(row: Reservation): number {
  return Math.max(daysBetween(row.arrival, row.departure), 1)
}

// What the guest still owes: the folio balance once there is one, otherwise the booking total less the advance.
function due(row: Reservation): number {
  return row.balance ?? Math.max(row.total - row.advance, 0)
}

function paidShare(row: Reservation): number {
  if (row.total <= 0) return 100
  return Math.min(Math.round((row.advance / row.total) * 100), 100)
}

function missingText(row: Reservation): string {
  return (row.file?.missing ?? []).map((item) => BOOKING_FILE_LABELS[item] ?? item).join(', ')
}

let requestId = 0

// Each call gets an id, so an older response that arrives late cannot overwrite a newer one.
async function loadReservations() {
  if (workingProperty.id === null) return
  const id = ++requestId
  loading.value = true
  error.value = ''

  const params: Record<string, string> = {}
  if (search.value.trim()) params.search = search.value.trim()
  // Every booking still to arrive, confirmed or not: each one holds a room. Checked-in, checked-out and cancelled stays are shown elsewhere.
  params.arriving = '1'
  if (checkInFrom.value) params.check_in_from = checkInFrom.value
  if (checkInTo.value) params.check_in_to = checkInTo.value

  try {
    const res = await api.get<{ data: Reservation[] }>(`/properties/${workingProperty.id}/reservations`, { params })
    if (id !== requestId) return
    reservations.value = res.data.data
    listState.value = 'ready'
  } catch (e) {
    if (id !== requestId) return
    error.value = errorMessage(e)
    // A failed first load shows in the table. A failed refresh keeps the rows and shows the message above them.
    if (listState.value !== 'ready') listState.value = 'error'
  } finally {
    if (id === requestId) loading.value = false
  }
}

async function loadCurrency() {
  if (workingProperty.id === null) return
  try {
    const res = await api.get<{ data: HotelSummary }>(`/properties/${workingProperty.id}/summary`)
    currency.value = res.data.data.property.currency
    businessDate.value = res.data.data.business_date
    currencyReady.value = true
  } catch (e) {
    error.value = errorMessage(e)
  }
}

let searchTimer: ReturnType<typeof setTimeout> | undefined
watch(search, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(loadReservations, 250)
})
watch([checkInFrom, checkInTo], loadReservations)

watch(
  () => workingProperty.id,
  () => {
    loadCurrency()
    loadReservations()
  },
)

// A booking saved from the New booking panel (opened from any page) reloads this list.
watch(bookingsChanged, loadReservations)

// The header search opens this page with ?search=…; use it as the search text.
watch(
  () => route.query.search,
  (term) => {
    if (typeof term === 'string') search.value = term
  },
)

onMounted(() => {
  if (typeof route.query.search === 'string') search.value = route.query.search
  loadCurrency()
  loadReservations()
})
</script>

<template>
  <Alert :message="listState === 'error' && !reservations.length ? '' : error" />
  <p role="status" class="sr-only">{{ loading ? 'Loading reservations' : '' }}</p>

  <!-- Fills the screen below the header (4rem) and the page padding (2rem), and grows with a longer list. -->
  <section class="flex flex-col rounded-sm bg-white p-6 ring-1 ring-brand-line md:min-h-[calc(100dvh-6rem)]">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Reservations</h1>
        <p class="mt-1 text-sm text-muted">
          Bookings that have not checked in yet, in order of arrival.
          <template v-if="businessDate"> Business date {{ longDate(businessDate) }}.</template>
        </p>
      </div>

      <div class="flex gap-2">
        <button
          type="button"
          disabled
          title="Export is not built yet"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="download" />
          Export
        </button>
        <button
          type="button"
          disabled
          title="Choosing columns is not built yet"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="table-columns" />
          Columns
        </button>
      </div>
    </div>

    <div class="mt-5 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-80">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input
          v-model="search"
          type="search"
          placeholder="Guest, reference, room or room type"
          aria-label="Search reservations"
          class="w-full rounded-xs bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>

      <div class="flex items-center gap-2 text-sm text-muted">
        <span>Arriving</span>
        <input
          v-model="checkInFrom"
          type="date"
          aria-label="Check-in from"
          class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
        <span>to</span>
        <input
          v-model="checkInTo"
          type="date"
          aria-label="Check-in to"
          class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
    </div>

    <div class="mt-4 flex flex-wrap gap-2" role="group" aria-label="Show">
      <button
        v-for="item in views"
        :key="item.key"
        type="button"
        :aria-pressed="view === item.key"
        class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-sm ring-1 transition-colors"
        :class="view === item.key ? 'bg-brand text-white ring-brand' : 'bg-white text-ink ring-brand-line hover:bg-gray-200'"
        @click="view = item.key"
      >
        {{ item.label }}
        <span
          class="min-w-5 rounded-full px-1.5 text-xs font-semibold tabular-nums"
          :class="
            view === item.key
              ? 'bg-white/20 text-white'
              : item.tone === 'danger' && viewCounts[item.key] > 0
                ? 'bg-rose-100 text-rose-800'
                : item.tone === 'warn' && viewCounts[item.key] > 0
                  ? 'bg-amber-100 text-amber-900'
                  : 'bg-gray-100 text-muted'
          "
        >
          {{ viewCounts[item.key] }}
        </span>
      </button>
    </div>

    <!-- On a refresh the old rows stay and dim, so the table never jumps to blank. -->
    <div
      class="mt-5 overflow-x-auto rounded-sm ring-1 ring-brand-line transition-opacity"
      :class="{ 'opacity-60': loading && listState === 'ready' }"
      :aria-busy="loading"
    >
      <table class="w-full min-w-[64rem] text-left text-sm">
        <thead class="bg-gray-50 text-xs text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-4 py-3 font-medium">Guest</th>
            <th scope="col" class="px-4 py-3 font-medium">Stay</th>
            <th scope="col" class="px-4 py-3 font-medium">Room</th>
            <th scope="col" class="px-4 py-3 font-medium">Source</th>
            <th scope="col" class="px-4 py-3 font-medium">Booking file</th>
            <th scope="col" class="px-4 py-3 text-right font-medium">Payment</th>
            <th scope="col" class="w-10 px-2 py-3"><span class="sr-only">Open</span></th>
          </tr>
        </thead>

        <tbody v-for="group in pageGroups" :key="group.date">
          <tr class="border-b border-brand-line">
            <th
              colspan="7"
              scope="colgroup"
              class="px-4 py-2 text-left text-xs font-semibold"
              :class="{
                'bg-rose-50 text-rose-800': dateHeading(group.date).tone === 'danger',
                'bg-brand-soft text-brand': dateHeading(group.date).tone === 'today',
                'bg-gray-50 text-ink/80': dateHeading(group.date).tone === 'plain',
              }"
            >
              <span class="inline-flex items-center gap-2">
                <Icon v-if="dateHeading(group.date).tone === 'danger'" name="triangle-exclamation" />
                {{ dateHeading(group.date).label }}
                <span class="font-normal opacity-80">· {{ longDate(group.date) }} · {{ plural(arrivalsByDate.get(group.date) ?? group.rows.length, 'arrival') }}</span>
              </span>
            </th>
          </tr>

          <tr
            v-for="reservation in group.rows"
            :key="reservation.id"
            class="group cursor-pointer border-b border-brand-line last:border-0 hover:bg-gray-200 focus:bg-brand-soft/40 focus:outline-none"
            tabindex="0"
            @click="selectedId = reservation.id"
            @keydown.enter="selectedId = reservation.id"
          >
            <td class="px-4 py-3">
              <div class="flex items-center gap-2">
                <span class="font-semibold text-ink">{{ reservation.guest || 'No name' }}</span>
                <span
                  v-if="reservation.type !== 'Individual'"
                  class="rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-800 ring-1 ring-indigo-200"
                >
                  {{ reservation.type }}
                </span>
                <span
                  v-if="isUnconfirmed(reservation.status)"
                  class="whitespace-nowrap rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-900 ring-1 ring-amber-300"
                >
                  {{ reservation.status }}
                </span>
              </div>
              <div class="mt-0.5 font-mono text-xs text-muted">{{ reservation.ref }}</div>
            </td>

            <td class="px-4 py-3">
              <div class="whitespace-nowrap text-ink">
                {{ shortDate(reservation.arrival) }}
                <span class="mx-1 text-muted">→</span>
                {{ shortDate(reservation.departure) }}
              </div>
              <div class="mt-0.5 text-xs text-muted">
                {{ plural(nights(reservation), 'night') }} · {{ plural(reservation.adults, 'adult') }}
                <template v-if="reservation.planned_check_in"> · arrives {{ reservation.planned_check_in }}</template>
              </div>
            </td>

            <td class="px-4 py-3">
              <div v-if="reservation.room_number" class="font-semibold text-ink">Room {{ reservation.room_number }}</div>
              <span
                v-else
                class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-900 ring-1 ring-amber-300"
              >
                Needs a room
              </span>
              <div class="mt-0.5 text-xs text-muted">{{ reservation.room_type }}</div>
            </td>

            <td class="px-4 py-3 text-ink/80">{{ reservation.source }}</td>

            <td class="px-4 py-3">
              <span v-if="!reservation.file" class="text-xs text-muted">—</span>
              <span v-else-if="reservation.file.complete" class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700">
                <Icon name="circle-check" />
                Complete
              </span>
              <span
                v-else
                class="inline-flex items-center gap-1.5 text-xs font-medium text-amber-800"
                :title="`Missing: ${missingText(reservation)}`"
              >
                <Icon name="triangle-exclamation" />
                {{ reservation.file.missing.length }} to do
              </span>
            </td>

            <td class="px-4 py-3 text-right">
              <Spinner v-if="!currencyReady" size="sm" class="ml-auto" />
              <template v-else>
                <div class="font-semibold tabular-nums text-ink">{{ money(reservation.total) }}</div>
                <div class="mt-1 flex items-center justify-end gap-2 text-xs">
                  <span class="h-1.5 w-16 overflow-hidden rounded-full bg-gray-200" aria-hidden="true">
                    <span class="block h-full rounded-full bg-emerald-600" :style="{ width: `${paidShare(reservation)}%` }" />
                  </span>
                  <span v-if="due(reservation) <= 0" class="font-medium text-emerald-700">Paid</span>
                  <span v-else-if="reservation.advance > 0" class="tabular-nums text-muted">{{ money(due(reservation)) }} due</span>
                  <span v-else class="text-muted">Nothing paid</span>
                </div>
              </template>
            </td>

            <td class="px-2 py-3 text-muted group-hover:text-brand">
              <Icon name="chevron-right" />
            </td>
          </tr>
        </tbody>

        <tbody v-if="!pageRows.length">
          <tr v-if="listState === 'loading'">
            <td colspan="7" class="px-4 py-14">
              <div class="flex justify-center">
                <Spinner />
              </div>
            </td>
          </tr>
          <tr v-else-if="listState === 'error' && !reservations.length">
            <td colspan="7" class="px-4 py-12 text-center text-sm text-rose-800">{{ error }}</td>
          </tr>
          <tr v-else>
            <td colspan="7" class="px-4 py-12 text-center text-sm text-muted">{{ emptyText }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <TablePager
      v-if="shown.length"
      v-model:page="page"
      class="mt-auto pt-4"
      label="Reservation pages"
      :page-size="PAGE_SIZE"
      :total="shown.length"
    />
  </section>

  <ReservationDetailPanel
    :property-id="workingProperty.id"
    :reservation-id="selectedId"
    :currency="currency"
    @close="selectedId = null"
    @changed="loadReservations"
  />
</template>
