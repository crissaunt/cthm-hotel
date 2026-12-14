<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface VipLevel {
  id: number
  name: string
  color: string | null
  disabled: boolean
}

interface Prefill {
  roomTypeId?: string
  checkIn?: string
  guestName?: string
  phone?: string
  email?: string
}

const props = defineProps<{ open: boolean; currency: string; prefill?: Prefill }>()
const emit = defineEmits<{ close: []; created: [] }>()

type Mode = 'reservation' | 'walkin'

interface NamedOption {
  id: number
  name: string
}

interface RoomTypeOption {
  id: number
  name: string
  base_price: number
  tax_percent: number
  adults_capacity: number | null
  children_capacity: number | null
}

const idTypes = ['Passport', 'National ID', "Driver's licence", 'Other']
const paymentMethods = ['Cash', 'Card', 'UPI', 'Bank Transfer']
const bookedViaOptions = ['Direct', 'Phone', 'Walk-in', 'OTA', 'Website', 'Agent']
const purposes = ['Leisure', 'Business', 'Event / Wedding', 'Medical', 'Pilgrimage', 'Crew', 'Other']
const marketSegments = [
  'Corporate',
  'Leisure',
  'Group',
  'MICE',
  'Government',
  'Wedding',
  'Long Stay',
  'Airline Crew',
  'Complimentary',
  'House Use',
]
const checkboxClass = 'h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30'

const inputClass =
  'mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30 disabled:bg-gray-50 disabled:text-muted'
const stepperButton =
  'flex h-9 w-9 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:cursor-not-allowed disabled:opacity-40'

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
  if (!from || !to) return 0
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000)
}

function roundMoney(amount: number): number {
  return Math.round(amount * 100) / 100
}

function blankBooking() {
  const today = new Date()
  return {
    guest_name: '',
    phone: '',
    email: '',
    others: '',
    room_type_id: '',
    stay: 'overnight' as 'overnight' | 'day',
    check_in_date: isoDate(today),
    check_out_date: isoDate(new Date(today.getTime() + 86_400_000)),
    adults: 1,
    children: 0,
    arrival_time: '14:00',
    departure_time: '11:00',
    meal_plan: 'Room only',
    voucher: '',
    booked_via: 'Direct',
    company: '',
    travel_agent: '',
    market_segment: '',
    whatsapp_consent: false,
    booked_on_behalf: false,
    special_requests: '',
    airport_pickup: false,
    valet_parking: false,
    early_checkin: false,
    late_checkout: false,
    accessible_room: false,
    purpose_of_visit: '',
    guest_category: 'Standard',
    vip_level_id: '',
    id_type: '',
    id_number: '',
    nationality: '',
    payment: 'Cash',
    amount_collected: '',
  }
}

const mode = ref<Mode>('reservation')
const booking = ref(blankBooking())

// ---- Returning guests: earlier guests with the same phone ----
interface KnownGuest {
  id: number
  code: string
  name: string
  phone: string
  email: string | null
}

const knownGuests = ref<KnownGuest[]>([])
let lookupTimer: ReturnType<typeof setTimeout> | undefined

const normalName = (name: string) => name.trim().replace(/\s+/g, ' ').toLowerCase()
const sameGuest = computed(() => knownGuests.value.find((guest) => normalName(guest.name) === normalName(booking.value.guest_name)) ?? null)
// Only people who share the phone under another name: the desk confirms who this is, nothing is merged on its own.
const otherGuests = computed(() => (sameGuest.value ? [] : knownGuests.value))

watch(
  () => booking.value.phone,
  (phone) => {
    clearTimeout(lookupTimer)
    knownGuests.value = []
    if (workingProperty.id === null || phone.replace(/\D/g, '').length < 6) return
    lookupTimer = setTimeout(async () => {
      try {
        const res = await api.get<{ data: KnownGuest[] }>(`/properties/${workingProperty.id}/guests/lookup`, { params: { phone } })
        if (booking.value.phone === phone) knownGuests.value = res.data.data
      } catch {
        knownGuests.value = []
      }
    }, 400)
  },
)

