<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import { MODES_NEEDING_REFERENCE, clockTime, shortDate, type ReservationDetail } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import BookingConfirmationDialog from '@/components/BookingConfirmationDialog.vue'
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import RestrictionNotice from '@/components/RestrictionNotice.vue'
import { can } from '@/lib/session'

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
const emit = defineEmits<{ close: []; created: [id: number] }>()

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

interface RatePlanOption {
  id: number
  name: string
  code: string | null
  modifier_type: string
  modifier_value: number
  is_default: boolean
  cancellation_policy: string | null
}

interface RateQuote {
  nights: number
  lines: { date: string; base: number; season: string | null; rate: number }[]
  before_tax: number
  tax_percent: number
  tax: number
  total: number
  rate_plan: { id: number; name: string; code: string | null; cancellation_policy: string | null } | null
  non_refundable: boolean
  not_included: string[]
  /** Rate restrictions the stay breaks. Missing from the tutorial's example answers. */
  restrictions?: string[]
}

interface AvailabilityOption {
  id: number
  name: string
  free_rooms: number
  fits: boolean
  available: boolean
  /** What the stay breaks on the default rate plan. Missing from the tutorial's example answers. */
  restrictions?: string[]
  nights: number
  total: number
}

interface AvailabilityCheck {
  requested: AvailabilityOption | null
  room_types: AvailabilityOption[]
  alternatives: {
    room_types: AvailabilityOption[]
    dates: { check_in_date: string; check_out_date: string; nights: number; free_rooms: number; total: number }[]
  } | null
  can_waitlist: boolean
}

const bookedViaOptions = ['Direct', 'Phone', 'Walk-in', 'OTA', 'Website', 'Agent']
const purposes = ['Leisure', 'Business', 'Event / Wedding', 'Medical', 'Pilgrimage', 'Crew', 'Other']
const titles = ['Mr', 'Mrs', 'Ms', 'Dr', 'Prof', 'Other']
const customerTypes = ['Individual', 'Group', 'Corporate', 'Government Agency', 'VIP', 'Conference Delegate']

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
// The most the server accepts. What fits in a room is shown on each room type.
const MAX_ADULTS = 20
const MAX_CHILDREN = 10

const sectionClass = 'grid gap-x-6 gap-y-4 py-6 md:grid-cols-[7.5rem_minmax(0,1fr)]'
const askClass = 'mt-1 text-xs text-muted'
const labelClass = 'block text-sm font-medium text-ink'
const errorClass = 'mt-1 block text-xs font-normal text-red-700'
const checkLabel = 'flex items-start gap-2 text-sm text-ink'
const checkboxClass = 'mt-0.5 h-4 w-4 shrink-0 rounded border-brand-line accent-brand'
const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand disabled:bg-gray-50 disabled:text-muted'
const stepperClass = 'mt-1 flex h-9 items-center rounded-lg bg-white ring-1 ring-brand-line'
const stepperButton =
  'flex h-9 w-10 items-center justify-center rounded-lg text-xs text-ink hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent'
const primaryButton =
  'h-10 w-full rounded-lg bg-brand px-4 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50'
const secondaryButton =
  'inline-flex min-h-9 items-center justify-center gap-2 rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-ink ring-1 ring-brand-line hover:ring-brand disabled:cursor-not-allowed disabled:opacity-50'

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

const property = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id) ?? null)
// The hotel's own date, which can be behind the calendar until End of Day is closed.
const hotelDate = computed(() => property.value?.business_date ?? '')

function blankBooking() {
  const today = hotelDate.value || isoDate(new Date())
  return {
    first_name: '',
    last_name: '',
    phone: '',
    email: '',
    nationality: '',
    // One place for everyone the form allows. Only the people counted under Stay are shown and sent, so lowering
    // the count and raising it again brings a name back.
    other_adults: Array.from({ length: MAX_ADULTS - 1 }, () => ''),
    child_guests: Array.from({ length: MAX_CHILDREN }, () => ({ name: '', age: '' as number | '' })),
    room_type_id: '',
    rate_plan_id: '',
    check_in_date: today,
    check_out_date: addDays(today, 1),
    adults: 1,
    children: 0,
    arrival_time: property.value?.checkin_time?.slice(0, 5) || '14:00',
    departure_time: property.value?.checkout_time?.slice(0, 5) || '12:00',
    booked_via: 'Direct',
    company: '',
    travel_agent: '',
    market_segment: '',
    special_requests: '',
    valet_parking: false,
    early_checkin: false,
    late_checkout: false,
    purpose_of_visit: '',
    title: '',
    address_line: '',
    city: '',
    other_contacts: '',
    customer_type: '',
    special_needs: '',
    other_services: '',
    vip_level_id: '',
    // Reservation payment: a booking defaults to paying at the hotel, so no money is taken by accident.
    payment_arrangement: 'Pay at hotel',
    advance_amount: '',
    payment_mode: 'Cash',
    payment_reference: '',
    // Both reviews are the desk's own confirmation, never assumed. Special requests are not guaranteed unless staff say so.
    guest_history_reviewed: false,
    special_requests_reviewed: false,
    special_requests_guaranteed: false,
  }
}

const booking = ref(blankBooking())
const guestName = computed(() => `${booking.value.first_name.trim()} ${booking.value.last_name.trim()}`.trim())

/** Fills both name fields. A guest saved with one full name is split at the last space, for the desk to correct. */
function setGuestName(guest: { name: string; first_name?: string; last_name?: string | null }) {
  const name = guest.name.trim().replace(/\s+/g, ' ')
  const lastSpace = name.lastIndexOf(' ')
  if (guest.first_name && guest.last_name && `${guest.first_name} ${guest.last_name}` === name) {
    booking.value.first_name = guest.first_name
    booking.value.last_name = guest.last_name
  } else {
    booking.value.first_name = lastSpace === -1 ? name : name.slice(0, lastSpace)
    booking.value.last_name = lastSpace === -1 ? '' : name.slice(lastSpace + 1)
  }
}

// One key per attempt at the booking. A repeated tap or a retry after a lost reply saves one booking, not two.
const submissionKey = ref(crypto.randomUUID())
// Set only when staff confirm that a phone used under another name is a new guest.
const confirmedNewGuest = ref(false)
// After a save the panel stays open for the booking confirmation. "Done" hands the new booking back to the parent.
const createdId = ref<number | null>(null)
const createdDetail = ref<ReservationDetail | null>(null)
const confirmationOpen = ref(false)
const openingConfirmation = ref(false)

// ---- Returning guests: earlier guests with the same phone ----
interface KnownGuest {
  id: number
  code: string
  name: string
  first_name: string
  last_name: string | null
  phone: string
  email: string | null
}

const knownGuests = ref<KnownGuest[]>([])
let lookupTimer: ReturnType<typeof setTimeout> | undefined

const normalName = (name: string) => name.trim().replace(/\s+/g, ' ').toLowerCase()
const sameGuest = computed(() => knownGuests.value.find((guest) => normalName(guest.name) === normalName(guestName.value)) ?? null)
// Only people who share the phone under another name: the desk confirms who this is, nothing is merged on its own.
const otherGuests = computed(() => (sameGuest.value ? [] : knownGuests.value))

