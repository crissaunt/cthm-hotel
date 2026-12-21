<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import { MODES_NEEDING_REFERENCE, shortDate, type ReservationDetail } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import BookingConfirmationDialog from '@/components/BookingConfirmationDialog.vue'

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
}

interface AvailabilityOption {
  id: number
  name: string
  free_rooms: number
  fits: boolean
  available: boolean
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

const idTypes = ['Passport', 'National ID', "Driver's licence", 'Other']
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
const checkboxClass = 'h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30'

const inputClass =
  'mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30 disabled:bg-gray-50 disabled:text-muted'
const stepperButton =
  'flex h-9 w-9 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line hover:bg-gray-200 disabled:cursor-not-allowed disabled:opacity-40'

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

function blankBooking() {
  const today = new Date()
  return {
    first_name: '',
    last_name: '',
    phone: '',
    email: '',
    others: '',
    room_type_id: '',
    rate_plan_id: '',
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
    title: '',
    address_line: '',
    city: '',
    other_contacts: '',
    customer_type: '',
    special_needs: '',
    other_services: '',
    vip_level_id: '',
    id_type: '',
    id_number: '',
    nationality: '',
    payment: 'Cash',
    amount_collected: '',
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

const mode = ref<Mode>('reservation')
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

// Prices and availability come from the server, which uses the same rules it saves with.
const quote = ref<RateQuote | null>(null)
const quoteError = ref('')
const quoteLoading = ref(false)
// Shows the Quote column's spinner while the room types or the quote are loading.
const sidebarLoading = computed(() => quoteLoading.value || roomTypesLoading.value)
const availability = ref<AvailabilityCheck | null>(null)
const checksFailed = ref(false)
const ratePlans = ref<RatePlanOption[]>([])
let checkSequence = 0
let quoteTimer: ReturnType<typeof setTimeout> | undefined

const roomCharge = computed(() => quote.value?.before_tax ?? 0)
const tax = computed(() => quote.value?.tax ?? 0)
const total = computed(() => quote.value?.total ?? 0)
// Only a fully booked room type blocks Confirm. When the checks cannot load, the server decides on save.
const fullyBooked = computed(() => (availability.value?.requested?.free_rooms ?? 1) < 1)

function planLabel(plan: RatePlanOption): string {
  if (plan.modifier_type === 'Absolute') return `${money(plan.modifier_value)}/night`
  if (plan.modifier_type === 'Percent') return `${plan.modifier_value > 0 ? '+' : ''}${plan.modifier_value}%`
  return `${plan.modifier_value > 0 ? '+' : ''}${money(plan.modifier_value)}/night`
}

async function refreshQuote(): Promise<void> {
  const sequence = ++checkSequence

  if (!props.open || workingProperty.id === null || selectedRoomType.value === null || nights.value < 1) {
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
    room_type_id: Number(booking.value.room_type_id),
  }

  try {
    const [quoteResponse, availabilityResponse] = await Promise.all([
      api.get<{ data: RateQuote }>(`/properties/${workingProperty.id}/rate-quote`, {
        params: { ...stay, rate_plan_id: booking.value.rate_plan_id ? Number(booking.value.rate_plan_id) : undefined },
      }),
      api.get<{ data: AvailabilityCheck }>(`/properties/${workingProperty.id}/availability`, { params: stay }),
    ])

    // A newer request has started since this one, so its answer is out of date.
    if (sequence !== checkSequence) return

    quote.value = quoteResponse.data.data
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
    quoteLoading.value = props.open && booking.value.room_type_id !== '' && nights.value >= 1
    quoteTimer = setTimeout(refreshQuote, 250)
  },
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
    mode.value = 'reservation'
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
    createdId.value = null
    createdDetail.value = null
    confirmationOpen.value = false
    confirmedNewGuest.value = false
    submissionKey.value = crypto.randomUUID()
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

// The server refuses these too. Checking them here keeps the Confirm button honest about why it is off.
const paymentIncomplete = computed(() => {
  if (booking.value.payment_arrangement === 'Deposit paid') {
    return (
      !(Number(booking.value.advance_amount) > 0) ||
      !booking.value.payment_mode ||
      (MODES_NEEDING_REFERENCE.includes(booking.value.payment_mode) && !booking.value.payment_reference.trim())
    )
  }
  if (booking.value.payment_arrangement === 'Bill to company') return !booking.value.company
  return false
})

const canConfirm = computed(
  () =>
    mode.value === 'reservation' &&
    createdId.value === null &&
    !saving.value &&
    !datesInvalid.value &&
    Boolean(booking.value.first_name.trim()) &&
    Boolean(booking.value.phone.trim() || booking.value.email.trim()) &&
    selectedRoomType.value !== null &&
    !fullyBooked.value &&
    booking.value.guest_history_reviewed &&
    booking.value.special_requests_reviewed &&
    !paymentIncomplete.value &&
    // A phone used under other names needs staff to pick one of them, or confirm a new guest.
    !(otherGuests.value.length > 0 && !confirmedNewGuest.value),
)

const notice = ref('')
const waitlisting = ref(false)

// Only a stay that is fully booked can go on the waitlist, and the guest must be reachable.
const canWaitlist = computed(
  () =>
    mode.value === 'reservation' &&
    !waitlisting.value &&
    !saving.value &&
    fullyBooked.value &&
    availability.value?.can_waitlist === true &&
    Boolean(booking.value.first_name.trim()) &&
    Boolean(booking.value.phone.trim() || booking.value.email.trim()) &&
    selectedRoomType.value !== null,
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
    })
    notice.value = `${guestName.value} is on the waitlist for ${shortDate(booking.value.check_in_date)}. Book them from the Waitlist screen when a room opens.`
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
    })
    createdId.value = res.data.data.id
    notice.value = 'Booking saved. Give the guest the booking confirmation and record it.'
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <!-- A click outside does not close the form, so a stray click cannot lose what was typed. -->
  <div v-if="open" class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />

  <aside
    v-if="open"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-6xl"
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
            class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-gray-200 hover:text-ink"
            @click="emit('close')"
          >
            <Icon name="xmark" />
          </button>
        </div>
      </header>

      <div class="min-h-0 flex-1 flex flex-row">
        <div class="min-h-0 overflow-y-auto px-6 py-6">
          <Alert :message="error" />
          <Alert v-if="notice" :message="notice" tone="success" />
          <p v-if="checksFailed && !error" class="mb-3 rounded-xs bg-amber-50 px-3 py-2 text-sm text-amber-800">
            Availability and prices could not be checked here. The server checks again when you confirm.
          </p>

          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              First name
              <input v-model="booking.first_name" required maxlength="120" autocomplete="off" :class="inputClass" />
              <span v-if="errors.first_name || errors.guest_name" class="mt-1 block text-xs text-red-700">{{ errors.first_name ?? errors.guest_name }}</span>
            </label>

            <label class="block text-sm font-medium text-ink">
              Last name
              <input v-model="booking.last_name" maxlength="120" autocomplete="off" placeholder="Leave empty if the guest has one name" :class="inputClass" />
              <span v-if="errors.last_name" class="mt-1 block text-xs text-red-700">{{ errors.last_name }}</span>
            </label>

            <label class="block text-sm font-medium text-ink">
              Phone
              <input v-model="booking.phone" maxlength="50" placeholder="e.g. 91488 69914" :class="inputClass" />
              <span v-if="errors.phone" class="mt-1 block text-xs text-red-700">{{ errors.phone }}</span>
            </label>

            <label class="block text-sm font-medium text-ink">
              Email
              <input v-model="booking.email" type="email" maxlength="255" :class="inputClass" />
              <span v-if="errors.email" class="mt-1 block text-xs text-red-700">{{ errors.email }}</span>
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
              <div class="mt-2 flex flex-wrap items-center gap-3">
                <button
                  type="button"
                  :aria-pressed="confirmedNewGuest"
                  class="rounded-xs px-2 py-1 ring-1 ring-amber-300 hover:ring-brand"
                  :class="confirmedNewGuest ? 'bg-amber-200 text-amber-950' : 'bg-white text-ink'"
                  @click="confirmedNewGuest = !confirmedNewGuest"
                >
                  {{ confirmedNewGuest ? 'Kept as a new guest' : 'None of them: new guest' }}
                </button>
                <span class="text-amber-800">Choose one, or confirm a new guest, before you confirm the booking.</span>
              </div>
            </div>