function useKnownGuest(guest: KnownGuest) {
  booking.value.guest_name = guest.name
  if (!booking.value.email && guest.email) booking.value.email = guest.email
}
const roomTypes = ref<RoomTypeOption[]>([])
const roomTypesLoading = ref(false)
const companies = ref<NamedOption[]>([])
const travelAgents = ref<NamedOption[]>([])
const vipLevels = ref<VipLevel[]>([])
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})

const propertyName = computed(
  () => workingProperty.list.find((property) => property.id === workingProperty.id)?.property_name ?? '',
)

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: props.currency }).format(amount)
}

const nights = computed(() => dayDifference(booking.value.check_in_date, booking.value.check_out_date))

const selectedRoomType = computed(
  () => roomTypes.value.find((roomType) => String(roomType.id) === booking.value.room_type_id) ?? null,
)
const maxAdults = computed(() => selectedRoomType.value?.adults_capacity ?? 20)
const maxChildren = computed(() => selectedRoomType.value?.children_capacity ?? 10)

// A room type with a smaller capacity pulls the guest counts down to what it holds.
watch(selectedRoomType, () => {
  booking.value.adults = Math.min(Math.max(booking.value.adults, 1), maxAdults.value)
  booking.value.children = Math.min(Math.max(booking.value.children, 0), maxChildren.value)
})

const roomCharge = computed(() =>
  selectedRoomType.value ? roundMoney(selectedRoomType.value.base_price * Math.max(nights.value, 0)) : 0,
)
const tax = computed(() =>
  selectedRoomType.value ? roundMoney((roomCharge.value * (selectedRoomType.value.tax_percent ?? 0)) / 100) : 0,
)
const total = computed(() => roundMoney(roomCharge.value + tax.value))

// The price is a preview only; the server calculates the saved amount from the same room type.
const nightlyDates = computed(() =>
  Array.from({ length: Math.max(nights.value, 0) }, (_, index) => {
    const date = addDays(booking.value.check_in_date, index)
    return {
      date,
      label: new Date(`${date}T00:00:00Z`).toLocaleDateString('en-GB', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        timeZone: 'UTC',
      }),
    }
  }),
)

function setNights(count: number) {
  if (!booking.value.check_in_date) return
  booking.value.check_out_date = addDays(booking.value.check_in_date, Math.max(count, 1))
}

async function loadRoomTypes() {
  if (workingProperty.id === null) return
  roomTypesLoading.value = true
  try {
    const res = await api.get<{ data: RoomTypeOption[] }>(`/properties/${workingProperty.id}/room-types`)
    roomTypes.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    roomTypesLoading.value = false
  }
}