watch(
  () => booking.value.phone,
  (phone) => {
    clearTimeout(lookupTimer)
    knownGuests.value = []
    confirmedNewGuest.value = false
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
  setGuestName(guest)
  if (!booking.value.email && guest.email) booking.value.email = guest.email
}

// ---- Search: is this guest already in the hotel's history? Uses the name, phone and email typed above. ----
interface GuestSearchResult {
  id: number
  code: string
  name: string
  first_name: string
  last_name: string | null
  phone: string | null
  email: string | null
  vip: boolean
  vip_level: string | null
  stays: number
  upcoming: number
  checked_out: number
  last_stay: { ref: string; status: string; arrival: string; departure: string } | null
}

const guestSearchOpen = ref(false)
const guestSearchLoading = ref(false)
const guestSearchError = ref('')
const guestResults = ref<GuestSearchResult[]>([])

async function searchGuests() {
  if (workingProperty.id === null) return
  const name = guestName.value
  const phone = booking.value.phone.trim()
  const email = booking.value.email.trim()
  guestSearchOpen.value = true
  guestSearchError.value = ''
  if (!name && !email && phone.replace(/\D/g, '').length < 4) {
    guestResults.value = []
    guestSearchError.value = 'Type a name, phone or email first.'
    return
  }
  guestSearchLoading.value = true
  try {
    const res = await api.get<{ data: GuestSearchResult[] }>(`/properties/${workingProperty.id}/guests/search`, {
      params: { name, phone, email },
    })
    guestResults.value = res.data.data
  } catch (e) {
    guestResults.value = []
    guestSearchError.value = errorMessage(e)
  } finally {
    guestSearchLoading.value = false
  }
}

function useSearchedGuest(guest: GuestSearchResult) {
  setGuestName(guest)
  if (guest.phone) booking.value.phone = guest.phone
  if (guest.email) booking.value.email = guest.email
  guestSearchOpen.value = false
  guestResults.value = []
}

function stayLine(guest: GuestSearchResult): string {
  if (!guest.last_stay) return 'No stays here yet'
  return `Last stay ${shortDate(guest.last_stay.arrival)}, ${guest.last_stay.status}`
}
const roomTypes = ref<RoomTypeOption[]>([])
const roomTypesLoading = ref(false)
const companies = ref<NamedOption[]>([])
const travelAgents = ref<NamedOption[]>([])
const vipLevels = ref<VipLevel[]>([])
// What the guest arranged to pay, and how money was paid. Both come from the server, never a local list.
const paymentArrangements = ref<string[]>([])
const paymentModes = ref<string[]>([])
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})

const propertyName = computed(() => property.value?.property_name ?? '')

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: props.currency }).format(amount)
}

const nights = computed(() => dayDifference(booking.value.check_in_date, booking.value.check_out_date))

const selectedRoomType = computed(
  () => roomTypes.value.find((roomType) => String(roomType.id) === booking.value.room_type_id) ?? null,
)
// Prices and availability come from the server, which uses the same rules it saves with.
const quote = ref<RateQuote | null>(null)
const quoteError = ref('')
const quoteLoading = ref(false)
const availability = ref<AvailabilityCheck | null>(null)
const checksFailed = ref(false)
const ratePlans = ref<RatePlanOption[]>([])
let checkSequence = 0
let quoteTimer: ReturnType<typeof setTimeout> | undefined

const total = computed(() => quote.value?.total ?? 0)
// Only a fully booked room type blocks Confirm. When the checks cannot load, the server decides on save.
const fullyBooked = computed(() => (availability.value?.requested?.free_rooms ?? 1) < 1)
// Rate restrictions block Confirm too, unless a user who may override gives a reason.
const restrictions = computed(() => quote.value?.restrictions ?? [])
const overrideReason = ref('')
const mayOverride = computed(() => can('reservations.override_restrictions'))
// With no room, or closed dates this user cannot override, the waitlist is what is left to offer.
const waitlistOnly = computed(() => fullyBooked.value || (restrictions.value.length > 0 && !mayOverride.value))

function planLabel(plan: RatePlanOption): string {
  if (plan.modifier_type === 'Absolute') return `${money(plan.modifier_value)}/night`
  if (plan.modifier_type === 'Percent') return `${plan.modifier_value > 0 ? '+' : ''}${plan.modifier_value}%`
  return `${plan.modifier_value > 0 ? '+' : ''}${money(plan.modifier_value)}/night`
}

async function refreshQuote(): Promise<void> {
  const sequence = ++checkSequence

  if (!props.open || workingProperty.id === null || nights.value < 1) {
    quote.value = null
    availability.value = null
    quoteError.value = ''
    checksFailed.value = false
    quoteLoading.value = false
    return
  }

  quoteLoading.value = true

  const stay = {
    check_in_date: booking.value.check_in_date,
    check_out_date: booking.value.check_out_date,
    adults: booking.value.adults,
    children: booking.value.children,
    room_type_id: selectedRoomType.value?.id,
  }

  try {
    const [quoteResponse, availabilityResponse] = await Promise.all([
      // Free rooms show before a room type is chosen. A price needs the room type.
      stay.room_type_id === undefined
        ? null
        : api.get<{ data: RateQuote }>(`/properties/${workingProperty.id}/rate-quote`, {
            params: { ...stay, rate_plan_id: booking.value.rate_plan_id ? Number(booking.value.rate_plan_id) : undefined },
          }),
      api.get<{ data: AvailabilityCheck }>(`/properties/${workingProperty.id}/availability`, { params: stay }),
    ])

    // A newer request has started since this one, so its answer is out of date.
    if (sequence !== checkSequence) return

    quote.value = quoteResponse?.data.data ?? null
    availability.value = availabilityResponse.data.data
    quoteError.value = ''
    checksFailed.value = false
  } catch (e) {
    if (sequence !== checkSequence) return

    quote.value = null
    availability.value = null
    checksFailed.value = true
    quoteError.value = errorMessage(e)
  } finally {
    if (sequence === checkSequence) quoteLoading.value = false
  }
}

watch(
  () =>
    [
      props.open,
      workingProperty.id,
      booking.value.room_type_id,
      booking.value.rate_plan_id,
      booking.value.check_in_date,
      booking.value.check_out_date,
      booking.value.adults,
      booking.value.children,
      roomTypes.value.length,
    ] as const,
  () => {
    clearTimeout(quoteTimer)
    // Show loading during the debounce too, so the sidebar never shows a stale total while a new quote is pending.
    quoteLoading.value = props.open && nights.value >= 1
    quoteTimer = setTimeout(refreshQuote, 250)
  },
)

// A reason was given for one stay, so it does not carry over to another.
watch(
  () => [booking.value.room_type_id, booking.value.rate_plan_id, booking.value.check_in_date, booking.value.check_out_date],
  () => (overrideReason.value = ''),
)

function setNights(count: number) {
  if (!booking.value.check_in_date) return
  booking.value.check_out_date = addDays(booking.value.check_in_date, Math.max(count, 1))
}

// Moving check-in past check-out keeps the stay valid instead of showing an error.
function keepNights() {
  if (booking.value.check_in_date && nights.value < 1) setNights(1)
}

function useDates(dates: { check_in_date: string; check_out_date: string }) {
  booking.value.check_in_date = dates.check_in_date
  booking.value.check_out_date = dates.check_out_date
}

// ---- The room rack: every room type with its free rooms ----
interface RackRoom {
  id: number
  name: string
  price: number
  capacity: string
  fits: boolean
  full: boolean
  restricted: boolean
  chosen: boolean
  tag: string
}

const people = (count: number, one: string, many: string) => `${count} ${count === 1 ? one : many}`

function capacityText(room: RoomTypeOption): string {
  const parts = [
    room.adults_capacity === null ? '' : people(room.adults_capacity, 'adult', 'adults'),
    room.children_capacity ? people(room.children_capacity, 'child', 'children') : '',
  ].filter(Boolean)
  return parts.length ? `Holds ${parts.join(' and ')}` : 'No guest limit set'
}

