<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { errorMessage } from '@/lib/api'
import { readPages } from '@/lib/page-data'
import { openNewBooking } from '@/lib/booking-form'
import { workingProperty } from '@/lib/properties'
import { isUnconfirmed } from '@/lib/reservation-detail'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import TablePager from '@/components/TablePager.vue'
import ReservationDetailPanel from '@/components/ReservationDetailPanel.vue'

interface Reservation {
  id: number
  ref: string
  guest: string
  room: string
  room_number: string | null
  arrival: string
  departure: string
  /** The day the guest really left, once checked out. */
  left_on?: string | null
  status: string
  total: number
  advance: number
}

interface Guest {
  key: string
  name: string
  code: string
  phone: string | null
  email: string | null
  vip: boolean
  vip_level: string | null
  reservations: Reservation[]
}

// What a booking says about the guest. Each one is drawn as a small key tag.
type Kind = 'stayed' | 'inhouse' | 'upcoming' | 'enquiry' | 'lost'

const keyStyles: Record<Kind, string> = {
  stayed: 'border-brand bg-brand',
  inhouse: 'border-emerald-700 bg-emerald-700',
  upcoming: 'border-brand bg-white',
  enquiry: 'border-gray-300 bg-gray-100',
  lost: 'border-dashed border-gray-500 bg-white',
}

const keyLegend: { kind: Kind; label: string }[] = [
  { kind: 'stayed', label: 'Stayed' },
  { kind: 'inhouse', label: 'In the hotel' },
  { kind: 'upcoming', label: 'Upcoming' },
  { kind: 'lost', label: 'Cancelled or no-show' },
  { kind: 'enquiry', label: 'Waitlist or quote' },
]

function kindOf(reservation: Reservation): Kind {
  if (reservation.status === 'Checked In') return 'inhouse'
  if (reservation.status === 'Checked Out') return 'stayed'
  if (['Cancelled', 'No Show'].includes(reservation.status)) return 'lost'
  if (reservation.status === 'Confirmed' || isUnconfirmed(reservation.status)) return 'upcoming'
  return 'enquiry'
}

function guestCameFor(reservation: Reservation): boolean {
  return ['stayed', 'inhouse'].includes(kindOf(reservation))
}

const route = useRoute()
const router = useRouter()

const guestList = ref<Guest[]>([])
const currency = ref('PHP')
const loaded = ref(false)
const loading = ref(false)
const error = ref('')
const search = ref('')

function nightsOf(reservation: Reservation): number {
  return Math.round((Date.parse(`${reservation.departure}T00:00:00Z`) - Date.parse(`${reservation.arrival}T00:00:00Z`)) / 86_400_000)
}

function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

function plural(count: number, word: string): string {
  return `${count} ${word}${count === 1 ? '' : 's'}`
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
}

// The figures count real stays only: the guest checked in. A future, cancelled or no-show booking adds nothing.
function staysOf(guest: Guest): Reservation[] {
  return guest.reservations.filter(guestCameFor)
}

function nightCount(guest: Guest): number {
  return staysOf(guest).reduce((sum, reservation) => sum + nightsOf(reservation), 0)
}

function lifetime(guest: Guest): number {
  return staysOf(guest).reduce((sum, reservation) => sum + reservation.total, 0)
}

function currentStay(guest: Guest): Reservation | null {
  return guest.reservations.find((reservation) => kindOf(reservation) === 'inhouse') ?? null
}

// The server sends bookings oldest first, so the first upcoming one is the next.
function nextStay(guest: Guest): Reservation | null {
  return guest.reservations.find((reservation) => kindOf(reservation) === 'upcoming') ?? null
}

function lastDeparture(guest: Guest): string | null {
  const departures = guest.reservations.filter((reservation) => kindOf(reservation) === 'stayed').map((reservation) => reservation.left_on ?? reservation.departure)
  return departures.sort().at(-1) ?? null
}

function lastArrival(guest: Guest): string {
  return staysOf(guest).at(-1)?.arrival ?? ''
}

// The last few bookings as keys, oldest first; the count says how many earlier ones are left out.
const KEYS_SHOWN = 8
function keysOf(guest: Guest): { shown: Reservation[]; earlier: number } {
  const shown = guest.reservations.slice(-KEYS_SHOWN)
  return { shown, earlier: guest.reservations.length - shown.length }
}

// Guest list ----------------------------------------------------------------

type Tab = 'all' | 'inhouse' | 'upcoming' | 'returning' | 'vip'
const tab = ref<Tab>('all')

