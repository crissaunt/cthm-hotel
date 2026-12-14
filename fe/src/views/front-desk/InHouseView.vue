<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import CheckInSidebar from '@/components/CheckInSidebar.vue'
import CheckOutDialog from '@/components/CheckOutDialog.vue'
import type { ReservationDetail } from '@/lib/reservation-detail'

interface Stay {
  id: number
  ref: string
  guest: string
  adults: number
  room: string
  arrival: string
  departure: string
  status: string
  type: string
  source: string
  total: number
  advance: number
  /** The folio balance; null when the stay has no folio yet. */
  balance: number | null
}

interface InHouseLists {
  date: string
  until: string | null
  currency: string
  arrivals: Stay[]
  in_house: Stay[]
  departures: Stay[]
}

type Tab = 'arrivals' | 'inhouse' | 'departures'

const error = ref('')
const loading = ref(false)
const lists = ref<InHouseLists | null>(null)
const tab = ref<Tab>('arrivals')
// Empty until the first response, which fills in the property's business date.
const date = ref('')
const until = ref('')

const currency = computed(() => lists.value?.currency ?? 'PHP')

const rows = computed<Stay[]>(() => {
  if (!lists.value) return []
  if (tab.value === 'arrivals') return lists.value.arrivals
  if (tab.value === 'inhouse') return lists.value.in_house
  return lists.value.departures
})

const tabs = computed<{ key: Tab; label: string; icon: IconName; count: number }[]>(() => [
  { key: 'arrivals', label: 'Arrivals', icon: 'right-to-bracket', count: lists.value?.arrivals.length ?? 0 },
  { key: 'inhouse', label: 'In house', icon: 'users', count: lists.value?.in_house.length ?? 0 },
  { key: 'departures', label: 'Departures', icon: 'right-from-bracket', count: lists.value?.departures.length ?? 0 },
])

const emptyText = computed(() => {
  if (loading.value || !lists.value) return 'Loading guests…'
  if (tab.value === 'arrivals') return 'No arrivals for this date.'
  if (tab.value === 'inhouse') return 'No guests in house on this date.'
  return 'No departures for this date.'
})

function todayIso(): string {
  const now = new Date()
  return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-')
}

function addDays(value: string, days: number): string {
  const next = new Date(`${value}T00:00:00`)
  next.setDate(next.getDate() + days)
  return [next.getFullYear(), String(next.getMonth() + 1).padStart(2, '0'), String(next.getDate()).padStart(2, '0')].join('-')
}

function formatDate(value: string, options: Intl.DateTimeFormatOptions): string {
  return new Date(`${value}T00:00:00`).toLocaleDateString('en-US', options)
}

/** Overdue arrivals and departures are carried into the business date: say so on the row. */
function overdueNote(stay: Stay): string {
  if (!date.value) return ''
  if (tab.value === 'arrivals' && stay.arrival < date.value) return `Overdue: was due in ${formatDate(stay.arrival, { month: 'short', day: 'numeric' })}`
  if (tab.value === 'departures' && stay.status === 'Checked In' && stay.departure < date.value) return `Overdue: was due out ${formatDate(stay.departure, { month: 'short', day: 'numeric' })}`
  return ''
}

function nightsBetween(arrival: string, departure: string): number {
  const ms = new Date(`${departure}T00:00:00`).getTime() - new Date(`${arrival}T00:00:00`).getTime()
  return Math.round(ms / 86_400_000)
}

const dateLabel = computed(() =>
  date.value ? formatDate(date.value, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }) : '',
)

function stayLabel(stay: Stay): string {
  const short = { month: 'short' as const, day: 'numeric' as const }
  const nights = nightsBetween(stay.arrival, stay.departure)
  return `${formatDate(stay.arrival, short)} - ${formatDate(stay.departure, short)} · ${nights} ${nights === 1 ? 'night' : 'nights'}`
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
}

function initials(name: string): string {
  return name
    .split(' ')
    .map((part) => part.charAt(0))
    .slice(0, 2)
    .join('')
    .toUpperCase()
}

const checkingInId = ref<number | null>(null)
const checkInError = ref<{ id: number; message: string } | null>(null)
const checkInDetail = ref<ReservationDetail | null>(null)

