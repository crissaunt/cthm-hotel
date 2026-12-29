<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { api, errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { can } from '@/lib/session'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import TablePager from '@/components/TablePager.vue'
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
  /** Nothing charged or paid yet, so a balance of zero does not mean paid. */
  bill_empty: boolean
  /** What the guest still has to pay for the whole stay. Set before arrival, when no room night is on the bill yet. */
  to_pay?: number | null
}

interface InHouseLists {
  date: string
  until: string | null
  business_date?: string
  currency: string
  arrivals: Stay[]
  in_house: Stay[]
  departures: Stay[]
}

type Tab = 'arrivals' | 'inhouse' | 'departures'

const error = ref('')
const loading = ref(false)
const lists = ref<InHouseLists | null>(null)
// Another page can open one of the lists, for example ?tab=departures.
const openOn = useRoute().query.tab
const tab = ref<Tab>(openOn === 'inhouse' || openOn === 'departures' ? openOn : 'arrivals')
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

const PAGE_SIZE = 8
const page = ref(1)
const pageCount = computed(() => Math.max(1, Math.ceil(rows.value.length / PAGE_SIZE)))
const pageRows = computed(() => rows.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE))

const emptyText = computed(() => {
  if (tab.value === 'arrivals') return 'No arrivals due'
  if (tab.value === 'inhouse') return 'No guests in house'
  return 'No departures due'
})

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
  return stay.to_pay ?? stay.balance ?? stay.total - stay.advance
}