            <div class="sm:col-span-2" data-test="guest-search">
              <div class="flex flex-wrap items-center gap-3">
                <button
                  type="button"
                  class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm font-medium text-ink ring-1 ring-brand-line hover:ring-brand"
                  :disabled="guestSearchLoading"
                  @click="searchGuests"
                >
                  <Icon name="magnifying-glass" />
                  {{ guestSearchLoading ? 'Searching…' : 'Search existing guests' }}
                </button>
                <span class="text-xs text-muted">Looks for this name, phone or email in the hotel's guest history.</span>
              </div>

              <div v-if="guestSearchOpen && !guestSearchLoading" class="mt-3 rounded-xs bg-white p-3 ring-1 ring-brand-line" data-test="guest-search-results">
                <p v-if="guestSearchError" class="text-sm text-red-700">{{ guestSearchError }}</p>
                <p v-else-if="!guestResults.length" class="text-sm text-muted">
                  No earlier guest matches. Keep the details above to book them as a new guest.
                </p>
                <ul v-else class="divide-y divide-brand-line">
                  <li v-for="guest in guestResults" :key="guest.id" class="flex flex-wrap items-center justify-between gap-3 py-2 text-sm">
                    <div>
                      <p class="font-medium text-ink">
                        {{ guest.name }} <span class="font-normal text-muted">({{ guest.code }})</span>
                        <span v-if="guest.vip" class="ml-1 rounded-xs bg-brand-soft px-1.5 py-0.5 text-xs text-brand">{{ guest.vip_level ?? 'VIP' }}</span>
                      </p>
                      <p class="text-xs text-muted">
                        {{ [guest.phone, guest.email].filter(Boolean).join(' · ') || 'No contact details' }}
                      </p>
                      <p class="text-xs text-muted">
                        {{ guest.stays }} {{ guest.stays === 1 ? 'stay' : 'stays' }} here ·
                        <span v-if="guest.upcoming" class="font-medium text-emerald-800">{{ guest.upcoming }} upcoming</span>
                        <span v-else>no upcoming booking</span>
                        · {{ stayLine(guest) }}
                      </p>
                    </div>
                    <button type="button" class="rounded-xs bg-brand px-3 py-1.5 text-xs font-medium text-white hover:opacity-90" @click="useSearchedGuest(guest)">
                      Use this guest
                    </button>
                  </li>
                </ul>
              </div>
            </div>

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

          <div class="mt-4 grid gap-4 sm:grid-cols-2" data-test="customer-profile">
            <label class="block text-sm font-medium text-ink">
              Title
              <select v-model="booking.title" :class="inputClass">
                <option value="">Select</option>
                <option v-for="title in titles" :key="title" :value="title">{{ title }}</option>
              </select>
            </label>

            <label class="block text-sm font-medium text-ink">
              Customer type
              <select v-model="booking.customer_type" :class="inputClass">
                <option value="">Select</option>
                <option v-for="customerType in customerTypes" :key="customerType" :value="customerType">{{ customerType }}</option>
              </select>
            </label>

            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Address
              <input v-model="booking.address_line" maxlength="255" :class="inputClass" />
            </label>

            <label class="block text-sm font-medium text-ink sm:col-span-2">
              City
              <input v-model="booking.city" maxlength="255" :class="inputClass" />
            </label>

            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Other contact details
              <textarea v-model="booking.other_contacts" rows="2" maxlength="1000" :class="inputClass" />
            </label>

            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Special needs
              <input v-model="booking.special_needs" maxlength="2000" :class="inputClass" />
            </label>

            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Other services to be used
              <input v-model="booking.other_services" maxlength="2000" placeholder="e.g. airport transfer, spa, meeting room" :class="inputClass" />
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

          <div v-if="availability?.requested" class="mt-2 text-sm">
            <p v-if="fullyBooked" class="font-medium text-red-700">Fully booked for these dates.</p>
            <p v-else class="text-ink">
              {{ availability.requested.free_rooms }} {{ availability.requested.free_rooms === 1 ? 'room' : 'rooms' }} free for these dates.
            </p>
          </div>

