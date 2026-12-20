<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import RoomTransferDialog from '@/components/RoomTransferDialog.vue'

interface Room {
  id: number
  room_number: string
  room_type_id: number
  floor: string | null
  housekeeping_status: string | null
  accessible: boolean
  accessibility_features: string | null
  notes: string | null
}

interface RoomType {
  id: number
  room_type_name: string
}

interface Booking {
  id: number
  ref: string
  guest: string
  room: string
  arrival: string
  departure: string
  status: string
  adults: number
  total: number
  advance: number
}

type Filter = 'all' | 'ready' | 'dirty' | 'occupied' | 'arriving' | 'departing' | 'out'
type Tab = 'status' | 'now' | 'requests' | 'folio' | 'availability' | 'history' | 'details'

const filters: { key: Filter; label: string }[] = [
  { key: 'all', label: 'All rooms' },
  { key: 'ready', label: 'Ready to sell' },
  { key: 'dirty', label: 'Dirty' },
  { key: 'occupied', label: 'Occupied' },
  { key: 'arriving', label: 'Arriving today' },
  { key: 'departing', label: 'Departing today' },
  { key: 'out', label: 'Out of service' },
]

const tabs: { key: Tab; label: string }[] = [
  { key: 'status', label: 'Status' },
  { key: 'now', label: 'Now' },
  { key: 'requests', label: 'Guest requests' },
  { key: 'folio', label: 'Folio and billing' },
  { key: 'availability', label: 'Availability' },
  { key: 'history', label: 'History' },
  { key: 'details', label: 'Details' },
]

const housekeepingStatuses = ['Dirty', 'Clean', 'Inspected', 'Ready']

const rooms = ref<Room[]>([])
const roomTypes = ref<RoomType[]>([])
const bookings = ref<Booking[]>([])
const currency = ref('PHP')
// Rooms and bookings load from separate requests. A refresh keeps what is on screen; only the first load shows a spinner.
type LoadState = 'loading' | 'ready' | 'error'
const roomsState = ref<LoadState>('loading')
const roomsError = ref('')
const bookingsState = ref<LoadState>('loading')
const bookingsError = ref('')
const anyLoading = computed(() => roomsState.value === 'loading' || bookingsState.value === 'loading')
const error = ref('')

const search = ref('')
const floorFilter = ref('all')
const typeFilter = ref('all')
const activeFilter = ref<Filter>('all')
const selectedRoomId = ref<number | null>(null)
const activeTab = ref<Tab>('status')
const savingStatus = ref(false)
const moveOpen = ref(false)

const today = isoDate(new Date())

function isoDate(date: Date): string {
  const offset = date.getTimezoneOffset() * 60000
  return new Date(date.getTime() - offset).toISOString().slice(0, 10)
}

function dayDifference(from: string, to: string): number {
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000)
}

function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' })
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
}

function surname(name: string): string {
  return name.trim().split(/\s+/).pop() ?? name
}

const typeNames = computed(() => new Map(roomTypes.value.map((roomType) => [roomType.id, roomType.room_type_name])))

function typeName(room: Room): string {
  return typeNames.value.get(room.room_type_id) ?? 'Unknown room type'
}

// Bookings are matched to rooms by room number, because the reservations list shows the number of the assigned room.
function inHouse(room: Room): Booking | undefined {
  return bookings.value.find(
    (booking) =>
      booking.room === room.room_number &&
      booking.status === 'Checked In' &&
      booking.arrival <= today &&
      booking.departure >= today,
  )
}

function arrivingToday(room: Room): boolean {
  return bookings.value.some(
    (booking) => booking.room === room.room_number && booking.status === 'Confirmed' && booking.arrival === today,
  )
}

function departingToday(room: Room): boolean {
  return bookings.value.some(
    (booking) => booking.room === room.room_number && booking.status === 'Checked In' && booking.departure === today,
  )
}

function isOutOfService(room: Room): boolean {
  return room.housekeeping_status === 'Out of Order'
}

function isReadyToSell(room: Room): boolean {
  return !inHouse(room) && !['Dirty', 'Out of Order'].includes(room.housekeeping_status ?? '')
}

const filterTests: Record<Filter, (room: Room) => boolean> = {
  all: () => true,
  ready: isReadyToSell,
  dirty: (room) => room.housekeeping_status === 'Dirty',
  occupied: (room) => Boolean(inHouse(room)),
  arriving: arrivingToday,
  departing: departingToday,
  out: isOutOfService,
}

