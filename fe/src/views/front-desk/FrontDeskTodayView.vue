<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { can, session } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import { readInventory, type InventoryGrid } from '@/lib/inventory'
import { dateTime, formatMoney, shortDate } from '@/lib/reservation-detail'
import type { HotelSummary } from '@/types'
import DashboardCard from '@/components/DashboardCard.vue'
import Icon from '@/components/Icon.vue'
import OccupancyOutlook from '@/components/OccupancyOutlook.vue'
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import Spinner from '@/components/Spinner.vue'

interface RoomRow {
  id: number
  room_number: string
  floor: string | { floor_name: string } | null
  housekeeping_status: string
  occupancy_status: string
}

// One stay as the in-house endpoint lists it.
interface Stay {
  id: number
  ref: string
  guest: string
  room: string
  // Null until a room is assigned; room_type is always the booked type.
  room_number: string | null
  room_type: string
  status: string
  arrival: string
  departure: string
  planned_check_in: string | null
  // What the guest still owes. Null when the stay has no bill.
  balance: number | null
}

interface DayLists {
  date: string
  currency: string
  arrivals: Stay[]
  in_house: Stay[]
  departures: Stay[]
}

// A guest who arrived before the room was ready.
interface QueueEntry {
  id: number
  guest: string
  room: string | null
  room_type: string
  room_state: string
  queue_status: string
  waited_minutes: number
}

// One row of the guest list: a stay that arrives, is in the hotel or leaves on the business date.
interface GuestRow {
  id: number
  guest: string
  roomNumber: string | null
  roomType: string
  arrival: string
  departure: string
  status: string
  kind: string
}

// Each part of the page loads from its own request, so a slow one does not hold up the rest.
type Source = 'summary' | 'day' | 'rooms' | 'outlook' | 'queue'
type LoadState = 'loading' | 'error' | 'ready'

const summary = ref<HotelSummary | null>(null)
const day = ref<DayLists | null>(null)
const rooms = ref<RoomRow[]>([])
const outlook = ref<InventoryGrid | null>(null)
const queue = ref<QueueEntry[]>([])
const states = ref<Record<Source, LoadState>>({ summary: 'loading', day: 'loading', rooms: 'loading', outlook: 'loading', queue: 'loading' })
const errors = ref<Record<Source, string>>({ summary: '', day: '', rooms: '', outlook: '', queue: '' })

const anyLoading = computed(() => Object.values(states.value).includes('loading'))

function stateOf(source: Source): LoadState {
  return states.value[source]
}

const housekeepingStates = ['Clean', 'Inspected', 'Ready', 'Dirty', 'Out of Order']

const barColor: Record<string, string> = {
  Clean: 'bg-green-500',
  Inspected: 'bg-teal-500',
  Ready: 'bg-sky-500',
  Dirty: 'bg-amber-500',
  'Out of Order': 'bg-red-500',
}

const statusStyle: Record<string, string> = {
  Clean: 'bg-green-50 text-green-700 ring-green-200',
  Inspected: 'bg-teal-50 text-teal-700 ring-teal-200',
  Ready: 'bg-sky-50 text-sky-700 ring-sky-200',
  Dirty: 'bg-amber-50 text-amber-700 ring-amber-200',
  'Out of Order': 'bg-red-50 text-red-700 ring-red-200',
}

const occupied = computed(() => summary.value?.occupancy.Occupied ?? 0)
const totalRooms = computed(() => summary.value?.counts.rooms ?? 0)
const occupancyPct = computed(() => (totalRooms.value ? Math.round((occupied.value / totalRooms.value) * 100) : 0))
const openTasks = computed(() => (summary.value?.housekeeping.Dirty ?? 0) + (summary.value?.housekeeping['Out of Order'] ?? 0))

const arrivals = computed(() => day.value?.arrivals ?? [])
const departures = computed(() => day.value?.departures ?? [])
// Departures that have not checked out yet.
const dueOut = computed(() => departures.value.filter((stay) => stay.status === 'Checked In'))
const inHouse = computed(() => day.value?.in_house ?? [])
// The lists show the first few. Guests still to leave come before those who have gone.
const LIST_ROWS = 5
const shownArrivals = computed(() => arrivals.value.slice(0, LIST_ROWS))
const shownDepartures = computed(() => [...dueOut.value, ...departures.value.filter((stay) => stay.status !== 'Checked In')].slice(0, LIST_ROWS))
const shownQueue = computed(() => queue.value.slice(0, LIST_ROWS))