// Check-in opens when the hotel's business date reaches the arrival.
function arrivesLater(stay: Stay): boolean {
  const today = lists.value?.business_date
  return today !== undefined && stay.arrival > today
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

const router = useRouter()
const canCharge = computed(() => can('folio.post'))
const openingBillId = ref<number | null>(null)
const chargeError = ref<{ id: number; message: string } | null>(null)

// Opens the guest's bill on its charge form. Loading the bills also opens one for a stay that has none yet.
async function addCharge(stay: Stay) {
  if (workingProperty.id === null) return
  openingBillId.value = stay.id
  chargeError.value = null
  try {
    const res = await api.get<{ data: { id: number; reservation_id: number | null; status: string }[] }>(`/properties/${workingProperty.id}/folios`)
    const bill = res.data.data.find((folio) => folio.reservation_id === stay.id && folio.status === 'Open')
    if (!bill) {
      chargeError.value = { id: stay.id, message: 'This guest has no open bill.' }
      return
    }
    await router.push({ path: '/front-desk/billing', query: { folio: String(bill.id), action: 'charge' } })
  } catch (e) {
    chargeError.value = { id: stay.id, message: errorMessage(e) }
  } finally {
    openingBillId.value = null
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
    await readPage<{ data: InHouseLists }>(`/properties/${workingProperty.id}/in-house`, (body) => {
      if (id !== requestId) return
      lists.value = body.data
      date.value = body.data.date
      loading.value = false
    }, params)
  } catch (e) {
    if (id !== requestId) return
    error.value = errorMessage(e)
    // The rows on screen are still the last ones that loaded, so the date goes back to theirs.
    if (lists.value) date.value = lists.value.date
  } finally {
    if (id === requestId) loading.value = false
  }
}

function shift(days: number) {
  date.value = addDays(date.value || todayIso(), days)
  page.value = 1
  // The server refuses a range that ends before it starts. Clearing Until reloads the lists by itself.
  if (until.value && until.value < date.value) until.value = ''
  else load()
}

watch(until, () => {
  page.value = 1
  load()
})

watch(
  () => workingProperty.id,
  () => {
    date.value = ''
    lists.value = null
    load()
  },
)

onMounted(load)
</script>

<template>
  <!-- Fills the screen below the header (4rem) and the page padding (2rem). The table takes the space that is left. -->
  <div class="flex flex-col md:h-[calc(100dvh-6rem)]">
    <!-- Errors that come with the lists show here. A failed first load shows in the table instead. -->
    <Alert class="rounded-lg!" :message="lists ? error : ''" />
    <p role="status" class="sr-only">{{ loading ? 'Loading guests' : '' }}</p>

    <section class="flex shrink-0 flex-wrap items-start justify-between gap-6">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Guests in Hotel</h1>
          <PageTutorialButton lesson="fd-in-house" />
        </div>
        <p class="mt-1 text-sm text-muted">Arrivals, guests in house and departures, in one list.</p>
      </div>

      <div data-tour="fd.inhouse.dates" class="flex flex-wrap items-center overflow-hidden rounded-xl bg-white ring-1 ring-brand-line">
        <button data-tour="fd.inhouse.prev"
          type="button"
          class="p-3 text-ink/70 transition hover:bg-gray-100 hover:text-brand"
          aria-label="Previous day"
          @click="shift(-1)"
        >
          <Icon name="chevron-left" />
        </button>
        <span data-tour="fd.inhouse.date" class="flex min-w-40 justify-center px-2 font-semibold text-brand">
          <Spinner v-if="!date && !error" size="sm" />
          <template v-else>{{ dateLabel }}</template>
        </span>
        <button data-tour="fd.inhouse.next"
          type="button"
          class="p-3 text-ink/70 transition hover:bg-gray-100 hover:text-brand"
          aria-label="Next day"
          @click="shift(1)"
        >
          <Icon name="chevron-right" />
        </button>

        <span class="mx-1 h-6 w-px bg-brand-line" aria-hidden="true" />

        <label data-tour="fd.inhouse.until" class="flex items-center gap-2 px-3 text-sm text-muted">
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
      The key rack: the room number is a solid key tag that leads each row, and
      everything else on the sheet stays quiet. A dashed tag means no room yet.
    -->
    <section class="mt-4 flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-brand-line bg-white" :aria-busy="loading">
      <div data-tour="fd.inhouse.tabs" class="flex shrink-0 overflow-x-auto border-b border-brand-line px-2" role="group" aria-label="Guest lists">
        <button :data-tour="`fd.inhouse.tab.${item.key}`"
          v-for="item in tabs"
          :key="item.key"
          type="button"
          class="flex h-10 shrink-0 items-center gap-2.5 border-b-2 px-4 text-sm transition-colors focus-visible:-outline-offset-2"
          :class="
            item.key === tab
              ? 'border-brand font-semibold text-brand'
              : 'border-transparent text-muted hover:border-brand/30 hover:text-brand'
          "
          :aria-pressed="item.key === tab"
          @click="tab = item.key"
        >
          <Icon :name="item.icon" />
          {{ item.label }}
          <Spinner v-if="!lists && !error" size="sm" />
          <span
            v-else
            class="min-w-6 rounded-md px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums"
            :class="item.key === tab ? 'bg-brand-soft text-brand' : 'bg-gray-100 text-muted'"
          >
            {{ lists ? item.count : '–' }}
          </span>
        </button>
      </div>

      <div class="fit-table overflow-x-auto transition-opacity" style="--fit-rows: 8; --fit-min: 3.375rem" :class="{ 'opacity-60': loading && !!lists }">
        <table data-tour="fd.inhouse.table" class="w-full min-w-[68rem] table-fixed text-left text-sm">
          <thead class="sticky top-0 z-10 bg-white text-xs text-muted">
            <tr class="h-8 border-b border-brand-line">
              <th scope="col" class="w-44 pl-6 pr-4 font-semibold">Room</th>
              <th scope="col" class="px-4 font-semibold">Guest</th>
              <th scope="col" class="px-4 font-semibold">Stay</th>
              <th scope="col" class="w-32 px-4 font-semibold">Source</th>
              <th scope="col" class="w-36 px-4 text-right font-semibold">Balance</th>
              <th scope="col" class="w-76 pl-4 pr-6 text-right font-semibold">Action</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="stay in pageRows"
              :key="stay.id"
              class="fit-row border-b border-brand-line transition-colors"
              :class="overdueNote(stay) ? 'bg-rose-50 hover:bg-rose-100/70' : 'hover:bg-gray-100'"
            >
              <td class="py-1 pl-6 pr-4">
                <span
                  v-if="stay.room_number"
                  class="inline-flex h-7 min-w-18 items-center gap-2.5 rounded-l-xl rounded-r-md bg-brand pl-2.5 pr-3 font-semibold tabular-nums text-white"
                >
                  <!-- The hole the key ring goes through. -->
                  <span class="size-2 shrink-0 rounded-full bg-white" aria-hidden="true" />
                  {{ stay.room_number }}
                </span>
                <span
                  v-else
                  class="inline-flex h-7 items-center gap-2.5 whitespace-nowrap rounded-l-xl rounded-r-md border border-dashed border-amber-700 pl-2.5 pr-3 text-xs font-semibold text-amber-800"
                >
                  <span class="size-2 shrink-0 rounded-full border border-amber-700" aria-hidden="true" />
                  No room yet
                </span>
                <p class="mt-0.5 truncate text-xs text-muted">{{ stay.room_type }}</p>
              </td>
              <td class="px-4 py-1">
                <RouterLink data-tour="fd.inhouse.guest-link"
                  :to="{ name: 'front-desk-registration', params: { id: stay.id } }"
                  class="block truncate font-semibold text-ink underline-offset-4 hover:text-brand hover:underline focus-visible:-outline-offset-2"
                  :title="`Open the registration card for ${stay.guest}`"
                >
                  {{ stay.guest }}
                </RouterLink>
                <p class="truncate text-xs text-muted">{{ stay.ref }}</p>
              </td>
              <td class="px-4 py-1">
                <p class="text-ink">{{ stayDates(stay) }}</p>
                <p v-if="overdueNote(stay)" class="text-xs font-semibold text-rose-700">{{ overdueNote(stay) }}</p>
                <p v-else class="text-xs text-muted">{{ stayNights(stay) }}</p>
              </td>
              <td class="truncate px-4 py-1 text-muted">{{ stay.source }}</td>
              <td class="px-4 py-1 text-right tabular-nums">
                <template v-if="balanceOf(stay) > 0">
                  <p class="font-semibold text-amber-800">{{ money(balanceOf(stay)) }}</p>
                  <p class="text-xs text-muted">to pay</p>
                </template>
                <template v-else-if="balanceOf(stay) < 0">
                  <p class="font-semibold text-emerald-700">{{ money(-balanceOf(stay)) }}</p>
                  <p class="text-xs text-muted">in credit</p>
                </template>
                <p v-else class="text-muted">{{ !stay.bill_empty ? 'Paid' : stay.to_pay === 0 && stay.total > 0 ? 'Company or agent pays' : 'No charges yet' }}</p>
              </td>
              <td class="py-1 pl-4 pr-6 text-right">
                <template v-if="tab === 'arrivals'">
                  <button data-tour="fd.inhouse.checkin"
                    type="button"
                    :disabled="checkingInId === stay.id || arrivesLater(stay)"
                    :title="arrivesLater(stay) ? 'Check-in opens on the arrival date' : undefined"
                    class="inline-flex h-9 w-32 items-center justify-center gap-2 rounded-lg border border-brand/30 bg-white text-sm font-semibold text-brand transition-colors hover:border-brand hover:bg-brand hover:text-white disabled:cursor-not-allowed disabled:opacity-60"
                    @click="checkIn(stay)"
                  >
                    <Icon name="right-to-bracket" />
                    {{ checkingInId === stay.id ? 'Opening…' : 'Check in' }}
                  </button>
                  <p v-if="checkInError?.id === stay.id" class="mt-1 text-xs text-rose-700">{{ checkInError.message }}</p>
                </template>
                <template v-else-if="stay.status === 'Checked In'">
                  <button data-tour="fd.inhouse.charge"
                    v-if="canCharge"
                    type="button"
                    :disabled="openingBillId !== null"
                    :aria-label="`Add a charge for ${stay.guest}`"
                    class="mr-2 inline-flex h-9 w-32 items-center justify-center gap-2 rounded-lg border border-brand/30 bg-white text-sm font-semibold text-brand transition-colors hover:border-brand hover:bg-brand hover:text-white disabled:cursor-not-allowed disabled:opacity-60"
                    @click="addCharge(stay)"
                  >
                    <Icon name="plus" />
                    {{ openingBillId === stay.id ? 'Opening…' : 'Add charge' }}
                  </button>
                  <button data-tour="fd.inhouse.checkout"
                    type="button"
                    :disabled="checkingInId === stay.id"
                    class="inline-flex h-9 w-32 items-center justify-center gap-2 rounded-lg border border-brand/30 bg-white text-sm font-semibold text-brand transition-colors hover:border-brand hover:bg-brand hover:text-white disabled:cursor-not-allowed disabled:opacity-60"
                    @click="checkOut(stay)"
                  >
                    <Icon name="right-from-bracket" />
                    {{ checkingInId === stay.id ? 'Opening…' : 'Check out' }}
                  </button>
                  <p v-if="chargeError?.id === stay.id" class="mt-1 text-xs text-rose-700">{{ chargeError.message }}</p>
                  <p v-if="checkOutError?.id === stay.id" class="mt-1 text-xs text-rose-700">{{ checkOutError.message }}</p>
                </template>
                <span v-else class="text-xs text-muted">{{ stay.status }}</span>
              </td>
            </tr>
            <tr v-if="!lists && !error">
              <td colspan="6" class="fit-empty">
                <div class="flex justify-center">
                  <Spinner />
                </div>
              </td>
            </tr>
            <tr v-else-if="!lists">
              <td colspan="6" class="fit-empty px-6 text-center text-rose-800">{{ error }}</td>
            </tr>
            <tr v-else-if="!rows.length">
              <td colspan="6" class="fit-empty px-6 text-center">
                <p class="font-semibold text-ink">{{ emptyText }}</p>
                <p class="mt-1 text-muted">Use the date at the top of the page to look at another day.</p>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <TablePager data-tour="fd.inhouse.pager"
        v-if="lists && rows.length"
        v-model:page="page"
        class="mt-auto shrink-0 px-6 py-1.5"
        label="Guest list pages"
        :page-size="PAGE_SIZE"
        :total="rows.length"
      />
    </section>
  </div>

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
