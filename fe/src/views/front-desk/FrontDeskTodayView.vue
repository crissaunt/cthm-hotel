<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { api, errorMessage } from '@/lib/api'
import { can, session } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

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

const summary = ref<HotelSummary | null>(null)
const day = ref<DayLists | null>(null)
const rooms = ref<RoomRow[]>([])
const error = ref('')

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

const stats = computed<{ label: string; value: number | string; icon: IconName; note: string }[]>(() => [
  { label: 'Arrivals', value: arrivals.value.length, icon: 'right-to-bracket', note: 'Due to check in today' },
  {
    label: 'Departures',
    value: dueOut.value.length,
    icon: 'right-from-bracket',
    note: `${departures.value.length - dueOut.value.length} of ${departures.value.length} checked out`,
  },
  { label: 'In-house', value: occupied.value, icon: 'users', note: 'Rooms occupied' },
  { label: 'Occupancy', value: `${occupancyPct.value}%`, icon: 'key', note: `${occupied.value} of ${totalRooms.value} rooms` },
  { label: 'Open tasks', value: openTasks.value, icon: 'broom', note: 'Dirty or out of order' },
])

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

const floors = computed(() => {
  const map = new Map<string, RoomRow[]>()
  for (const room of rooms.value) {
    const name = floorName(room)
    map.set(name, [...(map.get(name) ?? []), room])
  }
  return [...map.entries()]
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([name, list]) => [name, [...list].sort((a, b) => a.room_number.localeCompare(b.room_number, undefined, { numeric: true }))] as const)
})

function barWidth(state: string): string {
  const count = summary.value?.housekeeping[state] ?? 0
  return `${totalRooms.value ? (count / totalRooms.value) * 100 : 0}%`
}

async function load() {
  if (workingProperty.id === null) return
  error.value = ''
  try {
    const base = `/properties/${workingProperty.id}`
    const [summaryRes, roomsRes, dayRes] = await Promise.all([
      api.get<{ data: HotelSummary }>(`${base}/summary`),
      can('config.view') ? api.get<{ data: RoomRow[] }>(`${base}/config/rooms`) : Promise.resolve(null),
      // With no date, the list is for the hotel's business date.
      api.get<{ data: DayLists }>(`${base}/in-house`),
    ])
    summary.value = summaryRes.data.data
    rooms.value = roomsRes?.data.data ?? []
    day.value = dayRes.data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <p v-if="!summary && !error" class="text-sm text-muted">Loading…</p>

  <template v-if="summary">
    <section class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <p class="text-sm text-muted">{{ greeting }}, {{ session.user?.name?.split(' ')[0] }}</p>
        <h1 class="mt-1 font-display text-3xl font-semibold tracking-tight text-ink">Front Desk Overview</h1>
        <p class="mt-1 text-sm text-muted">{{ summary.property.property_name }}</p>
      </div>
      <div class="rounded-sm bg-brand-soft px-4 py-3 text-right">
        <p class="text-xs uppercase tracking-wider text-muted">Business date</p>
        <p class="mt-1 text-lg font-semibold text-brand">{{ formatDate(summary.business_date, true) }}</p>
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
        <p class="mt-3 text-3xl font-semibold text-ink">{{ stat.value }}</p>
        <p class="mt-1 text-xs text-muted">{{ stat.note }}</p>
      </div>
    </section>

    <section class="mt-8 grid gap-6 lg:grid-cols-3">
      <div class="space-y-6 lg:col-span-2">
        <div class="grid gap-6 sm:grid-cols-2">
          <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
            <div class="flex items-center justify-between">
              <h2 class="font-semibold text-ink">Arrivals</h2>
              <RouterLink to="/front-desk/in-house" class="text-sm text-brand hover:underline">Check in</RouterLink>
            </div>
            <p v-if="!arrivals.length" class="mt-6 text-center text-sm text-muted">No arrivals left for today.</p>
            <ul v-else class="mt-4 divide-y divide-brand-line">
              <li v-for="stay in arrivals" :key="stay.id" class="flex items-center justify-between gap-3 py-2 text-sm">
                <span class="font-medium text-ink">{{ stay.guest }}</span>
                <span :class="isLate(stay.arrival) ? 'text-rose-700' : 'text-muted'">
                  {{ stay.room }}<template v-if="isLate(stay.arrival)"> · Overdue since {{ stay.arrival }}</template>
                </span>
              </li>
            </ul>
          </div>
          <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
            <h2 class="font-semibold text-ink">Departures</h2>
            <p v-if="!departures.length" class="mt-6 text-center text-sm text-muted">No departures today.</p>
            <ul v-else class="mt-4 divide-y divide-brand-line">
              <li v-for="stay in departures" :key="stay.id" class="flex items-center justify-between gap-3 py-2 text-sm">
                <span class="font-medium text-ink">{{ stay.guest }}</span>
                <span :class="stay.status === 'Checked In' ? 'text-amber-700' : 'text-muted'">
                  {{ stay.room }} · {{ stay.status !== 'Checked In' ? 'Checked out' : isLate(stay.departure) ? `Overdue since ${stay.departure}` : 'Due out' }}
                </span>
              </li>
            </ul>
          </div>
        </div>

        <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <div class="flex items-center justify-between">
            <h2 class="font-semibold text-ink">Room board</h2>
            <RouterLink v-if="can('config.view')" to="/hotel/config/rooms" class="text-sm text-brand hover:underline">
              Manage rooms
            </RouterLink>
          </div>
          <p v-if="!floors.length" class="mt-6 text-center text-sm text-muted">No rooms yet.</p>
          <div v-for="[floor, list] in floors" :key="floor" class="mt-6">
            <p class="text-xs font-medium uppercase tracking-wider text-muted">{{ floor }}</p>
            <div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
              <div
                v-for="room in list"
                :key="room.id"
                class="rounded-xs p-3 ring-1"
                :class="room.occupancy_status === 'Occupied' ? 'bg-brand-soft ring-brand-line' : 'bg-white ring-brand-line'"
              >
                <p class="font-semibold text-ink">Room {{ room.room_number }}</p>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                  <span
                    class="rounded-full px-2 py-1 ring-1"
                    :class="statusStyle[room.housekeeping_status] ?? 'bg-gray-50 text-gray-700 ring-gray-200'"
                  >
                    {{ room.housekeeping_status }}
                  </span>
                  <span v-if="room.occupancy_status === 'Occupied'" class="text-brand">Occupied</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="space-y-6">
        <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <h2 class="font-semibold text-ink">In-house guests</h2>
          <p class="mt-3 text-sm text-muted">{{ occupied }} {{ occupied === 1 ? 'room is' : 'rooms are' }} occupied.</p>
          <ul v-if="inHouse.length" class="mt-3 divide-y divide-brand-line">
            <li v-for="stay in inHouse" :key="stay.id" class="flex items-center justify-between gap-3 py-2 text-sm">
              <span class="font-medium text-ink">{{ stay.guest }}</span>
              <span class="text-muted">Room {{ stay.room }}</span>
            </li>
          </ul>
        </div>

        <div class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <h2 class="font-semibold text-ink">Housekeeping</h2>
          <div class="mt-4 space-y-3">
            <div v-for="state in housekeepingStates" :key="state">
              <div class="flex justify-between text-sm">
                <span class="text-ink/80">{{ state }}</span>
                <span class="font-medium text-ink">{{ summary.housekeeping[state] ?? 0 }}</span>
              </div>
              <div class="mt-1 h-2 rounded-full bg-brand-soft">
                <div class="h-2 rounded-full" :class="barColor[state]" :style="{ width: barWidth(state) }" />
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  </template>
</template>