const counts = computed(() =>
  Object.fromEntries(filters.map((filter) => [filter.key, rooms.value.filter(filterTests[filter.key]).length])) as Record<
    Filter,
    number
  >,
)

const floors = computed(() => [...new Set(rooms.value.map((room) => room.floor).filter((floor): floor is string => Boolean(floor)))])

const visibleRooms = computed(() => {
  const term = search.value.trim().toLowerCase()
  return rooms.value.filter((room) => {
    if (floorFilter.value !== 'all' && (room.floor ?? '') !== floorFilter.value) return false
    if (typeFilter.value !== 'all' && String(room.room_type_id) !== typeFilter.value) return false
    if (!filterTests[activeFilter.value](room)) return false
    if (term) {
      const guest = inHouse(room)?.guest.toLowerCase() ?? ''
      if (!room.room_number.toLowerCase().includes(term) && !guest.includes(term)) return false
    }
    return true
  })
})

const floorGroups = computed(() => {
  const byFloor = new Map<string, Room[]>()
  for (const room of visibleRooms.value) {
    const key = room.floor ?? 'No floor'
    const list = byFloor.get(key) ?? []
    list.push(room)
    byFloor.set(key, list)
  }
  return [...byFloor.entries()].map(([name, list]) => ({ name, rooms: list }))
})

function cardClass(room: Room): string {
  if (inHouse(room)) return 'bg-emerald-900 text-white ring-emerald-900'
  switch (room.housekeeping_status) {
    case 'Dirty':
      return 'bg-amber-50 text-ink ring-amber-300'
    case 'Out of Order':
      return 'bg-rose-50 text-ink ring-rose-300'
    case 'Inspected':
      return 'bg-sky-50 text-ink ring-sky-300'
    default:
      return 'bg-emerald-50 text-ink ring-emerald-300'
  }
}

function subtleClass(room: Room): string {
  return inHouse(room) ? 'text-white/75' : 'text-muted'
}

const selectedRoom = computed(() => rooms.value.find((room) => room.id === selectedRoomId.value) ?? null)

const currentStay = computed(() => (selectedRoom.value ? (inHouse(selectedRoom.value) ?? null) : null))

// Every booking for the selected room, earliest first, excluding cancelled ones.
const roomStays = computed(() => {
  if (!selectedRoom.value) return []
  return bookings.value
    .filter((booking) => booking.room === selectedRoom.value?.room_number && booking.status !== 'Cancelled')
    .sort((a, b) => a.arrival.localeCompare(b.arrival))
})

const nextArrival = computed(
  () => roomStays.value.find((booking) => booking.status === 'Confirmed' && booking.arrival >= today) ?? null,
)

function openRoom(room: Room) {
  selectedRoomId.value = room.id
  activeTab.value = 'status'
}

// After a move the guest is in a new room: reload the board. The panel stays on the old room, which now shows as empty and dirty.
async function onRoomMoved() {
  moveOpen.value = false
  await load()
}

// Sets the housekeeping status of the open room. "Out of Order" takes it out of service.
async function setHousekeeping(status: string) {
  if (workingProperty.id === null || selectedRoom.value === null) return
  savingStatus.value = true
  error.value = ''
  try {
    await api.patch(`/properties/${workingProperty.id}/rooms/${selectedRoom.value.id}/housekeeping`, {
      housekeeping_status: status,
    })
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    savingStatus.value = false
  }
}

async function loadRooms() {
  if (workingProperty.id === null) return
  if (roomsState.value !== 'ready') roomsState.value = 'loading'
  roomsError.value = ''
  try {
    const base = `/properties/${workingProperty.id}`
    const [roomRes, typeRes] = await Promise.all([
      api.get<{ data: Room[] }>(`${base}/config/rooms`),
      api.get<{ data: RoomType[] }>(`${base}/config/room_types`),
    ])
    rooms.value = roomRes.data.data
    roomTypes.value = typeRes.data.data
    roomsState.value = 'ready'
  } catch (e) {
    roomsError.value = errorMessage(e)
    roomsState.value = 'error'
  }
}

async function loadBookings() {
  if (workingProperty.id === null) return
  if (bookingsState.value !== 'ready') bookingsState.value = 'loading'
  bookingsError.value = ''
  try {
    const res = await api.get<{ data: Booking[] }>(`/properties/${workingProperty.id}/reservations`)
    bookings.value = res.data.data
    bookingsState.value = 'ready'
  } catch (e) {
    bookingsError.value = errorMessage(e)
    bookingsState.value = 'error'
  }
}

