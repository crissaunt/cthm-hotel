<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { can, session } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import { shortDate } from '@/lib/reservation-detail'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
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
}

interface DayLists {
  date: string
  arrivals: Stay[]
  in_house: Stay[]
  departures: Stay[]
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
type Source = 'summary' | 'day' | 'rooms'
type LoadState = 'loading' | 'error' | 'ready'

const summary = ref<HotelSummary | null>(null)
const day = ref<DayLists | null>(null)
const rooms = ref<RoomRow[]>([])
const states = ref<Record<Source, LoadState>>({ summary: 'loading', day: 'loading', rooms: 'loading' })
const errors = ref<Record<Source, string>>({ summary: '', day: '', rooms: '' })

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

/** Whether a date is before the day shown, so the arrival or departure is overdue. */
function isLate(date: string): boolean {
  return !!day.value?.date && date < day.value.date
}

// Each stat names the request it needs, so it only fills in once that request has come back.
const stats = computed<{ label: string; source: Source; value: number | string; icon: IconName; note: string }[]>(() => [
  { label: 'Arrivals', source: 'day', value: arrivals.value.length, icon: 'right-to-bracket', note: 'Due to check in today' },
  {
    label: 'Departures',
    source: 'day',
    value: dueOut.value.length,
    icon: 'right-from-bracket',
    note: `${departures.value.length - dueOut.value.length} of ${departures.value.length} checked out`,
  },
  { label: 'In-house', source: 'summary', value: occupied.value, icon: 'users', note: 'Rooms occupied' },
  { label: 'Occupancy', source: 'summary', value: `${occupancyPct.value}%`, icon: 'key', note: `${occupied.value} of ${totalRooms.value} rooms` },
  { label: 'Open tasks', source: 'summary', value: openTasks.value, icon: 'broom', note: 'Dirty or out of order' },
])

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

const greeting = computed(() => {
  const hour = new Date().getHours()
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

// All three start at once. Each one fills in its own part as it arrives.
function load() {
  void loadSummary()
  void loadDay()
  void loadRooms()
}

onMounted(load)
</script>

<template>
  <!-- One live region for the page, so a screen reader hears that the overview is loading. -->
  <p role="status" class="sr-only">{{ anyLoading ? 'Loading the front desk overview' : '' }}</p>

  <section class="flex flex-wrap items-end justify-between gap-4">
    <div>
      <p class="text-sm text-muted">{{ greeting }}, {{ session.user?.name?.split(' ')[0] }}</p>
      <h1 class="mt-1 font-display font-semibold tracking-tight text-ink">Front Desk Overview</h1>
      <p class="mt-1 min-h-5 text-sm text-muted">
        <template v-if="stateOf('summary') === 'ready'">{{ summary?.property.property_name }}</template>
        <Spinner v-else-if="stateOf('summary') === 'loading'" size="sm" />
        <span v-else class="text-rose-800">{{ errors.summary }}</span>
      </p>
    </div>
    <div class="min-w-56 rounded-sm bg-brand-soft px-4 py-3 text-right">
      <p class="text-xs uppercase tracking-wider text-muted">Business date</p>
      <p class="mt-1 min-h-7 font-semibold text-brand">
        <template v-if="stateOf('summary') === 'ready' && summary">{{ formatDate(summary.business_date, true) }}</template>
        <Spinner v-else-if="stateOf('summary') === 'loading'" size="sm" class="ml-auto" />
        <span v-else>—</span>
      </p>
    </div>
  </section>

  <section class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
    <div v-for="stat in stats" :key="stat.label" class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex items-center gap-2 text-sm text-muted">
        <span class="flex h-8 w-8 items-center justify-center rounded-xs bg-brand-soft text-brand">
          <Icon :name="stat.icon" />
        </span>
        {{ stat.label }}
      </div>
      <template v-if="stateOf(stat.source) === 'ready'">
        <p class="mt-3 font-semibold text-ink">{{ stat.value }}</p>
        <p class="mt-1 text-xs text-muted">{{ stat.note }}</p>
      </template>
      <div v-else-if="stateOf(stat.source) === 'loading'" class="mt-4 flex h-12 items-center">
        <Spinner size="sm" />
      </div>
      <template v-else>
        <p class="mt-3 font-semibold text-muted">—</p>
      </template>
    </div>
  </section>

  <section class="mt-8 grid gap-6 lg:grid-cols-3">
    <!-- min-w-0 lets the wide tables scroll inside their cards instead of widening the page -->
    <div class="min-w-0 space-y-6 lg:col-span-2">
      <div class="grid gap-6 sm:grid-cols-2">
        <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <div class="flex items-center justify-between">
            <h2 class="font-semibold text-ink">Arrivals</h2>
            <RouterLink to="/front-desk/in-house" class="text-sm text-brand hover:underline">Check in</RouterLink>
          </div>
          <template v-if="stateOf('day') === 'ready'">
            <p v-if="!arrivals.length" class="mt-6 text-center text-sm text-muted">No arrivals left for today.</p>
            <ul v-else class="mt-4 divide-y divide-brand-line">
              <li v-for="stay in arrivals" :key="stay.id" class="flex items-center justify-between gap-3 py-2 text-sm">
                <span class="font-medium text-ink">{{ stay.guest }}</span>
                <span :class="isLate(stay.arrival) ? 'text-rose-700' : 'text-muted'">
                  {{ stay.room }}<template v-if="isLate(stay.arrival)"> · Overdue since {{ stay.arrival }}</template>
                </span>
              </li>
            </ul>
          </template>
          <div v-else-if="stateOf('day') === 'loading'" class="flex justify-center py-8">
            <Spinner />
          </div>
          <p v-else class="mt-6 text-sm text-rose-800">{{ errors.day }}</p>
        </div>

        <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <h2 class="font-semibold text-ink">Departures</h2>
          <template v-if="stateOf('day') === 'ready'">
            <p v-if="!departures.length" class="mt-6 text-center text-sm text-muted">No departures today.</p>
            <ul v-else class="mt-4 divide-y divide-brand-line">
              <li v-for="stay in departures" :key="stay.id" class="flex items-center justify-between gap-3 py-2 text-sm">
                <span class="font-medium text-ink">{{ stay.guest }}</span>
                <span :class="stay.status === 'Checked In' ? 'text-amber-700' : 'text-muted'">
                  {{ stay.room }} · {{ stay.status !== 'Checked In' ? 'Checked out' : isLate(stay.departure) ? `Overdue since ${stay.departure}` : 'Due out' }}
                </span>
              </li>
            </ul>
          </template>
          <div v-else-if="stateOf('day') === 'loading'" class="flex justify-center py-8">
            <Spinner />
          </div>
          <p v-else class="mt-6 text-sm text-rose-800">{{ errors.day }}</p>
        </div>
      </div>

      <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
        <h2 class="font-semibold text-ink">Guest list</h2>
        <template v-if="stateOf('day') === 'ready'">
          <p v-if="!guestRows.length" class="mt-6 text-center text-sm text-muted">No guests arriving, in the hotel or leaving today.</p>
          <div v-else class="mt-4 overflow-x-auto">
            <table class="w-full min-w-[32rem] text-left text-sm">
              <thead class="text-xs uppercase tracking-wider text-muted">
                <tr class="border-b border-brand-line">
                  <th scope="col" class="px-3 py-2 font-medium">Guest</th>
                  <th scope="col" class="px-3 py-2 font-medium">Room</th>
                  <th scope="col" class="px-3 py-2 font-medium">Arrival</th>
                  <th scope="col" class="px-3 py-2 font-medium">Departure</th>
                  <th scope="col" class="px-3 py-2 font-medium">Today</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-brand-line">
                <tr v-for="row in guestRows" :key="row.id">
                  <td class="px-3 py-2 font-medium text-ink">{{ row.guest }}</td>
                  <td class="px-3 py-2">
                    <span v-if="row.roomNumber" class="text-ink">{{ row.roomNumber }}</span>
                    <span v-else class="text-amber-700">Not assigned</span>
                    <span class="block text-xs text-muted">{{ row.roomType }}</span>
                  </td>
                  <td class="whitespace-nowrap px-3 py-2 text-muted">{{ shortDate(row.arrival) }}</td>
                  <td class="whitespace-nowrap px-3 py-2 text-muted">{{ shortDate(row.departure) }}</td>
                  <td class="whitespace-nowrap px-3 py-2" :class="row.kind === 'Due out' || (row.kind === 'Arriving' && isLate(row.arrival)) ? 'text-amber-700' : 'text-ink'">
                    {{ row.kind }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
        <div v-else-if="stateOf('day') === 'loading'" class="flex justify-center py-8">
          <Spinner />
        </div>
        <p v-else class="mt-6 text-sm text-rose-800">{{ errors.day }}</p>
      </div>
    </div>

    <div class="min-w-0 space-y-6">
      <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
        <h2 class="font-semibold text-ink">Housekeeping</h2>
        <div v-if="stateOf('summary') === 'ready'" class="mt-4 space-y-3">
          <div v-for="state in housekeepingStates" :key="state">
            <div class="flex justify-between text-sm">
              <span class="text-ink/80">{{ state }}</span>
              <span class="font-medium text-ink">{{ summary?.housekeeping[state] ?? 0 }}</span>
            </div>
            <div class="mt-1 h-2 rounded-full bg-brand-soft">
              <div class="h-2 rounded-full" :class="barColor[state]" :style="{ width: barWidth(state) }" />
            </div>
          </div>
        </div>
        <div v-else-if="stateOf('summary') === 'loading'" class="flex justify-center py-8">
          <Spinner />
        </div>
        <p v-else class="mt-4 text-sm text-rose-800">{{ errors.summary }}</p>
      </div>

      <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
        <div class="flex items-center justify-between">
          <h2 class="font-semibold text-ink">Room clean</h2>
          <RouterLink v-if="can('config.view')" to="/hotel/config/rooms" class="text-sm text-brand hover:underline">
            Manage rooms
          </RouterLink>
        </div>

        <template v-if="!can('config.view')">
          <p class="mt-6 text-center text-sm text-muted">You need room access to see the room list.</p>
        </template>
        <template v-else-if="stateOf('rooms') === 'ready'">
          <p v-if="!sortedRooms.length" class="mt-6 text-center text-sm text-muted">No rooms yet.</p>
          <div v-else class="mt-4 overflow-x-auto">
            <table class="w-full min-w-[20rem] text-left text-sm">
              <thead class="text-xs uppercase tracking-wider text-muted">
                <tr class="border-b border-brand-line">
                  <th scope="col" class="px-3 py-2 font-medium">Room</th>
                  <th scope="col" class="px-3 py-2 font-medium">Floor</th>
                  <th scope="col" class="px-3 py-2 font-medium">Clean</th>
                  <th scope="col" class="px-3 py-2 font-medium">Occupancy</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-brand-line">
                <tr v-for="room in sortedRooms" :key="room.id">
                  <td class="px-3 py-2 font-medium text-ink">{{ room.room_number }}</td>
                  <td class="px-3 py-2 text-muted">{{ floorName(room) }}</td>
                  <td class="px-3 py-2">
                    <span
                      class="rounded-full px-2 py-1 text-xs ring-1"
                      :class="statusStyle[room.housekeeping_status] ?? 'bg-gray-50 text-gray-700 ring-gray-200'"
                    >
                      {{ room.housekeeping_status }}
                    </span>
                  </td>
                  <td class="px-3 py-2" :class="room.occupancy_status === 'Occupied' ? 'font-medium text-brand' : 'text-muted'">
                    {{ room.occupancy_status }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
        <div v-else-if="stateOf('rooms') === 'loading'" class="flex justify-center py-10">
          <Spinner />
        </div>
        <p v-else class="mt-6 text-sm text-rose-800">{{ errors.rooms }}</p>
      </div>
    </div>
  </section>
</template>
