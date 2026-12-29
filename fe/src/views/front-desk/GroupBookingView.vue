<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, ref, watch } from 'vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import RestrictionNotice from '@/components/RestrictionNotice.vue'
import type { BillingAccount } from '@/lib/billing-accounts'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { formatMoney, shortDate } from '@/lib/reservation-detail'
import { parseGuestRows, readCsvText } from '@/lib/group-names'
import StatusBadge from '@/components/StatusBadge.vue'

interface GroupRow {
  id: number
  code: string
  name: string
  type: string | null
  company: string | null
  arrival: string
  departure: string
  cutoff: string | null
  status: string
}

interface RoomType {
  id: number
  name: string
  base_price: number
  tax_percent: number
  adults_capacity: number | null
  children_capacity: number | null
}

interface RoomingRow {
  id: number
  code: string
  guest: string
  room_type: string
  room: string | null
  adults: number
  children: number
  arrival: string
  departure: string
  status: string
  amount: number
  paid: number
  others: string[]
}

interface GroupDetail {
  id: number
  code: string
  name: string
  type: string | null
  status: string
  arrival: string
  departure: string
  valid_until: string | null
  payer: string | null
  payer_name: string | null
  /** The paying company has an account on Companies & Agents. */
  payer_linked?: boolean
  main_guest: string | null
  main_guest_phone: string | null
  blocks: { room_type: string; rooms: number; rate: number }[]
  rooming: RoomingRow[]
  totals: { rooms: number; charges: number; paid: number; due: number }
  movements: { date: string; arrivals: number; departures: number; in_house: number }[]
  /** Rate restrictions a quotation would break if it were booked. Missing from the tutorial's example answers. */
  restrictions?: string[]
}

interface Quotation {
  code: string
  status: string
  issued: string
  valid_until: string | null
  property: { name: string; address: string; phone: string | null; email: string | null; gstin: string | null }
  group: { name: string; type: string | null; arrival: string; departure: string; nights: number }
  payer: string | null
  lines: { room_type: string; rooms: number; nights: number; rate: number; before_tax: number; tax: number; total: number }[]
  totals: { rooms: number; before_tax: number; tax: number; total: number }
  terms: string[]
}

// One room's guests: the primary guest (gets the room key at check-in) and a name for each other adult.
interface RoomGuest {
  guest_name: string
  occupants: string[]
  adults: number
  children: number
}

interface WizardResult {
  kind: 'quote' | 'book'
  id: number
  code: string
  rooms: number
}

type DetailTab = 'guests' | 'rooms' | 'bill'

const statuses = ['Quoted', 'Confirmed', 'Cancelled']
const groupTypes = ['Corporate', 'Wedding', 'Event', 'Tour', 'Other']
const phoneCodes = ['+91', '+63', '+1', '+44']
const steps = ['Group', 'Rooms', 'Guest names', 'Price and confirm']

const base = () => `/properties/${workingProperty.id}`
const currency = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.currency ?? 'PHP')
const money = (amount: number) => formatMoney(amount, currency.value)

const groups = ref<GroupRow[]>([])
// Until the first answer is in, the list does not claim to be empty.
const loaded = ref(false)
const loadError = ref('')
const search = ref('')
const statusFilter = ref('all')
const arrivalFrom = ref('')
const arrivalTo = ref('')

const arrivalRangeError = computed(() =>
  arrivalFrom.value && arrivalTo.value && arrivalTo.value < arrivalFrom.value ? 'The second arrival date must be on or after the first.' : '',
)

// The hotel's date decides which rooms can be checked in. Unknown, check-in is offered and the server decides.
const businessDate = ref('')

async function loadBusinessDate() {
  const propertyId = workingProperty.id
  if (propertyId === null) return
  try {
    await readPage<{ data: { business_date: string } }>(`${base()}/business-date`, (body) => {
      if (propertyId === workingProperty.id) businessDate.value = body.data.business_date
    })
  } catch {
    // Left to the server's own check.
  }
}

const startGroupLoad = newestLoad()

async function loadGroups() {
  if (workingProperty.id === null) return
  const isNewest = startGroupLoad()
  loadError.value = ''
  if (arrivalRangeError.value) return
  const params: Record<string, string> = {}
  if (search.value.trim()) params.search = search.value.trim()
  if (statusFilter.value !== 'all') params.status = statusFilter.value
  if (arrivalFrom.value) params.arrival_from = arrivalFrom.value
  if (arrivalTo.value) params.arrival_to = arrivalTo.value
  try {
    await readPage<{ data: GroupRow[] }>(`${base()}/group-bookings`, (body) => {
      if (!isNewest()) return
      groups.value = body.data
      loaded.value = true
    }, params)
  } catch (e) {
    if (isNewest()) loadError.value = errorMessage(e)
  }
}

watch([search, statusFilter, arrivalFrom, arrivalTo], loadGroups)

// The panels and the quotation take focus when they open, so Escape closes them.
const wizardEl = ref<HTMLElement | null>(null)
const detailEl = ref<HTMLElement | null>(null)
const quotationEl = ref<HTMLElement | null>(null)
const focusOn = (panel: typeof wizardEl) => nextTick(() => panel.value?.focus())

// Wizard -----------------------------------------------------------------

const showForm = ref(false)
const step = ref(0)
const attempted = ref(false)
const formError = ref('')
const submitting = ref<'quote' | 'book' | null>(null)
const roomTypes = ref<RoomType[]>([])
const quantities = ref<Record<number, number>>({})
const guestsByType = ref<Record<number, RoomGuest[]>>({})
const result = ref<WizardResult | null>(null)
const pasteOpen = ref(false)
const pasteText = ref('')
const namesMessage = ref('')
const csvInput = ref<HTMLInputElement | null>(null)

function blankGroup() {
  return {
    name: '',
    type: 'Wedding',
    arrival: '',
    departure: '',
    payer: 'guest' as 'guest' | 'company',
    mainGuest: '',
    phoneCode: '',
    phone: '',
    validUntil: '',
    contactName: '',
  }
}

const form = ref(blankGroup())

// Companies already on Companies & Agents. Picking or typing one of these names links the group to that account.
const companies = ref<BillingAccount[]>([])
const linkedCompany = computed(() => {
  const name = form.value.mainGuest.trim().toLowerCase()
  if (form.value.payer !== 'company' || !name) return null
  return companies.value.find((account) => account.name.toLowerCase() === name) ?? null
})
const companyNote = computed(() => {
  if (form.value.payer !== 'company' || !form.value.mainGuest.trim()) return ''
  if (!linkedCompany.value) return 'Not on Companies & Agents, so the rooms cannot be billed to it. Add the company there first to bill it.'
  if (!linkedCompany.value.can_be_billed) return 'This company is not approved for billing yet. Until it is, each guest pays for their own room.'
  return 'The rooms will be billed to this company’s account.'
})

async function loadCompanies() {
  try {
    const res = await api.get<{ data: BillingAccount[] }>(`${base()}/billing-accounts`)
    companies.value = res.data.data.filter((account) => account.kind === 'company' && account.active)
  } catch {
    // The name can still be typed; the group is then saved without an account.
    companies.value = []
  }
}

const nights = computed(() => {
  if (!form.value.arrival || !form.value.departure) return 0
  const diff = new Date(`${form.value.departure}T00:00:00Z`).getTime() - new Date(`${form.value.arrival}T00:00:00Z`).getTime()
  return Math.max(0, Math.round(diff / 86_400_000))
})