// Free rooms are checked on the default rate plan, so another plan says nothing about the types not chosen.
const onDefaultPlan = computed(() => ratePlans.value.find((plan) => String(plan.id) === booking.value.rate_plan_id)?.is_default ?? true)

const rack = computed<RackRoom[]>(() =>
  roomTypes.value.map((room) => {
    const option = availability.value?.room_types.find((item) => item.id === room.id)
    const fits =
      (room.adults_capacity === null || booking.value.adults <= room.adults_capacity) &&
      (room.children_capacity === null || booking.value.children <= room.children_capacity)
    const full = option !== undefined && option.free_rooms < 1
    const chosen = String(room.id) === booking.value.room_type_id
    const restricted = !full && (chosen ? restrictions.value.length > 0 : onDefaultPlan.value && (option?.restrictions?.length ?? 0) > 0)
    return {
      id: room.id,
      name: room.name,
      price: room.base_price,
      capacity: fits ? capacityText(room) : `Too small. ${capacityText(room)}`,
      fits,
      full,
      restricted,
      chosen,
      tag: option === undefined ? '…' : full ? 'Full' : restricted ? 'Restricted' : `${option.free_rooms} free`,
    }
  }),
)
const roomTooSmall = computed(() => rack.value.some((room) => room.chosen && !room.fits))

function tagClass(room: RackRoom): string {
  if (room.full || room.restricted) return 'border-dashed border-rose-700 bg-white text-rose-800'
  if (room.chosen) return 'border-brand bg-brand text-white'
  return room.fits ? 'border-brand bg-white text-brand' : 'border-gray-300 bg-white text-muted'
}

// ---- Others staying: optional names, filled in again at check-in ----
const shownAdults = computed(() => booking.value.adults - 1)
const shownChildren = computed(() => booking.value.child_guests.slice(0, booking.value.children))
const childAgeOk = (age: number | '') => age !== '' && Number.isInteger(age) && age >= 0 && age < 18

const companions = computed(() => [
  ...booking.value.other_adults
    .slice(0, shownAdults.value)
    .filter((name) => name.trim())
    .map((name) => ({ full_name: name.trim(), age: null as number | null })),
  ...shownChildren.value.filter((child) => child.name.trim()).map((child) => ({ full_name: child.name.trim(), age: child.age === '' ? null : child.age })),
])

// ---- The booking slip ----
const dayAndTime = (day: string, time: string) => (time ? `${shortDate(day)}, ${clockTime(time)}` : shortDate(day))
const partyText = computed(() =>
  [
    people(Math.max(nights.value, 0), 'night', 'nights'),
    people(booking.value.adults, 'adult', 'adults'),
    booking.value.children ? people(booking.value.children, 'child', 'children') : '',
  ]
    .filter(Boolean)
    .join(', '),
)

// Nights in a row at the same rate share one line, so a long stay stays readable.
const rateLines = computed(() => {
  const groups: { from: string; nights: number; rate: number; season: string | null }[] = []
  for (const line of quote.value?.lines ?? []) {
    const last = groups[groups.length - 1]
    if (last && last.rate === line.rate && last.season === line.season) last.nights++
    else groups.push({ from: line.date, nights: 1, rate: line.rate, season: line.season })
  }
  return groups
})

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
    const res = await api.get<{
      data: {
        rate_plans: RatePlanOption[]
        companies: NamedOption[]
        travel_agents: NamedOption[]
        payment_arrangements: string[]
        payment_modes: string[]
      }
    }>(`/properties/${workingProperty.id}/booking-options`)
    companies.value = res.data.data.companies
    travelAgents.value = res.data.data.travel_agents
    ratePlans.value = res.data.data.rate_plans
    paymentArrangements.value = res.data.data.payment_arrangements
    paymentModes.value = res.data.data.payment_modes

    // The property's default plan is chosen unless the desk has already picked one.
    if (booking.value.rate_plan_id === '') {
      const defaultPlan = ratePlans.value.find((plan) => plan.is_default)
      if (defaultPlan) booking.value.rate_plan_id = String(defaultPlan.id)
    }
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
    const next = blankBooking()
    if (props.prefill?.checkIn) {
      next.check_in_date = props.prefill.checkIn
      next.check_out_date = addDays(props.prefill.checkIn, 1)
    }
    if (props.prefill?.roomTypeId) next.room_type_id = props.prefill.roomTypeId
    if (props.prefill?.phone) next.phone = props.prefill.phone
    if (props.prefill?.email) next.email = props.prefill.email
    booking.value = next
    if (props.prefill?.guestName) setGuestName({ name: props.prefill.guestName })
    error.value = ''
    errors.value = {}
    notice.value = ''
    waitlisted.value = false
    overrideReason.value = ''
    guestSearchOpen.value = false
    guestResults.value = []
    createdId.value = null
    createdDetail.value = null
    confirmationOpen.value = false
    confirmedNewGuest.value = false
    submissionKey.value = crypto.randomUUID()
    loadVipLevels()
    nextTick(() => panel.value?.focus())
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

// Every booking needs at least one night.
const datesInvalid = computed(() => Boolean(booking.value.check_in_date && booking.value.check_out_date) && nights.value < 1)

// What the desk still has to do, each with the field it belongs to. The server refuses these too.
const missing = computed<{ label: string; target: string }[]>(() => {
  const form = booking.value
  const list: { label: string; target: string }[] = []
  const need = (isMissing: boolean, label: string, target: string) => {
    if (isMissing) list.push({ label, target })
  }

  need(!form.check_in_date, 'Check-in date', 'nb-check-in')
  need(!form.check_out_date || datesInvalid.value, 'Check-out date', 'nb-check-out')
  need(selectedRoomType.value === null, 'Room', 'nb-first-room')
  need(roomTooSmall.value, 'A room that fits everyone', 'nb-first-room')
  need(!form.first_name.trim(), 'First name', 'nb-first-name')
  need(!form.phone.trim() && !form.email.trim(), 'Phone or email', 'nb-phone')
  // A child may be left out, but half a child's details would be lost or read as an adult at check-in.
  shownChildren.value.forEach((child, index) => {
    need(child.age !== '' && !child.name.trim(), `Name of child ${index + 1}`, `nb-child-name-${index}`)
    need((child.age !== '' || child.name.trim() !== '') && !childAgeOk(child.age), `Age of child ${index + 1}, 0 to 17`, `nb-child-age-${index}`)
  })
  // The waitlist needs only a stay and a way to reach the guest.
  if (waitlistOnly.value) return list

  need(restrictions.value.length > 0 && !overrideReason.value.trim(), 'Reason for the exception', 'nb-override')

  // A phone used under other names needs staff to pick one of them, or confirm a new guest.
  need(otherGuests.value.length > 0 && !confirmedNewGuest.value, 'Whose phone this is', 'nb-phone-match')
  need(!form.guest_history_reviewed, 'Guest history check', 'nb-history')
  need(!form.special_requests_reviewed, 'Special requests check', 'nb-requests-reviewed')
  if (form.payment_arrangement === 'Deposit paid') {
    need(!(Number(form.advance_amount) > 0), 'Deposit amount', 'nb-deposit')
    need(MODES_NEEDING_REFERENCE.includes(form.payment_mode) && !form.payment_reference.trim(), 'Payment reference', 'nb-reference')
  }
  need(form.payment_arrangement === 'Bill to company' && !form.company, 'Company to bill', 'nb-company')
  return list
})

const canConfirm = computed(() => createdId.value === null && !saving.value && !waitlistOnly.value && missing.value.length === 0)