/** Whether a date is before the day shown, so the arrival or departure is overdue. */
function isLate(date: string): boolean {
  return !!day.value?.date && date < day.value.date
}

function owes(stay: Stay): boolean {
  return stay.status === 'Checked In' && (stay.balance ?? 0) > 0.004
}

function money(amount: number | null): string {
  return formatMoney(amount ?? 0, day.value?.currency ?? 'PHP')
}

/** Opens the bookings list on this one booking. */
function bookingLink(stay: Stay) {
  return { path: '/front-desk/reservations', query: { search: stay.ref } }
}

function waited(minutes: number): string {
  return minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h ${minutes % 60} min`
}

// A room a guest can move into now: empty, and neither dirty nor out of order. The server uses the same rule at check-in.
const readyRooms = computed(() => rooms.value.filter((room) => room.occupancy_status === 'Vacant' && !['Dirty', 'Out of Order'].includes(room.housekeeping_status)).length)
const vacantNote = computed(() => (can('config.view') && states.value.rooms === 'ready' ? `${readyRooms.value} ready for a guest` : 'No guest in the room'))

// Each stat names the request it needs, so it only fills in once that request has come back.
const stats = computed<{ label: string; source: Source; value: number | string; icon: IconName; note: string; to?: string }[]>(() => [
  { label: 'Arrivals', source: 'day', value: arrivals.value.length, icon: 'right-to-bracket', note: 'Due to check in today', to: '/front-desk/in-house' },
  {
    label: 'Departures',
    source: 'day',
    value: dueOut.value.length,
    icon: 'right-from-bracket',
    note: `${departures.value.length - dueOut.value.length} of ${departures.value.length} checked out`,
    to: '/front-desk/in-house?tab=departures',
  },
  { label: 'In-house', source: 'summary', value: occupied.value, icon: 'users', note: 'Rooms occupied', to: '/front-desk/in-house?tab=inhouse' },
  { label: 'Occupancy', source: 'summary', value: `${occupancyPct.value}%`, icon: 'key', note: `${occupied.value} of ${totalRooms.value} rooms now`, to: '/front-desk/tape-chart' },
  { label: 'Vacant rooms', source: 'summary', value: summary.value?.occupancy.Vacant ?? 0, icon: 'door-open', note: vacantNote.value, to: '/front-desk/tape-chart' },
  {
    label: 'Open tasks',
    source: 'summary',
    value: openTasks.value,
    icon: 'broom',
    note: 'Dirty or out of order',
    to: can('housekeeping.view') ? '/housekeeping' : undefined,
  },
])

// What the desk should deal with, worked out from the lists on this page. Only lines with something in them show.
const attention = computed(() => {
  const plural = (count: number, one: string, many: string) => (count === 1 ? one : many)
  const lateIn = arrivals.value.filter((stay) => isLate(stay.arrival)).length
  const lateOut = dueOut.value.filter((stay) => isLate(stay.departure)).length
  const noRoom = arrivals.value.filter((stay) => !stay.room_number).length
  const unpaid = dueOut.value.filter(owes)
  const roomReady = queue.value.filter((entry) => entry.room_state === 'ready').length
  const items: { count: number; text: string; note: string; to: string; urgent: boolean }[] = [
    { count: lateOut, text: plural(lateOut, 'Overdue departure', 'Overdue departures'), note: 'Still in the room after the check-out day', to: '/front-desk/in-house?tab=departures', urgent: true },
    { count: lateIn, text: plural(lateIn, 'Overdue arrival', 'Overdue arrivals'), note: 'Expected on an earlier day', to: '/front-desk/in-house', urgent: true },
    { count: roomReady, text: plural(roomReady, 'Early guest can check in', 'Early guests can check in'), note: 'The room is ready now', to: '/front-desk/arrival-queue', urgent: false },
    { count: noRoom, text: plural(noRoom, 'Arrival without a room', 'Arrivals without a room'), note: 'Give a room before the guest comes', to: '/front-desk/tape-chart', urgent: false },
    {
      count: unpaid.length,
      text: plural(unpaid.length, 'Departure with a balance', 'Departures with a balance'),
      note: `${money(unpaid.reduce((sum, stay) => sum + (stay.balance ?? 0), 0))} to collect before check-out`,
      to: '/front-desk/billing',
      urgent: false,
    },
  ]
  return items.filter((item) => item.count > 0)
})
// The queue is one line of the list, so a queue that cannot load says so without hiding the others.
const attentionState = computed<LoadState>(() => (states.value.day === 'ready' && states.value.queue === 'loading' ? 'loading' : states.value.day))

function describeEvent(event: string): string {
  return event.replace(/[._]/g, ' ').replace(/^\w/, (c) => c.toUpperCase())
}

function eventCode(changes: Record<string, unknown> | null): string {
  return typeof changes?.code === 'string' ? changes.code : ''
}

// Arrivals first, then departures, then guests in the hotel. A stay that appears in more than one list is shown once.
const guestRows = computed<GuestRow[]>(() => {
  const seen = new Set<number>()
  const rows: GuestRow[] = []
  const add = (stay: Stay, kind: string) => {
    if (seen.has(stay.id)) return
    seen.add(stay.id)
    rows.push({
      id: stay.id,
      guest: stay.guest,
      roomNumber: stay.room_number,
      roomType: stay.room_type,
      arrival: stay.arrival,
      departure: stay.departure,
      status: stay.status,
      kind,
    })
  }
  arrivals.value.forEach((stay) => add(stay, 'Arriving'))
  departures.value.forEach((stay) => add(stay, stay.status === 'Checked In' ? 'Due out' : 'Checked out'))
  inHouse.value.forEach((stay) => add(stay, 'In house'))
  return rows
})

// The guest list, narrowed to one kind and shown a page at a time.
const guestFilters = ['All', 'Arriving', 'Leaving', 'In house'] as const
const guestFilter = ref<(typeof guestFilters)[number]>('All')
const guestPage = ref(1)
const GUEST_ROWS = 10

function rowsFor(filter: (typeof guestFilters)[number]): GuestRow[] {
  if (filter === 'All') return guestRows.value
  if (filter === 'Leaving') return guestRows.value.filter((row) => row.kind === 'Due out' || row.kind === 'Checked out')
  return guestRows.value.filter((row) => row.kind === filter)
}

const filteredGuests = computed(() => rowsFor(guestFilter.value))
const guestPages = computed(() => Math.max(1, Math.ceil(filteredGuests.value.length / GUEST_ROWS)))
// A refresh can leave fewer pages than the one open.
const currentGuestPage = computed(() => Math.min(guestPage.value, guestPages.value))
const shownGuests = computed(() => filteredGuests.value.slice((currentGuestPage.value - 1) * GUEST_ROWS, currentGuestPage.value * GUEST_ROWS))

function filterGuests(filter: (typeof guestFilters)[number]) {
  guestFilter.value = filter
  guestPage.value = 1
}

function kindStyle(row: GuestRow): string {
  if (row.kind === 'Due out' || (row.kind === 'Arriving' && isLate(row.arrival))) return 'bg-amber-50 text-amber-800 ring-amber-200'
  if (row.kind === 'Arriving') return 'bg-sky-50 text-sky-800 ring-sky-200'
  if (row.kind === 'In house') return 'bg-green-50 text-green-800 ring-green-200'
  return 'bg-gray-50 text-gray-700 ring-gray-200'
}

const greeting = computed(() => {
  // The hotel's hour, whatever the computer is set to.
  const timeZone = workingProperty.list.find((item) => item.id === workingProperty.id)?.timezone || undefined
  const hour = Number(new Date().toLocaleString('en-GB', { hour: '2-digit', timeZone }))
  return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening'
})

function formatDate(value: string, withWeekday = false): string {
  return new Date(`${value}T00:00:00`).toLocaleDateString(undefined, {
    weekday: withWeekday ? 'long' : undefined,
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  })
}

function dayMonth(iso: string): string {
  return new Date(`${iso}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })
}

