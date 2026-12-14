<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import type { Property } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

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
  tax_percent: number | null
}

interface Reservation {
  id: number
  room: string
  status: string
  arrival: string
  departure: string
}

interface TypeResult {
  id: number
  name: string
  free: number
  total: number
  basePrice: number
  taxPercent: number
}

interface PropertyResult {
  propertyId: number
  propertyName: string
  currency: string
  error: string | null
  types: TypeResult[]
}

interface TripStay {
  key: number
  propertyName: string
  roomTypeName: string
  checkIn: string
  checkOut: string
  nights: number
  adults: number
  children: number
  total: number
  currency: string
}

const today = isoDate(new Date())
const checkIn = ref(today)
const nights = ref(1)
const adults = ref(2)
const children = ref(0)

const searching = ref(false)
const searched = ref(false)
const error = ref('')
const results = ref<PropertyResult[]>([])
const trip = ref<TripStay[]>([])
let nextKey = 1

function isoDate(date: Date): string {
  const offset = date.getTimezoneOffset() * 60000
  return new Date(date.getTime() - offset).toISOString().slice(0, 10)
}

function addDays(iso: string, days: number): string {
  const date = new Date(`${iso}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + days)
  return date.toISOString().slice(0, 10)
}

function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

function money(amount: number, currency: string): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(amount)
}

// Price of one room for the whole stay, with tax, before any season or rate plan rules.
function stayTotal(type: TypeResult, stayNights: number): number {
  const before = type.basePrice * stayNights
  return Math.round((before + (before * type.taxPercent) / 100) * 100) / 100
}

async function searchProperty(property: Property, checkOut: string): Promise<PropertyResult> {
  const base = `/properties/${property.id}`
  const empty: PropertyResult = {
    propertyId: property.id,
    propertyName: property.property_name,
    currency: property.currency,
    error: null,
    types: [],
  }

  try {
    const [roomRes, typeRes, reservationRes] = await Promise.all([
      api.get<{ data: Room[] }>(`${base}/config/rooms`),
      api.get<{ data: RoomType[] }>(`${base}/config/room_types`),
      api.get<{ data: Reservation[] }>(`${base}/reservations`),
    ])
    const rooms = roomRes.data.data
    const roomTypes = typeRes.data.data
    // Waitlist, inquiry and quoted stays hold no room, so they do not count as taken.
    const stays = reservationRes.data.data.filter(
      (reservation) => !['Cancelled', 'Checked Out', 'No Show', 'Waitlist', 'Inquiry', 'Quoted'].includes(reservation.status),
    )

    // Reservations name a room number when assigned, or the room type name while unassigned.
    const typeIdOf = (reservation: Reservation): number | undefined =>
      rooms.find((room) => room.room_number === reservation.room)?.room_type_id ??
      roomTypes.find((roomType) => roomType.room_type_name === reservation.room)?.id

    const types = roomTypes.map((roomType): TypeResult => {
      const physical = rooms.filter((room) => room.room_type_id === roomType.id && room.housekeeping_status !== 'Out of Order').length
      const taken = stays.filter(
        (stay) => typeIdOf(stay) === roomType.id && stay.arrival < checkOut && stay.departure > checkIn.value,
      ).length
      return {
        id: roomType.id,
        name: roomType.room_type_name,
        free: Math.max(physical - taken, 0),
        total: physical,
        basePrice: roomType.base_price,
        taxPercent: roomType.tax_percent ?? 0,
      }
    })

    return { ...empty, types }
  } catch (e) {
    return { ...empty, error: errorMessage(e) }
  }
}

async function search() {
  if (!checkIn.value || nights.value < 1 || adults.value < 1 || workingProperty.list.length === 0) return
  searching.value = true
  searched.value = true
  error.value = ''

  const checkOut = addDays(checkIn.value, nights.value)
  results.value = await Promise.all(workingProperty.list.map((property) => searchProperty(property, checkOut)))
  searching.value = false
}

function addToTrip(result: PropertyResult, type: TypeResult) {
  if (type.free === 0) return
  trip.value.push({
    key: nextKey++,
    propertyName: result.propertyName,
    roomTypeName: type.name,
    checkIn: checkIn.value,
    checkOut: addDays(checkIn.value, nights.value),
    nights: nights.value,
    adults: adults.value,
    children: children.value,
    total: stayTotal(type, nights.value),
    currency: result.currency,
  })
}

function removeFromTrip(key: number) {
  trip.value = trip.value.filter((stay) => stay.key !== key)
}

const tripTotal = computed(() => {
  const currencies = [...new Set(trip.value.map((stay) => stay.currency))]
  if (currencies.length !== 1) return null
  return { amount: trip.value.reduce((sum, stay) => sum + stay.total, 0), currency: currencies[0] ?? 'PHP' }
})
</script>

<template>
  <Alert :message="error" />

  <header>
    <h1 class="text-lg font-semibold text-ink">Central reservations</h1>
    <p class="mt-1 text-sm text-muted">Find a room across every property you manage, and book into whichever has space.</p>
  </header>

  <form class="mt-6 rounded-sm bg-white p-6 ring-1 ring-brand-line" @submit.prevent="search">
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_1fr_auto] lg:items-end">
      <label class="block text-sm font-medium text-ink">
        Check-in
        <input v-model="checkIn" type="date" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </label>
      <label class="block text-sm font-medium text-ink">
        Nights
        <input v-model.number="nights" type="number" min="1" max="60" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </label>
      <label class="block text-sm font-medium text-ink">
        Adults
        <input v-model.number="adults" type="number" min="1" max="20" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </label>
      <label class="block text-sm font-medium text-ink">
        Children
        <input v-model.number="children" type="number" min="0" max="10" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </label>
      <button
        type="submit"
        :disabled="searching"
        class="inline-flex items-center justify-center gap-2 rounded-xs bg-brand px-6 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-60"
      >
        <Icon name="magnifying-glass" /> {{ searching ? 'Searching…' : 'Search' }}
      </button>
    </div>
  </form>

  <section v-if="searched" class="mt-6 space-y-4">
    <h2 class="text-sm font-semibold text-ink">Availability at your properties</h2>

    <p v-if="!results.length && !searching" class="rounded-sm bg-white p-8 text-center text-sm text-muted ring-1 ring-brand-line">
      No properties yet. Add one under Hotel configuration first.
    </p>

    <article v-for="result in results" :key="result.propertyId" class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <h3 class="text-sm font-semibold text-ink">{{ result.propertyName }}</h3>

      <p v-if="result.error" class="mt-3 text-sm text-red-700">{{ result.error }}</p>
      <p v-else-if="!result.types.length" class="mt-3 text-sm text-muted">No room types yet at this property.</p>

      <ul v-else class="mt-4 divide-y divide-brand-line">
        <li v-for="type in result.types" :key="type.id" class="flex flex-wrap items-center justify-between gap-4 py-3 text-sm">
          <div>
            <p class="font-medium text-ink">{{ type.name }}</p>
            <p class="text-xs text-muted">{{ type.free }} of {{ type.total }} free · {{ money(type.basePrice, result.currency) }} / night</p>
          </div>
          <div class="flex items-center gap-4">
            <span class="font-semibold text-ink">
              {{ money(stayTotal(type, nights), result.currency) }} <span class="text-xs font-normal text-muted">for {{ nights }} night(s)</span>
            </span>
            <button
              type="button"
              :disabled="type.free === 0"
              :title="type.free === 0 ? 'No rooms free' : 'Add this stay to the trip'"
              class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:cursor-not-allowed disabled:opacity-50"
              @click="addToTrip(result, type)"
            >
              Add to trip
            </button>
          </div>
        </li>
      </ul>
    </article>
  </section>

  <section class="mt-6 rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <h2 class="text-sm font-semibold text-ink">Trips</h2>
      <div class="flex items-center gap-2">
        <input
          disabled
          placeholder="Guest or ITN reference"
          title="Trip search is not built yet"
          class="w-64 rounded-xs bg-gray-50 px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed"
        />
      </div>
    </div>

    <ul v-if="trip.length" class="mt-4 divide-y divide-brand-line">
      <li v-for="stay in trip" :key="stay.key" class="flex flex-wrap items-center justify-between gap-4 py-3 text-sm">
        <div>
          <p class="font-medium text-ink">{{ stay.propertyName }} · {{ stay.roomTypeName }}</p>
          <p class="text-xs text-muted">
            {{ shortDate(stay.checkIn) }} → {{ shortDate(stay.checkOut) }} · {{ stay.nights }} night(s) · {{ stay.adults }} adult(s), {{ stay.children }} child(ren)
          </p>
        </div>
        <div class="flex items-center gap-4">
          <span class="font-semibold text-ink">{{ money(stay.total, stay.currency) }}</span>
          <button type="button" class="text-sm text-muted hover:text-ink" @click="removeFromTrip(stay.key)">Remove</button>
        </div>
      </li>
    </ul>
    <p v-else class="mt-8 text-center text-sm text-muted">No trips yet. Add stays from the search above.</p>

    <div v-if="trip.length" class="mt-4 flex flex-wrap items-center justify-between gap-4 border-t border-brand-line pt-4">
      <p class="text-sm text-muted">
        Trip total:
        <span class="font-semibold text-ink">{{ tripTotal ? money(tripTotal.amount, tripTotal.currency) : 'mixed currencies' }}</span>
      </p>
      <button
        type="button"
        disabled
        title="Booking a trip across properties is not built yet"
        class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
      >
        Book trip
      </button>
    </div>
  </section>
</template>