const TABS: { key: Tab; label: string; match: (guest: Guest) => boolean }[] = [
  { key: 'all', label: 'All guests', match: () => true },
  { key: 'inhouse', label: 'In the hotel', match: (guest) => currentStay(guest) !== null },
  { key: 'upcoming', label: 'Upcoming', match: (guest) => nextStay(guest) !== null },
  { key: 'returning', label: 'Returning', match: (guest) => staysOf(guest).length > 1 },
  { key: 'vip', label: 'VIP', match: (guest) => guest.vip || guest.vip_level !== null },
]

type Sort = 'value' | 'recent' | 'name'
const sort = ref<Sort>('value')

const sorters: Record<Sort, (a: Guest, b: Guest) => number> = {
  value: (a, b) => lifetime(b) - lifetime(a),
  recent: (a, b) => lastArrival(b).localeCompare(lastArrival(a)),
  name: (a, b) => a.name.localeCompare(b.name),
}

/** The digits of a phone number without the leading 0 or +63, so spacing and the country code do not matter. */
function phoneDigits(value: string): string {
  return value.replace(/\D/g, '').replace(/^(63|0)(?=9)/, '')
}

const found = computed(() => {
  const term = search.value.trim().toLowerCase()
  if (!term) return guestList.value
  const digits = /^[\d\s()+-]+$/.test(term) ? phoneDigits(term) : ''
  return guestList.value.filter(
    (guest) =>
      [guest.name, guest.phone ?? '', guest.email ?? ''].some((field) => field.toLowerCase().includes(term)) ||
      (digits !== '' && phoneDigits(guest.phone ?? '').includes(digits)),
  )
})

const tabs = computed(() => TABS.map((item) => ({ ...item, count: found.value.filter(item.match).length })))

const rows = computed(() => {
  const match = TABS.find((item) => item.key === tab.value)?.match ?? (() => true)
  return found.value.filter(match).sort(sorters[sort.value])
})

const PAGE_SIZE = 10
const page = ref(1)
const pageRows = computed(() => rows.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE))
watch([search, tab, sort, () => workingProperty.id], () => {
  page.value = 1
})
// A reload that returns fewer guests must not leave the table on a page that is gone.
watch(
  () => rows.value.length,
  (count) => {
    page.value = Math.min(page.value, Math.max(1, Math.ceil(count / PAGE_SIZE)))
  },
)

const emptyText = computed(() => {
  if (search.value.trim()) return 'No guest matches this search. Try part of the name, the phone number or the email.'
  if (tab.value !== 'all') return 'No guests in this group.'
  return 'No guests yet. A guest appears here after their first booking.'
})

// One guest -----------------------------------------------------------------

const selectedKey = computed(() => (typeof route.query.guest === 'string' ? route.query.guest : null))
const selectedGuest = computed(() => guestList.value.find((guest) => guest.key === selectedKey.value) ?? null)
// The booking whose sidebar is open.
const selectedReservationId = ref<number | null>(null)

function openGuest(guest: Guest) {
  router.push({ query: { guest: guest.key } })
}

function closeGuest() {
  router.push({ query: {} })
}

