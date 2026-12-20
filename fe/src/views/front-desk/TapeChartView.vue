<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import RoomTransferDialog from '@/components/RoomTransferDialog.vue'

const DAYS = 14
const SHOWN_STATUSES = ['Confirmed', 'Checked In', 'Checked Out']

interface Room {
  id: number
  room_number: string
  room_type_id: number
  housekeeping_status: string | null
  occupancy_status: string | null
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
  planned_check_in: string | null
  planned_check_out: string | null
}

const rooms = ref<Room[]>([])
const roomTypes = ref<RoomType[]>([])
const bookings = ref<Booking[]>([])
// Rooms and bookings load from separate requests, so each part shows as soon as its own data is in.
type LoadState = 'loading' | 'ready' | 'error'
const roomsState = ref<LoadState>('loading')
const roomsError = ref('')
const bookingsState = ref<LoadState>('loading')
const bookingsError = ref('')
const anyLoading = computed(() => roomsState.value === 'loading' || bookingsState.value === 'loading')
const error = ref('')
const roomTypeFilter = ref('all')
const selected = ref<Booking | null>(null)
const showAutoAssign = ref(false)
const assigning = ref(false)
const timesSaving = ref(false)
const arrivalTime = ref('')
const departureTime = ref('')

// The stay panel shows the times saved on the selected stay.
watch(selected, (booking) => {
  arrivalTime.value = booking?.planned_check_in ?? ''
  departureTime.value = booking?.planned_check_out ?? ''
})

function isoDate(date: Date): string {
  const offset = date.getTimezoneOffset() * 60000
  return new Date(date.getTime() - offset).toISOString().slice(0, 10)
}