function departureLabel(stay: Stay): string {
  if (stay.status !== 'Checked In') return 'Checked out'
  return isLate(stay.departure) ? `Overdue · ${dayMonth(stay.departure)}` : 'Due out'
}

function departureStyle(stay: Stay): string {
  if (stay.status !== 'Checked In') return 'bg-gray-50 text-gray-700 ring-gray-200'
  return isLate(stay.departure) ? 'bg-red-50 text-red-700 ring-red-200' : 'bg-amber-50 text-amber-800 ring-amber-200'
}

function floorName(room: RoomRow): string {
  if (room.floor && typeof room.floor === 'object') return room.floor.floor_name
  return room.floor || 'No floor'
}

// Rooms in room-number order, so the room clean table reads top to bottom.
const sortedRooms = computed(() =>
  [...rooms.value].sort((a, b) => a.room_number.localeCompare(b.room_number, undefined, { numeric: true })),
)

function barWidth(state: string): string {
  const count = summary.value?.housekeeping[state] ?? 0
  return `${totalRooms.value ? (count / totalRooms.value) * 100 : 0}%`
}

async function loadSummary() {
  if (workingProperty.id === null) return
  states.value.summary = 'loading'
  errors.value.summary = ''
  try {
    await readPage<{ data: HotelSummary }>(`/properties/${workingProperty.id}/summary`, (body) => {
      summary.value = body.data
      states.value.summary = 'ready'
    })
  } catch (e) {
    errors.value.summary = errorMessage(e)
    states.value.summary = 'error'
  }
}