async function openForm() {
  form.value = blankGroup()
  quantities.value = {}
  guestsByType.value = {}
  step.value = 0
  attempted.value = false
  formError.value = ''
  result.value = null
  pasteOpen.value = false
  pasteText.value = ''
  namesMessage.value = ''
  showForm.value = true
  void focusOn(wizardEl)
  void loadBusinessDate()
  void loadCompanies()
  try {
    const res = await api.get<{ data: RoomType[] }>(`${base()}/room-types`)
    roomTypes.value = res.data.data
  } catch (e) {
    formError.value = errorMessage(e)
  }
}

// Step 1 problem to show, or empty when the step can move on.
const stepOneError = computed(() => {
  if (!form.value.name.trim()) return 'Enter a group name.'
  if (!form.value.arrival || !form.value.departure) return 'Choose the arrival and departure dates.'
  if (businessDate.value && form.value.arrival < businessDate.value) return 'The arrival date has already passed. Choose today or a later date.'
  if (form.value.departure <= form.value.arrival) return 'The departure must be after the arrival.'
  if (!form.value.mainGuest.trim()) return form.value.payer === 'company' ? 'Enter the company name.' : 'Enter the main guest.'
  return ''
})

const totalRooms = computed(() => Object.values(quantities.value).reduce((sum, count) => sum + count, 0))

// Keeps one guest entry per room of each type that has a quantity.
watch(quantities, (counts) => {
  const next: Record<number, RoomGuest[]> = {}
  for (const type of roomTypes.value) {
    const count = counts[type.id] ?? 0
    if (count === 0) continue
    const existing = guestsByType.value[type.id] ?? []
    next[type.id] = Array.from({ length: count }, (_, index) => existing[index] ?? {
      guest_name: '',
      occupants: [],
      adults: Math.min(2, type.adults_capacity ?? 2),
      children: 0,
    })
  }
  guestsByType.value = next
}, { deep: true })

// Keeps one name field for each adult after the primary guest, so 2 adults means 2 names in the room.
watch(guestsByType, (byType) => {
  for (const guests of Object.values(byType)) {
    for (const guest of guests) {
      // The server takes up to 20 adults a room, so a slip such as 200 does not draw 199 fields.
      const others = Math.min(19, Math.max(0, (Number(guest.adults) || 1) - 1))
      if (guest.occupants.length < others) {
        guest.occupants.push(...Array.from({ length: others - guest.occupants.length }, () => ''))
      } else if (guest.occupants.length > others) {
        guest.occupants.splice(others)
      }
    }
  }
}, { deep: true, immediate: true })

const roomsInOrder = computed(() =>
  roomTypes.value.flatMap((type) =>
    (guestsByType.value[type.id] ?? []).map((guest, index) => ({ type, guest, number: index + 1 })),
  ),
)

const stepTwoError = computed(() => {
  if (totalRooms.value === 0) return 'Choose at least one room.'
  return totalRooms.value > 100 ? 'A group can have up to 100 rooms. Book the rest as a second group.' : ''
})

const stepThreeError = computed(() => {
  for (const { type, guest } of roomsInOrder.value) {
    if (!guest.guest_name.trim()) return 'Enter the primary guest for every room.'
    if (guest.adults < 1) return `${type.name} needs at least one adult.`
    if (type.adults_capacity !== null && guest.adults > type.adults_capacity) {
      return `${type.name} holds up to ${type.adults_capacity} ${type.adults_capacity === 1 ? 'adult' : 'adults'}.`
    }
    if (type.children_capacity !== null && guest.children > type.children_capacity) {
      return `${type.name} holds up to ${type.children_capacity} ${type.children_capacity === 1 ? 'child' : 'children'}.`
    }
    if (guest.occupants.some((name) => !name.trim())) return 'Enter a name for every adult in each room.'
  }
  return ''
})

const currentError = computed(() => {
  if (step.value === 0) return stepOneError.value
  if (step.value === 1) return stepTwoError.value
  if (step.value === 2) return stepThreeError.value
  return ''
})

const priceRows = computed(() =>
  roomTypes.value
    .filter((type) => (quantities.value[type.id] ?? 0) > 0)
    .map((type) => {
      const rooms = quantities.value[type.id] ?? 0
      const beforeTax = type.base_price * nights.value * rooms
      const tax = beforeTax * (type.tax_percent / 100)
      return { type, rooms, beforeTax, tax, total: beforeTax + tax }
    }),
)

const priceTotal = computed(() => priceRows.value.reduce((sum, row) => sum + row.total, 0))

// Rate restrictions on the group's dates and room types, shown with the price. If they cannot load, the server still
// checks when the group is booked.
const restrictions = ref<string[]>([])
const overrideReason = ref('')
const checkingRestrictions = ref(false)
const startRestrictionCheck = newestLoad()

watch(
  () => [step.value, showForm.value, form.value.arrival, form.value.departure, priceRows.value.map((row) => row.type.id).join()] as const,
  async ([current, open]) => {
    const isNewest = startRestrictionCheck()
    restrictions.value = []
    overrideReason.value = ''
    checkingRestrictions.value = false
    if (!open || current !== steps.length - 1 || workingProperty.id === null || stepOneError.value || priceRows.value.length === 0) return
    checkingRestrictions.value = true
    try {
      const res = await api.get<{ data: string[] }>(`${base()}/group-bookings/restrictions`, {
        params: { arrival: form.value.arrival, departure: form.value.departure, room_type_ids: priceRows.value.map((row) => row.type.id) },
      })
      if (isNewest()) restrictions.value = res.data.data
    } catch {
      // Left to the server's own check.
    } finally {
      if (isNewest()) checkingRestrictions.value = false
    }
  },
)

const restrictedWithoutReason = computed(() => restrictions.value.length > 0 && overrideReason.value.trim() === '')

function nextStep() {
  attempted.value = true
  if (currentError.value) return
  attempted.value = false
  step.value++
}

// Fills the rooms in order with names pasted from Excel or read from a CSV file.
function applyGuestNames(text: string) {
  const rows = parseGuestRows(text)

  if (rows.length === 0) {
    namesMessage.value = 'No guest names found in that text.'
    return
  }

  const slots = roomsInOrder.value
  rows.slice(0, slots.length).forEach((row, index) => {
    slots[index]!.guest.guest_name = row.name
  })

  const extra = rows.length - slots.length
  namesMessage.value = extra > 0
    ? `${Math.min(rows.length, slots.length)} name(s) filled. ${extra} did not fit: go back to Rooms and add more rooms.`
    : `${rows.length} name(s) filled.`
  pasteText.value = ''
  pasteOpen.value = false
}

async function onCsvChosen(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  applyGuestNames(await readCsvText(file))
  input.value = ''
}