// Loads the stay and opens the check-in sidebar. A failure to load shows under the row.
async function checkIn(stay: Stay) {
  if (workingProperty.id === null) return
  checkingInId.value = stay.id
  checkInError.value = null
  try {
    const res = await api.get<{ data: ReservationDetail }>(`/properties/${workingProperty.id}/reservations/${stay.id}`)
    checkInDetail.value = res.data.data
  } catch (e) {
    checkInError.value = { id: stay.id, message: errorMessage(e) }
  } finally {
    checkingInId.value = null
  }
}

const checkOutDetail = ref<ReservationDetail | null>(null)
const checkOutError = ref<{ id: number; message: string } | null>(null)

// Loads the stay and opens the check-out dialog. A failure to load shows under the row.
async function checkOut(stay: Stay) {
  if (workingProperty.id === null) return
  checkingInId.value = stay.id
  checkOutError.value = null
  try {
    const res = await api.get<{ data: ReservationDetail }>(`/properties/${workingProperty.id}/reservations/${stay.id}`)
    checkOutDetail.value = res.data.data
  } catch (e) {
    checkOutError.value = { id: stay.id, message: errorMessage(e) }
  } finally {
    checkingInId.value = null
  }
}

// The dialog stays open on its done step; the lists reload behind it.
async function onCheckedOut() {
  await load()
}

// The sidebar has checked the guest in, so close it and reload the lists.
async function onCheckedIn() {
  checkInDetail.value = null
  await load()
}

let requestId = 0

// Each call gets an id, so an older response that arrives late cannot overwrite a newer one.
async function load() {
  if (workingProperty.id === null) return
  const id = ++requestId
  loading.value = true
  error.value = ''

  const params: Record<string, string> = {}
  if (date.value) params.date = date.value
  if (until.value) params.until = until.value

  try {
    const res = await api.get<{ data: InHouseLists }>(`/properties/${workingProperty.id}/in-house`, { params })
    if (id !== requestId) return
    lists.value = res.data.data
    date.value = res.data.data.date
  } catch (e) {
    if (id !== requestId) return
    error.value = errorMessage(e)
  } finally {
    if (id === requestId) loading.value = false
  }
}

function shift(days: number) {
  date.value = addDays(date.value || todayIso(), days)
  load()
}

watch(until, load)

watch(
  () => workingProperty.id,
  () => {
    date.value = ''
    load()
  },
)

onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <section class="flex flex-wrap items-start justify-between gap-6">
    <div>
      <h1 class="font-display text-3xl font-semibold tracking-tight text-ink">In House</h1>
      <p class="mt-1 text-sm text-muted">Arrivals, guests in house and departures, in one list.</p>
    </div>

    <div class="flex flex-wrap items-center overflow-hidden rounded-sm bg-white ring-1 ring-brand-line">
      <button
        type="button"
        class="p-3 text-ink/70 transition hover:bg-brand-soft hover:text-brand"
        aria-label="Previous day"
        @click="shift(-1)"
      >
        <Icon name="chevron-left" />
      </button>
      <span class="min-w-40 px-2 text-center font-semibold text-brand">{{ dateLabel }}</span>
      <button
        type="button"
        class="p-3 text-ink/70 transition hover:bg-brand-soft hover:text-brand"
        aria-label="Next day"
        @click="shift(1)"
      >
        <Icon name="chevron-right" />
      </button>

      <span class="mx-1 h-6 w-px bg-brand-line" aria-hidden="true" />

      <label class="flex items-center gap-2 px-3 text-sm text-muted">
        Until
        <input
          v-model="until"
          type="date"
          :min="date"
          class="bg-transparent py-2 text-sm text-ink focus:outline-none"
        />
      </label>
    </div>
  </section>

  <div class="mt-6 flex flex-wrap gap-3" role="group" aria-label="Guest lists">
    <button
      v-for="item in tabs"
      :key="item.key"
      type="button"
      class="flex min-w-35 items-center justify-between  gap-6 rounded-sm px-4 py-1 text-left ring-1 transition"
      :class="item.key === tab ? 'bg-brand-soft text-brand ring-brand' : 'bg-white text-ink/80 ring-brand-line hover:ring-brand'"
      :aria-pressed="item.key === tab"
      @click="tab = item.key"
    >
      <span class="flex items-center gap-3 text-sm font-medium">
        <Icon :name="item.icon" />
        {{ item.label }}
      </span>
      <span class="text-2xl font-semibold">{{ item.count }}</span>
    </button>
  </div>

  <section class="mt-6 overflow-x-auto rounded-sm bg-white ring-1 ring-brand-line">
    <table class="w-full min-w-[46rem] text-left text-sm">
      <thead class="text-xs uppercase tracking-wider text-muted">
        <tr class="border-b border-brand-line">
          <th scope="col" class="px-6 py-3 font-medium">Guest</th>
          <th scope="col" class="px-6 py-3 font-medium">Room</th>
          <th scope="col" class="px-6 py-3 font-medium">Stay</th>
          <th scope="col" class="px-6 py-3 font-medium">Source</th>
          <th scope="col" class="px-6 py-3 text-right font-medium">Due</th>
          <th scope="col" class="px-6 py-3 text-right font-medium">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="stay in rows" :key="stay.id" class="border-b border-brand-line last:border-0">
          <td class="px-6 py-4">
            <div class="flex items-center gap-3">
              <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-soft text-xs font-semibold text-brand">
                {{ initials(stay.guest) }}
              </span>
              <div>
                <p class="font-medium text-ink">{{ stay.guest }}</p>
                <p class="text-xs text-muted">{{ stay.adults }} {{ stay.adults === 1 ? 'adult' : 'adults' }}</p>
              </div>
            </div>
          </td>
          <td class="px-6 py-4 text-ink">{{ stay.room }}</td>
          <td class="px-6 py-4 text-ink/80">
            {{ stayLabel(stay) }}
            <p v-if="overdueNote(stay)" class="mt-1 text-xs font-medium text-rose-700">{{ overdueNote(stay) }}</p>
          </td>
          <td class="px-6 py-4">
            <span class="rounded-xs bg-white px-2 py-1 text-xs text-ink/80 ring-1 ring-brand-line">{{ stay.source }}</span>
          </td>
          <td class="px-6 py-4 text-right font-medium text-amber-700">{{ money(stay.balance ?? stay.total - stay.advance) }}</td>
          <td class="px-6 py-4 text-right">
            <template v-if="tab === 'arrivals'">
              <button
                type="button"
                :disabled="checkingInId === stay.id"
                class="rounded-xs bg-brand px-4 py-2 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                @click="checkIn(stay)"
              >
                {{ checkingInId === stay.id ? 'Checking in…' : 'Check in' }}
              </button>
              <p v-if="checkInError?.id === stay.id" class="mt-2 text-xs text-rose-700">{{ checkInError.message }}</p>
            </template>
            <template v-else-if="stay.status === 'Checked In'">
              <button
                type="button"
                :disabled="checkingInId === stay.id"
                class="rounded-xs bg-brand px-4 py-2 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
                @click="checkOut(stay)"
              >
                {{ checkingInId === stay.id ? 'Opening…' : 'Check out' }}
              </button>
              <p v-if="checkOutError?.id === stay.id" class="mt-2 text-xs text-rose-700">{{ checkOutError.message }}</p>
            </template>
            <span v-else class="rounded-full bg-gray-100 px-2 py-1 text-xs text-muted ring-1 ring-brand-line">{{ stay.status }}</span>
          </td>
        </tr>
        <tr v-if="!rows.length">
          <td colspan="6" class="px-6 py-12 text-center text-sm text-muted">{{ emptyText }}</td>
        </tr>
      </tbody>
    </table>
  </section>

  <CheckInSidebar
    v-if="checkInDetail && workingProperty.id !== null"
    :property-id="workingProperty.id"
    :detail="checkInDetail"
    :currency="currency"
    @close="checkInDetail = null"
    @checked-in="onCheckedIn"
  />

  <CheckOutDialog
    v-if="checkOutDetail && workingProperty.id !== null"
    :property-id="workingProperty.id"
    :detail="checkOutDetail"
    :currency="currency"
    @close="checkOutDetail = null"
    @checked-out="onCheckedOut"
  />
</template>