async function loadDay() {
  if (workingProperty.id === null) return
  states.value.day = 'loading'
  errors.value.day = ''
  try {
    // With no date, the list is for the hotel's business date.
    await readPage<{ data: DayLists }>(`/properties/${workingProperty.id}/in-house`, (body) => {
      day.value = body.data
      states.value.day = 'ready'
    })
  } catch (e) {
    errors.value.day = errorMessage(e)
    states.value.day = 'error'
  }
}

async function loadRooms() {
  if (workingProperty.id === null) return
  // Without room access there is nothing to load; the section explains that instead.
  if (!can('config.view')) {
    states.value.rooms = 'ready'
    return
  }
  states.value.rooms = 'loading'
  errors.value.rooms = ''
  try {
    await readPage<{ data: RoomRow[] }>(`/properties/${workingProperty.id}/config/rooms`, (body) => {
      rooms.value = body.data
      states.value.rooms = 'ready'
    })
  } catch (e) {
    errors.value.rooms = errorMessage(e)
    states.value.rooms = 'error'
  }
}

async function loadOutlook() {
  if (workingProperty.id === null) return
  states.value.outlook = 'loading'
  errors.value.outlook = ''
  try {
    // With no start date the grid opens on the business date.
    await readInventory(workingProperty.id, null, 7, (grid) => {
      outlook.value = grid
      states.value.outlook = 'ready'
    })
  } catch (e) {
    errors.value.outlook = errorMessage(e)
    states.value.outlook = 'error'
  }
}

async function loadQueue() {
  if (workingProperty.id === null) return
  states.value.queue = 'loading'
  errors.value.queue = ''
  try {
    await readPage<{ data: { queue: QueueEntry[] } }>(`/properties/${workingProperty.id}/arrival-queue`, (body) => {
      queue.value = body.data.queue
      states.value.queue = 'ready'
    })
  } catch (e) {
    errors.value.queue = errorMessage(e)
    states.value.queue = 'error'
  }
}

// All start at once. Each one fills in its own part as it arrives.
function load() {
  void loadSummary()
  void loadDay()
  void loadRooms()
  void loadOutlook()
  void loadQueue()
}

onMounted(load)
</script>

