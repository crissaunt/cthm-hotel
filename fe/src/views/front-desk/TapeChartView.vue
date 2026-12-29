<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { readPage, readPages } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import RoomTransferDialog from '@/components/RoomTransferDialog.vue'
import { isUnconfirmed, shortDate, UNCONFIRMED_STATUSES } from '@/lib/reservation-detail'
import { readInventory, type InventoryGrid } from '@/lib/inventory'

// Placeholders shown while the plan loads. Two shapes of bar a room, so the rows do not look like a pattern of real stays.
const LOADING_ROWS = 9
function loadingBar(index: number) {
  const from = (index * 17) % 45
  return { left: `${from + 2}%`, width: `${18 + ((index * 11) % 24)}%` }
}

// How many days the plan shows. The arrows move the window by the same number of days.
const VIEW_SIZES = [1, 3, 7, 15, 30] as const
const dayCount = ref<number>(15)
const SHOWN_STATUSES = [...UNCONFIRMED_STATUSES, 'Confirmed', 'Checked In', 'Checked Out']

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

// A room taken out of sale from its first night to its last, both included.
interface RoomBlock {
  id: number
  room_id: number
  reason: string
  from: string
  to: string
  status: string
  note: string | null
}

const rooms = ref<Room[]>([])
const blocks = ref<RoomBlock[]>([])
const roomTypes = ref<RoomType[]>([])
const bookings = ref<Booking[]>([])
// Rooms and bookings load from separate requests, so each part shows as soon as its own data is in.
type LoadState = 'loading' | 'ready' | 'error'
const roomsState = ref<LoadState>('loading')
const roomsError = ref('')
const bookingsState = ref<LoadState>('loading')
const bookingsError = ref('')
const anyLoading = computed(() => roomsState.value === 'loading' || bookingsState.value === 'loading')
// The plan opens on the hotel's business date, so the days are not drawn until it is known (or has failed to load).
const datesReady = ref(false)
const planReady = computed(() => datesReady.value && roomsState.value === 'ready')
const error = ref('')
const roomTypeFilter = ref('all')
const selected = ref<Booking | null>(null)
const showAutoAssign = ref(false)
const assigning = ref(false)
const timesSaving = ref(false)
// A change that failed, shown in the panel it was made in. Each panel starts without the last one's message.
const panelError = ref('')
const autoAssignEl = ref<HTMLElement | null>(null)
const stayEl = ref<HTMLElement | null>(null)
const arrivalTime = ref('')
const departureTime = ref('')

// The stay panel shows the times saved on the selected stay.
watch(selected, (booking) => {
  arrivalTime.value = booking?.planned_check_in ?? ''
  departureTime.value = booking?.planned_check_out ?? ''
})

