<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import { bookingsChanged } from '@/lib/booking-form'
import ReservationDetailPanel from '@/components/ReservationDetailPanel.vue'

type Status = 'Confirmed' | 'Checked In' | 'Checked Out' | 'Cancelled'

interface Reservation {
  id: number
  ref: string
  guest: string
  room: string
  arrival: string
  departure: string
  status: Status
  type: string
  source: string
  total: number
  advance: number
}

const statusOptions: ('All' | Status)[] = ['All', 'Confirmed', 'Checked In', 'Checked Out', 'Cancelled']

const statusStyle: Record<Status, string> = {
  Confirmed: 'bg-brand-soft text-brand ring-brand-line',
  'Checked In': 'bg-green-50 text-green-700 ring-green-200',
  'Checked Out': 'bg-gray-100 text-gray-700 ring-gray-200',
  Cancelled: 'bg-red-50 text-red-700 ring-red-200',
}

const reservations = ref<Reservation[]>([])
const loaded = ref(false)
const loading = ref(false)
const error = ref('')
const currency = ref('PHP')
const search = ref('')
const status = ref<'All' | Status>('All')
const checkInFrom = ref('')
const checkInTo = ref('')
// The reservation open in the detail panel. The panel is local state, so the URL does not change.
const selectedId = ref<number | null>(null)

const route = useRoute()

const hasFilters = computed(
  () => Boolean(search.value.trim()) || status.value !== 'All' || Boolean(checkInFrom.value) || Boolean(checkInTo.value),
)

const emptyText = computed(() =>
  hasFilters.value ? 'No reservations match these filters.' : 'No reservations yet. They appear here once bookings are made.',
)

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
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
  if (status.value !== 'All') params.status = status.value
  if (checkInFrom.value) params.check_in_from = checkInFrom.value
  if (checkInTo.value) params.check_in_to = checkInTo.value

  try {
    const res = await api.get<{ data: Reservation[] }>(`/properties/${workingProperty.id}/reservations`, { params })
    if (id !== requestId) return
    reservations.value = res.data.data
  } catch (e) {
    if (id !== requestId) return
    error.value = errorMessage(e)
  } finally {
    if (id === requestId) {
      loading.value = false
      loaded.value = true
    }
  }
}

async function loadCurrency() {
  if (workingProperty.id === null) return
  try {
    const res = await api.get<{ data: HotelSummary }>(`/properties/${workingProperty.id}/summary`)
    currency.value = res.data.data.property.currency
  } catch (e) {
    error.value = errorMessage(e)
  }
}

let searchTimer: ReturnType<typeof setTimeout> | undefined
watch(search, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(loadReservations, 250)
})
watch([status, checkInFrom, checkInTo], loadReservations)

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
  <Alert :message="error" />

  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div>
      <h1 class="text-lg font-semibold text-ink">Reservations</h1>
      <p class="mt-1 text-sm text-muted">All bookings.</p>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-72">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input
          v-model="search"
          type="search"
          placeholder="Search..."
          aria-label="Search reservations"
          class="w-full rounded-xs bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>

      <select
        v-model="status"
        aria-label="Status"
        class="rounded-xs bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option v-for="option in statusOptions" :key="option" :value="option">
          Status: {{ option === 'All' ? 'all' : option }}
        </option>
      </select>

      <div class="flex items-center gap-2 text-sm text-muted">
        <span>Check-in</span>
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

      <div class="ml-auto flex gap-2">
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

    <div class="mt-6 overflow-x-auto">
      <table class="w-full min-w-[60rem] text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-3 py-3 font-medium">Ref</th>
            <th scope="col" class="px-3 py-3 font-medium">Guest</th>
            <th scope="col" class="px-3 py-3 font-medium">Room</th>
            <th scope="col" class="px-3 py-3 font-medium">In</th>
            <th scope="col" class="px-3 py-3 font-medium">Out</th>
            <th scope="col" class="px-3 py-3 font-medium">Status</th>
            <th scope="col" class="px-3 py-3 font-medium">Type</th>
            <th scope="col" class="px-3 py-3 font-medium">Source</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Total</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Advance</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="reservation in reservations"
            :key="reservation.id"
            class="cursor-pointer border-b border-brand-line last:border-0 hover:bg-brand-soft"
            tabindex="0"
            @click="selectedId = reservation.id"
            @keydown.enter="selectedId = reservation.id"
          >
            <td class="px-3 py-3 text-ink">{{ reservation.ref }}</td>
            <td class="px-3 py-3 text-ink">{{ reservation.guest }}</td>
            <td class="max-w-44 truncate px-3 py-3 text-ink/80">{{ reservation.room }}</td>
            <td class="px-3 py-3 text-ink/80">{{ reservation.arrival }}</td>
            <td class="px-3 py-3 text-ink/80">{{ reservation.departure }}</td>
            <td class="px-3 py-3">
              <span class="rounded-full px-2 py-1 text-xs font-medium ring-1" :class="statusStyle[reservation.status]">
                {{ reservation.status }}
              </span>
            </td>
            <td class="px-3 py-3 text-ink/80">{{ reservation.type }}</td>
            <td class="px-3 py-3 text-ink/80">{{ reservation.source }}</td>
            <td class="px-3 py-3 text-right text-ink">{{ money(reservation.total) }}</td>
            <td class="px-3 py-3 text-right text-ink">{{ money(reservation.advance) }}</td>
          </tr>
          <tr v-if="!reservations.length">
            <td colspan="10" class="px-3 py-12 text-center text-sm text-muted">
              {{ !loaded || loading ? 'Loading reservations…' : emptyText }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <ReservationDetailPanel
    :property-id="workingProperty.id"
    :reservation-id="selectedId"
    :currency="currency"
    @close="selectedId = null"
    @changed="loadReservations"
  />
</template>