function downloadTemplate() {
  const blob = new Blob(['Guest,Phone\n'], { type: 'text/csv' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = 'guest-names-template.csv'
  link.click()
  URL.revokeObjectURL(url)
}

function payloadFromForm() {
  return {
    name: form.value.name.trim(),
    type: form.value.type,
    arrival: form.value.arrival,
    departure: form.value.departure,
    payer: form.value.payer,
    main_guest: form.value.mainGuest.trim(),
    company_id: linkedCompany.value?.id ?? null,
    phone_code: form.value.phoneCode,
    phone: form.value.phone.trim(),
    valid_until: form.value.validUntil || null,
    contact_name: form.value.payer === 'company' ? form.value.contactName.trim() || null : null,
    rooms: roomsInOrder.value.map(({ type, guest }) => ({
      room_type_id: type.id,
      guest_name: guest.guest_name.trim(),
      occupants: guest.occupants.map((name) => name.trim()),
      adults: guest.adults,
      children: guest.children,
    })),
  }
}

// Saves the group as a quotation (holds nothing) or books it straight away (holds the rooms).
async function submitWizard(kind: 'quote' | 'book') {
  attempted.value = true
  if (workingProperty.id === null || stepOneError.value || stepTwoError.value || stepThreeError.value) return
  submitting.value = kind
  formError.value = ''
  try {
    const path = kind === 'quote' ? 'group-bookings/quotations' : 'group-bookings'
    const override = kind === 'book' && restrictions.value.length > 0 ? { restriction_override_reason: overrideReason.value.trim() } : {}
    const res = await api.post<{ data: { id: number; code: string } }>(`${base()}/${path}`, { ...payloadFromForm(), ...override })
    result.value = { kind, id: res.data.data.id, code: res.data.data.code, rooms: totalRooms.value }
    await loadGroups()
  } catch (e) {
    // A rule added since the price was shown: show it in the notice, where a manager can give a reason.
    const refused = fieldErrors(e).rate_restrictions
    if (refused) restrictions.value = [refused]
    formError.value = errorMessage(e)
  } finally {
    submitting.value = null
  }
}

function openResultGroup() {
  if (result.value === null) return
  const id = result.value.id
  showForm.value = false
  result.value = null
  openDetail(id)
}

function openResultQuotation() {
  if (result.value === null) return
  const id = result.value.id
  showForm.value = false
  result.value = null
  openDetail(id).then(() => openQuotation(id))
}

// Detail -----------------------------------------------------------------

const selectedId = ref<number | null>(null)
const detail = ref<GroupDetail | null>(null)
const detailError = ref('')
const checkingIn = ref(false)
const checkInMessage = ref('')
const bookingQuote = ref(false)
const tab = ref<DetailTab>('guests')
const nameEdits = ref<Record<number, string>>({})
const selectedRooms = ref<number[]>([])
const savingNames = ref(false)

const startDetailLoad = newestLoad()

async function openDetail(id: number) {
  const isNewest = startDetailLoad()
  const opening = selectedId.value !== id
  selectedId.value = id
  if (opening) void focusOn(detailEl)
  detail.value = null
  detailError.value = ''
  checkInMessage.value = ''
  idReasonFor.value = null
  idReason.value = ''
  quoteOverrideReason.value = ''
  selectedRooms.value = []
  nameEdits.value = {}
  tab.value = 'guests'
  void loadBusinessDate()
  try {
    const res = await api.get<{ data: GroupDetail }>(`${base()}/group-bookings/${id}`)
    if (isNewest()) detail.value = res.data.data
  } catch (e) {
    if (isNewest()) detailError.value = errorMessage(e)
  }
}

const isQuotation = computed(() => detail.value?.status === 'Quoted')
const quoteRestrictions = computed(() => (isQuotation.value ? (detail.value?.restrictions ?? []) : []))
const quoteOverrideReason = ref('')

// Rooms that can be checked in now: confirmed, and due on or before the hotel's date, as the server checks.
const canCheckIn = (row: RoomingRow): boolean => row.status === 'Confirmed' && !isQuotation.value && (!businessDate.value || row.arrival <= businessDate.value)
const checkInRows = computed(() => detail.value?.rooming.filter(canCheckIn) ?? [])
const arrivesLater = computed(() => checkInRows.value.length === 0 && (detail.value?.rooming.some((row) => row.status === 'Confirmed') ?? false))

const namedRooms = computed(() => detail.value?.rooming.filter((row) => row.guest.trim() !== '').length ?? 0)

const roomingUnassigned = computed(() => detail.value?.rooming.filter((row) => row.room === null).length ?? 0)

const changedNames = computed(() =>
  (detail.value?.rooming ?? []).filter((row) => {
    const edit = nameEdits.value[row.id]
    return edit !== undefined && edit.trim() !== row.guest
  }),
)

const billByType = computed(() => {
  const totals = new Map<string, { type: string; rooms: number; charges: number; paid: number }>()
  for (const row of detail.value?.rooming ?? []) {
    const entry = totals.get(row.room_type) ?? { type: row.room_type, rooms: 0, charges: 0, paid: 0 }
    entry.rooms++
    entry.charges += row.amount
    entry.paid += row.paid
    totals.set(row.room_type, entry)
  }
  return [...totals.values()]
})

function toggleRoom(id: number) {
  selectedRooms.value = selectedRooms.value.includes(id)
    ? selectedRooms.value.filter((value) => value !== id)
    : [...selectedRooms.value, id]
}

// Rooms whose main guest has no ID need a reason. The server names them; the desk gives one reason for the rooms asked for.
const idReasonFor = ref<{ rooms: number[] | null; message: string } | null>(null)
const idReason = ref('')

async function checkIn(reservationIds: number[] | null, waiverReason: string | null = null) {
  if (detail.value === null) return
  const groupId = detail.value.id
  checkingIn.value = true
  detailError.value = ''
  checkInMessage.value = ''
  try {
    const body = { id_waiver_reason: waiverReason, ...(reservationIds === null ? {} : { reservation_ids: reservationIds }) }
    const res = await api.post<{ data: { checked_in: number } }>(`${base()}/group-bookings/${groupId}/check-in`, body)
    idReasonFor.value = null
    idReason.value = ''
    await openDetail(groupId)
    checkInMessage.value = `${res.data.data.checked_in} room(s) checked in.`
    await loadGroups()
  } catch (e) {
    const needsReason = fieldErrors(e).id_waiver_reason
    if (needsReason) idReasonFor.value = { rooms: reservationIds, message: needsReason }
    else detailError.value = errorMessage(e)
  } finally {
    checkingIn.value = false
  }
}

async function saveNames() {
  if (detail.value === null) return
  const groupId = detail.value.id
  const rooms = changedNames.value.map((row) => ({ reservation_id: row.id, guest_name: (nameEdits.value[row.id] ?? '').trim() }))
  if (rooms.some((room) => room.guest_name === '')) {
    detailError.value = 'Enter a name for every changed room.'
    return
  }
  savingNames.value = true
  detailError.value = ''
  try {
    await api.post(`${base()}/group-bookings/${groupId}/rooming`, { rooms })
    await openDetail(groupId)
  } catch (e) {
    detailError.value = errorMessage(e)
  } finally {
    savingNames.value = false
  }
}

async function bookQuotation() {
  if (detail.value === null) return
  const groupId = detail.value.id
  bookingQuote.value = true
  detailError.value = ''
  try {
    await api.post(`${base()}/group-bookings/${groupId}/book`, {
      restriction_override_reason: quoteRestrictions.value.length > 0 ? quoteOverrideReason.value.trim() : undefined,
    })
    await openDetail(groupId)
    await loadGroups()
  } catch (e) {
    const refused = fieldErrors(e).rate_restrictions
    if (refused && detail.value) detail.value.restrictions = [refused]
    detailError.value = errorMessage(e)
  } finally {
    bookingQuote.value = false
  }
}

// Quotation page -----------------------------------------------------------

const quotationId = ref<number | null>(null)
const quotation = ref<Quotation | null>(null)
const quotationError = ref('')

const startQuotationLoad = newestLoad()

async function openQuotation(id: number) {
  const isNewest = startQuotationLoad()
  quotationId.value = id
  void focusOn(quotationEl)
  quotation.value = null
  quotationError.value = ''
  try {
    const res = await api.get<{ data: Quotation }>(`${base()}/group-bookings/${id}/quotation`)
    if (isNewest()) quotation.value = res.data.data
  } catch (e) {
    if (isNewest()) quotationError.value = errorMessage(e)
  }
}

function closeQuotation() {
  quotationId.value = null
  quotation.value = null
  void focusOn(detailEl)
}

// The server writes the valid-until date in the terms as 2027-01-12. The client reads it like the other dates.
const readableTerm = (term: string): string => term.replace(/\d{4}-\d{2}-\d{2}/g, (date) => shortDate(date))

const printQuotation = () => window.print()

// Another hotel: nothing of the last one may stay on screen while the new one loads.
watch(
  () => workingProperty.id,
  () => {
    groups.value = []
    loaded.value = false
    businessDate.value = ''
    showForm.value = false
    selectedId.value = null
    quotationId.value = null
    quotation.value = null
    void loadGroups()
  },
  { immediate: true },
)
</script>

<template>
  <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line print:hidden">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Group Bookings</h1>
          <PageTutorialButton lesson="fd-group-booking" />
        </div>
        <p class="mt-1 text-sm text-muted">Group Rooms Control - blocks, pickup and rooming lists.</p>
      </div>
      <button data-tour="fd.group.new"
        type="button"
        class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
        @click="openForm"
      >
        <Icon name="plus" /> New group booking
      </button>
    </div>

    <Alert class="mt-4 rounded-lg!" :message="arrivalRangeError" />
    <div v-if="loadError" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The groups did not load.</span> {{ loadError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="loadGroups">Try again</button>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-72">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input data-tour="fd.group.search"
          v-model="search"
          type="search"
          placeholder="Search group or company"
          aria-label="Search groups"
          class="w-full rounded-lg bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
      <select data-tour="fd.group.status"
        v-model="statusFilter"
        aria-label="Status"
        class="rounded-lg bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">Status: all</option>
        <option v-for="status in statuses" :key="status" :value="status">{{ status }}</option>
      </select>
      <div class="flex flex-wrap items-center gap-2 text-sm text-muted">
        <span>Arrival</span>
        <input data-tour="fd.group.from" v-model="arrivalFrom" type="date" aria-label="Arrival from" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <span>to</span>
        <input data-tour="fd.group.to" v-model="arrivalTo" type="date" :min="arrivalFrom || undefined" aria-label="Arrival to" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </div>
      <div class="ml-auto flex gap-2">
        <button
          type="button"
          disabled
          title="Export is not built yet"
          class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="download" /> Export
        </button>
        <button
          type="button"
          disabled
          title="Choosing columns is not built yet"
          class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="table-columns" /> Columns
        </button>
      </div>
    </div>

    <div class="relative mt-6 overflow-x-auto">
      <table data-tour="fd.group.table" class="w-full min-w-[48rem] text-left text-sm">
        <thead class="text-xs text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="sticky left-0 bg-white px-3 py-3 font-medium">Group</th>
            <th scope="col" class="px-3 py-3 font-medium">Code</th>
            <th scope="col" class="px-3 py-3 font-medium">Company</th>
            <th scope="col" class="px-3 py-3 font-medium">Arrive</th>
            <th scope="col" class="px-3 py-3 font-medium">Depart</th>
            <th scope="col" class="px-3 py-3 font-medium">Status</th>
          </tr>
        </thead>
        <tbody>
          <tr data-tour="fd.group.row"
            v-for="group in groups"
            :key="group.id"
            class="group cursor-pointer border-b border-brand-line last:border-0 hover:bg-gray-100"
            tabindex="0"
            @click="openDetail(group.id)"
            @keydown.enter="openDetail(group.id)"
          >
            <td class="sticky left-0 max-w-44 bg-white px-3 py-3 font-semibold text-ink group-hover:bg-gray-100 sm:max-w-none">{{ group.name }}</td>
            <td class="px-3 py-3 text-ink/80">{{ group.code }}</td>
            <td class="px-3 py-3 text-ink/80">{{ group.company ?? '—' }}</td>
            <td class="px-3 py-3 text-ink/80">{{ shortDate(group.arrival) }}</td>
            <td class="px-3 py-3 text-ink/80">{{ shortDate(group.departure) }}</td>
            <td class="px-3 py-3"><StatusBadge :status="group.status" /></td>
          </tr>
          <tr v-if="!groups.length && !(loadError && !loaded)">
            <td colspan="6" class="px-3 py-12 text-center text-sm text-muted">
              {{ !loaded ? 'Loading the groups…' : search || statusFilter !== 'all' || arrivalFrom || arrivalTo ? 'No groups match these filters.' : 'No group bookings yet.' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <!-- New group wizard -->
  <div v-if="showForm" class="fixed inset-0 z-30 bg-ink/40 print:hidden" aria-hidden="true" />
  <aside data-tour="fd.group.wizard"
    v-if="showForm"
    ref="wizardEl"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl ring-1 ring-brand-line outline-none print:hidden"
    role="dialog"
    aria-labelledby="group-booking-title"
    tabindex="-1"
    @keydown.esc="showForm = false"
  >
    <header class="border-b border-brand-line px-6 py-4">
      <div class="flex items-start justify-between gap-4">
        <h2 id="group-booking-title" class="text-lg font-semibold text-ink">New group booking</h2>
        <button data-tour="fd.group.close"
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="showForm = false"
        >
          <Icon name="xmark" />
        </button>
      </div>
      <ol data-tour="fd.group.steps" class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
        <li v-for="(label, index) in steps" :key="label" :class="index === step ? 'font-semibold text-brand' : 'text-muted'">
          {{ index + 1 }}. {{ label }}
        </li>
      </ol>
    </header>

    <div class="flex-1 overflow-y-auto p-6">
      <Alert class="rounded-lg!" :message="formError" />
      <RestrictionNotice v-if="!result && step === steps.length - 1" v-model:reason="overrideReason" :messages="restrictions" class="mb-4" />

      <!-- Result of saving a quotation or booking -->
      <template v-if="result">
        <p class="text-sm text-ink">
          <template v-if="result.kind === 'quote'">
            Quotation {{ result.code }} saved for {{ result.rooms }} room(s). No rooms are held until you book the group.
          </template>
          <template v-else>
            Group {{ result.code }} booked: {{ result.rooms }} room(s) confirmed.
          </template>
        </p>
        <button
          v-if="result.kind === 'quote'"
          type="button"
          class="mt-4 inline-flex items-center gap-2 text-sm font-semibold text-brand hover:text-brand-dark"
          @click="openResultQuotation"
        >
          <Icon name="file-lines" /> Open the quotation to print or send
        </button>
      </template>

      <!-- 1. Group -->
      <template v-else-if="step === 0">
        <div class="space-y-6">
          <label class="block text-sm font-medium text-ink">
            Group name <span class="text-rose-600">*</span>
            <input data-tour="fd.group.name" v-model="form.name" maxlength="255" placeholder="e.g. Sharma Wedding" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>

          <label class="block text-sm font-medium text-ink">
            Group type
            <select data-tour="fd.group.type" v-model="form.type" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option v-for="type in groupTypes" :key="type" :value="type">{{ type }}</option>
            </select>
          </label>

          <div class="grid gap-6 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              Arrival <span class="text-rose-600">*</span>
              <input data-tour="fd.group.arrival" v-model="form.arrival" type="date" :min="businessDate || undefined" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
            </label>
            <label class="block text-sm font-medium text-ink">
              Departure <span class="text-rose-600">*</span>
              <input data-tour="fd.group.departure" v-model="form.departure" type="date" :min="form.arrival || undefined" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
            </label>
          </div>

          <fieldset data-tour="fd.group.payer">
            <legend class="text-sm font-medium text-ink">Who pays</legend>
            <div class="mt-2 flex flex-wrap gap-6 text-sm text-ink">
              <label class="flex items-center gap-2">
                <input v-model="form.payer" type="radio" value="guest" class="h-4 w-4 text-brand focus:ring-brand/30" />
                The main room's guest
              </label>
              <label class="flex items-center gap-2">
                <input v-model="form.payer" type="radio" value="company" class="h-4 w-4 text-brand focus:ring-brand/30" />
                A company
              </label>
            </div>
          </fieldset>

          <div class="grid gap-6 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              {{ form.payer === 'company' ? 'Company' : 'Main guest' }} <span class="text-rose-600">*</span>
              <input data-tour="fd.group.main" v-model="form.mainGuest" :list="form.payer === 'company' ? 'group-companies' : undefined" maxlength="255" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
              <datalist id="group-companies">
                <option v-for="account in companies" :key="account.id" :value="account.name" />
              </datalist>
              <span v-if="companyNote" class="mt-1 block text-xs font-normal text-muted">{{ companyNote }}</span>
            </label>
            <label v-if="form.payer === 'company'" class="block text-sm font-medium text-ink">
              Contact name
              <input data-tour="fd.group.contact" v-model="form.contactName" maxlength="255" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
            </label>
            <div class="block text-sm font-medium text-ink">
              Phone
              <div class="mt-1 flex rounded-lg bg-white ring-1 ring-brand-line focus-within:ring-2 focus-within:ring-brand/30">
                <select data-tour="fd.group.phone-code" v-model="form.phoneCode" aria-label="Country code" class="rounded-l-lg bg-transparent py-2 pl-3 pr-2 text-sm font-normal text-ink focus:outline-none">
                  <option value="">Select</option>
                  <option v-for="code in phoneCodes" :key="code" :value="code">{{ code }}</option>
                </select>
                <input data-tour="fd.group.phone" v-model="form.phone" type="tel" maxlength="15" placeholder="Mobile number" class="w-full rounded-r-md bg-transparent px-3 py-2 text-sm font-normal text-ink placeholder:text-muted focus:outline-none" />
              </div>
            </div>
          </div>
        </div>
      </template>

      <!-- 2. Rooms -->
      <template v-else-if="step === 1">
        <p class="text-sm text-muted">
          {{ nights }} night{{ nights === 1 ? '' : 's' }} · choose how many rooms of each type. Rooms are checked against what is free on those dates when you book.
        </p>
        <ul data-tour="fd.group.rooms" class="mt-4 divide-y divide-brand-line rounded-xl ring-1 ring-brand-line">
          <li v-for="type in roomTypes" :key="type.id" class="flex flex-wrap items-center justify-between gap-4 px-4 py-3">
            <div>
              <p class="text-sm font-semibold text-ink">{{ type.name }}</p>
              <p class="text-xs text-muted">
                {{ money(type.base_price) }} per night · up to {{ type.adults_capacity ?? '—' }} adults
              </p>
            </div>
            <div class="flex items-center gap-2">
              <button data-tour="fd.group.fewer"
                type="button"
                :aria-label="`Fewer ${type.name} rooms`"
                class="flex h-8 w-8 items-center justify-center rounded-lg bg-white text-ink ring-1 ring-brand-line disabled:opacity-40"
                :disabled="(quantities[type.id] ?? 0) === 0"
                @click="quantities[type.id] = (quantities[type.id] ?? 0) - 1"
              >
                −
              </button>
              <span class="w-8 text-center text-sm font-semibold text-ink">{{ quantities[type.id] ?? 0 }}</span>
              <button data-tour="fd.group.more"
                type="button"
                :aria-label="`More ${type.name} rooms`"
                class="flex h-8 w-8 items-center justify-center rounded-lg bg-white text-ink ring-1 ring-brand-line"
                @click="quantities[type.id] = (quantities[type.id] ?? 0) + 1"
              >
                +
              </button>
            </div>
          </li>
          <li v-if="!roomTypes.length" class="px-4 py-6 text-sm text-muted">No room types yet. Add them under hotel configuration first.</li>
        </ul>
        <p data-tour="fd.group.total" class="mt-4 text-sm text-ink">Total rooms: <span class="font-semibold">{{ totalRooms }}</span></p>
      </template>

      <!-- 3. Guest names -->
      <template v-else-if="step === 2">
        <p class="text-sm text-muted">
          Name every adult in each room. The primary guest is the one who gets the room key at check-in. Pasting from Excel fills the primary guests.
        </p>

        <div class="mt-4 flex flex-wrap gap-2">
          <button data-tour="fd.group.paste" type="button" class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="pasteOpen = !pasteOpen">
            <Icon name="clipboard-list" /> Paste from Excel
          </button>
          <button data-tour="fd.group.csv" type="button" class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="csvInput?.click()">
            <Icon name="upload" /> Upload CSV
          </button>
          <input ref="csvInput" type="file" accept=".csv,text/csv" class="hidden" aria-label="Choose a CSV file of guest names" @change="onCsvChosen" />
          <button data-tour="fd.group.template" type="button" class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-brand ring-1 ring-brand-line hover:bg-gray-100" @click="downloadTemplate">
            <Icon name="download" /> Download template
          </button>
        </div>

        <div v-if="pasteOpen" class="mt-3 rounded-xl bg-white p-4 ring-1 ring-brand-line">
          <label class="block text-xs font-medium text-muted">
            Copy the guest names from Excel (one guest per row) and paste them here
            <textarea v-model="pasteText" rows="5" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
          <div class="mt-3 flex gap-2">
            <button type="button" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark" @click="applyGuestNames(pasteText)">Fill the rooms</button>
            <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="pasteOpen = false">Cancel</button>
          </div>
        </div>

        <p v-if="namesMessage" class="mt-3 text-sm text-ink">{{ namesMessage }}</p>

        <div v-for="type in roomTypes.filter((item) => (guestsByType[item.id]?.length ?? 0) > 0)" :key="type.id" class="mt-4">
          <h3 class="text-sm font-semibold text-ink">{{ type.name }}</h3>
          <div class="mt-2 space-y-3">
            <div
              v-for="(guest, index) in guestsByType[type.id]"
              :key="index"
              class="rounded-xl bg-white p-4 ring-1 ring-brand-line"
            >
              <div class="grid gap-3 sm:grid-cols-[1fr_6rem_6rem]">
              <label class="block text-xs font-medium text-muted">
                Room {{ index + 1 }} · primary guest (gets the room key)
                <input data-tour="fd.group.guest-name"
                  v-model="guest.guest_name"
                  maxlength="255"
                  class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                />
              </label>
              <label class="block text-xs font-medium text-muted">
                Adults
                <input data-tour="fd.group.adults"
                  v-model.number="guest.adults"
                  type="number"
                  min="1"
                  :max="type.adults_capacity ?? 20"
                  class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                />
              </label>
              <label class="block text-xs font-medium text-muted">
                Children
                <input data-tour="fd.group.children"
                  v-model.number="guest.children"
                  type="number"
                  min="0"
                  :max="type.children_capacity ?? 10"
                  class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                />
              </label>
              </div>
              <div v-if="guest.occupants.length" class="mt-3 grid gap-3 sm:grid-cols-2">
                <label v-for="(_, otherIndex) in guest.occupants" :key="otherIndex" class="block text-xs font-medium text-muted">
                  Adult {{ otherIndex + 2 }} name
                  <input data-tour="fd.group.occupant"
                    v-model="guest.occupants[otherIndex]"
                    maxlength="255"
                    class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                  />
                </label>
              </div>
            </div>
          </div>
        </div>
      </template>

      <!-- 4. Price and confirm -->
      <template v-else>
        <p class="text-sm text-muted">Rates come from the room types. Booking holds the rooms; saving a quotation does not.</p>
        <table data-tour="fd.group.price" class="mt-4 w-full text-left text-sm">
          <thead class="text-xs text-muted">
            <tr class="border-b border-brand-line">
              <th class="py-2 font-medium">Room type</th>
              <th class="py-2 text-right font-medium">Rooms</th>
              <th class="py-2 text-right font-medium">Before tax</th>
              <th class="py-2 text-right font-medium">Total</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in priceRows" :key="row.type.id" class="border-b border-brand-line">
              <td class="py-2 text-ink">{{ row.type.name }}</td>
              <td class="py-2 text-right text-ink">{{ row.rooms }}</td>
              <td class="py-2 text-right text-ink">{{ money(row.beforeTax) }}</td>
              <td class="py-2 text-right text-ink">{{ money(row.total) }}</td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <td colspan="3" class="py-3 text-right font-semibold text-ink">Rooms total (with tax)</td>
              <td class="py-3 text-right font-semibold text-ink">{{ money(priceTotal) }}</td>
            </tr>
          </tfoot>
        </table>

        <label class="mt-6 block text-sm font-medium text-ink">
          Quotation valid until (optional)
          <input data-tour="fd.group.valid" v-model="form.validUntil" type="date" :min="businessDate || undefined" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30 sm:w-64" />
        </label>
        <p class="mt-2 rounded-xl bg-gray-50 p-3 text-xs text-muted">
          Save as quotation: nothing is held or booked, and you can print it for the client. Book group: keeps the rooms and books the named guests now.
        </p>
      </template>
    </div>

    <footer class="flex items-center justify-between gap-4 border-t border-brand-line bg-gray-50 px-6 py-4">
      <p v-if="!result && attempted && currentError" class="text-sm text-rose-700">{{ currentError }}</p>
      <span v-else />
      <div class="flex gap-2">
        <template v-if="result">
          <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="showForm = false">
            Close
          </button>
          <button v-if="result.kind === 'book'" type="button" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark" @click="openResultGroup">
            Open group
          </button>
        </template>
        <template v-else>
          <button data-tour="fd.group.back" v-if="step > 0" type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="step--">
            Back
          </button>
          <button data-tour="fd.group.next"
            v-if="step < steps.length - 1"
            type="button"
            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
            @click="nextStep"
          >
            Next
          </button>
          <template v-else>
            <button data-tour="fd.group.quote"
              type="button"
              :disabled="submitting !== null"
              class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
              @click="submitWizard('quote')"
            >
              {{ submitting === 'quote' ? 'Saving…' : 'Save as quotation' }}
            </button>
            <button data-tour="fd.group.book"
              type="button"
              :disabled="submitting !== null || checkingRestrictions || restrictedWithoutReason"
              class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
              @click="submitWizard('book')"
            >
              {{ submitting === 'book' ? 'Booking…' : 'Book group' }}
            </button>
          </template>
        </template>
      </div>
    </footer>
  </aside>

  <!-- Group detail: rooming list, bill, movement sheet, check-in -->
  <div v-if="selectedId !== null && quotationId === null" class="fixed inset-0 z-30 bg-ink/40 print:hidden" aria-hidden="true" />
  <aside data-tour="fd.group.detail"
    v-if="selectedId !== null && quotationId === null"
    ref="detailEl"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl ring-1 ring-brand-line outline-none print:hidden"
    role="dialog"
    aria-labelledby="group-detail-title"
    tabindex="-1"
    @keydown.esc="selectedId = null"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div>
        <h2 id="group-detail-title" class="text-lg font-semibold text-ink">{{ detail?.name ?? 'Group' }}</h2>
        <p v-if="detail" class="text-sm text-muted">
          {{ detail.code }} · {{ detail.type ?? 'Group' }} · {{ shortDate(detail.arrival) }} → {{ shortDate(detail.departure) }}
          <span v-if="isQuotation && detail.valid_until"> · valid until {{ shortDate(detail.valid_until) }}</span>
        </p>
      </div>
      <div class="flex items-center gap-2">
        <StatusBadge v-if="detail" :status="isQuotation ? 'Quotation' : detail.status" />
        <button data-tour="fd.group.detail-close"
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="selectedId = null"
        >
          <Icon name="xmark" />
        </button>
      </div>
    </header>

    <div class="flex-1 space-y-6 overflow-y-auto p-6">
      <Alert class="rounded-lg!" :message="detailError" />
      <RestrictionNotice v-model:reason="quoteOverrideReason" :messages="quoteRestrictions" class="mb-4" />
      <form
        v-if="idReasonFor"
        class="space-y-3 rounded-xl bg-amber-50 p-4 ring-1 ring-amber-300"
        @submit.prevent="checkIn(idReasonFor.rooms, idReason.trim())"
      >
        <p class="text-sm text-amber-900">{{ idReasonFor.message }}</p>
        <label class="block text-sm text-amber-900">
          Reason
          <input v-model="idReason" type="text" maxlength="255" required class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line" />
        </label>
        <div class="flex gap-2">
          <button type="submit" :disabled="checkingIn || idReason.trim() === ''" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50">
            Check in without ID
          </button>
          <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line" @click="idReasonFor = null">Cancel</button>
        </div>
      </form>
      <p v-if="checkInMessage" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ checkInMessage }}</p>
      <p v-if="!detail && !detailError" class="text-sm text-muted">Loading group…</p>

      <template v-if="detail">
        <div v-if="isQuotation" class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
          This is a quotation. No rooms are held until you book the group.
        </div>
        <div v-else-if="checkInRows.length" class="rounded-xl bg-emerald-50 p-4 ring-1 ring-emerald-200">
          <p class="text-sm font-semibold text-emerald-900">What to do next: {{ checkInRows.length }} room(s) not yet checked in.</p>
          <div class="mt-3 flex flex-wrap gap-2">
            <button
              type="button"
              :disabled="checkingIn"
              class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
              @click="checkIn(null)"
            >
              {{ checkingIn ? 'Checking in…' : `Check in all (${checkInRows.length})` }}
            </button>
            <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="tab = 'guests'">
              Check in one by one
            </button>
          </div>
        </div>

        <p v-else-if="arrivesLater" class="rounded-xl bg-gray-50 p-4 text-sm text-ink">
          This group arrives on {{ shortDate(detail.arrival) }}. Check-in opens that day.
        </p>

        <dl data-tour="fd.group.totals" class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
          <div class="rounded-xl bg-white p-3 ring-1 ring-brand-line">
            <dt class="text-xs text-muted">Rooms</dt>
            <dd class="text-ink">{{ namedRooms }} named of {{ detail.totals.rooms }}</dd>
          </div>
          <div class="rounded-xl bg-white p-3 ring-1 ring-brand-line">
            <dt class="text-xs text-muted">Room charges (with tax)</dt>
            <dd class="text-ink">{{ money(detail.totals.charges) }}</dd>
          </div>
          <div class="rounded-xl bg-white p-3 ring-1 ring-brand-line">
            <dt class="text-xs text-muted">Paid so far</dt>
            <dd class="text-ink">{{ money(detail.totals.paid) }}</dd>
          </div>
          <div class="rounded-xl bg-white p-3 ring-1 ring-brand-line">
            <dt class="text-xs text-muted">Still to pay</dt>
            <dd class="text-ink">{{ money(detail.totals.due) }}</dd>
          </div>
        </dl>

        <p class="text-sm text-muted">
          Main guest: <span class="text-ink">{{ detail.main_guest ?? '—' }}</span>
          <span v-if="detail.main_guest_phone"> · {{ detail.main_guest_phone }}</span>
          · Who pays: <span class="text-ink">{{ detail.payer === 'company' ? detail.payer_name : 'Main guest' }}</span>
          <span v-if="detail.payer === 'company' && detail.payer_linked === false"> (not on Companies &amp; Agents)</span>
        </p>

        <div data-tour="fd.group.tabs" class="flex gap-1 border-b border-brand-line text-sm">
          <button
            v-for="item in [{ key: 'guests', label: `Guests (${detail.rooming.length})` }, { key: 'rooms', label: 'Rooms' }, { key: 'bill', label: 'Bill' }]"
            :key="item.key"
            type="button"
            class="-mb-px border-b-2 px-3 py-2"
            :class="tab === item.key ? 'border-brand font-semibold text-ink' : 'border-transparent text-muted hover:text-ink'"
            @click="tab = item.key as DetailTab"
          >
            {{ item.label }}
          </button>
        </div>

        <!-- Guests -->
        <section v-if="tab === 'guests'">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs text-muted">
              <template v-if="checkInRows.length">Tick rooms to check them in together.{{ ' ' }}</template>
              <span v-if="roomingUnassigned" class="text-amber-700">{{ roomingUnassigned }} room(s) without a room number, so they need one from the Room Plan before check-in.</span>
            </p>
            <div class="flex gap-2">
              <button
                v-if="selectedRooms.length && !isQuotation"
                type="button"
                :disabled="checkingIn"
                class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
                @click="checkIn(selectedRooms)"
              >
                Check in ({{ selectedRooms.length }})
              </button>
              <button
                type="button"
                :disabled="!changedNames.length || savingNames"
                class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                @click="saveNames"
              >
                {{ savingNames ? 'Saving…' : `Save names (${changedNames.length})` }}
              </button>
            </div>
          </div>

          <div class="mt-3 overflow-x-auto rounded-xl ring-1 ring-brand-line">
            <table class="w-full min-w-[36rem] text-left text-sm">
              <thead class="bg-gray-50 text-xs text-muted">
                <tr>
                  <th class="px-2 py-2 font-medium"><span class="sr-only">Select</span></th>
                  <th class="px-2 py-2 font-medium">Guest</th>
                  <th class="px-2 py-2 font-medium">Room</th>
                  <th class="px-2 py-2 font-medium">Status</th>
                  <th class="px-2 py-2 text-right font-medium">Owes</th>
                  <th class="px-2 py-2 font-medium"><span class="sr-only">Action</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in detail.rooming" :key="row.id" class="border-t border-brand-line align-top">
                  <td class="px-2 py-2">
                    <input
                      v-if="canCheckIn(row)"
                      type="checkbox"
                      class="mt-2 h-4 w-4 text-brand focus:ring-brand/30"
                      :checked="selectedRooms.includes(row.id)"
                      :aria-label="`Select ${row.guest}`"
                      @change="toggleRoom(row.id)"
                    />
                  </td>
                  <td class="px-2 py-2">
                    <input
                      :value="nameEdits[row.id] ?? row.guest"
                      maxlength="255"
                      :aria-label="`Guest name for ${row.room_type}`"
                      class="w-full rounded-lg bg-white px-2 py-1.5 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                      :disabled="row.status !== 'Confirmed' && row.status !== 'Quoted'"
                      @input="nameEdits[row.id] = ($event.target as HTMLInputElement).value"
                    />
                    <p class="mt-1 text-xs text-muted">
                      Primary guest (gets the key) · {{ row.room_type }} · {{ row.adults }}A{{ row.children ? ` ${row.children}C` : '' }}
                    </p>
                    <p v-if="row.others.length" class="text-xs text-muted">Also staying: {{ row.others.join(', ') }}</p>
                  </td>
                  <td class="px-2 py-2 text-ink">{{ row.room ?? 'Not assigned' }}</td>
                  <td class="px-2 py-2"><StatusBadge :status="row.status" /></td>
                  <td class="px-2 py-2 text-right text-ink/80">{{ row.amount - row.paid > 0 ? money(row.amount - row.paid) : '—' }}</td>
                  <td class="px-2 py-2 text-right">
                    <button
                      v-if="canCheckIn(row)"
                      type="button"
                      :disabled="checkingIn"
                      class="rounded-lg bg-white px-3 py-1.5 text-sm whitespace-nowrap text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                      @click="checkIn([row.id])"
                    >
                      Check in
                    </button>
                  </td>
                </tr>
                <tr v-if="!detail.rooming.length">
                  <td colspan="6" class="px-3 py-6 text-center text-sm text-muted">No rooms in this group.</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="mt-2 text-xs text-muted">Give rooms on the Room Plan, with Auto-assign arrivals.</p>
        </section>

        <!-- Rooms -->
        <section v-else-if="tab === 'rooms'" class="space-y-6">
          <div>
            <h3 class="text-sm font-semibold text-ink">Room blocks</h3>
            <ul class="mt-2 divide-y divide-brand-line rounded-xl text-sm ring-1 ring-brand-line">
              <li v-for="block in detail.blocks" :key="block.room_type" class="flex justify-between px-3 py-2">
                <span class="text-ink">{{ block.room_type }} · {{ block.rooms }} room{{ block.rooms === 1 ? '' : 's' }}</span>
                <span class="text-muted">{{ money(block.rate) }} / night</span>
              </li>
            </ul>
          </div>

          <div>
            <h3 class="text-sm font-semibold text-ink">Movement sheet</h3>
            <div class="mt-2 overflow-x-auto rounded-xl ring-1 ring-brand-line">
              <table class="w-full min-w-[24rem] text-left text-sm">
                <thead class="bg-gray-50 text-xs text-muted">
                  <tr>
                    <th class="px-3 py-2 font-medium">Date</th>
                    <th class="px-3 py-2 text-right font-medium">Arrive</th>
                    <th class="px-3 py-2 text-right font-medium">Depart</th>
                    <th class="px-3 py-2 text-right font-medium">In house</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="day in detail.movements" :key="day.date" class="border-t border-brand-line">
                    <td class="px-3 py-2 text-ink">{{ shortDate(day.date) }}</td>
                    <td class="px-3 py-2 text-right text-ink">{{ day.arrivals }}</td>
                    <td class="px-3 py-2 text-right text-ink">{{ day.departures }}</td>
                    <td class="px-3 py-2 text-right text-ink">{{ day.in_house }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </section>

        <!-- Bill -->
        <section v-else>
          <div class="overflow-x-auto rounded-xl ring-1 ring-brand-line">
            <table class="w-full min-w-[32rem] text-left text-sm">
              <thead class="bg-gray-50 text-xs text-muted">
                <tr>
                  <th class="px-3 py-2 font-medium">Room type</th>
                  <th class="px-3 py-2 text-right font-medium">Rooms</th>
                  <th class="px-3 py-2 text-right font-medium">Charges (with tax)</th>
                  <th class="px-3 py-2 text-right font-medium">Paid</th>
                  <th class="px-3 py-2 text-right font-medium">Still to pay</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="line in billByType" :key="line.type" class="border-t border-brand-line">
                  <td class="px-3 py-2 text-ink">{{ line.type }}</td>
                  <td class="px-3 py-2 text-right text-ink">{{ line.rooms }}</td>
                  <td class="px-3 py-2 text-right text-ink">{{ money(line.charges) }}</td>
                  <td class="px-3 py-2 text-right text-ink">{{ money(line.paid) }}</td>
                  <td class="px-3 py-2 text-right text-ink">{{ money(line.charges - line.paid) }}</td>
                </tr>
                <tr v-if="!billByType.length">
                  <td colspan="5" class="px-3 py-6 text-center text-sm text-muted">No rooms to bill yet.</td>
                </tr>
              </tbody>
              <tfoot>
                <tr class="border-t border-brand-line font-semibold text-ink">
                  <td class="px-3 py-2">Total</td>
                  <td class="px-3 py-2 text-right">{{ detail.totals.rooms }}</td>
                  <td class="px-3 py-2 text-right">{{ money(detail.totals.charges) }}</td>
                  <td class="px-3 py-2 text-right">{{ money(detail.totals.paid) }}</td>
                  <td class="px-3 py-2 text-right">{{ money(detail.totals.due) }}</td>
                </tr>
              </tfoot>
            </table>
          </div>
          <p class="mt-2 text-xs text-muted">Extras are not counted here. Paid is the deposit taken on each room. A company’s rooms move to its account at check-out.</p>
        </section>
      </template>
    </div>

    <footer class="flex items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
      <p class="text-xs text-muted">
        {{ isQuotation ? 'Booking holds the rooms and confirms the named guests.' : 'Check-in moves each room that has arrived.' }}
      </p>
      <div class="flex gap-2">
        <template v-if="isQuotation">
          <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" :disabled="!detail" @click="detail && openQuotation(detail.id)">
            Open quotation
          </button>
          <button
            type="button"
            :disabled="bookingQuote || !detail || (quoteRestrictions.length > 0 && !quoteOverrideReason.trim())"
            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
            @click="bookQuotation"
          >
            {{ bookingQuote ? 'Booking…' : 'Book group' }}
          </button>
        </template>
        <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="selectedId = null">
          Close
        </button>
      </div>
    </footer>
  </aside>

  <!-- Printable quotation -->
  <!-- Placed on the body, so printing can leave out the menu and the page header. -->
  <Teleport to="body">
  <section
    v-if="quotationId !== null"
    ref="quotationEl"
    tabindex="-1"
    @keydown.esc="closeQuotation"
    class="group-quotation fixed inset-0 z-50 overflow-y-auto bg-gray-50 p-6 outline-none print:static print:overflow-visible print:bg-white print:p-0"
    aria-label="Group quotation"
  >
    <div class="mx-auto mb-4 flex max-w-3xl items-center justify-between gap-4 print:hidden">
      <button type="button" class="inline-flex items-center gap-2 text-sm text-ink hover:text-brand" @click="closeQuotation">
        <Icon name="arrow-left" /> Back to the group
      </button>
      <button
        type="button"
        :disabled="!quotation"
        class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:opacity-50"
        @click="printQuotation"
      >
        <Icon name="print" /> Print / Save as PDF
      </button>
    </div>

    <Alert :message="quotationError" class="mx-auto max-w-3xl" />
    <p v-if="!quotation && !quotationError" class="mx-auto max-w-3xl text-sm text-muted">Loading quotation…</p>

    <article v-if="quotation" class="mx-auto max-w-3xl rounded-xl bg-white p-8 ring-1 ring-brand-line print:ring-0">
      <header class="flex flex-wrap items-start justify-between gap-6">
        <div>
          <h1 class="text-2xl font-semibold tracking-tight text-ink">{{ quotation.property.name }}</h1>
          <p v-if="quotation.property.address" class="mt-1 text-sm text-muted">{{ quotation.property.address }}</p>
          <p class="text-sm text-muted">
            <span v-if="quotation.property.phone">{{ quotation.property.phone }}</span>
            <span v-if="quotation.property.phone && quotation.property.email"> · </span>
            <span v-if="quotation.property.email">{{ quotation.property.email }}</span>
          </p>
          <p v-if="quotation.property.gstin" class="text-sm text-muted">GSTIN: {{ quotation.property.gstin }}</p>
        </div>
        <div class="text-right">
          <p class="text-lg font-semibold text-ink">Group quotation</p>
          <p class="text-sm text-muted">{{ quotation.code }}</p>
          <p class="text-sm text-muted">Issued {{ shortDate(quotation.issued) }}</p>
        </div>
      </header>

      <div class="mt-6 rounded-xl bg-gray-50 p-4 text-sm text-ink">
        <p>
          <span class="font-semibold">Group:</span> {{ quotation.group.name }}<span v-if="quotation.group.type"> ({{ quotation.group.type }})</span>
        </p>
        <p class="mt-1">
          <span class="font-semibold">Stay:</span> {{ shortDate(quotation.group.arrival) }} → {{ shortDate(quotation.group.departure) }} · {{ quotation.group.nights }} night{{ quotation.group.nights === 1 ? '' : 's' }}
        </p>
        <p v-if="quotation.payer" class="mt-1">
          <span class="font-semibold">Billed to:</span> {{ quotation.payer }}
        </p>
      </div>

      <table class="mt-6 w-full text-left text-sm">
        <thead class="border-b border-brand-line text-xs text-muted">
          <tr>
            <th class="py-2 font-medium">Room type</th>
            <th class="py-2 text-right font-medium">Rooms</th>
            <th class="py-2 text-right font-medium">Nights</th>
            <th class="py-2 text-right font-medium">Rate / night</th>
            <th class="py-2 text-right font-medium">Tax</th>
            <th class="py-2 text-right font-medium">Amount</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="line in quotation.lines" :key="line.room_type" class="border-b border-brand-line">
            <td class="py-2 text-ink">{{ line.room_type }}</td>
            <td class="py-2 text-right text-ink">{{ line.rooms }}</td>
            <td class="py-2 text-right text-ink">{{ line.nights }}</td>
            <td class="py-2 text-right text-ink">{{ money(line.rate) }}</td>
            <td class="py-2 text-right text-ink">{{ money(line.tax) }}</td>
            <td class="py-2 text-right font-semibold text-ink">{{ money(line.total) }}</td>
          </tr>
        </tbody>
      </table>

      <dl class="mt-4 ml-auto w-full max-w-xs space-y-1 text-sm">
        <div class="flex justify-between text-muted"><dt>Rooms before tax</dt><dd>{{ money(quotation.totals.before_tax) }}</dd></div>
        <div class="flex justify-between text-muted"><dt>Tax</dt><dd>{{ money(quotation.totals.tax) }}</dd></div>
        <div class="flex justify-between font-semibold text-ink"><dt>Total</dt><dd>{{ money(quotation.totals.total) }}</dd></div>
      </dl>

      <div class="mt-8">
        <h2 class="text-sm font-semibold text-ink">Terms</h2>
        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-ink">
          <li v-for="term in quotation.terms" :key="term">{{ readableTerm(term) }}</li>
        </ul>
      </div>
    </article>
  </section>
  </Teleport>
</template>

<style>
@media print {
  body:has(> .group-quotation) > :not(.group-quotation) {
    display: none !important;
  }
  /* The receipt and registration card hide the whole page when printing, and their styles stay loaded. */
  .group-quotation,
  .group-quotation * {
    visibility: visible;
  }
}
</style>