          <div v-if="fullyBooked && availability?.alternatives" class="mt-3 rounded-sm border border-brand-line p-4 text-sm">
            <h4 class="font-semibold text-ink">Other options</h4>
            <ul v-if="availability?.alternatives?.room_types.length" class="mt-2 space-y-2">
              <li v-for="option in availability?.alternatives?.room_types ?? []" :key="option.id" class="flex items-center justify-between gap-3">
                <span class="text-ink">{{ option.name }} · {{ option.free_rooms }} free · {{ money(option.total) }} for {{ option.nights }} nights</span>
                <button type="button" class="text-brand hover:underline" @click="booking.room_type_id = String(option.id)">Use this room</button>
              </li>
            </ul>
            <ul v-if="availability?.alternatives?.dates.length" class="mt-2 space-y-2">
              <li v-for="date in availability?.alternatives?.dates ?? []" :key="date.check_in_date" class="flex items-center justify-between gap-3">
                <span class="text-ink">{{ shortDate(date.check_in_date) }} → {{ shortDate(date.check_out_date) }} · {{ date.free_rooms }} free</span>
                <button
                  type="button"
                  class="text-brand hover:underline"
                  @click="booking.check_in_date = date.check_in_date; booking.check_out_date = date.check_out_date"
                >
                  Use these dates
                </button>
              </li>
            </ul>
            <p v-if="!availability?.alternatives?.room_types.length && !availability?.alternatives?.dates.length" class="mt-2 text-muted">
              No other rooms or nearby dates are free. You can add the guest to the waitlist.
            </p>
          </div>

          <label v-if="ratePlans.length" class="mt-4 block text-sm font-medium text-ink">
            Rate plan
            <select v-model="booking.rate_plan_id" :class="inputClass">
              <option v-for="plan in ratePlans" :key="plan.id" :value="String(plan.id)">{{ plan.name }} · {{ planLabel(plan) }}</option>
            </select>
          </label>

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
            <ul v-if="quote && selectedRoomType" class="mt-3 divide-y divide-brand-line text-sm">
              <li v-for="line in quote.lines" :key="line.date" class="flex justify-between gap-3 py-2">
                <span class="text-muted">
                  {{ shortDate(line.date) }}
                  <span v-if="line.season" class="text-ink"> · {{ line.season }}</span>
                </span>
                <span class="text-ink">{{ money(line.rate) }}</span>
              </li>
            </ul>
            <p v-else-if="quoteError" class="mt-3 text-sm text-red-700">{{ quoteError }}</p>
            <p v-else class="mt-3 text-sm text-muted">Choose a room type and dates to see the rates.</p>
            <p v-if="quote?.rate_plan?.cancellation_policy" class="mt-3 text-sm text-ink">Cancellation: {{ quote.rate_plan.cancellation_policy }}</p>
            <p v-if="quote?.non_refundable" class="mt-1 text-sm font-medium text-red-700">Non-refundable rate.</p>
            <p v-if="quote?.not_included?.length" class="mt-3 text-xs text-muted">Not included in this price: {{ quote.not_included.join('; ') }}.</p>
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

