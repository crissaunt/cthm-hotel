<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import CheckInSidebar from '@/components/CheckInSidebar.vue'
import CheckOutDialog from '@/components/CheckOutDialog.vue'
import type { ReservationDetail } from '@/lib/reservation-detail'

interface Stay {
  id: number
  ref: string
  guest: string
  adults: number
  room: string
  // Null until a room is assigned; room_type is always the booked type.
  room_number: string | null
  room_type: string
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

// The table always shows seven rows. Rows with no guest are left blank.
const PAGE_SIZE = 7
const page = ref(1)
const pageCount = computed(() => Math.max(1, Math.ceil(rows.value.length / PAGE_SIZE)))
const pageRows = computed(() => rows.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE))
const blankRowCount = computed(() => (lists.value ? PAGE_SIZE - pageRows.value.length : 0))
const firstShown = computed(() => (page.value - 1) * PAGE_SIZE + 1)
const lastShown = computed(() => Math.min(page.value * PAGE_SIZE, rows.value.length))

function goToPage(target: number) {
  page.value = Math.min(Math.max(1, target), pageCount.value)
}

// Each tab starts on its first page. A list that shrinks keeps the page in range.
watch(tab, () => {
  page.value = 1
})
watch(pageCount, (count) => {
  if (page.value > count) page.value = count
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

function stayDates(stay: Stay): string {
  const short = { month: 'short' as const, day: 'numeric' as const }
  return `${formatDate(stay.arrival, short)} to ${formatDate(stay.departure, short)}`
}

function stayNights(stay: Stay): string {
  const nights = nightsBetween(stay.arrival, stay.departure)
  return `${nights} ${nights === 1 ? 'night' : 'nights'}`
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
}

/** What the guest still owes: above zero is to pay, below zero is money held in credit. */
function balanceOf(stay: Stay): number {
  return stay.balance ?? stay.total - stay.advance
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
  page.value = 1
  load()
}

watch(until, () => {
  page.value = 1
  load()
})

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
  <!-- Errors that come with the lists show here. A failed first load shows in the table instead. -->
  <Alert :message="lists ? error : ''" />
  <p role="status" class="sr-only">{{ loading ? 'Loading guests' : '' }}</p>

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
      <span class="flex min-w-40 justify-center px-2 font-semibold text-brand">
        <Spinner v-if="!date && !error" size="sm" />
        <template v-else>{{ dateLabel }}</template>
      </span>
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

  <!--
    The register: three index tabs sit on top of one ruled sheet. The active tab
    opens into the sheet, so the list and the tab that chose it read as one piece.
  -->
  <div class="mt-6 flex flex-wrap items-end gap-1" role="group" aria-label="Guest lists">
    <button
      v-for="item in tabs"
      :key="item.key"
      type="button"
      class="relative -mb-px flex min-w-40 items-center justify-between gap-6 rounded-t-sm border-x px-4 text-left text-sm transition"
      :class="
        item.key === tab
          ? 'z-10 h-12 border-x-brand border-t-2 border-t-brand border-b border-b-brand bg-brand font-semibold text-white'
          : 'h-11 border-x-gray-200 border-t border-t-gray-200 border-b border-b-gray-200 bg-gray-50 text-ink/70 hover:bg-white hover:text-brand'
      "
      :aria-pressed="item.key === tab"
      @click="tab = item.key"
    >
      <span class="flex items-center gap-2.5">
        <Icon :name="item.icon" />
        {{ item.label }}
      </span>
      <Spinner v-if="!lists && !error" size="sm" />
      <span v-else class="text-base font-semibold tabular-nums">{{ item.count }}</span>
    </button>
  </div>

  <!--
    The log sheet: a plum header bar, faintly striped rows so the eye can follow a
    line across, and the room number shown as a key tag.
  -->
  <section
    class="overflow-hidden rounded-b-sm rounded-tr-sm border-x border-b border-x-gray-500 border-b-gray-200 bg-white transition-opacity"
    :class="{ 'opacity-60': loading && !!lists }"
    :aria-busy="loading"
  >
    <div class="overflow-x-auto">
      <table
        class="w-full min-w-[52rem] table-fixed text-left text-sm [&_td+td]:border-l [&_td+td]:border-gray-500 [&_th+th]:border-l [&_th+th]:border-white/25"
      >
        <thead class="bg-brand text-xs text-white">
          <tr class="h-11">
            <th scope="col" class="w-12 px-2 text-center font-semibold">No.</th>
            <th scope="col" class="w-32 px-4 font-semibold">Room</th>
            <th scope="col" class="px-4 font-semibold">Guest</th>
            <th scope="col" class="px-4 font-semibold">Stay</th>
            <th scope="col" class="w-32 px-4 font-semibold">Source</th>
            <th scope="col" class="w-40 px-4 text-right font-semibold">Balance</th>
            <th scope="col" class="w-40 px-4 text-center font-semibold">Action</th>
          </tr>
        </thead>
        <tbody class="[&>tr:nth-child(even)]:bg-brand-soft/40">
          <tr
            v-for="(stay, i) in pageRows"
            :key="stay.id"
            class="h-14 border-b border-gray-200 last:border-0 hover:bg-brand-soft"
          >
            <td class="px-2 text-center tabular-nums" :class="overdueNote(stay) ? 'font-semibold text-rose-700' : 'text-muted'">
              {{ firstShown + i }}
            </td>
            <td class="px-4">
              <span
                v-if="stay.room_number"
                class="inline-flex h-7 items-center gap-2 rounded-xs border border-brand/40 bg-white px-2.5 font-semibold tabular-nums text-brand"
              >
                <Icon name="key" class="text-xs" />
                {{ stay.room_number }}
              </span>
              <span v-else class="text-xs font-semibold text-amber-700">No room yet</span>
              <p class="mt-0.5 truncate text-xs text-muted">{{ stay.room_type }}</p>
            </td>
            <td class="px-4">
              <RouterLink
                :to="{ name: 'front-desk-registration', params: { id: stay.id } }"
                class="block truncate font-semibold text-ink underline decoration-brand/30 underline-offset-4 hover:text-brand hover:decoration-brand"
                :title="`Open the registration card for ${stay.guest}`"
              >
                {{ stay.guest }}
              </RouterLink>
              <p class="text-xs text-muted">{{ stay.ref }}</p>
            </td>
            <td class="px-4">
              <p class="text-ink">{{ stayDates(stay) }}</p>
              <p v-if="overdueNote(stay)" class="text-xs font-semibold text-rose-700">{{ overdueNote(stay) }}</p>
              <p v-else class="text-xs text-muted">{{ stayNights(stay) }}</p>
            </td>
            <td class="px-4 text-ink/80">{{ stay.source }}</td>
            <td class="px-4 text-right tabular-nums">
              <template v-if="balanceOf(stay) > 0">
                <p class="font-semibold text-amber-700">{{ money(balanceOf(stay)) }}</p>
                <p class="text-xs text-muted">to pay</p>
              </template>
              <template v-else-if="balanceOf(stay) < 0">
                <p class="font-semibold text-emerald-700">{{ money(-balanceOf(stay)) }}</p>
                <p class="text-xs text-muted">in credit</p>
              </template>
              <p v-else class="text-muted">Paid</p>
            </td>
            <td class="px-4 text-center">
              <template v-if="tab === 'arrivals'">
                <button
                  type="button"
                  :disabled="checkingInId === stay.id"
                  class="inline-flex h-8 w-full items-center justify-center gap-2 rounded-xs bg-brand px-3 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-60"
                  @click="checkIn(stay)"
                >
                  <Icon name="right-to-bracket" />
                  {{ checkingInId === stay.id ? 'Opening…' : 'Check in' }}
                </button>
                <p v-if="checkInError?.id === stay.id" class="mt-1 text-xs text-rose-700">{{ checkInError.message }}</p>
              </template>
              <template v-else-if="stay.status === 'Checked In'">
                <button
                  type="button"
                  :disabled="checkingInId === stay.id"
                  class="inline-flex h-8 w-full items-center justify-center gap-2 rounded-xs border border-brand bg-white px-3 text-sm font-semibold text-brand hover:bg-brand hover:text-white disabled:cursor-not-allowed disabled:opacity-60"
                  @click="checkOut(stay)"
                >
                  <Icon name="right-from-bracket" />
                  {{ checkingInId === stay.id ? 'Opening…' : 'Check out' }}
                </button>
                <p v-if="checkOutError?.id === stay.id" class="mt-1 text-xs text-rose-700">{{ checkOutError.message }}</p>
              </template>
              <span v-else class="text-xs text-muted">{{ stay.status }}</span>
            </td>
          </tr>
          <tr v-if="!lists && !error">
            <td colspan="7" class="h-[392px]">
              <div class="flex justify-center">
                <Spinner />
              </div>
            </td>
          </tr>
          <tr v-else-if="!lists">
            <td colspan="7" class="h-[392px] px-6 text-center text-rose-800">{{ error }}</td>
          </tr>
          <tr v-for="n in blankRowCount" :key="`blank-${n}`" class="h-14 border-b border-gray-200 last:border-0">
            <td class="px-2 text-center tabular-nums text-muted/70">
              {{ (page - 1) * PAGE_SIZE + pageRows.length + n }}
            </td>
            <td v-for="c in 6" :key="c"></td>
          </tr>
        </tbody>
      </table>
    </div>

    <nav
      v-if="lists"
      aria-label="Guest list pages"
      class="flex items-center border-t border-gray-500 bg-white px-4 py-3 text-sm"
    >
      <div class="inline-flex h-8 items-stretch overflow-hidden rounded-xs border border-gray-300">
        <button
          type="button"
          class="inline-flex items-center gap-2 px-3 text-ink hover:bg-brand-soft hover:text-brand disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-transparent"
          :disabled="page <= 1"
          @click="goToPage(page - 1)"
        >
          <Icon name="chevron-left" />
          Previous
        </button>
        <span class="flex items-center border-x border-gray-300 bg-gray-50 px-4 tabular-nums text-ink">
          Page {{ page }} of {{ pageCount }}
        </span>
        <button
          type="button"
          class="inline-flex items-center gap-2 px-3 text-ink hover:bg-brand-soft hover:text-brand disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-transparent"
          :disabled="page >= pageCount"
          @click="goToPage(page + 1)"
        >
          Next
          <Icon name="chevron-right" />
        </button>
      </div>
    </nav>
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