const panel = ref<HTMLElement | null>(null)

function goToField(target: string) {
  const field = document.getElementById(target)
  // The first room can be too small to pick, and a disabled field takes no focus, so its row still scrolls into view.
  ;(field?.closest('label') ?? field)?.scrollIntoView({ block: 'center' })
  field?.focus({ preventScroll: true })
}

const notice = ref('')
const waitlisting = ref(false)
// The guest is on the waitlist, so the form is finished and cannot add them twice.
const waitlisted = ref(false)

// Only a stay that is fully booked or restricted can go on the waitlist, and the guest must be reachable.
const canWaitlist = computed(
  () => !waitlisting.value && !waitlisted.value && waitlistOnly.value && (restrictions.value.length > 0 || availability.value?.can_waitlist === true) && missing.value.length === 0,
)

async function joinWaitlist() {
  if (!canWaitlist.value || workingProperty.id === null) return
  waitlisting.value = true
  error.value = ''
  errors.value = {}
  notice.value = ''

  try {
    await api.post(`/properties/${workingProperty.id}/waitlist`, {
      first_name: booking.value.first_name.trim(),
      last_name: booking.value.last_name.trim() || null,
      phone: booking.value.phone || null,
      email: booking.value.email || null,
      room_type_id: Number(booking.value.room_type_id),
      check_in_date: booking.value.check_in_date,
      check_out_date: booking.value.check_out_date,
      adults: booking.value.adults,
      children: booking.value.children,
      rate_plan_id: booking.value.rate_plan_id ? Number(booking.value.rate_plan_id) : null,
      booked_via: booking.value.booked_via || null,
      market_segment: booking.value.market_segment || null,
      purpose: booking.value.purpose_of_visit || null,
      special_requests: booking.value.special_requests || null,
      nationality: booking.value.nationality.trim() || null,
      occupants: companions.value,
      arrival_time: booking.value.arrival_time || null,
      departure_time: booking.value.departure_time || null,
    })
    waitlisted.value = true
    notice.value = `${guestName.value} is on the waitlist for ${shortDate(booking.value.check_in_date)}. Book them from the Waitlist screen when the dates open up.`
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    waitlisting.value = false
  }
}

// Loads the saved booking so the confirmation shows what the server stored, not what the form held.
async function loadCreatedDetail() {
  if (createdId.value === null || workingProperty.id === null) return
  const res = await api.get<{ data: ReservationDetail }>(`/properties/${workingProperty.id}/reservations/${createdId.value}`)
  createdDetail.value = res.data.data
}

async function openConfirmation() {
  openingConfirmation.value = true
  error.value = ''
  try {
    await loadCreatedDetail()
    confirmationOpen.value = true
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    openingConfirmation.value = false
  }
}