          <div v-if="mode === 'reservation'" class="mt-6 rounded-sm border border-brand-line p-4">
            <h3 class="text-sm font-semibold text-ink">Payment and review</h3>
            <label class="mt-3 block text-sm font-medium text-ink">
              Payment arrangement
              <select v-model="booking.payment_arrangement" :class="inputClass">
                <option v-for="arrangement in paymentArrangements" :key="arrangement">{{ arrangement }}</option>
              </select>
              <span v-if="errors.payment_arrangement" class="mt-1 block text-xs text-red-700">{{ errors.payment_arrangement }}</span>
            </label>
            <div v-if="booking.payment_arrangement === 'Deposit paid'" class="mt-3 grid gap-4 sm:grid-cols-3">
              <label class="block text-sm font-medium text-ink">
                Deposit amount
                <input v-model="booking.advance_amount" inputmode="decimal" placeholder="0.00" :class="inputClass" />
                <span v-if="total > 0" class="mt-1 block text-xs text-muted">Between 20% and 30% of the total: {{ money(total * 0.2) }} to {{ money(total * 0.3) }}</span>
                <span v-if="errors.advance_amount" class="mt-1 block text-xs text-red-700">{{ errors.advance_amount }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Paid by
                <select v-model="booking.payment_mode" :class="inputClass">
                  <option v-for="modeOption in paymentModes" :key="modeOption">{{ modeOption }}</option>
                </select>
                <span v-if="errors.payment_mode" class="mt-1 block text-xs text-red-700">{{ errors.payment_mode }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Reference{{ MODES_NEEDING_REFERENCE.includes(booking.payment_mode) ? ` (required for ${booking.payment_mode})` : '' }}
                <input v-model="booking.payment_reference" placeholder="Receipt or card reference" :class="inputClass" />
                <span v-if="errors.payment_reference" class="mt-1 block text-xs text-red-700">{{ errors.payment_reference }}</span>
              </label>
            </div>
            <div class="mt-4 space-y-2 text-sm text-ink">
              <label class="flex items-center gap-2">
                <input v-model="booking.guest_history_reviewed" type="checkbox" :class="checkboxClass" />
                Guest history reviewed
                <span v-if="errors.guest_history_reviewed" class="text-xs text-red-700">{{ errors.guest_history_reviewed }}</span>
              </label>
              <label class="flex items-center gap-2">
                <input v-model="booking.special_requests_reviewed" type="checkbox" :class="checkboxClass" />
                Special requests reviewed with the guest. They are not guaranteed unless the hotel confirms them.
                <span v-if="errors.special_requests_reviewed" class="text-xs text-red-700">{{ errors.special_requests_reviewed }}</span>
              </label>
            </div>
          </div>

          <div v-if="mode === 'walkin'" class="mt-6 rounded-sm border border-brand-line p-4">
            <h3 class="text-sm font-semibold text-ink">Payment</h3>
            <div class="mt-3 flex flex-wrap gap-2">
              <button
                v-for="method in paymentModes"
                :key="method"
                type="button"
                :aria-pressed="booking.payment === method"
                class="rounded-xs px-3 py-2 text-sm ring-1"
                :class="booking.payment === method ? 'bg-brand-soft text-brand ring-brand' : 'bg-white text-ink ring-brand-line hover:bg-gray-200'"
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

          <div v-if="sidebarLoading" class="mt-6 flex flex-col items-center gap-2" role="status">
            <Spinner />
            <span class="text-sm text-muted">Loading quote…</span>
          </div>

          <div v-else-if="!sidebarLoading" class="mt-4 space-y-2 text-sm">
            <div class="flex justify-between gap-3">
              <span class="truncate text-ink/80">{{ selectedRoomType?.name ?? 'No room type chosen' }}</span>
              <span class="text-ink">{{ money(roomCharge) }}</span>
            </div>
            <div class="flex justify-between gap-3">
              <span class="text-ink/80">Tax ({{ selectedRoomType?.tax_percent ?? 0 }}%)</span>
              <span class="text-ink">{{ money(tax) }}</span>
            </div>
          </div>

          <div v-if="!sidebarLoading" class="mt-4 rounded-sm bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-end justify-between gap-3">
              <span class="text-sm text-ink">Total</span>
              <span class="text-2xl font-semibold text-ink">{{ money(total) }}</span>
            </div>
            <p class="mt-1 text-xs text-muted">{{ booking.check_in_date }} → {{ booking.check_out_date }} · {{ nights }} night{{ nights === 1 ? '' : 's' }}</p>
          </div>

          <p class="mt-3 text-xs text-muted">This is an estimate. The server calculates the saved price when you confirm.</p>

          <div class="mt-auto space-y-2 pt-6">
            <template v-if="mode === 'reservation' && createdId === null">
              <button
                type="submit"
                :disabled="!canConfirm"
                class="w-full rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
              >
                {{ saving ? 'Saving…' : 'Confirm booking' }}
              </button>
              <div class="grid grid-cols-2 gap-2">
                <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200" @click="emit('close')">
                  Cancel
                </button>
                <button
                  type="button"
                  :disabled="!canWaitlist"
                  :title="fullyBooked ? 'Add this guest to the waitlist for these dates' : 'Waitlist is for stays that are fully booked'"
                  class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200 disabled:cursor-not-allowed disabled:opacity-50"
                  @click="joinWaitlist"
                >
                  {{ waitlisting ? 'Adding…' : 'Waitlist' }}
                </button>
              </div>
            </template>

            <template v-else-if="mode === 'reservation'">
              <button
                type="button"
                :disabled="openingConfirmation"
                class="w-full rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
                @click="openConfirmation"
              >
                {{ openingConfirmation ? 'Opening…' : 'Booking confirmation' }}
              </button>
              <button type="button" class="w-full rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200" @click="finishBooking">
                Done
              </button>
            </template>

            <template v-else>
              <button type="button" disabled title="Walk-in check-in is not built yet" class="w-full rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
                Collect {{ money(total) }} and continue to check-in
              </button>
              <button type="button" class="w-full rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200" @click="emit('close')">
                Cancel
              </button>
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