// The currency only formats money in the stay panel, so it can arrive last without blocking the board.
async function loadCurrency() {
  if (workingProperty.id === null) return
  try {
    const res = await api.get<{ data: HotelSummary }>(`/properties/${workingProperty.id}/summary`)
    currency.value = res.data.data.property.currency
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function load() {
  void loadRooms()
  void loadBookings()
  void loadCurrency()
}

watch(() => workingProperty.id, load)
onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Room Board</h1>
        <p class="mt-1 text-sm text-muted">Tap a room to change its status, see who is in it, who stayed and who cleaned it.</p>
      </div>
      <div class="flex items-center gap-2">
        <div class="inline-flex rounded-xs bg-gray-100 p-1 text-sm">
          <button type="button" aria-pressed="true" class="rounded-xs bg-brand px-4 py-2 font-medium text-white">Board</button>
          <button type="button" disabled title="Insights are not built yet" class="rounded-xs px-4 py-2 text-muted disabled:cursor-not-allowed">
            Insights
          </button>
        </div>
        <button
          type="button"
          aria-label="Refresh"
          :disabled="anyLoading"
          class="flex h-9 w-9 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:opacity-50"
          @click="load"
        >
          <Icon name="arrows-rotate" />
        </button>
      </div>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full md:w-96">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input
          v-model="search"
          type="search"
          placeholder="Room number or guest"
          aria-label="Room number or guest"
          class="w-full rounded-xs bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
      <select
        v-model="floorFilter"
        aria-label="Floor"
        class="min-w-44 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">All floors</option>
        <option v-for="floor in floors" :key="floor" :value="floor">{{ floor }}</option>
      </select>
      <select
        v-model="typeFilter"
        aria-label="Room type"
        class="min-w-56 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">All room types</option>
        <option v-for="roomType in roomTypes" :key="roomType.id" :value="String(roomType.id)">{{ roomType.room_type_name }}</option>
      </select>
    </div>

    <div class="mt-4 flex flex-wrap gap-2">
      <button
        v-for="filter in filters"
        :key="filter.key"
        type="button"
        :aria-pressed="activeFilter === filter.key"
        class="rounded-full px-3 py-2 text-sm ring-1"
        :class="
          activeFilter === filter.key
            ? 'bg-brand text-white ring-brand'
            : 'bg-white text-ink ring-brand-line hover:bg-brand-soft'
        "
        @click="activeFilter = filter.key"
      >
        {{ filter.label }}
        <span class="ml-1 opacity-70">{{ counts[filter.key] }}</span>
      </button>
      <button
        type="button"
        disabled
        title="Housekeeping tasks are not built yet"
        class="rounded-full bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
      >
        Open task <span class="ml-1 opacity-70">0</span>
      </button>
    </div>

    <div class="mt-6 space-y-6">
      <div v-for="group in floorGroups" :key="group.name">
        <h2 class="text-sm font-semibold text-ink">{{ group.name }}</h2>
        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-6 xl:grid-cols-8">
          <button
            v-for="room in group.rooms"
            :key="room.id"
            type="button"
            class="flex min-h-28 flex-col rounded-sm p-3 text-left ring-2 transition hover:brightness-95"
            :class="cardClass(room)"
            @click="openRoom(room)"
          >
            <div class="flex items-start justify-between gap-2">
              <span class="text-base font-semibold">Room {{ room.room_number }}</span>
              <Icon v-if="inHouse(room)" name="bed" class="text-sm opacity-80" />
              <Icon v-else-if="arrivingToday(room)" name="right-to-bracket" class="text-sm opacity-80" />
              <Icon v-else-if="departingToday(room)" name="right-from-bracket" class="text-sm opacity-80" />
            </div>
            <p class="mt-1 truncate text-xs" :class="subtleClass(room)">{{ typeName(room) }}</p>
            <p v-if="inHouse(room)" class="mt-2 truncate text-sm font-semibold">{{ surname(inHouse(room)?.guest ?? '') }}</p>
            <p class="mt-auto pt-2 text-xs font-semibold uppercase tracking-wide" :class="subtleClass(room)">
              {{ room.housekeeping_status ?? '—' }}
            </p>
          </button>
        </div>
      </div>

      <div v-if="roomsState === 'loading' && !rooms.length" class="flex justify-center py-14">
        <Spinner />
      </div>
      <p v-else-if="roomsState === 'error' && !rooms.length" class="py-12 text-center text-sm text-rose-800">{{ roomsError }}</p>
      <p v-else-if="!visibleRooms.length" class="py-12 text-center text-sm text-muted">
        {{ rooms.length ? 'No rooms match these filters.' : 'No rooms yet. Add them under Hotel configuration → Rooms.' }}
      </p>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-4 text-xs text-muted">
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-emerald-50 ring-1 ring-emerald-300" /> Clean</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-sky-50 ring-1 ring-sky-300" /> Inspected</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-amber-50 ring-1 ring-amber-300" /> Dirty</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-rose-50 ring-1 ring-rose-300" /> Out of service</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-emerald-900" /> Occupied</span>
      <span class="inline-flex items-center gap-2"><Icon name="right-to-bracket" /> Arrives today</span>
      <span class="inline-flex items-center gap-2"><Icon name="right-from-bracket" /> Leaves today</span>
      <span v-if="bookingsState === 'loading'" class="inline-flex items-center gap-2"><Spinner size="sm" /> Loading guests…</span>
      <span v-else-if="bookingsState === 'error'" class="text-rose-800">{{ bookingsError }}</span>
    </div>
  </section>

  <div v-if="selectedRoom" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" @click="selectedRoomId = null" />
  <aside
    v-if="selectedRoom"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl ring-1 ring-brand-line"
    role="dialog"
    aria-labelledby="room-title"
    @keydown.esc="selectedRoomId = null"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div>
        <h2 id="room-title" class="text-lg font-semibold text-ink">Room {{ selectedRoom.room_number }}</h2>
        <p class="mt-1 text-sm text-muted">{{ typeName(selectedRoom) }} · Floor {{ selectedRoom.floor ?? 'not set' }}</p>
      </div>
      <button
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="selectedRoomId = null"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <div class="px-6 pt-4">
      <div class="flex flex-wrap gap-2 text-xs">
        <span class="rounded-full bg-emerald-50 px-2 py-1 font-medium text-emerald-800 ring-1 ring-emerald-300">
          {{ selectedRoom.housekeeping_status ?? 'No status' }}
        </span>
        <span class="rounded-full bg-gray-100 px-2 py-1 text-ink/80 ring-1 ring-brand-line">
          {{ currentStay ? 'Occupied' : 'Vacant' }}
        </span>
      </div>

      <nav class="mt-4 flex gap-1 overflow-x-auto border-b border-brand-line" role="tablist">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          role="tab"
          :aria-selected="activeTab === tab.key"
          class="shrink-0 border-b-2 px-3 py-2 text-sm"
          :class="activeTab === tab.key ? 'border-brand font-medium text-brand' : 'border-transparent text-muted hover:text-ink'"
          @click="activeTab = tab.key"
        >
          {{ tab.label }}
        </button>
      </nav>
    </div>

    <div class="flex-1 overflow-y-auto p-6">
      <Alert :message="error" class="mb-4" />
      <template v-if="activeTab === 'status'">
        <h3 class="text-sm font-semibold text-ink">Housekeeping status</h3>
        <div class="mt-3 grid grid-cols-2 gap-3">
          <button
            v-for="status in housekeepingStatuses"
            :key="status"
            type="button"
            :disabled="savingStatus || selectedRoom.housekeeping_status === status"
            class="rounded-sm bg-white px-4 py-4 text-sm font-medium text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:cursor-not-allowed"
            @click="setHousekeeping(status)"
            :class="selectedRoom.housekeeping_status === status ? 'bg-emerald-50 ring-2 ring-emerald-700' : ''"
          >
            {{ status }}
            <span v-if="selectedRoom.housekeeping_status === status" class="block text-xs font-normal text-muted">Now</span>
          </button>
        </div>

        <h3 class="mt-6 text-sm font-semibold text-ink">Out of service</h3>
        <p class="mt-2 text-sm text-muted">{{ isOutOfService(selectedRoom) ? 'This room is out of service.' : 'This room is in service.' }}</p>
        <button
          type="button"
          :disabled="savingStatus"
          class="mt-3 rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:cursor-not-allowed disabled:opacity-50"
          @click="setHousekeeping(isOutOfService(selectedRoom) ? 'Dirty' : 'Out of Order')"
        >
          {{ isOutOfService(selectedRoom) ? 'Put back in service' : 'Take out of service' }}
        </button>
      </template>

      <template v-else-if="activeTab === 'now'">
        <h3 class="text-sm font-semibold text-ink">In the room now</h3>
        <section v-if="currentStay" class="mt-3 rounded-sm border border-brand-line p-6">
          <p class="text-lg font-semibold text-ink">{{ currentStay.guest }}</p>
          <p class="mt-1 text-sm text-muted">
            {{ shortDate(currentStay.arrival) }} to {{ shortDate(currentStay.departure) }} ·
            {{ dayDifference(currentStay.arrival, currentStay.departure) }} night(s) · {{ currentStay.adults }} adult(s)
          </p>
          <div class="mt-4 grid grid-cols-3 gap-2 text-sm">
            <div class="rounded-xs bg-gray-50 p-3">
              <p class="text-xs text-muted">Stay total</p>
              <p class="font-semibold text-ink">{{ money(currentStay.total) }}</p>
            </div>
            <div class="rounded-xs bg-gray-50 p-3">
              <p class="text-xs text-muted">Paid</p>
              <p class="font-semibold text-ink">{{ money(currentStay.advance) }}</p>
            </div>
            <div class="rounded-xs bg-gray-50 p-3">
              <p class="text-xs text-muted">Balance</p>
              <p class="font-semibold text-ink">{{ money(currentStay.total - currentStay.advance) }}</p>
            </div>
          </div>
          <div class="mt-4 flex flex-wrap gap-2">
            <button type="button" disabled title="Check-out is not built yet" class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
              Check out
            </button>
            <button type="button" disabled title="Folio and billing is not built yet" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
              Folio and billing
            </button>
            <button type="button" disabled title="Guest requests are not built yet" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
              Guest requests
            </button>
            <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="moveOpen = true">
              Move room
            </button>
          </div>
        </section>
        <p v-else class="mt-3 text-sm text-muted">This room is empty.</p>

        <h3 class="mt-6 text-sm font-semibold text-ink">Next arrival</h3>
        <p v-if="nextArrival" class="mt-2 text-sm text-ink">
          {{ nextArrival.guest }} · {{ shortDate(nextArrival.arrival) }} to {{ shortDate(nextArrival.departure) }}
        </p>
        <p v-else class="mt-2 text-sm text-muted">No arrival is booked into this room yet.</p>
      </template>

      <template v-else-if="activeTab === 'availability'">
        <ul v-if="roomStays.length" class="divide-y divide-brand-line">
          <li v-for="stay in roomStays" :key="stay.id" class="flex items-center justify-between gap-3 py-3 text-sm">
            <span class="font-medium text-ink">{{ stay.guest }}</span>
            <span class="text-right text-muted">
              {{ shortDate(stay.arrival) }} → {{ shortDate(stay.departure) }} · {{ stay.status }}
            </span>
          </li>
        </ul>
        <p v-else class="text-sm text-muted">No bookings for this room.</p>
      </template>

      <dl v-else-if="activeTab === 'details'" class="grid grid-cols-2 gap-4 text-sm">
        <div>
          <dt class="text-xs text-muted">Room number</dt>
          <dd class="font-medium text-ink">{{ selectedRoom.room_number }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Room type</dt>
          <dd class="font-medium text-ink">{{ typeName(selectedRoom) }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Floor</dt>
          <dd class="font-medium text-ink">{{ selectedRoom.floor ?? '—' }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Accessible</dt>
          <dd class="font-medium text-ink">{{ selectedRoom.accessible ? 'Yes' : 'No' }}</dd>
        </div>
        <div class="col-span-2">
          <dt class="text-xs text-muted">Accessibility features</dt>
          <dd class="text-ink">{{ selectedRoom.accessibility_features || '—' }}</dd>
        </div>
        <div class="col-span-2">
          <dt class="text-xs text-muted">Notes</dt>
          <dd class="text-ink">{{ selectedRoom.notes || '—' }}</dd>
        </div>
      </dl>

      <p v-else class="text-sm text-muted">This section is not built yet.</p>
    </div>
  </aside>

  <RoomTransferDialog
    v-if="moveOpen && currentStay && selectedRoom && workingProperty.id !== null"
    :property-id="workingProperty.id"
    :reservation-id="currentStay.id"
    :current-room="selectedRoom.room_number"
    @close="moveOpen = false"
    @transferred="onRoomMoved"
  />
</template>