function addDays(iso: string, days: number): string {
  const date = new Date(`${iso}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + days)
  return date.toISOString().slice(0, 10)
}

function dayDifference(from: string, to: string): number {
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000)
}

// The hotel's business date. The plan opens on it, and a cleared date picker goes back to it.
const businessDate = ref('')
const start = ref(isoDate(new Date()))
watch(start, (value) => {
  if (!value) start.value = businessDate.value || isoDate(new Date())
})

// A guest still checked in after their departure date keeps the room until checked out, so their stay runs to the business date at least.
function stayEnd(booking: Booking): string {
  if (booking.status === 'Checked In' && businessDate.value && booking.departure <= businessDate.value) return addDays(businessDate.value, 1)
  return booking.departure
}

const days = computed(() => Array.from({ length: DAYS }, (_, index) => addDays(start.value, index)))

function dayLabel(date: string): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', timeZone: 'UTC' })
}

function isWeekend(date: string): boolean {
  const weekday = new Date(`${date}T00:00:00Z`).getUTCDay()
  return weekday === 0 || weekday === 6
}

function shiftWindow(days: number) {
  start.value = addDays(start.value, days)
}

// Bookings that overlap the visible window, keyed by room number (the reservations list identifies rooms by number).
const bookingsByRoom = computed(() => {
  const end = addDays(start.value, DAYS)
  const map = new Map<string, Booking[]>()
  for (const booking of bookings.value) {
    if (!SHOWN_STATUSES.includes(booking.status)) continue
    if (booking.arrival >= end || stayEnd(booking) <= start.value) continue
    const list = map.get(booking.room) ?? []
    list.push(booking)
    map.set(booking.room, list)
  }
  return map
})

function bookingsFor(room: Room): Booking[] {
  return bookingsByRoom.value.get(room.room_number) ?? []
}

function barStyle(booking: Booking) {
  const from = Math.max(dayDifference(start.value, booking.arrival), 0)
  const to = Math.min(dayDifference(start.value, stayEnd(booking)), DAYS)
  const slot = 100 / DAYS
  return { left: `${from * slot}%`, width: `${(to - from) * slot}%` }
}

// Moving a room is offered for a guest who is in house, as the stay panel and the room board both do.
const moveOpen = ref(false)

// The moved stay's room changed, so reload the chart and close the stay panel, which still shows the old room.
async function onRoomMoved() {
  moveOpen.value = false
  selected.value = null
  await load()
}

function barClass(status: string): string {
  if (status === 'Checked In') return 'bg-emerald-700 text-white'
  if (status === 'Checked Out') return 'bg-gray-200 text-ink'
  return 'bg-brand text-white'
}

// A room is busy on a day when a confirmed or checked-in stay covers that night, counting a guest who has not left yet.
function roomIsBusyOn(roomNumber: string, day: string): boolean {
  return bookings.value.some(
    (booking) =>
      booking.room === roomNumber &&
      ['Confirmed', 'Checked In'].includes(booking.status) &&
      booking.arrival <= day &&
      stayEnd(booking) > day,
  )
}

// Arrivals for the first day of the window that have no room yet. Their list row shows the room type name instead of a room number.
const arrivalPlan = computed(() => {
  const day = start.value
  const roomNumbers = new Set(rooms.value.map((room) => room.room_number))
  const typeIdByName = new Map(roomTypes.value.map((roomType) => [roomType.room_type_name, roomType.id]))
  const planned = new Set<number>()

  return bookings.value
    .filter((booking) => booking.status === 'Confirmed' && booking.arrival === day && !roomNumbers.has(booking.room))
    .map((booking) => {
      const typeId = typeIdByName.get(booking.room)
      const free = rooms.value.filter(
        (candidate) =>
          candidate.room_type_id === typeId &&
          candidate.housekeeping_status !== 'Out of Order' &&
          !planned.has(candidate.id) &&
          !roomIsBusyOn(candidate.room_number, day),
      )
      // A clean room first. A dirty one is only a fallback, flagged for review, since the guest cannot move in until it is cleaned.
      const room = free.find((candidate) => candidate.housekeeping_status !== 'Dirty') ?? free[0] ?? null
      if (room) planned.add(room.id)
      return { booking, typeName: booking.room, room, review: room?.housekeeping_status === 'Dirty' }
    })
})

const groups = computed(() => {
  const names = new Map(roomTypes.value.map((roomType) => [roomType.id, roomType.room_type_name]))
  const byType = new Map<number, Room[]>()

  for (const room of rooms.value) {
    if (roomTypeFilter.value !== 'all' && String(room.room_type_id) !== roomTypeFilter.value) continue
    const list = byType.get(room.room_type_id) ?? []
    list.push(room)
    byType.set(room.room_type_id, list)
  }

  return [...byType.entries()].map(([typeId, list]) => ({
    id: typeId,
    name: names.get(typeId) ?? 'Unknown room type',
    rooms: list,
    inUse: list.filter((room) => bookingsFor(room).some((booking) => booking.status === 'Checked In')).length,
  }))
})

// Every arrival that has a suggested room, as the API expects it.
const suggestedAssignments = computed(() =>
  arrivalPlan.value.flatMap((item) => (item.room ? [{ reservation_id: item.booking.id, room_id: item.room.id }] : [])),
)

async function assignSuggestedRooms() {
  if (workingProperty.id === null || suggestedAssignments.value.length === 0) return
  assigning.value = true
  error.value = ''
  try {
    await api.post(`/properties/${workingProperty.id}/reservations/room-assignments`, {
      assignments: suggestedAssignments.value,
    })
    showAutoAssign.value = false
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    assigning.value = false
  }
}

async function saveTimes() {
  if (workingProperty.id === null || selected.value === null) return
  timesSaving.value = true
  error.value = ''
  try {
    await api.patch(`/properties/${workingProperty.id}/reservations/${selected.value.id}/times`, {
      planned_check_in_time: arrivalTime.value || null,
      planned_check_out_time: departureTime.value || null,
    })
    selected.value = null
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    timesSaving.value = false
  }
}

// A refresh after a change keeps what is on screen; only the first load shows the spinner.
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

// The business date sets the day the plan opens on, the first time it loads.
async function loadBusinessDate() {
  if (workingProperty.id === null) return
  try {
    const res = await api.get<{ data: { business_date: string } }>(`/properties/${workingProperty.id}/business-date`)
    const firstLoad = !businessDate.value
    businessDate.value = res.data.data.business_date
    if (firstLoad) start.value = businessDate.value
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function load() {
  void loadBusinessDate()
  void loadRooms()
  void loadBookings()
}

watch(() => workingProperty.id, load)
onMounted(load)
</script>

<template>
  <Alert :message="error" />
  <p role="status" class="sr-only">{{ anyLoading ? 'Loading the tape chart' : '' }}</p>

  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <h1 class="text-lg font-semibold text-ink">Tape chart</h1>

    <div class="mt-4 flex flex-wrap items-center gap-3">
      <select
        v-model="roomTypeFilter"
        aria-label="Room type"
        class="min-w-64 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">All room types</option>
        <option v-for="roomType in roomTypes" :key="roomType.id" :value="String(roomType.id)">
          {{ roomType.room_type_name }}
        </option>
      </select>

      <div class="inline-flex rounded-xs bg-gray-100 p-1 text-sm">
        <button type="button" aria-pressed="true" class="rounded-xs bg-white px-3 py-2 font-medium text-brand shadow-sm">
          Days
        </button>
        <button type="button" disabled title="Hourly view is not built yet" class="rounded-xs px-3 py-2 text-muted disabled:cursor-not-allowed">
          Hourly
        </button>
      </div>

      <button
        type="button"
        class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft"
        @click="showAutoAssign = true"
      >
        Auto-assign arrivals
      </button>

      <div class="ml-auto flex items-center gap-2">
        <button
          type="button"
          aria-label="Previous week"
          class="flex h-9 w-9 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line hover:bg-brand-soft"
          @click="shiftWindow(-7)"
        >
          <Icon name="chevron-left" />
        </button>
        <input
          v-model="start"
          type="date"
          aria-label="Start date"
          class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
        <button
          type="button"
          aria-label="Next week"
          class="flex h-9 w-9 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line hover:bg-brand-soft"
          @click="shiftWindow(7)"
        >
          <Icon name="chevron-right" />
        </button>
      </div>
    </div>

    <div class="mt-6 overflow-x-auto rounded-sm ring-1 ring-brand-line">
      <div class="min-w-[60rem]">
        <div class="grid grid-cols-[11rem_repeat(14,minmax(4rem,1fr))] border-b border-brand-line bg-gray-50 text-xs text-muted">
          <div class="px-3 py-2 font-medium">Room</div>
          <div
            v-for="day in days"
            :key="day"
            class="border-l border-brand-line px-2 py-2 text-center"
            :class="isWeekend(day) ? 'font-semibold text-brand' : 'font-medium'"
          >
            {{ dayLabel(day) }}
          </div>
        </div>

        <template v-for="group in groups" :key="group.id">
          <div class="flex items-center gap-2 border-b border-brand-line bg-gray-50 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-ink/80">
            {{ group.name }}
            <span class="font-normal normal-case tracking-normal text-muted">{{ group.rooms.length }} rooms · {{ group.inUse }} in use</span>
          </div>

          <div
            v-for="room in group.rooms"
            :key="room.id"
            class="relative grid grid-cols-[11rem_repeat(14,minmax(4rem,1fr))] border-b border-brand-line last:border-0"
          >
            <div class="flex items-center gap-2 px-3 py-3">
              <span class="font-semibold text-ink">Room {{ room.room_number }}</span>
              <span class="text-xs uppercase tracking-wide text-muted">{{ room.housekeeping_status ?? '—' }}</span>
            </div>
            <div
              v-for="day in days"
              :key="day"
              class="h-14 border-l border-brand-line"
              :class="isWeekend(day) ? 'bg-brand-soft/40' : ''"
            />

            <div class="pointer-events-none absolute inset-y-0 left-[11rem] right-0">
              <button
                v-for="booking in bookingsFor(room)"
                :key="booking.id"
                type="button"
                class="pointer-events-auto absolute top-1/2 flex h-8 -translate-y-1/2 items-center overflow-hidden rounded-xs px-2 text-left text-xs font-medium shadow-sm ring-1 ring-black/5 hover:brightness-110"
                :class="barClass(booking.status)"
                :style="barStyle(booking)"
                :title="`${booking.guest} · ${booking.ref}`"
                @click="selected = booking"
              >
                <span class="truncate">{{ booking.guest }}</span>
              </button>
            </div>
          </div>
        </template>

        <div v-if="roomsState === 'loading' && !rooms.length" class="flex justify-center py-14">
          <Spinner />
        </div>
        <p v-else-if="roomsState === 'error'" class="px-6 py-12 text-center text-sm text-rose-800">{{ roomsError }}</p>
        <p v-else-if="!rooms.length" class="px-6 py-12 text-center text-sm text-muted">No rooms yet. Add them under Hotel configuration → Rooms.</p>
      </div>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-4 text-xs text-muted">
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-brand" /> Confirmed</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-emerald-700" /> Checked in</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-gray-200" /> Checked out</span>
      <span v-if="bookingsState === 'loading'" class="inline-flex items-center gap-2"><Spinner size="sm" /> Loading bookings…</span>
      <span v-else-if="bookingsState === 'error'" class="text-rose-800">{{ bookingsError }}</span>
      <span class="ml-auto">Click a booking to see its details.</span>
    </div>
  </section>

  <div v-if="showAutoAssign" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" @click="showAutoAssign = false" />
  <aside
    v-if="showAutoAssign"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-sm flex-col bg-white shadow-2xl ring-1 ring-brand-line"
    role="dialog"
    aria-labelledby="auto-assign-title"
    @keydown.esc="showAutoAssign = false"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div>
        <h2 id="auto-assign-title" class="text-lg font-semibold text-ink">Auto-assign arrivals</h2>
        <p class="mt-1 text-sm text-muted">Suggested room plan for {{ start }}</p>
      </div>
      <button
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="showAutoAssign = false"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 overflow-y-auto p-6">
      <Alert :message="error" class="mb-4" />
      <div v-if="anyLoading" class="flex justify-center py-10">
        <Spinner />
      </div>
      <template v-else-if="arrivalPlan.length">
        <ul class="divide-y divide-brand-line">
          <li v-for="item in arrivalPlan" :key="item.booking.id" class="py-3 text-sm">
            <p class="font-semibold text-ink">{{ item.booking.guest }}</p>
            <p class="mt-1 text-muted">{{ item.booking.ref }} · {{ item.typeName }}</p>
            <p class="mt-1" :class="item.room ? 'text-ink' : 'text-red-700'">
              {{ item.room ? `Suggested: Room ${item.room.room_number}` : 'No free room of this type' }}
              <span v-if="item.review" class="ml-2 rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200">
                Review: room is dirty, clean it before check-in
              </span>
            </p>
          </li>
        </ul>
        <p class="mt-4 text-xs text-muted">
          Rooms are matched to each guest's type and preferences. Assigning places them now; "Review" flags a choice worth a second look.
        </p>
      </template>

      <template v-else>
        <p class="text-sm text-ink">Every arrival for this day already has a room.</p>
        <p class="mt-3 text-xs text-muted">
          Rooms are matched to each guest's type and preferences. Assigning places them now; "Review" flags a choice worth a second look.
        </p>
      </template>
    </div>

    <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button
        v-if="arrivalPlan.length"
        type="button"
        :disabled="assigning || suggestedAssignments.length === 0"
        :title="suggestedAssignments.length === 0 ? 'No arrival has a free room to suggest' : undefined"
        class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
        @click="assignSuggestedRooms"
      >
        {{ assigning ? 'Assigning…' : 'Assign suggested rooms' }}
      </button>
      <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="showAutoAssign = false">
        Close
      </button>
    </footer>
  </aside>

  <div v-if="selected" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" @click="selected = null" />
  <aside
    v-if="selected"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-sm flex-col bg-white shadow-2xl ring-1 ring-brand-line"
    role="dialog"
    aria-labelledby="stay-title"
    @keydown.esc="selected = null"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div>
        <h2 id="stay-title" class="text-lg font-semibold text-ink">{{ selected.guest }}</h2>
        <p class="mt-1 text-sm text-muted">{{ selected.ref }} · {{ selected.status }}</p>
      </div>
      <button
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="selected = null"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 space-y-4 overflow-y-auto p-6">
      <Alert :message="error" />
      <dl class="grid grid-cols-3 gap-3 rounded-sm bg-gray-50 p-4 text-sm">
        <div>
          <dt class="text-xs text-muted">Room</dt>
          <dd class="font-semibold text-ink">{{ selected.room }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Check-in</dt>
          <dd class="font-semibold text-ink">{{ selected.arrival }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Check-out</dt>
          <dd class="font-semibold text-ink">{{ selected.departure }}</dd>
        </div>
      </dl>

      <div class="grid grid-cols-2 gap-2">
        <button
          type="button"
          :disabled="selected.status !== 'Checked In'"
          :title="selected.status !== 'Checked In' ? 'Only a guest who is in house can move rooms' : undefined"
          class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:cursor-not-allowed disabled:opacity-50"
          @click="moveOpen = true"
        >
          Move room
        </button>
        <button type="button" disabled title="Changing dates is not built yet" class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
          Change dates
        </button>
      </div>

      <button
        type="button"
        disabled
        title="Check-out is not built yet"
        class="w-full rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
      >
        Check out
      </button>

      <section class="rounded-sm border border-brand-line p-4">
        <h3 class="text-sm font-semibold text-ink">Arrival / departure times</h3>
        <div class="mt-3 grid grid-cols-[1fr_auto_1fr_auto] items-center gap-2 text-sm">
          <input v-model="arrivalTime" type="time" aria-label="Arrival time" class="rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          <span class="text-muted">to</span>
          <input v-model="departureTime" type="time" aria-label="Departure time" class="rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          <button
            type="button"
            :disabled="timesSaving"
            class="rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:cursor-not-allowed disabled:opacity-50"
            @click="saveTimes"
          >
            {{ timesSaving ? 'Saving…' : 'Set' }}
          </button>
        </div>
        <p class="mt-3 text-xs text-muted">Leave a time empty to clear it.</p>
      </section>
    </div>

    <footer class="flex items-center justify-between border-t border-brand-line px-6 py-4">
      <button type="button" disabled title="Opening reservations is not built yet" class="inline-flex items-center gap-2 text-sm text-brand disabled:cursor-not-allowed disabled:opacity-50">
        Open reservation
      </button>
      <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="selected = null">
        Close
      </button>
    </footer>
  </aside>

  <RoomTransferDialog
    v-if="moveOpen && selected && workingProperty.id !== null"
    :property-id="workingProperty.id"
    :reservation-id="selected.id"
    :current-room="selected.room"
    @close="moveOpen = false"
    @transferred="onRoomMoved"
  />
</template>