async function onConfirmationRecorded() {
  try {
    await loadCreatedDetail()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Done closes the panel. The parent reloads the bookings list when it hears about the new booking.
function finishBooking() {
  if (createdId.value === null) return
  emit('created', createdId.value)
}

async function submit() {
  if (!canConfirm.value || workingProperty.id === null) return
  saving.value = true
  error.value = ''
  errors.value = {}

  try {
    const res = await api.post<{ data: { id: number } }>(`/properties/${workingProperty.id}/reservations`, {
      idempotency_key: submissionKey.value,
      new_guest: confirmedNewGuest.value,
      first_name: booking.value.first_name.trim(),
      last_name: booking.value.last_name.trim() || null,
      phone: booking.value.phone || null,
      email: booking.value.email || null,
      nationality: booking.value.nationality.trim() || null,
      occupants: companions.value,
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
      title: booking.value.title || null,
      address_line: booking.value.address_line || null,
      city: booking.value.city || null,
      other_contacts: booking.value.other_contacts || null,
      customer_type: booking.value.customer_type || null,
      arrival_time: booking.value.arrival_time || null,
      departure_time: booking.value.departure_time || null,
      special_needs: booking.value.special_needs || null,
      other_services: booking.value.other_services || null,
      rate_plan_id: booking.value.rate_plan_id ? Number(booking.value.rate_plan_id) : null,
      payment_arrangement: booking.value.payment_arrangement,
      advance_amount: booking.value.payment_arrangement === 'Deposit paid' ? Number(booking.value.advance_amount) : null,
      payment_mode: booking.value.payment_mode || null,
      payment_reference: booking.value.payment_arrangement === 'Deposit paid' ? booking.value.payment_reference || null : null,
      guest_history_reviewed: booking.value.guest_history_reviewed,
      special_requests_reviewed: booking.value.special_requests_reviewed,
      special_requests_guaranteed: booking.value.special_requests_guaranteed,
      restriction_override_reason: restrictions.value.length > 0 ? overrideReason.value.trim() || null : undefined,
    })
    createdId.value = res.data.data.id
    notice.value = 'Booking saved. Give the guest the booking confirmation and record it.'
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
    // A rule was added after the price was shown: load it, so the form says what to do next.
    if (errors.value.rate_restrictions) refreshQuote()
  } finally {
    saving.value = false
  }
}

/** Esc closes an empty form or a saved booking. Once something is typed only the Close and Cancel buttons do. */
function closeOnEscape() {
  if (createdId.value !== null || (!guestName.value && !booking.value.phone && !booking.value.email)) emit('close')
}
</script>

<template>
  <!-- A click outside does not close the form, so a stray click cannot lose what was typed. -->
  <div v-if="open" class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />

  <aside data-tour="fd.nb"
    v-if="open"
    ref="panel"
    tabindex="-1"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-6xl outline-none"
    role="dialog"
    aria-modal="true"
    aria-labelledby="new-booking-title"
    @keydown.esc="closeOnEscape"
  >
    <form class="flex h-full w-full flex-col overflow-hidden bg-white shadow-2xl ring-1 ring-brand-line" @submit.prevent="submit">
      <header class="flex items-center justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="new-booking-title" class="font-bold text-ink">New booking</h2>
          <p class="text-sm text-muted">{{ propertyName }}</p>
        </div>
        <!-- Starting a lesson closes this form, so the button goes once there is something to lose. -->
        <PageTutorialButton v-if="createdId === null && !guestName && !booking.phone && !booking.email" lesson="fd-new-booking" label="Panel tutorial" class="ml-auto" />
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="emit('close')"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="min-h-0 flex-1 overflow-y-auto lg:grid lg:grid-cols-[minmax(0,1fr)_21rem] lg:overflow-hidden">
        <!-- The form follows the order of a booking call: when, which room, who, what they need, how they pay. -->
        <div class="min-h-0 px-6 lg:overflow-y-auto">
          <p v-if="checksFailed" class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
            Free rooms and prices could not be checked. {{ quoteError }} The server checks again when you confirm.
          </p>

          <!-- A saved booking is changed from Bookings, not here. -->
          <fieldset :disabled="createdId !== null || waitlisted" class="min-w-0 divide-y divide-brand-line">
            <section :class="sectionClass" aria-labelledby="nb-stay">
              <div>
                <h3 id="nb-stay" class="text-sm font-bold text-ink">Stay</h3>
                <p :class="askClass">When do they arrive and leave, and how many people?</p>
              </div>
              <div class="min-w-0 space-y-4">
                <div class="grid gap-4 sm:grid-cols-3">
                  <label :class="labelClass">
                    Check-in
                    <input data-tour="fd.nb.check-in" id="nb-check-in" v-model="booking.check_in_date" type="date" required :class="inputClass" @change="keepNights" />
                    <span v-if="errors.check_in_date" :class="errorClass">{{ errors.check_in_date }}</span>
                  </label>
                  <label :class="labelClass">
                    Check-out
                    <input data-tour="fd.nb.check-out"
                      id="nb-check-out"
                      v-model="booking.check_out_date"
                      type="date"
                      required
                      :min="booking.check_in_date ? addDays(booking.check_in_date, 1) : undefined"
                      :class="inputClass"
                    />
                    <span v-if="errors.check_out_date" :class="errorClass">{{ errors.check_out_date }}</span>
                    <span v-else-if="datesInvalid" :class="errorClass">Check-out must be after check-in.</span>
                  </label>
                  <div data-tour="fd.nb.nights" role="group" aria-labelledby="nb-nights">
                    <span id="nb-nights" class="block text-sm font-medium text-ink">Nights</span>
                    <div :class="stepperClass">
                      <button type="button" :class="stepperButton" :disabled="nights <= 1" aria-label="Fewer nights" @click="setNights(nights - 1)">
                        <Icon name="minus" />
                      </button>
                      <output class="flex-1 text-center text-sm font-semibold tabular-nums text-ink">{{ Math.max(nights, 0) }}</output>
                      <button type="button" :class="stepperButton" aria-label="More nights" @click="setNights(nights + 1)"><Icon name="plus" /></button>
                    </div>
                  </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                  <label :class="labelClass">
                    Arrival time
                    <input data-tour="fd.nb.arrival-time" v-model="booking.arrival_time" type="time" :class="inputClass" />
                    <span v-if="errors.arrival_time" :class="errorClass">{{ errors.arrival_time }}</span>
                  </label>
                  <label :class="labelClass">
                    Departure time
                    <input data-tour="fd.nb.departure-time" v-model="booking.departure_time" type="time" :class="inputClass" />
                    <span v-if="errors.departure_time" :class="errorClass">{{ errors.departure_time }}</span>
                  </label>
                </div>

                <template v-if="hotelDate && booking.check_in_date">
                  <p v-if="booking.check_in_date < hotelDate" class="text-xs font-medium text-amber-800">
                    Check-in is before the hotel's date, {{ shortDate(hotelDate) }}.
                  </p>
                  <p v-else-if="booking.check_in_date > hotelDate" class="text-xs text-muted">
                    The hotel's date is {{ shortDate(hotelDate) }}. This guest can check in once it reaches {{ shortDate(booking.check_in_date) }}.
                  </p>
                  <p v-else class="text-xs text-muted">Arriving today, by the hotel's date.</p>
                </template>

                <div class="grid gap-4 sm:grid-cols-3">
                  <div data-tour="fd.nb.adults" role="group" aria-labelledby="nb-adults">
                    <span id="nb-adults" class="block text-sm font-medium text-ink">Adults</span>
                    <div :class="stepperClass">
                      <button type="button" :class="stepperButton" :disabled="booking.adults <= 1" aria-label="Fewer adults" @click="booking.adults--">
                        <Icon name="minus" />
                      </button>
                      <output class="flex-1 text-center text-sm font-semibold tabular-nums text-ink">{{ booking.adults }}</output>
                      <button type="button" :class="stepperButton" :disabled="booking.adults >= MAX_ADULTS" aria-label="More adults" @click="booking.adults++">
                        <Icon name="plus" />
                      </button>
                    </div>
                    <span v-if="errors.adults" :class="errorClass">{{ errors.adults }}</span>
                  </div>
                  <div data-tour="fd.nb.children" role="group" aria-labelledby="nb-children">
                    <span id="nb-children" class="block text-sm font-medium text-ink">Children</span>
                    <div :class="stepperClass">
                      <button type="button" :class="stepperButton" :disabled="booking.children <= 0" aria-label="Fewer children" @click="booking.children--">
                        <Icon name="minus" />
                      </button>
                      <output class="flex-1 text-center text-sm font-semibold tabular-nums text-ink">{{ booking.children }}</output>
                      <button type="button" :class="stepperButton" :disabled="booking.children >= MAX_CHILDREN" aria-label="More children" @click="booking.children++">
                        <Icon name="plus" />
                      </button>
                    </div>
                    <span v-if="errors.children" :class="errorClass">{{ errors.children }}</span>
                  </div>
                </div>
              </div>
            </section>

            <section :class="sectionClass" aria-labelledby="nb-room">
              <div>
                <h3 id="nb-room" class="text-sm font-bold text-ink">Room</h3>
                <p :class="askClass">Offer what is free on these dates.</p>
              </div>
              <div class="min-w-0 space-y-4">
                <div v-if="roomTypesLoading" class="flex justify-center py-8"><Spinner /></div>
                <p v-else-if="!roomTypes.length" class="text-sm text-muted">This hotel has no room types yet. Add them in the hotel's configuration.</p>
                <!-- The key rack: one tag per room type, with how many rooms are left. A full type can still be picked, for the waitlist. -->
                <div data-tour="fd.nb.rooms" v-else role="radiogroup" aria-labelledby="nb-room" class="divide-y divide-brand-line rounded-xl ring-1 ring-brand-line">
                  <label
                    v-for="(room, index) in rack"
                    :key="room.id"
                    class="relative flex items-center gap-3 px-3 py-3 sm:gap-4 transition-colors first:rounded-t-sm last:rounded-b-sm has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand"
                    :class="[room.chosen ? 'bg-brand-soft' : room.fits ? 'hover:bg-gray-100' : '', room.fits || room.chosen ? 'cursor-pointer' : 'cursor-not-allowed']"
                  >
                    <input
                      :id="index === 0 ? 'nb-first-room' : undefined"
                      v-model="booking.room_type_id"
                      type="radio"
                      name="room-type"
                      :value="String(room.id)"
                      :disabled="!room.fits && !room.chosen"
                      class="sr-only"
                    />
                    <span
                      class="inline-flex h-7 w-20 shrink-0 sm:w-24 items-center gap-2.5 rounded-l-xl rounded-r-md border pl-2.5 text-xs font-semibold tabular-nums transition-opacity"
                      :class="[tagClass(room), { 'opacity-50': quoteLoading }]"
                    >
                      <!-- The hole the key ring goes through. -->
                      <span class="size-2 shrink-0 rounded-full" :class="room.chosen && !room.full && !room.restricted ? 'bg-white' : 'border border-current'" aria-hidden="true" />
                      {{ room.tag }}
                    </span>
                    <span class="min-w-0 flex-1">
                      <span class="block truncate text-sm font-semibold" :class="room.fits ? 'text-ink' : 'text-muted'">{{ room.name }}</span>
                      <span class="block text-xs" :class="room.fits ? 'text-muted' : 'font-medium text-amber-800'">{{ room.capacity }}</span>
                    </span>
                    <span class="shrink-0 text-right text-sm tabular-nums" :class="room.fits ? 'text-ink' : 'text-muted'">
                      {{ money(room.price) }}
                      <span class="block text-xs text-muted"><span class="hidden sm:inline">base price </span>a night</span>
                    </span>
                    <Icon name="check" class="hidden! text-brand sm:inline-block!" :class="{ invisible: !room.chosen }" />
                  </label>
                </div>
                <span v-if="errors.room_type_id" :class="errorClass">{{ errors.room_type_id }}</span>

                <RestrictionNotice v-if="!fullyBooked" v-model:reason="overrideReason" :messages="restrictions" field-id="nb-override" />

                <div v-if="(fullyBooked || restrictions.length) && availability?.alternatives" class="rounded-xl bg-amber-50 p-4 text-sm text-amber-950">
                  <h4 class="font-semibold">{{ fullyBooked ? `${selectedRoomType?.name} is full on these dates` : 'What you can offer instead' }}</h4>
                  <ul v-if="availability.alternatives.room_types.length || availability.alternatives.dates.length" class="mt-2 divide-y divide-amber-200">
                    <li v-for="option in availability.alternatives.room_types" :key="option.id" class="flex items-center justify-between gap-3 py-2">
                      <span>{{ option.name }}, {{ option.free_rooms }} free, {{ money(option.total) }} in total</span>
                      <button type="button" class="shrink-0 font-semibold text-brand underline underline-offset-4" @click="booking.room_type_id = String(option.id)">
                        Use this room
                      </button>
                    </li>
                    <li v-for="date in availability.alternatives.dates" :key="date.check_in_date" class="flex items-center justify-between gap-3 py-2">
                      <span>{{ shortDate(date.check_in_date) }} to {{ shortDate(date.check_out_date) }}, {{ date.free_rooms }} free</span>
                      <button type="button" class="shrink-0 font-semibold text-brand underline underline-offset-4" @click="useDates(date)">Use these dates</button>
                    </li>
                  </ul>
                  <p v-else class="mt-1">No other room or nearby date is open. You can add the guest to the waitlist.</p>
                </div>

                <label v-if="ratePlans.length" :class="labelClass">
                  Rate plan
                  <select data-tour="fd.nb.rate-plan" v-model="booking.rate_plan_id" :class="inputClass">
                    <option v-for="plan in ratePlans" :key="plan.id" :value="String(plan.id)">{{ plan.name }} ({{ planLabel(plan) }})</option>
                  </select>
                  <span v-if="quote?.rate_plan?.cancellation_policy" class="mt-1 block text-xs font-normal text-muted">
                    Cancellation: {{ quote.rate_plan.cancellation_policy }}
                  </span>
                  <span v-if="quote?.non_refundable" class="mt-1 block text-xs font-semibold text-red-700">This rate is non-refundable. Tell the guest.</span>
                </label>
              </div>
            </section>

            <section :class="sectionClass" aria-labelledby="nb-guest">
              <div>
                <h3 id="nb-guest" class="text-sm font-bold text-ink">Guest</h3>
                <p :class="askClass">Who is staying, and have they stayed before?</p>
              </div>
              <div class="min-w-0 space-y-4">
                <div class="grid gap-4 sm:grid-cols-2">
                  <label :class="labelClass">
                    First name
                    <input data-tour="fd.nb.first-name" id="nb-first-name" v-model="booking.first_name" required maxlength="120" autocomplete="off" :class="inputClass" />
                    <span v-if="errors.first_name || errors.guest_name" :class="errorClass">{{ errors.first_name ?? errors.guest_name }}</span>
                  </label>
                  <label :class="labelClass">
                    Last name
                    <input data-tour="fd.nb.last-name" v-model="booking.last_name" maxlength="120" autocomplete="off" placeholder="Leave empty if one name" :class="inputClass" />
                    <span v-if="errors.last_name" :class="errorClass">{{ errors.last_name }}</span>
                  </label>
                  <label :class="labelClass">
                    Phone
                    <input data-tour="fd.nb.phone" id="nb-phone" v-model="booking.phone" type="tel" maxlength="50" autocomplete="off" placeholder="e.g. 0917 123 4567" :class="inputClass" />
                    <span v-if="errors.phone" :class="errorClass">{{ errors.phone }}</span>
                  </label>
                  <label :class="labelClass">
                    Email
                    <input data-tour="fd.nb.email" v-model="booking.email" type="email" maxlength="255" autocomplete="off" :class="inputClass" />
                    <span v-if="errors.email" :class="errorClass">{{ errors.email }}</span>
                  </label>
                  <label :class="labelClass">
                    Nationality (optional)
                    <input data-tour="fd.nb.nationality" v-model="booking.nationality" maxlength="100" autocomplete="off" :class="inputClass" />
                    <span v-if="errors.nationality" :class="errorClass">{{ errors.nationality }}</span>
                  </label>
                </div>

                <p v-if="sameGuest" class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-900" data-test="returning-guest">
                  <Icon name="circle-check" /> Returning guest {{ sameGuest.code }}. This stay is added to their history.
                </p>
                <div v-else-if="otherGuests.length" id="nb-phone-match" tabindex="-1" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-950" data-test="phone-match">
                  <p class="font-semibold">This phone was used under another name. Is it one of these guests?</p>
                  <div class="mt-2 flex flex-wrap gap-2">
                    <button v-for="guest in otherGuests" :key="guest.id" type="button" :class="secondaryButton" @click="useKnownGuest(guest)">
                      {{ guest.name }} ({{ guest.code }})
                    </button>
                    <button
                      type="button"
                      :aria-pressed="confirmedNewGuest"
                      :class="[secondaryButton, { 'bg-amber-200! ring-amber-700!': confirmedNewGuest }]"
                      @click="confirmedNewGuest = !confirmedNewGuest"
                    >
                      <Icon v-if="confirmedNewGuest" name="check" />
                      No, this is a new guest
                    </button>
                  </div>
                </div>

                <div data-test="guest-search">
                  <button data-tour="fd.nb.search" type="button" :class="secondaryButton" :disabled="guestSearchLoading" @click="searchGuests">
                    <Icon name="magnifying-glass" />
                    {{ guestSearchLoading ? 'Searching…' : 'Search past guests' }}
                  </button>

                  <div data-tour="fd.nb.search-results" v-if="guestSearchOpen && !guestSearchLoading" class="mt-3 rounded-xl px-3 ring-1 ring-brand-line" data-test="guest-search-results">
                    <p v-if="guestSearchError" class="py-3 text-sm text-red-700">{{ guestSearchError }}</p>
                    <p v-else-if="!guestResults.length" class="py-3 text-sm text-muted">No past guest matches. Keep these details to book a new guest.</p>
                    <ul v-else class="divide-y divide-brand-line">
                      <li v-for="guest in guestResults" :key="guest.id" class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <div class="min-w-0">
                          <p class="font-semibold text-ink">
                            {{ guest.name }} <span class="font-normal text-muted">({{ guest.code }})</span>
                            <span v-if="guest.vip" class="ml-1 rounded-md bg-brand-soft px-1.5 py-0.5 text-xs text-brand">{{ guest.vip_level ?? 'VIP' }}</span>
                          </p>
                          <p class="text-xs text-muted">{{ [guest.phone, guest.email].filter(Boolean).join(', ') || 'No contact details' }}</p>
                          <p class="text-xs text-muted">
                            {{ people(guest.stays, 'stay', 'stays') }}<template v-if="guest.upcoming">, {{ guest.upcoming }} upcoming</template>. {{ stayLine(guest) }}.
                          </p>
                        </div>
                        <button type="button" :class="secondaryButton" @click="useSearchedGuest(guest)">Use this guest</button>
                      </li>
                    </ul>
                  </div>
                </div>

                <label data-tour="fd.nb.history" :class="checkLabel">
                  <input id="nb-history" v-model="booking.guest_history_reviewed" type="checkbox" :class="checkboxClass" />
                  <span>
                    I checked the guest's history
                    <span v-if="errors.guest_history_reviewed" :class="errorClass">{{ errors.guest_history_reviewed }}</span>
                  </span>
                </label>

                <div data-tour="fd.nb.others" v-if="shownAdults + booking.children > 0" role="group" aria-labelledby="nb-others" class="border-t border-brand-line pt-4" data-test="others-staying">
                  <h4 id="nb-others" class="text-sm font-semibold text-ink">Others staying (optional)</h4>
                  <p class="mt-0.5 text-xs text-muted">Names given here are filled in at check-in. IDs are taken then.</p>
                  <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <label v-for="number in shownAdults" :key="`adult-${number}`" :class="labelClass">
                      Adult {{ number + 1 }}
                      <input v-model="booking.other_adults[number - 1]" maxlength="255" autocomplete="off" placeholder="Full name" :class="inputClass" />
                    </label>
                    <div v-for="(child, index) in shownChildren" :key="`child-${index}`" class="grid grid-cols-[minmax(0,1fr)_5rem] gap-2">
                      <label :class="labelClass">
                        Child {{ index + 1 }}
                        <input :id="`nb-child-name-${index}`" v-model="child.name" maxlength="255" autocomplete="off" placeholder="Full name" :class="inputClass" />
                      </label>
                      <label :class="labelClass">
                        Age
                        <input :id="`nb-child-age-${index}`" v-model.number="child.age" type="number" min="0" max="17" :class="inputClass" />
                      </label>
                    </div>
                  </div>
                  <span v-if="errors.occupants" :class="errorClass">{{ errors.occupants }}</span>
                </div>
              </div>
            </section>

            <section :class="sectionClass" aria-labelledby="nb-requests">
              <div>
                <h3 id="nb-requests" class="text-sm font-bold text-ink">Requests</h3>
                <p :class="askClass">Is there anything they need for the stay?</p>
              </div>
              <div class="min-w-0 space-y-4">
                <label :class="labelClass">
                  Special requests
                  <textarea data-tour="fd.nb.requests" v-model="booking.special_requests" rows="2" maxlength="2000" placeholder="e.g. high floor, quiet room, extra pillows" :class="inputClass" />
                  <span v-if="errors.special_requests" :class="errorClass">{{ errors.special_requests }}</span>
                </label>
                <div class="grid gap-4 sm:grid-cols-2">
                  <label :class="labelClass">
                    Special needs
                    <input data-tour="fd.nb.needs" v-model="booking.special_needs" maxlength="2000" placeholder="e.g. wheelchair access, allergies" :class="inputClass" />
                  </label>
                  <label :class="labelClass">
                    Other services
                    <input data-tour="fd.nb.services" v-model="booking.other_services" maxlength="2000" placeholder="e.g. airport pickup, spa" :class="inputClass" />
                  </label>
                </div>
                <div data-tour="fd.nb.extras" class="flex flex-wrap gap-x-6 gap-y-2">
                  <label :class="checkLabel"><input v-model="booking.early_checkin" type="checkbox" :class="checkboxClass" /> Early check-in</label>
                  <label :class="checkLabel"><input v-model="booking.late_checkout" type="checkbox" :class="checkboxClass" /> Late check-out</label>
                  <label :class="checkLabel"><input v-model="booking.valet_parking" type="checkbox" :class="checkboxClass" /> Valet parking</label>
                </div>
                <label data-tour="fd.nb.requests-reviewed" :class="checkLabel">
                  <input id="nb-requests-reviewed" v-model="booking.special_requests_reviewed" type="checkbox" :class="checkboxClass" />
                  <span>
                    I asked about special requests and told the guest they are not guaranteed
                    <span v-if="errors.special_requests_reviewed" :class="errorClass">{{ errors.special_requests_reviewed }}</span>
                  </span>
                </label>
              </div>
            </section>

            <section :class="sectionClass" aria-labelledby="nb-payment">
              <div>
                <h3 id="nb-payment" class="text-sm font-bold text-ink">Payment</h3>
                <p :class="askClass">How will the stay be paid?</p>
              </div>
              <div class="min-w-0 space-y-4">
                <div class="grid gap-4 sm:grid-cols-2">
                  <label :class="labelClass">
                    Payment arrangement
                    <select data-tour="fd.nb.arrangement" v-model="booking.payment_arrangement" :class="inputClass">
                      <option v-for="arrangement in paymentArrangements" :key="arrangement">{{ arrangement }}</option>
                    </select>
                    <span v-if="errors.payment_arrangement" :class="errorClass">{{ errors.payment_arrangement }}</span>
                  </label>
                  <label :class="labelClass">
                    Company{{ booking.payment_arrangement === 'Bill to company' ? '' : ' (optional)' }}
                    <select data-tour="fd.nb.company" id="nb-company" v-model="booking.company" :class="inputClass">
                      <option value="">None</option>
                      <option v-for="company in companies" :key="company.id" :value="String(company.id)">{{ company.name }}</option>
                    </select>
                    <span v-if="errors.company_id" :class="errorClass">{{ errors.company_id }}</span>
                  </label>
                </div>
                <div v-if="booking.payment_arrangement === 'Deposit paid'" class="grid gap-4 sm:grid-cols-3">
                  <label :class="labelClass">
                    Deposit amount
                    <input data-tour="fd.nb.deposit" id="nb-deposit" v-model="booking.advance_amount" inputmode="decimal" placeholder="0.00" :class="inputClass" />
                    <span v-if="errors.advance_amount" :class="errorClass">{{ errors.advance_amount }}</span>
                    <span v-else-if="total > 0" class="mt-1 block text-xs font-normal text-muted">20% to 30%: {{ money(total * 0.2) }} to {{ money(total * 0.3) }}</span>
                  </label>
                  <label :class="labelClass">
                    Paid by
                    <select data-tour="fd.nb.payment-mode" v-model="booking.payment_mode" :class="inputClass">
                      <option v-for="modeOption in paymentModes" :key="modeOption">{{ modeOption }}</option>
                    </select>
                    <span v-if="errors.payment_mode" :class="errorClass">{{ errors.payment_mode }}</span>
                  </label>
                  <label :class="labelClass">
                    Reference{{ MODES_NEEDING_REFERENCE.includes(booking.payment_mode) ? '' : ' (optional)' }}
                    <input data-tour="fd.nb.reference" id="nb-reference" v-model="booking.payment_reference" maxlength="255" placeholder="Receipt number" :class="inputClass" />
                    <span v-if="errors.payment_reference" :class="errorClass">{{ errors.payment_reference }}</span>
                  </label>
                </div>
              </div>
            </section>

            <details class="group py-4" data-test="customer-profile">
              <summary data-tour="fd.nb.more" class="flex cursor-pointer list-none items-center justify-between gap-4 rounded-lg py-2 text-sm">
                <span>
                  <span class="mr-3 font-bold text-ink">More details</span>
                  <span class="text-muted">Address, VIP level, travel agent and how they booked. All optional.</span>
                </span>
                <Icon name="chevron-down" class="text-muted transition group-open:rotate-180 motion-reduce:transition-none" />
              </summary>
              <div data-tour="fd.nb.more-fields" class="grid gap-4 pb-4 pt-4 sm:grid-cols-2 md:pl-36">
                <label :class="labelClass">
                  Title
                  <select v-model="booking.title" :class="inputClass">
                    <option value="">None</option>
                    <option v-for="title in titles" :key="title" :value="title">{{ title }}</option>
                  </select>
                </label>
                <label :class="labelClass">
                  VIP level
                  <select data-tour="fd.nb.vip" v-model="booking.vip_level_id" :class="inputClass">
                    <option value="">None</option>
                    <option v-for="level in vipLevels" :key="level.id" :value="String(level.id)">{{ level.name }}</option>
                  </select>
                </label>
                <label :class="labelClass">
                  Address
                  <input v-model="booking.address_line" maxlength="255" :class="inputClass" />
                </label>
                <label :class="labelClass">
                  City
                  <input v-model="booking.city" maxlength="255" :class="inputClass" />
                </label>
                <label :class="[labelClass, 'sm:col-span-2']">
                  Other contact details
                  <textarea v-model="booking.other_contacts" rows="2" maxlength="1000" :class="inputClass" />
                </label>
                <label :class="labelClass">
                  Booked via
                  <select data-tour="fd.nb.booked-via" v-model="booking.booked_via" :class="inputClass">
                    <option v-for="channel in bookedViaOptions" :key="channel">{{ channel }}</option>
                  </select>
                  <span v-if="booking.booked_via === 'Walk-in'" class="mt-1 block text-xs font-normal text-muted">After saving, check the guest in from Guests in Hotel.</span>
                </label>
                <label :class="labelClass">
                  Travel agent
                  <select v-model="booking.travel_agent" :class="inputClass">
                    <option value="">None</option>
                    <option v-for="agent in travelAgents" :key="agent.id" :value="String(agent.id)">{{ agent.name }}</option>
                  </select>
                </label>
                <label :class="labelClass">
                  Customer type
                  <select v-model="booking.customer_type" :class="inputClass">
                    <option value="">Not set</option>
                    <option v-for="customerType in customerTypes" :key="customerType" :value="customerType">{{ customerType }}</option>
                  </select>
                </label>
                <label :class="labelClass">
                  Market segment
                  <select v-model="booking.market_segment" :class="inputClass">
                    <option value="">Not set</option>
                    <option v-for="segment in marketSegments" :key="segment" :value="segment">{{ segment }}</option>
                  </select>
                </label>
                <label :class="labelClass">
                  Purpose of visit
                  <select v-model="booking.purpose_of_visit" :class="inputClass">
                    <option value="">Not set</option>
                    <option v-for="purpose in purposes" :key="purpose">{{ purpose }}</option>
                  </select>
                </label>
              </div>
            </details>
          </fieldset>
        </div>

        <!-- The booking slip fills in as the call goes on, then says what is still missing. -->
        <aside class="flex min-h-0 flex-col border-t border-brand-line bg-gray-50 lg:border-l lg:border-t-0" aria-labelledby="nb-slip">
          <div data-tour="fd.nb.slip" class="min-h-0 flex-1 px-6 py-5 lg:overflow-y-auto">
            <h3 id="nb-slip" class="break-words font-bold text-ink">{{ guestName || 'Booking slip' }}</h3>
            <dl v-if="booking.check_in_date && booking.check_out_date" class="mt-2 grid grid-cols-[4.5rem_minmax(0,1fr)] gap-y-0.5 text-sm tabular-nums">
              <dt class="text-muted">Arrives</dt>
              <dd class="text-ink">{{ dayAndTime(booking.check_in_date, booking.arrival_time) }}</dd>
              <dt class="text-muted">Leaves</dt>
              <dd class="text-ink">{{ dayAndTime(booking.check_out_date, booking.departure_time) }}</dd>
            </dl>
            <p v-else class="mt-1 text-sm text-ink">No dates yet</p>
            <p class="mt-1 text-sm text-muted">{{ partyText }}</p>

            <div class="mt-5 border-t border-brand-line pt-4 text-sm">
              <p v-if="!selectedRoomType" class="text-muted">Choose a room to see the price.</p>
              <div v-else-if="quoteLoading" class="flex items-center gap-3 text-muted" role="status"><Spinner size="sm" /> Working out the price…</div>
              <template v-else-if="quote">
                <p class="font-semibold text-ink">{{ selectedRoomType.name }}</p>
                <dl class="mt-2 space-y-2 tabular-nums">
                  <div v-for="line in rateLines" :key="line.from" class="flex justify-between gap-3">
                    <dt class="text-muted">
                      {{ people(line.nights, 'night', 'nights') }} at {{ money(line.rate) }}
                      <span v-if="line.season" class="block text-xs">{{ line.season }}, from {{ shortDate(line.from) }}</span>
                    </dt>
                    <dd class="text-ink">{{ money(line.rate * line.nights) }}</dd>
                  </div>
                  <div class="flex justify-between gap-3">
                    <dt class="text-muted">Tax ({{ quote.tax_percent }}%)</dt>
                    <dd class="text-ink">{{ money(quote.tax) }}</dd>
                  </div>
                  <div class="flex items-baseline justify-between gap-3 border-t border-ink pt-3 font-bold text-ink">
                    <dt>Total</dt>
                    <!-- The double line an accountant draws under a finished sum, as on the bill. -->
                    <dd class="border-b-4 border-double border-ink pb-0.5 text-base">{{ money(quote.total) }}</dd>
                  </div>
                </dl>
                <details v-if="quote.not_included.length" class="mt-4 text-xs text-muted">
                  <summary class="cursor-pointer">What this price leaves out</summary>
                  <ul class="mt-2 list-disc space-y-1 pl-4">
                    <li v-for="item in quote.not_included" :key="item">{{ item }}</li>
                  </ul>
                </details>
              </template>
              <p v-else class="text-red-700">{{ quoteError || 'Choose valid dates to see the price.' }}</p>
            </div>
          </div>

          <div data-tour="fd.nb.finish" class="space-y-3 border-t border-brand-line bg-white px-6 py-4">
            <!-- Results show beside the button that caused them, wherever the form is scrolled to. -->
            <div aria-live="polite" class="empty:hidden *:mb-0!"><Alert class="rounded-lg!" :message="error" /><Alert class="rounded-lg!" :message="notice" tone="success" /></div>
            <template v-if="createdId !== null">
              <button type="button" :disabled="openingConfirmation" :class="primaryButton" @click="openConfirmation">
                {{ openingConfirmation ? 'Opening…' : 'Booking confirmation' }}
              </button>
              <button type="button" :class="[secondaryButton, 'w-full']" @click="finishBooking">Done</button>
            </template>

            <button v-else-if="waitlisted" type="button" :class="primaryButton" @click="emit('close')">Done</button>

            <template v-else>
              <div v-if="missing.length" data-test="still-needed">
                <p class="text-sm font-semibold text-ink">Still needed</p>
                <ul class="mt-1">
                  <li v-for="item in missing" :key="item.label">
                    <button
                      type="button"
                      class="flex w-full items-center gap-2.5 rounded-lg py-1 text-left text-sm text-muted hover:text-brand hover:underline"
                      @click="goToField(item.target)"
                    >
                      <span class="size-2.5 shrink-0 rounded-full border border-current" aria-hidden="true" />
                      {{ item.label }}
                    </button>
                  </li>
                </ul>
              </div>
              <p v-else-if="!waitlistOnly" class="flex items-center gap-2 text-sm font-medium text-emerald-800"><Icon name="circle-check" /> Ready to confirm</p>

              <button v-if="waitlistOnly" type="button" :disabled="!canWaitlist" :class="primaryButton" @click="joinWaitlist">
                {{ waitlisting ? 'Adding…' : 'Add to waitlist' }}
              </button>
              <button data-tour="fd.nb.confirm" v-else type="submit" :disabled="!canConfirm" :class="primaryButton">{{ saving ? 'Saving…' : 'Confirm booking' }}</button>
              <button data-tour="fd.nb.cancel" type="button" :class="[secondaryButton, 'w-full']" @click="emit('close')">Cancel</button>
            </template>
          </div>
        </aside>
      </div>
    </form>
  </aside>

  <BookingConfirmationDialog
    v-if="confirmationOpen && createdDetail && workingProperty.id !== null"
    :property-id="workingProperty.id"
    :detail="createdDetail"
    :currency="currency"
    @close="confirmationOpen = false"
    @recorded="onConfirmationRecorded"
  />
</template>
