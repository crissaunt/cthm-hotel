<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { openNewBooking } from '@/lib/booking-form'
import { workingProperty } from '@/lib/properties'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import ReservationDetailPanel from '@/components/ReservationDetailPanel.vue'

interface Reservation {
  id: number
  ref: string
  guest: string
  room: string
  arrival: string
  departure: string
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

interface JourneyEvent {
  key: string
  reservationId: number
  date: string
  title: string
  detail: string
  tone: Tone
}

type Tone = 'stayed' | 'inhouse' | 'upcoming' | 'cancelled'

const toneDot: Record<Tone, string> = {
  stayed: 'bg-emerald-900',
  inhouse: 'bg-emerald-500',
  upcoming: 'bg-sky-500',
  cancelled: 'bg-rose-400',
}

const toneLabel: Record<Tone, string> = {
  stayed: 'stayed',
  inhouse: 'in-house',
  upcoming: 'upcoming',
  cancelled: 'cancelled',
}

const route = useRoute()
const router = useRouter()

const guestList = ref<Guest[]>([])
const currency = ref('PHP')
const loaded = ref(false)
const loading = ref(false)
const error = ref('')
const search = ref('')

function dayDifference(from: string, to: string): number {
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000)
}

function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
}

// Guests come from the server, already grouped by name plus email or phone, so people sharing a phone stay apart. Biggest lifetime value first.
const guests = computed<Guest[]>(() => [...guestList.value].sort((a, b) => lifetime(b) - lifetime(a)))

function activeStays(guest: Guest): Reservation[] {
  return guest.reservations.filter((reservation) => reservation.status !== 'Cancelled')
}

function stayCount(guest: Guest): number {
  return guest.reservations.filter((reservation) => ['Checked In', 'Checked Out'].includes(reservation.status)).length
}

function nightCount(guest: Guest): number {
  return activeStays(guest).reduce((sum, reservation) => sum + dayDifference(reservation.arrival, reservation.departure), 0)
}

function lifetime(guest: Guest): number {
  return activeStays(guest).reduce((sum, reservation) => sum + reservation.total, 0)
}

function lastStay(guest: Guest): string | null {
  const departures = activeStays(guest).map((reservation) => reservation.departure).sort()
  return departures[departures.length - 1] ?? null
}

const filteredGuests = computed(() => {
  const term = search.value.trim().toLowerCase()
  return term
    ? guests.value.filter((guest) => [guest.name, guest.phone ?? '', guest.email ?? ''].some((field) => field.toLowerCase().includes(term)))
    : guests.value
})

// The reservation whose sidebar is open, picked from a Journey row.
const selectedReservationId = ref<number | null>(null)

const selectedKey = computed(() => (typeof route.query.guest === 'string' ? route.query.guest : null))
const selectedGuest = computed(() => guests.value.find((guest) => guest.key === selectedKey.value) ?? null)

function openGuest(guest: Guest) {
  router.push({ query: { guest: guest.key } })
}

function closeGuest() {
  router.push({ query: {} })
}

function toneOf(reservation: Reservation): Tone {
  if (reservation.status === 'Cancelled') return 'cancelled'
  if (reservation.status === 'Checked In') return 'inhouse'
  if (reservation.status === 'Checked Out') return 'stayed'
  return 'upcoming'
}

function journey(guest: Guest): JourneyEvent[] {
  return guest.reservations
    .flatMap((reservation): JourneyEvent[] => {
      const stay = `${reservation.ref} · ${shortDate(reservation.arrival)} → ${shortDate(reservation.departure)}`
      if (reservation.status === 'Checked Out') {
        return [
          { key: `${reservation.id}-in`, date: reservation.arrival, title: `Checked in · ${reservation.room}`, detail: stay, reservationId: reservation.id, tone: 'stayed' },
          { key: `${reservation.id}-out`, date: reservation.departure, title: `Checked out · ${reservation.room}`, detail: stay, reservationId: reservation.id, tone: 'stayed' },
        ]
      }
      if (reservation.status === 'Checked In') {
        return [{ key: `${reservation.id}-in`, date: reservation.arrival, title: `Checked in · ${reservation.room}`, detail: stay, reservationId: reservation.id, tone: 'inhouse' }]
      }
      if (reservation.status === 'Cancelled') {
        return [{ key: `${reservation.id}-cancel`, date: reservation.arrival, title: 'Booking cancelled', detail: stay, reservationId: reservation.id, tone: 'cancelled' }]
      }
      return [{ key: `${reservation.id}-upcoming`, date: reservation.arrival, title: `Upcoming stay · ${reservation.room}`, detail: stay, reservationId: reservation.id, tone: 'upcoming' }]
    })
    .sort((a, b) => b.date.localeCompare(a.date))
}