<template>
  <!-- One live region for the page, so a screen reader hears that the overview is loading. -->
  <p role="status" class="sr-only">{{ anyLoading ? 'Loading the front desk overview' : '' }}</p>

  <div class="mx-auto  space-y-4 p-2">
    <header class="flex flex-wrap items-end justify-between gap-4">
      <div data-tour="fd.today.header">
        <p class="text-sm text-muted">{{ greeting }}, {{ session.user?.name?.split(' ')[0] }}</p>
        <div class="mt-0.5 flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Front Desk Overview</h1>
          <PageTutorialButton lesson="fd-today" />
        </div>
        <p class="mt-1 min-h-5 text-sm text-muted">
          <template v-if="stateOf('summary') === 'ready'">{{ summary?.property.property_name }}</template>
          <Spinner v-else-if="stateOf('summary') === 'loading'" size="sm" />
          <span v-else class="text-rose-800">{{ errors.summary }}</span>
        </p>
      </div>
      <div data-tour="fd.today.date" class="text-right">
        <p class="text-xs text-muted">Business date</p>
        <p class="mt-0.5 min-h-6 text-lg font-semibold text-ink">
          <template v-if="stateOf('summary') === 'ready' && summary">{{ formatDate(summary.business_date, true) }}</template>
          <Spinner v-else-if="stateOf('summary') === 'loading'" size="sm" class="ml-auto" />
          <span v-else>—</span>
        </p>
      </div>
    </header>

    <section data-tour="fd.today.stats" aria-label="The day in numbers" class="grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-6">
      <component
        :is="stat.to ? RouterLink : 'div'"
        v-for="stat in stats"
        :key="stat.label"
        :to="stat.to"
        :data-tour="`fd.today.stat.${stat.label.toLowerCase().replace(/ /g, '-')}`"
        class="block rounded-xl border border-brand-line bg-white p-4 transition-colors"
        :class="{ 'hover:border-brand/40 hover:bg-brand-subtle': stat.to }"
      >
        <div class="flex items-center justify-between gap-2">
          <span class="text-sm font-medium text-muted">{{ stat.label }}</span>
          <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-brand-soft text-sm text-brand"><Icon :name="stat.icon" /></span>
        </div>
        <template v-if="stateOf(stat.source) === 'ready'">
          <p class="mt-2 text-4xl font-semibold tracking-tight text-ink">{{ stat.value }}</p>
          <p class="mt-1 text-xs text-muted">{{ stat.note }}</p>
        </template>
        <div v-else-if="stateOf(stat.source) === 'loading'" class="mt-2 flex h-14 items-center"><Spinner size="sm" /></div>
        <p v-else class="mt-2 text-4xl font-semibold text-muted">—</p>
      </component>
    </section>

    <div class="grid gap-4 lg:grid-cols-3">
      <DashboardCard
        data-tour="fd.today.outlook"
        class="lg:col-span-2"
        title="Rooms booked, next 7 nights"
        note="Share of rooms that can be sold. Out-of-order rooms are left out."
        :state="stateOf('outlook')"
        :error="errors.outlook"
      >
        <template #action>
          <RouterLink to="/front-desk/calendar" class="shrink-0 text-sm font-medium text-brand hover:underline">Booking Calendar</RouterLink>
        </template>
        <OccupancyOutlook v-if="outlook" :nights="outlook.totals" :business-date="outlook.business_date" />
      </DashboardCard>

      <DashboardCard data-tour="fd.today.attention" title="Needs attention" :state="attentionState" :error="errors.day">
        <p v-if="!attention.length" class="mt-8 text-center text-sm text-muted">
          <Icon name="circle-check" class="mr-1 text-green-700" /> Nothing overdue or unsettled.
        </p>
        <ul v-else class="mt-2 divide-y divide-brand-line">
          <li v-for="item in attention" :key="item.text">
            <RouterLink :to="item.to" class="-mx-2 flex items-center gap-3 rounded-lg px-2 py-2 hover:bg-brand-subtle">
              <span
                class="flex h-8 min-w-8 shrink-0 items-center justify-center rounded-lg px-1 text-sm font-semibold"
                :class="item.urgent ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'"
              >{{ item.count }}</span>
              <span class="min-w-0 flex-1">
                <span class="block text-sm font-medium text-ink">{{ item.text }}</span>
                <span class="block text-xs text-muted">{{ item.note }}</span>
              </span>
              <Icon name="chevron-right" class="text-xs text-muted" />
            </RouterLink>
          </li>
        </ul>
        <p v-if="stateOf('queue') === 'error'" class="mt-3 text-xs text-rose-800">The early arrival queue could not be checked.</p>
      </DashboardCard>
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
      <DashboardCard data-tour="fd.today.arrivals" title="Arrivals" :state="stateOf('day')" :error="errors.day">
        <template #action>
          <RouterLink to="/front-desk/in-house" data-tour="fd.today.checkin" class="shrink-0 text-sm font-medium text-brand hover:underline">Check in</RouterLink>
        </template>
        <p v-if="!arrivals.length" class="mt-6 text-center text-sm text-muted">No arrivals left for today.</p>
        <ul v-else class="mt-2 divide-y divide-brand-line">
          <li v-for="stay in shownArrivals" :key="stay.id">
            <RouterLink :to="bookingLink(stay)" class="-mx-2 flex items-center justify-between gap-3 rounded-lg px-2 py-2 hover:bg-brand-subtle">
              <span class="min-w-0">
                <span class="block truncate text-sm font-medium text-ink">{{ stay.guest }}</span>
                <span class="block text-xs text-muted">
                  {{ stay.room_number ? `Room ${stay.room_number}` : 'No room yet' }} · {{ stay.room_type }}
                </span>
              </span>
              <span v-if="isLate(stay.arrival)" class="shrink-0 rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700 ring-1 ring-red-200">Overdue · {{ dayMonth(stay.arrival) }}</span>
              <span v-else-if="stay.planned_check_in" class="shrink-0 text-xs text-muted">{{ stay.planned_check_in }}</span>
            </RouterLink>
          </li>
        </ul>
        <RouterLink v-if="arrivals.length > LIST_ROWS" to="/front-desk/in-house" class="mt-3 inline-block text-sm font-medium text-brand hover:underline">See all {{ arrivals.length }}</RouterLink>
      </DashboardCard>

      <DashboardCard data-tour="fd.today.departures" title="Departures" :state="stateOf('day')" :error="errors.day">
        <p v-if="!departures.length" class="mt-6 text-center text-sm text-muted">No departures today.</p>
        <ul v-else class="mt-2 divide-y divide-brand-line">
          <li v-for="stay in shownDepartures" :key="stay.id">
            <!-- Not the bookings list: that holds only guests still to arrive. -->
            <RouterLink to="/front-desk/in-house?tab=departures" class="-mx-2 flex items-center justify-between gap-3 rounded-lg px-2 py-2 hover:bg-brand-subtle">
              <span class="min-w-0">
                <span class="block truncate text-sm font-medium text-ink">{{ stay.guest }}</span>
                <span class="block text-xs text-muted">
                  {{ stay.room_number ? `Room ${stay.room_number}` : stay.room_type }}<template v-if="owes(stay)"> · owes {{ money(stay.balance) }}</template>
                </span>
              </span>
              <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium ring-1" :class="departureStyle(stay)">{{ departureLabel(stay) }}</span>
            </RouterLink>
          </li>
        </ul>
        <RouterLink v-if="departures.length > LIST_ROWS" to="/front-desk/in-house?tab=departures" class="mt-3 inline-block text-sm font-medium text-brand hover:underline">See all {{ departures.length }}</RouterLink>
      </DashboardCard>

      <DashboardCard data-tour="fd.today.queue" title="Early arrivals waiting" :state="stateOf('queue')" :error="errors.queue">
        <template #action>
          <RouterLink to="/front-desk/arrival-queue" class="shrink-0 text-sm font-medium text-brand hover:underline">Open queue</RouterLink>
        </template>
        <p v-if="!queue.length" class="mt-6 text-center text-sm text-muted">No one is waiting for a room.</p>
        <ul v-else class="mt-2 divide-y divide-brand-line">
          <li v-for="entry in shownQueue" :key="entry.id" class="flex items-center justify-between gap-3 py-2">
            <span class="min-w-0">
              <span class="block truncate text-sm font-medium text-ink">{{ entry.guest }}</span>
              <span class="block text-xs text-muted">{{ entry.room ? `Room ${entry.room}` : 'No room yet' }} · waiting {{ waited(entry.waited_minutes) }}</span>
            </span>
            <span
              class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium ring-1"
              :class="entry.room_state === 'ready' ? 'bg-green-50 text-green-800 ring-green-200' : 'bg-amber-50 text-amber-800 ring-amber-200'"
            >{{ entry.queue_status }}</span>
          </li>
        </ul>
        <RouterLink v-if="queue.length > LIST_ROWS" to="/front-desk/arrival-queue" class="mt-3 inline-block text-sm font-medium text-brand hover:underline">See all {{ queue.length }}</RouterLink>
      </DashboardCard>
    </div>

    <div class="grid items-start gap-4 lg:grid-cols-3">
      <div class="min-w-0 space-y-4 lg:col-span-2">
        <DashboardCard data-tour="fd.today.guests" title="Guest list" :state="stateOf('day')" :error="errors.day">
          <p v-if="!guestRows.length" class="mt-6 text-center text-sm text-muted">No guests arriving, in the hotel or leaving today.</p>
          <template v-else>
            <div role="group" aria-label="Show guests" class="mt-3 flex flex-wrap gap-1">
              <button
                v-for="filter in guestFilters"
                :key="filter"
                type="button"
                class="h-8 rounded-lg px-3 text-sm font-medium transition-colors"
                :class="guestFilter === filter ? 'bg-brand-soft text-brand' : 'text-muted hover:bg-gray-100 hover:text-ink'"
                :aria-pressed="guestFilter === filter"
                @click="filterGuests(filter)"
              >
                {{ filter }} <span class="font-normal tabular-nums">{{ rowsFor(filter).length }}</span>
              </button>
            </div>
            <p v-if="!filteredGuests.length" class="py-8 text-center text-sm text-muted">No guests in this list today.</p>
            <!-- The table scrolls inside its card instead of widening the page. -->
            <div v-else class="mt-2 overflow-x-auto">
              <table class="w-full min-w-[32rem] text-left text-sm">
                <thead class="text-xs text-muted">
                  <tr class="border-b border-brand-line">
                    <th scope="col" data-tour="fd.today.guests.col.guest" class="px-3 py-2 font-medium">Guest</th>
                    <th scope="col" data-tour="fd.today.guests.col.room" class="px-3 py-2 font-medium">Room</th>
                    <th scope="col" data-tour="fd.today.guests.col.arrival" class="px-3 py-2 font-medium">Arrival</th>
                    <th scope="col" data-tour="fd.today.guests.col.departure" class="px-3 py-2 font-medium">Departure</th>
                    <th scope="col" data-tour="fd.today.guests.col.today" class="px-3 py-2 font-medium">Today</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-brand-line">
                  <tr v-for="row in shownGuests" :key="row.id">
                    <td data-tour="fd.today.guests.col.guest" class="px-3 py-2 font-medium text-ink">{{ row.guest }}</td>
                    <td data-tour="fd.today.guests.col.room" class="px-3 py-2">
                      <span v-if="row.roomNumber" class="text-ink">{{ row.roomNumber }}</span>
                      <span v-else class="text-amber-700">Not assigned</span>
                      <span class="block text-xs text-muted">{{ row.roomType }}</span>
                    </td>
                    <td data-tour="fd.today.guests.col.arrival" class="px-3 py-2 whitespace-nowrap text-muted">{{ shortDate(row.arrival) }}</td>
                    <td data-tour="fd.today.guests.col.departure" class="px-3 py-2 whitespace-nowrap text-muted">{{ shortDate(row.departure) }}</td>
                    <td data-tour="fd.today.guests.col.today" class="px-3 py-2 whitespace-nowrap">
                      <span class="rounded-full px-2 py-0.5 text-xs font-medium ring-1" :class="kindStyle(row)">{{ row.kind }}</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div v-if="guestPages > 1" class="mt-3 flex items-center justify-between gap-3 text-sm text-muted">
              <span role="status">Page {{ currentGuestPage }} of {{ guestPages }}</span>
              <span class="flex gap-2">
                <button type="button" class="h-8 rounded-lg px-3 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50" :disabled="currentGuestPage === 1" @click="guestPage = currentGuestPage - 1">Previous</button>
                <button type="button" class="h-8 rounded-lg px-3 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50" :disabled="currentGuestPage === guestPages" @click="guestPage = currentGuestPage + 1">Next</button>
              </span>
            </div>
          </template>
        </DashboardCard>

        <!-- Only for staff who may read the audit log: the server sends nothing to anyone else. -->
        <DashboardCard v-if="summary?.recent_activity" data-tour="fd.today.activity" title="Recent activity">
          <template #action>
            <RouterLink v-if="can('hotel_portal.view') && can('audit.view')" to="/hotel/audit-log" class="shrink-0 text-sm font-medium text-brand hover:underline">View all</RouterLink>
          </template>
          <p v-if="!summary.recent_activity.length" class="mt-6 text-center text-sm text-muted">Nothing recorded for this hotel yet.</p>
          <ol v-else class="mt-2 divide-y divide-brand-line">
            <li v-for="entry in summary.recent_activity.slice(0, 6)" :key="entry.id" class="flex items-center justify-between gap-4 py-2 text-sm">
              <span class="min-w-0 truncate text-ink">{{ describeEvent(entry.event) }} <span class="text-muted">{{ eventCode(entry.changes) }}</span></span>
              <span class="shrink-0 text-xs text-muted">{{ dateTime(entry.created_at) }}</span>
            </li>
          </ol>
        </DashboardCard>
      </div>

      <div class="min-w-0 space-y-4">
        <DashboardCard data-tour="fd.today.housekeeping" title="Housekeeping" :state="stateOf('summary')" :error="errors.summary">
          <div class="mt-3 space-y-3">
            <div v-for="state in housekeepingStates" :key="state">
              <div class="flex justify-between text-sm">
                <span class="text-ink">{{ state }}</span>
                <span class="font-medium text-ink tabular-nums">{{ summary?.housekeeping[state] ?? 0 }}</span>
              </div>
              <div class="mt-1 h-2 rounded-full bg-gray-100">
                <div class="h-2 rounded-full" :class="barColor[state]" :style="{ width: barWidth(state) }" />
              </div>
            </div>
          </div>
        </DashboardCard>

        <DashboardCard data-tour="fd.today.rooms" title="Room clean" :state="stateOf('rooms')" :error="errors.rooms">
          <template #action>
            <RouterLink v-if="can('config.manage') && can('hotel_portal.view')" to="/hotel/config/rooms" data-tour="fd.today.manage-rooms" class="shrink-0 text-sm font-medium text-brand hover:underline">Manage rooms</RouterLink>
          </template>
          <p v-if="!can('config.view')" class="mt-6 text-center text-sm text-muted">You need room access to see the room list.</p>
          <p v-else-if="!sortedRooms.length" class="mt-6 text-center text-sm text-muted">No rooms yet.</p>
          <div v-else class="mt-2 max-h-96 overflow-auto" tabindex="0" role="region" aria-label="Room list">
            <table class="w-full text-left text-sm">
              <thead class="sticky top-0 bg-white text-xs text-muted">
                <tr class="border-b border-brand-line">
                  <th scope="col" data-tour="fd.today.rooms.col.room" class="px-2 py-2 font-medium">Room</th>
                  <th scope="col" data-tour="fd.today.rooms.col.floor" class="px-2 py-2 font-medium">Floor</th>
                  <th scope="col" data-tour="fd.today.rooms.col.clean" class="px-2 py-2 font-medium">Clean</th>
                  <th scope="col" data-tour="fd.today.rooms.col.occupancy" class="px-2 py-2 font-medium">Occupancy</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-brand-line">
                <tr v-for="room in sortedRooms" :key="room.id">
                  <td data-tour="fd.today.rooms.col.room" class="px-2 py-2 font-medium text-ink">{{ room.room_number }}</td>
                  <td data-tour="fd.today.rooms.col.floor" class="px-2 py-2 text-muted">{{ floorName(room) }}</td>
                  <td data-tour="fd.today.rooms.col.clean" class="px-2 py-2">
                    <span
                      class="rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1"
                      :class="statusStyle[room.housekeeping_status] ?? 'bg-gray-50 text-gray-700 ring-gray-200'"
                    >{{ room.housekeeping_status }}</span>
                  </td>
                  <td data-tour="fd.today.rooms.col.occupancy" class="px-2 py-2" :class="room.occupancy_status === 'Occupied' ? 'font-medium text-brand' : 'text-muted'">{{ room.occupancy_status }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </DashboardCard>
      </div>
    </div>
  </div>
</template>