// The guest's bookings in the order the desk needs them: now, next, then past stays year by year.
const bookingGroups = computed(() => {
  const bookings = selectedGuest.value?.reservations ?? []
  const of = (kind: Kind) => bookings.filter((reservation) => kindOf(reservation) === kind)
  const past = of('stayed').reverse()
  const years = [...new Set(past.map((reservation) => reservation.arrival.slice(0, 4)))]

  return [
    { title: 'In the hotel now', bookings: of('inhouse') },
    { title: 'Upcoming', bookings: of('upcoming') },
    { title: 'Waitlist and quotes', bookings: of('enquiry') },
    ...years.map((year) => ({ title: `Stayed in ${year}`, bookings: past.filter((reservation) => reservation.arrival.startsWith(year)) })),
    { title: 'Did not stay', bookings: of('lost').reverse() },
  ].filter((group) => group.bookings.length > 0)
})

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  error.value = ''

  try {
    const base = `/properties/${workingProperty.id}`
    await readPages<[{ data: Guest[] }, { data: HotelSummary }]>([{ url: `${base}/guests` }, { url: `${base}/summary` }], (guests, summary) => {
      guestList.value = guests.data
      currency.value = summary.data.property.currency
      loaded.value = true
      loading.value = false
    })
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

watch(
  () => workingProperty.id,
  () => {
    loaded.value = false
    guestList.value = []
    void load()
  },
)
onMounted(load)
</script>

<template>
  <Alert class="rounded-lg!" :message="error" />

  <!-- One guest -->
  <template v-if="selectedKey">
    <button data-tour="fd.guests.back" type="button" class="mb-3 inline-flex items-center gap-2 rounded-lg text-sm text-muted hover:text-brand" @click="closeGuest">
      <Icon name="chevron-left" /> All guests
    </button>

    <div v-if="!selectedGuest" class="rounded-xl bg-white p-14 text-center text-sm text-muted ring-1 ring-brand-line">
      <div v-if="loading" class="flex justify-center"><Spinner /></div>
      <template v-else-if="loaded">This guest was not found. They may have no bookings left at this hotel.</template>
      <template v-else>The guest could not be loaded.</template>
    </div>

    <div v-else class="grid items-start gap-4 lg:grid-cols-[20rem_minmax(0,1fr)]">
      <section data-tour="fd.guests.profile" class="min-w-0 rounded-xl bg-white ring-1 ring-brand-line" aria-labelledby="guest-name">
        <div class="p-5">
          <h1 id="guest-name" class="break-words text-2xl font-semibold tracking-tight text-ink">{{ selectedGuest.name }}</h1>
          <p v-if="selectedGuest.vip || selectedGuest.vip_level" class="mt-1 text-sm text-ink">
            <Icon name="crown" class="mr-1 text-amber-600" />
            {{ selectedGuest.vip_level ? `VIP, ${selectedGuest.vip_level}` : 'VIP' }}
          </p>

          <dl data-tour="fd.guests.contact" class="mt-4 space-y-2 text-sm">
            <div>
              <dt class="text-xs text-muted">Phone</dt>
              <dd class="text-ink">{{ selectedGuest.phone || 'Not recorded' }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Email</dt>
              <dd class="break-words text-ink">{{ selectedGuest.email || 'Not recorded' }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Guest number</dt>
              <dd class="text-ink">{{ selectedGuest.code }}</dd>
            </div>
          </dl>

          <button data-tour="fd.guests.book"
            type="button"
            class="mt-5 w-full rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
            @click="
              openNewBooking({
                guestName: selectedGuest.name,
                phone: selectedGuest.phone ?? undefined,
                email: selectedGuest.email ?? undefined,
              })
            "
          >
            Book a stay
          </button>
        </div>

        <div data-tour="fd.guests.totals" class="border-t border-brand-line p-5">
          <dl class="space-y-2 text-sm">
            <div class="flex justify-between gap-4">
              <dt class="text-muted">Stays</dt>
              <dd class="font-semibold tabular-nums text-ink">{{ staysOf(selectedGuest).length }}</dd>
            </div>
            <div class="flex justify-between gap-4">
              <dt class="text-muted">Nights</dt>
              <dd class="font-semibold tabular-nums text-ink">{{ nightCount(selectedGuest) }}</dd>
            </div>
            <div class="flex justify-between gap-4">
              <dt class="text-muted">Average per night</dt>
              <dd class="font-semibold tabular-nums text-ink">
                {{ nightCount(selectedGuest) ? money(lifetime(selectedGuest) / nightCount(selectedGuest)) : '—' }}
              </dd>
            </div>
            <div class="flex justify-between gap-4">
              <dt class="text-muted">Lifetime value</dt>
              <dd class="font-semibold tabular-nums text-ink">{{ money(lifetime(selectedGuest)) }}</dd>
            </div>
          </dl>
          <p class="mt-3 text-xs text-muted">Room price with tax, for stays where the guest checked in. Food and other extras are not included.</p>
        </div>

        <p class="border-t border-brand-line p-5 text-xs text-muted">
          Not built yet: ID documents, notes and preferences, merging duplicates, anonymizing, and exporting guest data.
        </p>
      </section>

      <section data-tour="fd.guests.bookings" class="min-w-0 rounded-xl bg-white ring-1 ring-brand-line" aria-labelledby="bookings-title">
        <header class="border-b border-brand-line px-5 py-4">
          <h2 id="bookings-title" class="text-lg font-semibold text-ink">
            Bookings <span class="ml-1 font-normal tabular-nums text-muted">{{ selectedGuest.reservations.length }}</span>
          </h2>
        </header>

        <div v-for="group in bookingGroups" :key="group.title" class="border-b border-brand-line last:border-0">
          <h3 class="px-5 pt-3 text-sm font-semibold text-ink">{{ group.title }}</h3>
          <ul class="divide-y divide-gray-100 pb-1">
            <li v-for="booking in group.bookings" :key="booking.id">
              <button data-tour="fd.guests.booking"
                type="button"
                class="flex w-full items-center gap-3 px-5 py-2 text-left hover:bg-gray-100 focus-visible:-outline-offset-2 sm:gap-5"
                @click="selectedReservationId = booking.id"
              >
                <span
                  class="inline-flex h-7 w-24 shrink-0 items-center gap-2 rounded-l-xl rounded-r-md border pl-2.5 pr-2 font-semibold tabular-nums"
                  :class="[keyStyles[kindOf(booking)], guestCameFor(booking) ? 'text-white' : 'text-ink', booking.room_number ? 'text-sm' : 'text-xs']"
                >
                  <!-- The hole the key ring goes through. -->
                  <span class="size-2 shrink-0 rounded-full" :class="guestCameFor(booking) ? 'bg-white' : 'border border-current'" aria-hidden="true" />
                  <span class="truncate">{{ booking.room_number ?? 'No room' }}</span>
                </span>
                <span class="min-w-0 flex-1">
                  <span class="block text-sm text-ink">{{ shortDate(booking.arrival) }} to {{ shortDate(booking.departure) }}</span>
                  <span class="block text-xs text-muted">{{ plural(nightsOf(booking), 'night') }}, {{ booking.ref }}</span>
                </span>
                <span class="shrink-0 text-right">
                  <span class="block text-sm font-semibold tabular-nums" :class="kindOf(booking) === 'lost' ? 'text-muted' : 'text-ink'">
                    {{ money(booking.total) }}
                  </span>
                  <span class="block text-xs" :class="isUnconfirmed(booking.status) ? 'font-semibold text-amber-800' : 'text-muted'">{{ booking.status }}</span>
                </span>
                <Icon name="chevron-right" class="hidden text-muted sm:block" />
              </button>
            </li>
          </ul>
        </div>
      </section>
    </div>
  </template>

  <!-- Guest list -->
  <!-- Exactly as tall as the screen below the header (4rem) and the page padding (2rem). -->
  <section v-else class="flex flex-col overflow-hidden rounded-xl border border-brand-line bg-white md:h-[calc(100dvh-6rem)]" :aria-busy="loading">
    <div class="flex shrink-0 flex-wrap items-center justify-between gap-x-3 gap-y-2 px-6 pb-1 pt-3">
      <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-semibold tracking-tight text-ink">Guests</h1>
        <PageTutorialButton lesson="fd-guest-history" />
      </div>
      <div class="flex w-full flex-wrap items-center gap-3 sm:w-auto">
        <div class="relative w-full sm:w-80">
          <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
          <input data-tour="fd.guests.search"
            v-model="search"
            type="search"
            placeholder="Name, phone or email"
            aria-label="Search guests"
            class="w-full rounded-lg bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
          />
        </div>
        <label class="flex items-center gap-2 text-sm text-muted">
          Sort by
          <select data-tour="fd.guests.sort" v-model="sort" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
            <option value="value">Lifetime value</option>
            <option value="recent">Latest stay</option>
            <option value="name">Name</option>
          </select>
        </label>
      </div>
    </div>

    <div data-tour="fd.guests.tabs" class="flex shrink-0 overflow-x-auto border-b border-brand-line px-2" role="group" aria-label="Guest groups">
      <button :data-tour="`fd.guests.tab.${item.key}`"
        v-for="item in tabs"
        :key="item.key"
        type="button"
        class="flex h-10 shrink-0 items-center gap-2.5 border-b-2 px-4 text-sm transition-colors focus-visible:-outline-offset-2"
        :class="item.key === tab ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted hover:border-brand/30 hover:text-brand'"
        :aria-pressed="item.key === tab"
        @click="tab = item.key"
      >
        {{ item.label }}
        <span
          v-if="loaded"
          class="min-w-6 rounded-md px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums"
          :class="item.key === tab ? 'bg-brand-soft text-brand' : 'bg-gray-100 text-muted'"
        >
          {{ item.count }}
        </span>
      </button>
    </div>

    <div class="fit-table overflow-x-auto transition-opacity" :class="{ 'opacity-60': loading && loaded }">
      <table data-tour="fd.guests.table" class="w-full min-w-[62rem] table-fixed text-left text-sm">
        <thead class="sticky top-0 z-10 bg-white text-xs text-muted">
          <tr class="h-8 border-b border-brand-line">
            <th scope="col" class="pl-6 pr-4 font-semibold">Guest</th>
            <th scope="col" class="px-4 font-semibold">Contact</th>
            <th scope="col" class="w-72 px-4 font-semibold">Bookings, oldest to newest</th>
            <th scope="col" class="w-44 px-4 font-semibold">Last here</th>
            <th scope="col" class="w-40 pl-4 pr-6 text-right font-semibold">Lifetime value</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="guest in pageRows"
            :key="guest.key"
            class="fit-row cursor-pointer border-b border-brand-line transition-colors hover:bg-gray-100"
            @click="openGuest(guest)"
          >
            <td class="py-1 pl-6 pr-4">
              <button data-tour="fd.guests.name"
                type="button"
                class="block max-w-full truncate text-left font-semibold text-ink underline-offset-4 hover:text-brand hover:underline focus-visible:-outline-offset-2"
                @click.stop="openGuest(guest)"
              >
                {{ guest.name }}
              </button>
              <p v-if="guest.vip || guest.vip_level" class="truncate text-xs text-muted">
                <Icon name="crown" class="mr-1 text-amber-600" />{{ guest.vip_level ? `VIP, ${guest.vip_level}` : 'VIP' }}
              </p>
            </td>
            <td class="px-4 py-1">
              <p class="truncate" :class="guest.phone ? 'text-ink' : 'text-muted'">{{ guest.phone || 'No phone' }}</p>
              <p v-if="guest.email" class="truncate text-xs text-muted" :title="guest.email">{{ guest.email }}</p>
            </td>
            <td class="px-4 py-1">
              <!-- One key tag for each booking, so a regular and a first-time guest look different at a glance. -->
              <div class="flex items-center gap-1" aria-hidden="true">
                <span v-if="keysOf(guest).earlier" class="mr-1 text-xs tabular-nums text-muted">+{{ keysOf(guest).earlier }}</span>
                <span
                  v-for="booking in keysOf(guest).shown"
                  :key="booking.id"
                  class="h-3 w-5 rounded-l-xl rounded-r-md border"
                  :class="keyStyles[kindOf(booking)]"
                  :title="`${booking.status}, ${shortDate(booking.arrival)} to ${shortDate(booking.departure)}`"
                />
              </div>
              <p class="mt-0.5 text-xs text-muted">
                {{ staysOf(guest).length ? `${plural(staysOf(guest).length, 'stay')}, ${plural(nightCount(guest), 'night')}` : 'Has not stayed yet' }}
              </p>
            </td>
            <td class="px-4 py-1">
              <template v-if="currentStay(guest)">
                <p class="font-semibold text-emerald-700">In the hotel</p>
                <p class="text-xs text-muted">Room {{ currentStay(guest)?.room_number ?? 'not recorded' }}</p>
              </template>
              <template v-else>
                <p :class="lastDeparture(guest) ? 'text-ink' : 'text-muted'">{{ lastDeparture(guest) ? shortDate(lastDeparture(guest)!) : 'Never' }}</p>
                <p v-if="nextStay(guest)" class="text-xs text-muted">Next: {{ shortDate(nextStay(guest)!.arrival) }}</p>
              </template>
            </td>
            <td class="py-1 pl-4 pr-6 text-right tabular-nums" :class="lifetime(guest) ? 'font-semibold text-ink' : 'text-muted'">
              {{ lifetime(guest) ? money(lifetime(guest)) : '—' }}
            </td>
          </tr>
          <tr v-if="!pageRows.length">
            <td colspan="5" class="fit-empty px-6 text-center text-muted">
              <div v-if="loading" class="flex justify-center"><Spinner /></div>
              <template v-else-if="loaded">{{ emptyText }}</template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="rows.length" class="mt-auto shrink-0 border-t border-brand-line">
      <ul data-tour="fd.guests.legend" class="flex flex-wrap gap-x-5 gap-y-1 px-6 py-2 text-xs text-muted" aria-label="What the keys mean">
        <li v-for="item in keyLegend" :key="item.kind" class="inline-flex items-center gap-2">
          <span class="h-3 w-5 rounded-l-xl rounded-r-md border" :class="keyStyles[item.kind]" aria-hidden="true" /> {{ item.label }}
        </li>
      </ul>
      <TablePager data-tour="fd.guests.pager" v-model:page="page" class="px-6 py-1.5" label="Guest pages" :page-size="PAGE_SIZE" :total="rows.length" />
    </div>
  </section>

  <ReservationDetailPanel
    :property-id="workingProperty.id"
    :reservation-id="selectedReservationId"
    :currency="currency"
    @close="selectedReservationId = null"
    @changed="load"
  />
</template>