// Share of each status across this guest's bookings, for the progress bar.
function statusMix(guest: Guest): { tone: Tone; percent: number }[] {
  const total = guest.reservations.length
  const tones: Tone[] = ['stayed', 'inhouse', 'upcoming', 'cancelled']
  return tones
    .map((tone) => ({ tone, count: guest.reservations.filter((reservation) => toneOf(reservation) === tone).length }))
    .filter((segment) => segment.count > 0)
    .map((segment) => ({ tone: segment.tone, percent: (segment.count / total) * 100 }))
}

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  error.value = ''

  try {
    const base = `/properties/${workingProperty.id}`
    const [guestRes, summaryRes] = await Promise.all([
      api.get<{ data: Guest[] }>(`${base}/guests`),
      api.get<{ data: HotelSummary }>(`${base}/summary`),
    ])
    guestList.value = guestRes.data.data
    currency.value = summaryRes.data.data.property.currency
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
    loaded.value = true
  }
}

watch(() => workingProperty.id, load)
onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <!-- Guest profile -->
  <template v-if="selectedKey">
    <button type="button" class="mb-4 inline-flex items-center gap-2 text-sm text-muted hover:text-ink" @click="closeGuest">
      <Icon name="chevron-left" /> All guests
    </button>

    <p v-if="!selectedGuest" class="rounded-sm bg-white p-10 text-center text-sm text-muted ring-1 ring-brand-line">
      {{ loaded ? 'This guest was not found.' : 'Loading guest…' }}
    </p>

    <template v-else>
      <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
        <div class="flex flex-wrap items-start justify-between gap-6">
          <div class="flex items-center gap-4">
            <span class="flex h-14 w-14 items-center justify-center rounded-sm bg-brand-soft text-lg font-semibold text-brand">
              {{ selectedGuest.name.charAt(0).toUpperCase() }}
            </span>
            <div>
              <h1 class="text-lg font-semibold text-ink">{{ selectedGuest.name }}</h1>
              <p class="mt-1 text-sm text-muted">
                {{ selectedGuest.phone || 'Phone not recorded' }}
                <template v-if="selectedGuest.email"> · {{ selectedGuest.email }}</template>
              </p>
              <p class="mt-1 text-xs text-muted">
                {{ selectedGuest.code }}
                <template v-if="selectedGuest.vip_level"> · VIP: {{ selectedGuest.vip_level }}</template>
              </p>
            </div>
          </div>
          <div class="flex flex-col items-end gap-3">
            <button
              type="button"
              class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
              @click="
                openNewBooking({
                  guestName: selectedGuest.name,
                  phone: selectedGuest.phone ?? undefined,
                  email: selectedGuest.email ?? undefined,
                })
              "
            >
              <Icon name="calendar-days" /> Book a stay
            </button>
            <dl class="flex gap-6 text-right text-sm">
              <div>
                <dt class="text-xs text-muted">Stays</dt>
                <dd class="text-base font-semibold text-ink">{{ stayCount(selectedGuest) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Nights</dt>
                <dd class="text-base font-semibold text-ink">{{ nightCount(selectedGuest) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Lifetime</dt>
                <dd class="text-base font-semibold text-ink">{{ money(lifetime(selectedGuest)) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Per night</dt>
                <dd class="text-base font-semibold text-ink">
                  {{ nightCount(selectedGuest) ? money(lifetime(selectedGuest) / nightCount(selectedGuest)) : '—' }}
                </dd>
              </div>
            </dl>
          </div>
        </div>

        <div class="mt-6">
          <div class="flex h-2 overflow-hidden rounded-full bg-gray-100">
            <span v-for="segment in statusMix(selectedGuest)" :key="segment.tone" :class="toneDot[segment.tone]" :style="{ width: `${segment.percent}%` }" />
          </div>
          <div class="mt-2 flex flex-wrap gap-4 text-xs text-muted">
            <span v-for="tone in ['stayed', 'inhouse', 'upcoming', 'cancelled'] as Tone[]" :key="tone" class="inline-flex items-center gap-2">
              <span class="h-2 w-2 rounded-full" :class="toneDot[tone]" /> {{ toneLabel[tone] }}
            </span>
          </div>
        </div>
      </section>

      <div class="mt-6 grid gap-6 lg:grid-cols-[1fr_22rem]">
        <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <div class="flex items-baseline justify-between">
            <h2 class="text-sm font-semibold text-ink">Journey</h2>
            <span class="text-xs text-muted">{{ journey(selectedGuest).length }} events · newest first</span>
          </div>

          <ol v-if="journey(selectedGuest).length" class="mt-6 space-y-6">
            <li v-for="event in journey(selectedGuest)" :key="event.key">
              <button
                type="button"
                class="-mx-2 cursor-pointer flex w-[calc(100%+1rem)] gap-4 rounded-xs px-2 py-1 text-left hover:bg-brand-soft/50"
                :aria-label="`Open ${event.title}`"
                @click="selectedReservationId = event.reservationId"
              >
                <span class="mt-2 h-2.5 w-2.5 shrink-0 rounded-full" :class="toneDot[event.tone]" />
                <div class="min-w-0 flex-1">
                  <p class="text-sm font-semibold text-ink">{{ event.title }}</p>
                  <p class="mt-1 text-sm text-muted">{{ event.detail }}</p>
                </div>
                <span class="shrink-0 text-xs text-muted">{{ shortDate(event.date) }}</span>
              </button>
            </li>
          </ol>
          <p v-else class="mt-6 text-sm text-muted">No stays yet.</p>
        </section>

        <div class="space-y-6">
          <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
            <div class="flex items-center justify-between">
              <h2 class="text-sm font-semibold text-ink">Documents</h2>
              <span class="rounded-full bg-gray-100 px-2 py-1 text-xs text-muted ring-1 ring-brand-line">Not built yet</span>
            </div>
            <div class="mt-4 grid gap-3 text-sm">
              <label class="block text-muted">
                Document type
                <select disabled class="mt-1 w-full rounded-xs bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line"><option>Select</option></select>
              </label>
              <label class="block text-muted">
                ID number
                <input disabled class="mt-1 w-full rounded-xs bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line" />
              </label>
            </div>
            <button type="button" disabled title="Saving documents is not built yet" class="mt-4 rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
              Save documents
            </button>
          </section>

          <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
            <h2 class="text-sm font-semibold text-ink">Notes &amp; preferences</h2>
            <textarea
              disabled
              rows="3"
              placeholder="Allergies, room preferences, how they take their chai…"
              class="mt-3 w-full rounded-xs bg-gray-50 px-3 py-2 text-sm text-ink ring-1 ring-brand-line"
            />
            <div class="mt-3 flex items-center gap-3">
              <button type="button" disabled title="Saving notes is not built yet" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
                Save notes
              </button>
              <label class="flex items-center gap-2 text-sm text-muted">
                <input type="checkbox" disabled class="h-4 w-4 rounded border-brand-line" /> VIP
              </label>
            </div>
          </section>

          <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
            <h2 class="text-sm font-semibold text-ink">Profile actions</h2>
            <div class="mt-4 space-y-3">
              <button type="button" disabled title="Merging profiles is not built yet" class="w-full rounded-xs bg-white px-4 py-2 text-left text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
                Merge a duplicate
              </button>
              <button type="button" disabled title="Anonymizing profiles is not built yet" class="w-full rounded-xs bg-white px-4 py-2 text-left text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
                Anonymize profile
              </button>
              <button type="button" disabled title="Exporting guest data is not built yet" class="w-full rounded-xs bg-white px-4 py-2 text-left text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
                Export guest data
              </button>
            </div>
          </section>
        </div>
      </div>
    </template>
  </template>

  <!-- Guest list -->
  <section v-else class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Guest History</h1>
        <p class="mt-1 text-sm text-muted">Every guest, their stays and lifetime value. Click for the full journey.</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button type="button" disabled title="Export is not built yet" class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60">
          <Icon name="download" /> Export
        </button>
        <button type="button" disabled title="Choosing columns is not built yet" class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60">
          <Icon name="table-columns" /> Columns
        </button>
        <div class="relative w-64">
          <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
          <input
            v-model="search"
            type="search"
            placeholder="Name..."
            aria-label="Search guests"
            class="w-full rounded-xs bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
          />
        </div>
      </div>
    </div>

    <div class="mt-6 overflow-x-auto">
      <table class="w-full min-w-[56rem] text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-3 py-3 font-medium">Guest</th>
            <th scope="col" class="px-3 py-3 font-medium">Phone</th>
            <th scope="col" class="px-3 py-3 font-medium">Bookings</th>
            <th scope="col" class="px-3 py-3 font-medium">Stays</th>
            <th scope="col" class="px-3 py-3 font-medium">Nights</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Lifetime</th>
            <th scope="col" class="px-3 py-3 font-medium">Last stay</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="guest in filteredGuests"
            :key="guest.key"
            tabindex="0"
            class="cursor-pointer border-b border-brand-line last:border-0 hover:bg-brand-soft/50 focus:bg-brand-soft/50 focus:outline-none"
            @click="openGuest(guest)"
            @keydown.enter="openGuest(guest)"
          >
            <td class="px-3 py-3 font-semibold text-ink">{{ guest.name }}</td>
            <td class="px-3 py-3 text-muted">{{ guest.phone || '—' }}</td>
            <td class="px-3 py-3 text-ink">{{ guest.reservations.length }}</td>
            <td class="px-3 py-3 text-ink">{{ stayCount(guest) }}</td>
            <td class="px-3 py-3 text-ink">{{ nightCount(guest) }}</td>
            <td class="px-3 py-3 text-right font-semibold text-ink">{{ money(lifetime(guest)) }}</td>
            <td class="px-3 py-3 text-muted">{{ lastStay(guest) ? shortDate(lastStay(guest) as string) : '—' }}</td>
          </tr>
          <tr v-if="!filteredGuests.length">
            <td colspan="7" class="px-3 py-12 text-center text-sm text-muted">
              {{
                !loaded || loading
                  ? 'Loading guests…'
                  : search.trim()
                    ? 'No guests match this search.'
                    : 'No guests yet. Guests appear here after their first booking.'
              }}
            </td>
          </tr>
        </tbody>
      </table>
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