// Active companies and travel agents, shared by all hotels.
async function loadBookingOptions() {
  if (workingProperty.id === null) return
  try {
    const res = await api.get<{ data: { companies: NamedOption[]; travel_agents: NamedOption[] } }>(
      `/properties/${workingProperty.id}/booking-options`,
    )
    companies.value = res.data.data.companies
    travelAgents.value = res.data.data.travel_agents
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Active VIP levels from the hotel configuration. A guest who is not VIP keeps "None".
async function loadVipLevels() {
  if (workingProperty.id === null) return
  try {
    const res = await api.get<{ data: VipLevel[] }>(`/properties/${workingProperty.id}/config/vip_levels`)
    vipLevels.value = res.data.data.filter((level) => !level.disabled)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

watch(
  () => props.open,
  (isOpen) => {
    if (!isOpen) return
    mode.value = 'reservation'
    const next = blankBooking()
    if (props.prefill?.checkIn) {
      next.check_in_date = props.prefill.checkIn
      next.check_out_date = addDays(props.prefill.checkIn, 1)
    }
    if (props.prefill?.roomTypeId) next.room_type_id = props.prefill.roomTypeId
    if (props.prefill?.guestName) next.guest_name = props.prefill.guestName
    if (props.prefill?.phone) next.phone = props.prefill.phone
    if (props.prefill?.email) next.email = props.prefill.email
    booking.value = next
    error.value = ''
    errors.value = {}
    loadVipLevels()
  },
)

// Room types load once the panel is open and the working hotel is known, so a late hotel choice is not missed.
watch(
  () => [props.open, workingProperty.id] as const,
  ([isOpen, propertyId]) => {
    if (isOpen && propertyId !== null) {
      loadRoomTypes()
      loadBookingOptions()
    }
  },
  { immediate: true },
)

// Day use is not built yet, so every booking needs at least one night.
const datesInvalid = computed(() => Boolean(booking.value.check_in_date && booking.value.check_out_date) && nights.value < 1)

const canConfirm = computed(
  () =>
    mode.value === 'reservation' &&
    !saving.value &&
    !datesInvalid.value &&
    Boolean(booking.value.guest_name.trim()) &&
    selectedRoomType.value !== null,
)

async function submit() {
  if (!canConfirm.value || workingProperty.id === null) return
  saving.value = true
  error.value = ''
  errors.value = {}

  try {
    await api.post(`/properties/${workingProperty.id}/reservations`, {
      guest_name: booking.value.guest_name.trim(),
      phone: booking.value.phone || null,
      email: booking.value.email || null,
      room_type_id: Number(booking.value.room_type_id),
      check_in_date: booking.value.check_in_date,
      check_out_date: booking.value.check_out_date,
      adults: booking.value.adults,
      children: booking.value.children,
      vip_level_id: booking.value.vip_level_id ? Number(booking.value.vip_level_id) : null,
      booked_via: booking.value.booked_via || null,
      company_id: booking.value.company ? Number(booking.value.company) : null,
      travel_agent_id: booking.value.travel_agent ? Number(booking.value.travel_agent) : null,
      market_segment: booking.value.market_segment || null,
      purpose: booking.value.purpose_of_visit || null,
      special_requests: booking.value.special_requests || null,
      valet_parking: booking.value.valet_parking,
      early_checkin: booking.value.early_checkin,
      late_checkout: booking.value.late_checkout,
    })
    emit('created')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" @click="emit('close')" />

  <aside
    v-if="open"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-4xl"
    role="dialog"
    aria-labelledby="new-booking-title"
    @keydown.esc="emit('close')"
  >
    <form
      class="flex h-full w-full flex-col overflow-hidden bg-white shadow-2xl ring-1 ring-brand-line"
      @submit.prevent="submit"
    >
      <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="new-booking-title" class="text-lg font-semibold text-ink">
            {{ mode === 'reservation' ? 'New booking' : 'Walk-in' }}
          </h2>
          <p class="mt-1 text-sm text-muted">
            {{ propertyName }}
            <span v-if="mode === 'walkin'"> · Book, check in and collect in one step</span>
            <span v-else> · Live quote as you type</span>
          </p>
        </div>

        <div class="flex items-center gap-3">
          <div class="flex rounded-xs bg-gray-100 p-1 text-sm">
            <button
              type="button"
              :aria-pressed="mode === 'reservation'"
              class="rounded-xs px-3 py-2"
              :class="mode === 'reservation' ? 'bg-white text-ink shadow-sm' : 'text-muted'"
              @click="mode = 'reservation'"
            >
              Reservation
            </button>
            <button
              type="button"
              :aria-pressed="mode === 'walkin'"
              class="rounded-xs px-3 py-2"
              :class="mode === 'walkin' ? 'bg-white text-ink shadow-sm' : 'text-muted'"
              @click="mode = 'walkin'"
            >
              Walk-in
            </button>
          </div>
          <button
            type="button"
            aria-label="Close"
            class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
            @click="emit('close')"
          >
            <Icon name="xmark" />
          </button>
        </div>
      </header>

      <div class="grid min-h-0 flex-1 lg:grid-cols-[1fr_20rem]">
        <div class="min-h-0 overflow-y-auto px-6 py-6">
          <Alert :message="error" />

          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              Guest name
              <input v-model="booking.guest_name" required maxlength="255" placeholder="Type to find or create" :class="inputClass" />
              <span v-if="errors.guest_name" class="mt-1 block text-xs text-red-700">{{ errors.guest_name }}</span>
            </label>

            <label class="block text-sm font-medium text-ink">
              Phone
              <input v-model="booking.phone" maxlength="50" placeholder="e.g. 91488 69914" :class="inputClass" />
              <span v-if="errors.phone" class="mt-1 block text-xs text-red-700">{{ errors.phone }}</span>
            </label>

            <p v-if="sameGuest" class="rounded-xs bg-emerald-50 px-3 py-2 text-xs text-emerald-800 ring-1 ring-emerald-200 sm:col-span-2" data-test="returning-guest">
              <Icon name="circle-check" /> Returning guest {{ sameGuest.code }}. This stay is added to their history.
            </p>
            <div v-else-if="otherGuests.length" class="rounded-xs bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200 sm:col-span-2" data-test="phone-match">
              <p class="font-medium">This phone was used before by another name. Is the guest one of these?</p>
              <ul class="mt-2 flex flex-wrap gap-2">
                <li v-for="guest in otherGuests" :key="guest.id">
                  <button type="button" class="rounded-xs bg-white px-2 py-1 text-ink ring-1 ring-amber-300 hover:ring-brand" @click="useKnownGuest(guest)">
                    Use {{ guest.name }} ({{ guest.code }})
                  </button>
                </li>
              </ul>
              <p class="mt-2 text-amber-800">If not, keep the name you typed. They are kept as a separate guest.</p>
            </div>

            <label class="block text-sm font-medium text-ink">
              Email
              <input v-model="booking.email" type="email" maxlength="255" :class="inputClass" />
              <span v-if="errors.email" class="mt-1 block text-xs text-red-700">{{ errors.email }}</span>
            </label>

            <label class="block text-sm font-medium text-ink">
              VIP level
              <select v-model="booking.vip_level_id" :class="inputClass">
                <option value="">None</option>
                <option v-for="level in vipLevels" :key="level.id" :value="String(level.id)">{{ level.name }}</option>
              </select>
            </label>

            <label class="block text-sm font-medium text-ink">
              Others staying (optional)
              <input
                v-model="booking.others"
                placeholder="e.g. Ravi Sharma; Meera Sharma - their IDs are taken at check-in"
                :class="inputClass"
              />
            </label>
          </div>

          <div v-if="mode === 'walkin'" class="mt-4 grid gap-4 sm:grid-cols-3">
            <label class="block text-sm font-medium text-ink">
              ID type
              <select v-model="booking.id_type" :class="inputClass">
                <option value="">Select</option>
                <option v-for="idType in idTypes" :key="idType" :value="idType">{{ idType }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink">
              ID number
              <input v-model="booking.id_number" :class="inputClass" />
            </label>
            <label class="block text-sm font-medium text-ink">
              Nationality
              <input v-model="booking.nationality" :class="inputClass" />
            </label>
          </div>

          <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              Room type
              <select v-model="booking.room_type_id" required :class="inputClass">
                <option value="" disabled>{{ roomTypesLoading ? 'Loading room types…' : roomTypes.length ? 'Choose a room type' : 'No room types yet' }}</option>
                <option v-for="roomType in roomTypes" :key="roomType.id" :value="String(roomType.id)">
                  {{ roomType.name }} · {{ money(roomType.base_price) }}/night
                </option>
              </select>
              <span v-if="errors.room_type_id" class="mt-1 block text-xs text-red-700">{{ errors.room_type_id }}</span>
            </label>

            <label v-if="mode === 'walkin'" class="block text-sm font-medium text-ink">
              Room
              <select disabled :class="inputClass" title="Rooms are assigned at check-in">
                <option>Assigned at check-in</option>
              </select>
            </label>
          </div>

          <div class="mt-4 inline-flex rounded-xs bg-gray-100 p-1 text-sm">
            <button
              type="button"
              :aria-pressed="booking.stay === 'overnight'"
              class="rounded-xs px-3 py-2"
              :class="booking.stay === 'overnight' ? 'bg-white text-ink shadow-sm' : 'text-muted'"
              @click="booking.stay = 'overnight'"
            >
              Overnight
            </button>
            <button
              type="button"
              :aria-pressed="booking.stay === 'day'"
              class="rounded-xs px-3 py-2"
              :class="booking.stay === 'day' ? 'bg-white text-ink shadow-sm' : 'text-muted'"
              @click="booking.stay = 'day'"
            >
              Day use
            </button>
          </div>

          <div class="mt-4 grid gap-4 sm:grid-cols-3">
            <label class="block text-sm font-medium text-ink">
              Check-in
              <input
                v-model="booking.check_in_date"
                type="date"
                required
                :disabled="mode === 'walkin'"
                :class="inputClass"
              />
              <span v-if="errors.check_in_date" class="mt-1 block text-xs text-red-700">{{ errors.check_in_date }}</span>
            </label>

            <label class="block text-sm font-medium text-ink">
              Check-out
              <input
                v-model="booking.check_out_date"
                type="date"
                required
                :min="booking.check_in_date ? addDays(booking.check_in_date, 1) : undefined"
                :class="inputClass"
              />
              <span v-if="errors.check_out_date" class="mt-1 block text-xs text-red-700">{{ errors.check_out_date }}</span>
              <span v-else-if="datesInvalid" class="mt-1 block text-xs text-red-700">Check-out must be after check-in.</span>
            </label>

            <div>
              <span class="block text-sm font-medium text-ink">Nights</span>
              <div class="mt-1 flex items-center gap-2">
                <button type="button" :class="stepperButton" :disabled="nights <= 1" aria-label="Fewer nights" @click="setNights(nights - 1)">−</button>
                <input :value="nights" readonly aria-label="Nights" class="w-full rounded-xs bg-white px-3 py-2 text-center text-sm text-ink ring-1 ring-brand-line" />
                <button type="button" :class="stepperButton" aria-label="More nights" @click="setNights(nights + 1)">+</button>
              </div>
            </div>
          </div>

          <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div>
              <span class="block text-sm font-medium text-ink">Adults</span>
              <div class="mt-1 flex items-center gap-2">
                <button type="button" :class="stepperButton" :disabled="booking.adults <= 1" aria-label="Fewer adults" @click="booking.adults--">−</button>
                <input v-model.number="booking.adults" type="number" :min="1" :max="maxAdults" aria-label="Adults" class="w-full rounded-xs bg-white px-3 py-2 text-center text-sm text-ink ring-1 ring-brand-line" />
                <button type="button" :class="stepperButton" :disabled="booking.adults >= maxAdults" aria-label="More adults" @click="booking.adults++">+</button>
              </div>
              <span v-if="errors.adults" class="mt-1 block text-xs text-red-700">{{ errors.adults }}</span>
              <span v-else-if="selectedRoomType" class="mt-1 block text-xs text-muted">Up to {{ maxAdults }} in this room</span>
            </div>

            <div>
              <span class="block text-sm font-medium text-ink">Children</span>
              <div class="mt-1 flex items-center gap-2">
                <button type="button" :class="stepperButton" :disabled="booking.children <= 0" aria-label="Fewer children" @click="booking.children--">−</button>
                <input v-model.number="booking.children" type="number" :min="0" :max="maxChildren" aria-label="Children" class="w-full rounded-xs bg-white px-3 py-2 text-center text-sm text-ink ring-1 ring-brand-line" />
                <button type="button" :class="stepperButton" :disabled="booking.children >= maxChildren" aria-label="More children" @click="booking.children++">+</button>
              </div>
              <span v-if="errors.children" class="mt-1 block text-xs text-red-700">{{ errors.children }}</span>
              <span v-else-if="selectedRoomType" class="mt-1 block text-xs text-muted">Up to {{ maxChildren }} in this room</span>
            </div>
          </div>

          <div class="mt-4 grid gap-4 sm:grid-cols-3">
            <label class="block text-sm font-medium text-ink">
              Arrival time
              <select v-model="booking.arrival_time" :class="inputClass">
                <option v-for="hour in ['12:00', '13:00', '14:00', '15:00', '16:00']" :key="hour" :value="hour">{{ hour }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink">
              Departure time
              <select v-model="booking.departure_time" :class="inputClass">
                <option v-for="hour in ['10:00', '11:00', '12:00']" :key="hour" :value="hour">{{ hour }}</option>
              </select>
            </label>
            <p class="self-end pb-2 text-xs text-muted">Times are saved with the booking once the backend supports them.</p>
          </div>

          <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              Meal plan
              <select v-model="booking.meal_plan" :class="inputClass">
                <option>Room only</option>
                <option>Breakfast</option>
                <option>Half board</option>
                <option>Full board</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink">
              Voucher
              <input v-model="booking.voucher" placeholder="Optional code" :class="inputClass" />
            </label>
          </div>

          <section class="mt-6 rounded-sm border border-brand-line p-4">
            <h3 class="text-sm font-semibold text-ink">Rates for these dates</h3>
            <ul v-if="nightlyDates.length && selectedRoomType" class="mt-3 divide-y divide-brand-line text-sm">
              <li v-for="night in nightlyDates" :key="night.date" class="flex justify-between py-2">
                <span class="text-muted">{{ night.label }}</span>
                <span class="text-ink">{{ money(selectedRoomType.base_price) }}</span>
              </li>
            </ul>
            <p v-else class="mt-3 text-sm text-muted">Choose a room type and dates to see the rates.</p>
            <p class="mt-3 text-xs text-muted">Base room type price only. Season and rate plan rules are not applied yet.</p>
          </section>

          <div v-if="mode === 'reservation'" class="mt-4 flex flex-wrap items-center gap-4 text-sm">
            <button type="button" disabled title="Multiple rooms are not built yet" class="rounded-xs border border-dashed border-brand-line px-4 py-2 text-muted disabled:cursor-not-allowed">
              + Add another room
            </button>
            <button type="button" disabled title="Group bookings are not built yet" class="text-brand disabled:cursor-not-allowed disabled:opacity-50">
              Group booking with a main room
            </button>
          </div>

          <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              Booked via
              <select v-model="booking.booked_via" :class="inputClass">
                <option v-for="channel in bookedViaOptions" :key="channel">{{ channel }}</option>
              </select>
            </label>
          </div>

          <div v-if="mode === 'walkin'" class="mt-6 rounded-sm border border-brand-line p-4">
            <h3 class="text-sm font-semibold text-ink">Payment</h3>
            <div class="mt-3 flex flex-wrap gap-2">
              <button
                v-for="method in paymentMethods"
                :key="method"
                type="button"
                :aria-pressed="booking.payment === method"
                class="rounded-xs px-3 py-2 text-sm ring-1"
                :class="booking.payment === method ? 'bg-brand-soft text-brand ring-brand' : 'bg-white text-ink ring-brand-line hover:bg-brand-soft'"
                @click="booking.payment = method"
              >
                {{ method }}
              </button>
            </div>
            <label class="mt-3 block text-sm font-medium text-ink">
              Amount collected
              <input v-model="booking.amount_collected" inputmode="decimal" placeholder="0.00" :class="inputClass" />
            </label>
          </div>

          <details class="group mt-6 rounded-sm border border-brand-line">
            <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-sm font-semibold text-ink">
              Company, add-ons &amp; arrival details
              <Icon name="chevron-down" class="text-muted transition group-open:rotate-180" />
            </summary>

            <div class="space-y-4 border-t border-brand-line p-4">
              <div class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm font-medium text-ink">
                  Company (bill corporate)
                  <select v-model="booking.company" :class="inputClass">
                    <option value="">-</option>
                    <option v-for="company in companies" :key="company.id" :value="String(company.id)">{{ company.name }}</option>
                  </select>
                </label>
                <label class="block text-sm font-medium text-ink">
                  Travel agent
                  <select v-model="booking.travel_agent" :class="inputClass">
                    <option value="">-</option>
                    <option v-for="agent in travelAgents" :key="agent.id" :value="String(agent.id)">{{ agent.name }}</option>
                  </select>
                </label>
              </div>

              <label class="block text-sm font-medium text-ink sm:w-1/2 sm:pr-2">
                Market segment
                <select v-model="booking.market_segment" :class="inputClass">
                  <option value="">-</option>
                  <option v-for="segment in marketSegments" :key="segment" :value="segment">{{ segment }}</option>
                </select>
              </label>

              <label class="flex items-center gap-2 text-sm text-ink">
                <input v-model="booking.whatsapp_consent" type="checkbox" :class="checkboxClass" />
                Guest agrees to offers on WhatsApp
              </label>
              <label class="flex items-center gap-2 text-sm text-ink">
                <input v-model="booking.booked_on_behalf" type="checkbox" :class="checkboxClass" />
                Booked on someone's behalf
              </label>

              <label class="block text-sm font-medium text-ink">
                Special requests
                <textarea
                  v-model="booking.special_requests"
                  rows="3"
                  placeholder="e.g. prayer mat, high floor, allergy notes"
                  :class="inputClass"
                />
              </label>

              <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm text-ink">
                <label class="flex items-center gap-2">
                  <input v-model="booking.airport_pickup" type="checkbox" :class="checkboxClass" />
                  Airport pickup
                </label>
                <label class="flex items-center gap-2">
                  <input v-model="booking.valet_parking" type="checkbox" :class="checkboxClass" />
                  Valet parking
                </label>
                <label class="flex items-center gap-2">
                  <input v-model="booking.early_checkin" type="checkbox" :class="checkboxClass" />
                  Early check-in
                </label>
                <label class="flex items-center gap-2">
                  <input v-model="booking.late_checkout" type="checkbox" :class="checkboxClass" />
                  Late check-out
                </label>
                <label class="flex items-center gap-2">
                  <input v-model="booking.accessible_room" type="checkbox" :class="checkboxClass" />
                  Accessible room
                </label>
              </div>

              <div class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm font-medium text-ink">
                  Purpose of visit
                  <select v-model="booking.purpose_of_visit" :class="inputClass">
                    <option value="">-</option>
                    <option v-for="purpose in purposes" :key="purpose">{{ purpose }}</option>
                  </select>
                </label>
                <label class="block text-sm font-medium text-ink">
                  Guest category
                  <select v-model="booking.guest_category" :class="inputClass">
                    <option>Standard</option>
                    <option>VIP</option>
                  </select>
                </label>
              </div>
            </div>
          </details>
        </div>

        <aside class="flex min-h-0 flex-col border-t border-brand-line bg-gray-50 px-6 py-6 lg:border-l lg:border-t-0">
          <h3 class="text-xs font-semibold uppercase tracking-wider text-muted">Quote</h3>

          <div class="mt-4 space-y-2 text-sm">
            <div class="flex justify-between gap-3">
              <span class="truncate text-ink/80">{{ selectedRoomType?.name ?? 'No room type chosen' }}</span>
              <span class="text-ink">{{ money(roomCharge) }}</span>
            </div>
            <div class="flex justify-between gap-3">
              <span class="text-ink/80">Tax ({{ selectedRoomType?.tax_percent ?? 0 }}%)</span>
              <span class="text-ink">{{ money(tax) }}</span>
            </div>
          </div>

          <div class="mt-4 rounded-sm bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-end justify-between gap-3">
              <span class="text-sm text-ink">Total</span>
              <span class="text-2xl font-semibold text-ink">{{ money(total) }}</span>
            </div>
            <p class="mt-1 text-xs text-muted">{{ booking.check_in_date }} → {{ booking.check_out_date }} · {{ nights }} night{{ nights === 1 ? '' : 's' }}</p>
          </div>

          <p class="mt-3 text-xs text-muted">This is an estimate. The server calculates the saved price when you confirm.</p>

          <div class="mt-auto space-y-2 pt-6">
            <template v-if="mode === 'reservation'">
              <button
                type="submit"
                :disabled="!canConfirm"
                class="w-full rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
              >
                {{ saving ? 'Saving…' : 'Confirm booking' }}
              </button>
              <div class="grid grid-cols-2 gap-2">
                <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="emit('close')">
                  Cancel
                </button>
                <button type="button" disabled title="Waitlist is not built yet" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50">
                  Waitlist
                </button>
              </div>
            </template>

            <template v-else>
              <button type="button" disabled title="Walk-in check-in is not built yet" class="w-full rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
                Collect {{ money(total) }} and continue to check-in
              </button>
              <button type="button" class="w-full rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="emit('close')">
                Cancel
              </button>
            </template>
          </div>
        </aside>
      </div>
    </form>
  </aside>
</template>
