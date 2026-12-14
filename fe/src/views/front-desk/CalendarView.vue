<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { openNewBooking } from '@/lib/booking-form'
import { workingProperty } from '@/lib/properties'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const DAYS = 14

// Mirrors RoomAvailability::NOT_HOLDING on the server: these rows do not take a room.
const NOT_HOLDING_ROOMS = ['Cancelled', 'Checked Out', 'No Show', 'Waitlist', 'Inquiry', 'Quoted']

interface Room {
  id: number
  room_number: string
  room_type_id: number
  housekeeping_status: string | null
}

interface RoomType {
  id: number
  room_type_name: string
  base_price: number
}

interface Reservation {
  id: number
  guest: string
  room: string
  status: string
  arrival: string
  departure: string
}


const rooms = ref<Room[]>([])
const roomTypes = ref<RoomType[]>([])
const reservations = ref<Reservation[]>([])
const currency = ref('PHP')
const loaded = ref(false)
const loading = ref(false)
const error = ref('')

function isoDate(date: Date): string {
  const offset = date.getTimezoneOffset() * 60000
  return new Date(date.getTime() - offset).toISOString().slice(0, 10)
}

function addDays(iso: string, days: number): string {
  const date = new Date(`${iso}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + days)
  return date.toISOString().slice(0, 10)
}

const today = isoDate(new Date())
const start = ref(today)
watch(start, (value) => {
  if (!value) start.value = today
})

const days = computed(() => Array.from({ length: DAYS }, (_, index) => addDays(start.value, index)))

function longDate(date: string): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

const rangeLabel = computed(() => `Availability · ${longDate(days.value[0] ?? start.value)} – ${longDate(days.value[DAYS - 1] ?? start.value)}`)

function dayParts(date: string) {
  const parsed = new Date(`${date}T00:00:00Z`)
  return {
    weekday: parsed.toLocaleDateString('en-GB', { weekday: 'short', timeZone: 'UTC' }),
    day: parsed.getUTCDate(),
    weekend: parsed.getUTCDay() === 0 || parsed.getUTCDay() === 6,
  }
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value, maximumFractionDigits: 0 }).format(amount)
}

// Reservations list rows name the room they are in, or the room type while unassigned. Work out the type from either.
const reservationTypes = computed(() =>
  reservations.value
    .filter((reservation) => !NOT_HOLDING_ROOMS.includes(reservation.status))
    .map((reservation) => {
      const room = rooms.value.find((candidate) => candidate.room_number === reservation.room)
      const typeId = room?.room_type_id ?? roomTypes.value.find((roomType) => roomType.room_type_name === reservation.room)?.id ?? null
      return { typeId, arrival: reservation.arrival, departure: reservation.departure }
    }),
)

const rows = computed(() =>
  roomTypes.value.map((roomType) => {
    const physicalRooms = rooms.value.filter(
      (room) => room.room_type_id === roomType.id && room.housekeeping_status !== 'Out of Order',
    ).length

    const cells = days.value.map((day) => {
      const taken = reservationTypes.value.filter(
        (stay) => stay.typeId === roomType.id && stay.arrival <= day && stay.departure > day,
      ).length
      return { day, available: Math.max(physicalRooms - taken, 0) }
    })

    return { id: roomType.id, name: roomType.room_type_name, price: roomType.base_price, rooms: physicalRooms, cells }
  }),
)

function cellClass(available: number): string {
  if (available === 0) return 'bg-rose-50 text-rose-700 ring-rose-200'
  if (available === 1) return 'bg-amber-50 text-ink ring-amber-200'
  return 'bg-white text-ink ring-brand-line'
}

// A free cell starts a booking for that room type, one night from that day.
function bookCell(roomTypeId: number, day: string, available: number) {
  if (available === 0) return
  openNewBooking({ roomTypeId: String(roomTypeId), checkIn: day })
}

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  error.value = ''

  try {
    const base = `/properties/${workingProperty.id}`
    const [roomRes, typeRes, reservationRes, summaryRes] = await Promise.all([
      api.get<{ data: Room[] }>(`${base}/config/rooms`),
      api.get<{ data: RoomType[] }>(`${base}/config/room_types`),
      api.get<{ data: Reservation[] }>(`${base}/reservations`),
      api.get<{ data: HotelSummary }>(`${base}/summary`),
    ])
    rooms.value = roomRes.data.data
    roomTypes.value = typeRes.data.data
    reservations.value = reservationRes.data.data
    currency.value = summaryRes.data.data.property.currency
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
    loaded.value = true
  }
}

function shiftWindow(days: number) {
  start.value = addDays(start.value, days)
}

watch(() => workingProperty.id, load)
onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">{{ rangeLabel }}</h1>
        <p class="mt-1 text-sm text-muted">Click a free cell to start a booking.</p>
      </div>
      <div class="flex items-center gap-2">
        <button
          type="button"
          aria-label="Previous week"
          class="flex h-9 w-9 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line hover:bg-brand-soft"
          @click="shiftWindow(-7)"
        >
          <Icon name="chevron-left" />
        </button>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft"
          @click="start = today"
        >
          <Icon name="calendar-day" /> Today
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

    <div class="mt-6 overflow-x-auto">
      <div class="min-w-[60rem]">
        <div class="grid grid-cols-[13rem_repeat(14,minmax(4.5rem,1fr))] gap-px text-center text-xs">
          <div class="px-3 py-2 text-left text-muted">Room type</div>
          <div
            v-for="day in days"
            :key="day"
            class="rounded-xs px-1 py-2"
            :class="[day === today ? 'bg-emerald-50' : '', dayParts(day).weekend ? 'text-emerald-800' : 'text-muted']"
          >
            <p class="font-medium">{{ dayParts(day).weekday }}</p>
            <p class="text-sm font-semibold">{{ dayParts(day).day }}</p>
          </div>
        </div>

        <div
          v-for="row in rows"
          :key="row.id"
          class="mt-1 grid grid-cols-[13rem_repeat(14,minmax(4.5rem,1fr))] gap-px"
        >
          <div class="flex flex-col justify-center px-3 py-2">
            <span class="text-sm font-semibold text-ink">{{ row.name }}</span>
            <span class="text-xs text-muted">×{{ row.rooms }}</span>
          </div>
          <button
            v-for="cell in row.cells"
            :key="cell.day"
            type="button"
            :disabled="cell.available === 0"
            :title="cell.available === 0 ? 'No rooms free' : 'Start a booking for this night'"
            class="flex flex-col items-center justify-center rounded-xs px-1 py-2 ring-1 transition enabled:hover:brightness-95 disabled:cursor-not-allowed"
            :class="cellClass(cell.available)"
            @click="bookCell(row.id, cell.day, cell.available)"
          >
            <span class="text-base font-semibold">{{ cell.available }}</span>
            <span class="text-[0.65rem] text-muted">{{ money(row.price) }}</span>
          </button>
        </div>

        <p v-if="!rows.length" class="py-12 text-center text-sm text-muted">
          {{
            !loaded || loading
              ? 'Loading availability…'
              : 'No room types yet. Add them under Hotel configuration → Rooms.'
          }}
        </p>
      </div>
    </div>

    <p class="mt-4 text-xs text-muted">
      Number = rooms available · price = base nightly rate. Season and rate plan prices are not applied here yet.
    </p>
  </section>
</template>