// Focus goes into a panel when it opens, so Escape closes it.
watch([selected, showAutoAssign], () => {
  panelError.value = ''
  nextTick(() => (stayEl.value ?? autoAssignEl.value)?.focus())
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
// A guest due out on the business date itself leaves that day, so the bar ends there and the next arrival's bar can start.
function stayEnd(booking: Booking): string {
  if (booking.status === 'Checked In' && businessDate.value && booking.departure < businessDate.value) return addDays(businessDate.value, 1)
  return booking.departure
}

const days = computed(() => Array.from({ length: dayCount.value }, (_, index) => addDays(start.value, index)))

// The room column, then one column per day. Narrower day columns for the month view keep it readable.
const gridStyle = computed(() => {
  const minimum = dayCount.value >= 30 ? '2.75rem' : dayCount.value >= 15 ? '3.5rem' : '4rem'
  return { gridTemplateColumns: `11rem repeat(${dayCount.value}, minmax(${minimum}, 1fr))` }
})

function dayHeading(date: string): string {
  if (dayCount.value === 1) {
    return new Date(`${date}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
  }
  return dayLabel(date)
}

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
  const end = addDays(start.value, dayCount.value)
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

function blocksFor(room: Room): RoomBlock[] {
  const end = addDays(start.value, dayCount.value)
  return blocks.value.filter((block) => block.room_id === room.id && block.from < end && block.to >= start.value)
}

function blockTitle(block: RoomBlock): string {
  return `Blocked: ${block.reason}, ${block.from} to ${block.to}${block.note ? ` · ${block.note}` : ''}`
}

// Where a bar sits, from its first night to the day after its last night.
function barStyle(first: string, end: string) {
  const from = Math.max(dayDifference(start.value, first), 0)
  const to = Math.min(dayDifference(start.value, end), dayCount.value)
  const slot = 100 / dayCount.value
  return { left: `${from * slot}%`, width: `${(to - from) * slot}%` }
}

// Moving a room is offered for a guest who is in house, as the stay panel does.
const moveOpen = ref(false)
watch(moveOpen, (open) => {
  if (!open) nextTick(() => stayEl.value?.focus())
})

// The moved stay's room changed, so reload the chart and close the stay panel, which still shows the old room.
async function onRoomMoved() {
  moveOpen.value = false
  selected.value = null
  await load()
}

function barClass(status: string): string {
  if (status === 'Checked In') return 'bg-emerald-700 text-white'
  if (status === 'Checked Out') return 'bg-gray-200 text-ink'
  if (isUnconfirmed(status)) return 'bg-amber-100 text-amber-900'
  return 'bg-brand text-white'
}

// Whether a room can take a stay for all its nights, by the rule the server applies: no active block and no other booking
// on those nights, and no guest still checked in when the stay starts by the business date.
function roomIsFreeFor(room: Room, stay: Booking): boolean {
  const blocked = blocks.value.some((block) => block.room_id === room.id && block.from < stay.departure && block.to >= stay.arrival)
  if (blocked) return false

  return !bookings.value.some(
    (booking) =>
      booking.id !== stay.id &&
      booking.room === room.room_number &&
      (isUnconfirmed(booking.status) || ['Confirmed', 'Checked In'].includes(booking.status)) &&
      booking.arrival < stay.departure &&
      (booking.departure > stay.arrival || (booking.status === 'Checked In' && stay.arrival <= businessDate.value)),
  )
}

// On the business date the list also has guests due on an earlier day who are not in yet: they still need a room.
const isOverdue = (booking: Booking): boolean => businessDate.value !== '' && booking.arrival < businessDate.value
const isDue = (booking: Booking): boolean => booking.arrival === start.value || (start.value === businessDate.value && isOverdue(booking))

// Arrivals for the first day of the window that have no room yet. Their list row shows the room type name instead of a room number.
const arrivalPlan = computed(() => {
  const roomNumbers = new Set(rooms.value.map((room) => room.room_number))
  const typeIdByName = new Map(roomTypes.value.map((roomType) => [roomType.room_type_name, roomType.id]))
  const planned = new Set<number>()

  return bookings.value
    .filter((booking) => booking.status === 'Confirmed' && isDue(booking) && !roomNumbers.has(booking.room))
    // The guest who has waited longest gets the first choice of room.
    .sort((a, b) => a.arrival.localeCompare(b.arrival))
    .map((booking) => {
      const typeId = typeIdByName.get(booking.room)
      const free = rooms.value.filter(
        (candidate) =>
          candidate.room_type_id === typeId &&
          candidate.housekeeping_status !== 'Out of Order' &&
          !planned.has(candidate.id) &&
          roomIsFreeFor(candidate, booking),
      )
      // A clean room first. A dirty one is only a fallback, flagged for review, since the guest cannot move in until it is cleaned.
      const room = free.find((candidate) => candidate.housekeeping_status !== 'Dirty') ?? free[0] ?? null
      if (room) planned.add(room.id)
      return { booking, typeName: booking.room, room, review: room?.housekeeping_status === 'Dirty' }
    })
})

// Arrivals for that day with no room that are not confirmed: they cannot be given a room yet, so the list says so.
const unconfirmedArrivals = computed(() => {
  const roomNumbers = new Set(rooms.value.map((room) => room.room_number))
  return bookings.value.filter((booking) => isUnconfirmed(booking.status) && isDue(booking) && !roomNumbers.has(booking.room))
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
  panelError.value = ''
  try {
    await api.post(`/properties/${workingProperty.id}/reservations/room-assignments`, {
      assignments: suggestedAssignments.value,
    })
    showAutoAssign.value = false
    await load()
  } catch (e) {
    panelError.value = errorMessage(e)
  } finally {
    assigning.value = false
  }
}

async function saveTimes() {
  if (workingProperty.id === null || selected.value === null) return
  timesSaving.value = true
  panelError.value = ''
  try {
    await api.patch(`/properties/${workingProperty.id}/reservations/${selected.value.id}/times`, {
      planned_check_in_time: arrivalTime.value || null,
      planned_check_out_time: departureTime.value || null,
    })
    selected.value = null
    await load()
  } catch (e) {
    panelError.value = errorMessage(e)
  } finally {
    timesSaving.value = false
  }
}

// A refresh after a change keeps what is on screen; only the first load shows the spinner.
async function loadRooms() {
  const propertyId = workingProperty.id
  if (propertyId === null) return
  if (roomsState.value !== 'ready') roomsState.value = 'loading'
  roomsError.value = ''
  try {
    const base = `/properties/${propertyId}`
    await readPages<[{ data: Room[] }, { data: RoomType[] }, { data: RoomBlock[] }]>(
      [{ url: `${base}/config/rooms` }, { url: `${base}/config/room_types` }, { url: `${base}/room-blocks` }],
      (roomRes, typeRes, blockRes) => {
        // The user may have switched hotel while this was loading.
        if (propertyId !== workingProperty.id) return
        rooms.value = roomRes.data
        roomTypes.value = typeRes.data
        blocks.value = blockRes.data.filter((block) => block.status === 'Active')
        roomsState.value = 'ready'
      },
    )
  } catch (e) {
    if (propertyId !== workingProperty.id) return
    roomsError.value = errorMessage(e)
    roomsState.value = 'error'
  }
}

async function loadBookings() {
  const propertyId = workingProperty.id
  if (propertyId === null) return
  if (bookingsState.value !== 'ready') bookingsState.value = 'loading'
  bookingsError.value = ''
  try {
    await readPage<{ data: Booking[] }>(`/properties/${propertyId}/reservations`, (body) => {
      if (propertyId !== workingProperty.id) return
      bookings.value = body.data
      bookingsState.value = 'ready'
    })
  } catch (e) {
    if (propertyId !== workingProperty.id) return
    bookingsError.value = errorMessage(e)
    bookingsState.value = 'error'
  }
}

// The price and unassigned rows come from the server's inventory grid, the same counts the Booking Calendar shows.
const inventory = ref<InventoryGrid | null>(null)
const inventoryError = ref('')
const inventoryLoading = ref(true)
let inventoryRequest = 0

async function loadInventory() {
  if (workingProperty.id === null || !start.value) return
  const request = ++inventoryRequest
  inventoryLoading.value = true
  inventoryError.value = ''
  try {
    await readInventory(workingProperty.id, start.value, dayCount.value, (grid) => {
      if (request !== inventoryRequest) return
      inventory.value = grid
      inventoryLoading.value = false
    })
  } catch (e) {
    if (request === inventoryRequest) inventoryError.value = errorMessage(e)
  } finally {
    if (request === inventoryRequest) inventoryLoading.value = false
  }
}

watch([start, dayCount], () => void loadInventory())

// The default plan's nightly price and the stays with no room number yet, per room type and date.
const inventoryByType = computed(() => {
  const map = new Map<number, { plan: string; rates: Map<string, { rate: number; season: string | null }>; unassigned: Map<string, number> }>()
  for (const type of inventory.value?.room_types ?? []) {
    const row = type.rates[0]
    map.set(type.id, {
      plan: row?.name ?? 'Rate',
      rates: new Map((row?.nights ?? []).map((night) => [night.date, { rate: night.rate, season: night.season }])),
      unassigned: new Map(type.nights.map((night) => [night.date, night.unassigned])),
    })
  }
  return map
})

function formatRate(amount: number): string {
  return new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(amount)
}

// The business date sets the day the plan opens on, the first time it loads.
async function loadBusinessDate() {
  const propertyId = workingProperty.id
  if (propertyId === null) return
  try {
    await readPage<{ data: { business_date: string } }>(`/properties/${propertyId}/business-date`, (body) => {
      if (propertyId !== workingProperty.id) return
      // The plan opens on the business date, and follows it when the day has moved on since the last visit.
      const opened = !businessDate.value || start.value === businessDate.value
      const shown = start.value
      businessDate.value = body.data.business_date
      if (opened) start.value = businessDate.value
      datesReady.value = true
      // The prices are for the days on screen, so they wait for the date. A changed date loads them by itself.
      if (start.value === shown) void loadInventory()
    })
    if (propertyId !== workingProperty.id) return
  } catch (e) {
    if (propertyId !== workingProperty.id) return
    error.value = errorMessage(e)
    if (!datesReady.value) void loadInventory()
  }
  datesReady.value = true
}

function load() {
  void loadRooms()
  void loadBookings()
  void loadBusinessDate()
}

// Another hotel: nothing of the last one may stay on screen while the new one loads.
watch(
  () => workingProperty.id,
  () => {
    datesReady.value = false
    businessDate.value = ''
    roomsState.value = 'loading'
    bookingsState.value = 'loading'
    rooms.value = []
    bookings.value = []
    blocks.value = []
    inventory.value = null
    inventoryLoading.value = true
    selected.value = null
    void load()
  },
)
onMounted(load)
</script>

<template>
  <Alert class="rounded-lg!" :message="error" />
  <p role="status" class="sr-only">{{ anyLoading ? 'Loading the room plan' : '' }}</p>

  <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-center gap-3">
      <h1 class="text-2xl font-semibold tracking-tight text-ink">Room Plan</h1>
      <PageTutorialButton lesson="fd-tape-chart" />
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-3">
      <select data-tour="fd.plan.type"
        v-model="roomTypeFilter"
        aria-label="Room type"
        class="min-w-64 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">All room types</option>
        <option v-for="roomType in roomTypes" :key="roomType.id" :value="String(roomType.id)">
          {{ roomType.room_type_name }}
        </option>
      </select>

      <div data-tour="fd.plan.days" class="inline-flex rounded-lg bg-gray-100 p-1 text-sm" role="group" aria-label="Days shown">
        <button :data-tour="`fd.plan.days.${size}`"
          v-for="size in VIEW_SIZES"
          :key="size"
          type="button"
          :aria-pressed="dayCount === size"
          class="rounded-lg px-3 py-2"
          :class="dayCount === size ? 'bg-white font-medium text-brand shadow-sm' : 'text-ink hover:text-brand'"
          @click="dayCount = size"
        >
          {{ size === 1 ? '1 day' : `${size} days` }}
        </button>
      </div>

      <button data-tour="fd.plan.auto"
        type="button"
        class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100"
        @click="showAutoAssign = true"
      >
        Auto-assign arrivals
      </button>

      <div data-tour="fd.plan.window" class="ml-auto flex items-center gap-2">
        <button data-tour="fd.plan.back"
          type="button"
          :aria-label="`Back ${dayCount} ${dayCount === 1 ? 'day' : 'days'}`"
          class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-ink ring-1 ring-brand-line hover:bg-gray-100"
          @click="shiftWindow(-dayCount)"
        >
          <Icon name="chevron-left" />
        </button>
        <input data-tour="fd.plan.start"
          v-model="start"
          type="date"
          aria-label="Start date"
          class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
        <button data-tour="fd.plan.forward"
          type="button"
          :aria-label="`Forward ${dayCount} ${dayCount === 1 ? 'day' : 'days'}`"
          class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-ink ring-1 ring-brand-line hover:bg-gray-100"
          @click="shiftWindow(dayCount)"
        >
          <Icon name="chevron-right" />
        </button>
      </div>
    </div>

    <!-- Without its bookings every room looks free, so say so above the plan. -->
    <div v-if="bookingsState === 'error'" class="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-rose-50 px-4 py-3 text-sm text-rose-800" role="alert">
      <p><span class="font-semibold">The bookings did not load, so rooms may look free when they are not.</span> {{ bookingsError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="loadBookings">Try again</button>
    </div>

    <div data-tour="fd.plan.chart" class="mt-6 overflow-x-auto rounded-xl ring-1 ring-brand-line" :aria-busy="!planReady || bookingsState === 'loading'">
      <div class="w-max min-w-full">
        <div data-tour="fd.plan.header" class="grid border-b border-brand-line bg-gray-50 text-xs text-muted" :style="gridStyle">
          <div class="sticky left-0 z-10 border-r border-brand-line bg-gray-50 px-3 py-2 font-medium">Room</div>
          <div
            v-for="day in days"
            :key="day"
            class="border-l border-brand-line px-2 py-2 text-center"
            :class="datesReady && isWeekend(day) ? 'font-semibold text-brand' : 'font-medium'"
          >
            <span v-if="datesReady">{{ dayHeading(day) }}</span>
            <span v-else class="loading mx-auto block h-3 w-10 max-w-full" aria-hidden="true" />
          </div>
        </div>

        <!-- The shape of the plan while it loads: the same rows and heights, so nothing jumps when the rooms arrive. -->
        <div v-if="!planReady && roomsState !== 'error'" aria-hidden="true">
          <div class="flex h-8 items-center border-b border-brand-line bg-gray-50 px-3"><span class="loading h-3 w-40" /></div>
          <div v-for="row in LOADING_ROWS" :key="row" class="relative grid border-b border-brand-line last:border-0" :style="gridStyle">
            <div class="flex items-center gap-2 px-3 py-3"><span class="loading h-4 w-16" /><span class="loading h-3 w-10" /></div>
            <div v-for="day in days" :key="day" class="h-14 border-l border-brand-line" />
            <div class="absolute inset-y-0 left-[11rem] right-0"><span class="loading absolute top-1/2 h-8 -translate-y-1/2" :style="loadingBar(row)" /></div>
          </div>
        </div>

        <template v-for="group in planReady ? groups : []" :key="group.id">
          <div data-tour="fd.plan.group" class="border-b border-brand-line bg-gray-50 py-2 text-xs font-semibold text-ink/80">
            <span class="sticky left-3 inline-flex items-center gap-2">
            {{ group.name }}
            <span class="font-normal normal-case tracking-normal text-muted">{{ group.rooms.length }} rooms<template v-if="bookingsState === 'ready'"> · {{ group.inUse }} in use</template></span>
            </span>
          </div>

          <template v-if="inventoryByType.get(group.id) || inventoryLoading">
            <div data-tour="fd.plan.rate" class="grid border-b border-brand-line bg-white text-xs" :style="gridStyle">
              <div class="sticky left-0 z-10 border-r border-brand-line truncate bg-white px-3 py-2 text-muted" :title="`Nightly price before tax${inventoryByType.get(group.id) ? `, ${inventoryByType.get(group.id)!.plan}` : ''}`">
                Rate<template v-if="inventoryByType.get(group.id)"> · {{ inventoryByType.get(group.id)!.plan }}</template>
              </div>
              <div
                v-for="day in days"
                :key="day"
                class="border-l border-brand-line px-1 py-2 text-center tabular-nums"
                :class="inventoryByType.get(group.id)?.rates.get(day)?.season ? 'font-semibold text-brand' : 'text-ink'"
                :title="inventoryByType.get(group.id)?.rates.get(day)?.season ?? undefined"
              >
                <template v-if="inventoryByType.get(group.id)?.rates.has(day)">{{ formatRate(inventoryByType.get(group.id)!.rates.get(day)!.rate) }}</template>
                <!-- Days the prices are still coming for, on the first load and after a move to other dates. -->
                <span v-else-if="inventoryLoading" class="loading mx-auto my-0.5 block h-3 w-8 max-w-full" aria-hidden="true" />
              </div>
            </div>
            <div data-tour="fd.plan.unassigned" class="grid border-b border-brand-line bg-amber-50/40 text-xs" :style="gridStyle">
              <div class="sticky left-0 z-10 border-r border-brand-line bg-amber-50 px-3 py-2 text-muted" title="Bookings of this type that still need a room number">Unassigned</div>
              <div v-for="day in days" :key="day" class="min-h-8 border-l border-brand-line px-1 py-1.5 text-center">
                <span
                  v-if="(inventoryByType.get(group.id)?.unassigned.get(day) ?? 0) > 0"
                  class="inline-block min-w-6 rounded-full bg-amber-100 px-1.5 py-0.5 font-semibold text-amber-900 ring-1 ring-amber-300"
                >
                  {{ inventoryByType.get(group.id)!.unassigned.get(day) }}
                </span>
              </div>
            </div>
          </template>

          <div data-tour="fd.plan.room"
            v-for="(room, index) in group.rooms"
            :key="room.id"
            class="relative grid border-b border-brand-line last:border-0"
            :style="gridStyle"
          >
            <!-- Stays in view when the days scroll sideways, so a bar can always be traced to its room. -->
            <div class="sticky left-0 z-10 border-r border-brand-line flex items-center gap-2 bg-white px-3 py-3">
              <span class="font-semibold text-ink">Room {{ room.room_number }}</span>
              <span class="text-xs text-muted">{{ room.housekeeping_status ?? '—' }}</span>
            </div>
            <div
              v-for="day in days"
              :key="day"
              class="h-14 border-l border-brand-line"
              :class="isWeekend(day) ? 'bg-brand-soft/40' : ''"
            />

            <div class="pointer-events-none absolute inset-y-0 left-[11rem] right-0">
              <div data-tour="fd.plan.block"
                v-for="block in blocksFor(room)"
                :key="`block-${block.id}`"
                class="blocked pointer-events-auto absolute top-1/2 flex h-8 -translate-y-1/2 items-center overflow-hidden rounded-md px-2 text-xs font-medium text-ink ring-1 ring-gray-400"
                :style="barStyle(block.from, addDays(block.to, 1))"
                :title="blockTitle(block)"
              >
                <span class="truncate">Blocked: {{ block.reason }}</span>
              </div>
              <!-- Until the bookings are in, a room must not look free. -->
              <span v-if="bookingsState === 'loading' && !blocksFor(room).length" class="loading absolute top-1/2 h-8 -translate-y-1/2" :style="loadingBar(index + 1)" aria-hidden="true" />
              <button data-tour="fd.plan.booking"
                v-for="booking in bookingsFor(room)"
                :key="booking.id"
                type="button"
                class="pointer-events-auto absolute top-1/2 flex h-8 -translate-y-1/2 items-center overflow-hidden rounded-md px-2 text-left text-xs font-medium shadow-sm ring-1 ring-black/5 hover:brightness-110"
                :class="barClass(booking.status)"
                :style="barStyle(booking.arrival, stayEnd(booking))"
                :title="`${booking.guest} · ${booking.ref}${isUnconfirmed(booking.status) ? ` · ${booking.status}` : ''}`"
                @click="selected = booking"
              >
                <span class="truncate">{{ booking.guest }}</span>
              </button>
            </div>
          </div>
        </template>

        <div v-if="roomsState === 'error'" class="px-6 py-14 text-center text-sm" role="alert">
          <p class="font-semibold text-rose-800">The rooms did not load.</p>
          <p class="mt-1 text-muted">{{ roomsError }}</p>
          <button type="button" class="mt-4 rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="loadRooms">Try again</button>
        </div>
        <p v-else-if="planReady && !rooms.length" class="px-6 py-12 text-center text-sm text-muted">No rooms yet. Add them under Hotel configuration → Rooms.</p>
      </div>
    </div>

    <div data-tour="fd.plan.legend" class="mt-4 flex flex-wrap items-center gap-4 text-xs text-muted">
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-brand" /> Confirmed</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-amber-100 ring-1 ring-amber-300" /> Not confirmed</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-emerald-700" /> Checked in</span>
      <span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded bg-gray-200" /> Checked out</span>
      <span class="inline-flex items-center gap-2"><span class="blocked h-3 w-3 rounded ring-1 ring-gray-400" /> Blocked</span>
      <span v-if="inventoryError" class="text-rose-800">Prices and unassigned counts did not load: {{ inventoryError }}</span>
      <span class="inline-flex items-center gap-2"><span class="font-semibold text-brand">1,200</span> Season price</span>
      <span class="ml-auto">Click a booking to see its details.</span>
    </div>
  </section>

  <div v-if="showAutoAssign" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" />
  <aside data-tour="fd.plan.auto.panel"
    v-if="showAutoAssign"
    ref="autoAssignEl"
    tabindex="-1"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-sm flex-col bg-white shadow-2xl ring-1 ring-brand-line outline-none"
    role="dialog"
    aria-labelledby="auto-assign-title"
    @keydown.esc="showAutoAssign = false"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div>
        <h2 id="auto-assign-title" class="text-lg font-semibold text-ink">Auto-assign arrivals</h2>
        <p class="mt-1 text-sm text-muted">Suggested room plan for {{ shortDate(start) }}</p>
      </div>
      <button
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
        @click="showAutoAssign = false"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 overflow-y-auto p-6">
      <Alert class="rounded-lg!" :message="panelError" />
      <div v-if="anyLoading" class="flex justify-center py-10">
        <Spinner />
      </div>
      <template v-else-if="arrivalPlan.length">
        <ul class="divide-y divide-brand-line">
          <li v-for="item in arrivalPlan" :key="item.booking.id" class="py-3 text-sm">
            <p class="flex flex-wrap items-center gap-2 font-semibold text-ink">
              {{ item.booking.guest }}
              <span v-if="isOverdue(item.booking)" class="rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700 ring-1 ring-red-200">Overdue · {{ shortDate(item.booking.arrival) }}</span>
            </p>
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
          Each guest gets a free room of the type they booked. Special requests are not checked. "Review" means the room still has to be cleaned.
        </p>
      </template>

      <template v-else-if="!unconfirmedArrivals.length">
        <p class="text-sm text-ink">{{ start === businessDate ? 'Every arrival for this day, and every overdue one, already has a room.' : 'Every arrival for this day already has a room.' }}</p>
        <p class="mt-3 text-xs text-muted">
          Each guest gets a free room of the type they booked. Special requests are not checked. "Review" means the room still has to be cleaned.
        </p>
      </template>

      <section v-if="!anyLoading && unconfirmedArrivals.length" :class="{ 'mt-6': arrivalPlan.length }">
        <h3 class="text-sm font-semibold text-ink">Not confirmed yet</h3>
        <p class="mt-1 text-sm text-muted">Confirm these in Bookings before giving them a room.</p>
        <ul class="mt-2 divide-y divide-brand-line">
          <li v-for="booking in unconfirmedArrivals" :key="booking.id" class="py-3 text-sm">
            <p class="flex flex-wrap items-center gap-2 font-semibold text-ink">
              {{ booking.guest }}
              <span v-if="isOverdue(booking)" class="rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700 ring-1 ring-red-200">Overdue · {{ shortDate(booking.arrival) }}</span>
            </p>
            <p class="mt-1 text-muted">{{ booking.ref }} · {{ booking.room }} · {{ booking.status }}</p>
          </li>
        </ul>
      </section>
    </div>

    <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button data-tour="fd.plan.auto.assign"
        v-if="arrivalPlan.length"
        type="button"
        :disabled="assigning || suggestedAssignments.length === 0"
        :title="suggestedAssignments.length === 0 ? 'No arrival has a free room to suggest' : undefined"
        class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
        @click="assignSuggestedRooms"
      >
        {{ assigning ? 'Assigning…' : 'Assign suggested rooms' }}
      </button>
      <button data-tour="fd.plan.auto.close" type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="showAutoAssign = false">
        Close
      </button>
    </footer>
  </aside>

  <div v-if="selected" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" />
  <aside data-tour="fd.plan.stay"
    v-if="selected"
    ref="stayEl"
    tabindex="-1"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-sm flex-col bg-white shadow-2xl ring-1 ring-brand-line outline-none"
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
        class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
        @click="selected = null"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 space-y-4 overflow-y-auto p-6">
      <Alert class="rounded-lg!" :message="panelError" />
      <dl data-tour="fd.plan.stay.summary" class="grid grid-cols-3 gap-3 rounded-xl bg-gray-50 p-4 text-sm">
        <div>
          <dt class="text-xs text-muted">Room</dt>
          <dd class="font-semibold text-ink">{{ selected.room }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Check-in</dt>
          <dd class="font-semibold text-ink">{{ shortDate(selected.arrival) }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Check-out</dt>
          <dd class="font-semibold text-ink">{{ shortDate(selected.departure) }}</dd>
        </div>
      </dl>

      <p v-if="isUnconfirmed(selected.status)" class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-300">
        This booking is not confirmed yet. Open it in Bookings to confirm it.
      </p>

      <div class="grid grid-cols-2 gap-2">
        <button data-tour="fd.plan.stay.move"
          type="button"
          :disabled="selected.status !== 'Checked In'"
          :title="selected.status !== 'Checked In' ? 'Only a guest who is in house can move rooms' : undefined"
          class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
          @click="moveOpen = true"
        >
          Move room
        </button>
        <button data-tour="fd.plan.stay.dates" type="button" disabled title="Change dates from the booking in Bookings" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
          Change dates
        </button>
      </div>

      <button data-tour="fd.plan.stay.checkout"
        type="button"
        disabled
        title="Check guests out from Guests in Hotel"
        class="w-full rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
      >
        Check out
      </button>

      <section class="rounded-xl border border-brand-line p-4">
        <h3 class="text-sm font-semibold text-ink">Arrival / departure times</h3>
        <div class="mt-3 grid grid-cols-[1fr_auto_1fr_auto] items-center gap-2 text-sm">
          <input data-tour="fd.plan.stay.arrival" v-model="arrivalTime" type="time" aria-label="Arrival time" class="rounded-lg bg-white px-3 py-2 text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          <span class="text-muted">to</span>
          <input data-tour="fd.plan.stay.departure" v-model="departureTime" type="time" aria-label="Departure time" class="rounded-lg bg-white px-3 py-2 text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          <button data-tour="fd.plan.stay.set"
            type="button"
            :disabled="timesSaving"
            class="rounded-lg bg-white px-3 py-2 text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
            @click="saveTimes"
          >
            {{ timesSaving ? 'Saving…' : 'Set' }}
          </button>
        </div>
        <p class="mt-3 text-xs text-muted">Leave a time empty to clear it.</p>
      </section>
    </div>

    <footer class="flex items-center justify-between border-t border-brand-line px-6 py-4">
      <button data-tour="fd.plan.stay.open" type="button" disabled title="Find this booking in Bookings" class="inline-flex items-center gap-2 text-sm text-brand disabled:cursor-not-allowed disabled:opacity-50">
        Open reservation
      </button>
      <button data-tour="fd.plan.stay.close" type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="selected = null">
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

<style scoped>
/* Stripes set a blocked room apart from a booking without relying on colour. */
.blocked {
  background-image: repeating-linear-gradient(45deg, #e5e7eb 0 6px, #f9fafb 6px 12px);
}

/* A placeholder for something still loading. Pale purple, since grey bars mean checked out. */
.loading {
  border-radius: 2px;
  background-color: var(--color-brand-line);
  animation: loading 1.4s ease-in-out infinite;
}

@keyframes loading {
  50% {
    opacity: 0.45;
  }
}

@media (prefers-reduced-motion: reduce) {
  .loading {
    animation: none;
  }
}
</style>
