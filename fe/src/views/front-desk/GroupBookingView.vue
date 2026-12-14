<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import { formatMoney, shortDate } from '@/lib/reservation-detail'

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

interface GroupDetail {
  id: number
  code: string
  name: string
  type: string | null
  status: string
  arrival: string
  departure: string
  payer: string | null
  payer_name: string | null
  main_guest: string | null
  main_guest_phone: string | null
  blocks: { room_type: string; rooms: number; rate: number }[]
  rooming: {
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
  }[]
  movements: { date: string; arrivals: number; departures: number; in_house: number }[]
}

interface RoomGuest {
  guest_name: string
  adults: number
  children: number
}

const statuses = ['Open', 'Confirmed', 'Cancelled']
const groupTypes = ['Corporate', 'Wedding', 'Event', 'Tour', 'Other']
const phoneCodes = ['+91', '+63', '+1', '+44']
const steps = ['Group', 'Rooms', 'Guest names', 'Price and confirm']

const base = () => `/properties/${workingProperty.id}`
const currency = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.currency ?? 'PHP')
const money = (amount: number) => formatMoney(amount, currency.value)

const groups = ref<GroupRow[]>([])
const listError = ref('')
const search = ref('')
const statusFilter = ref('all')
const arrivalFrom = ref('')
const arrivalTo = ref('')

async function loadGroups() {
  if (workingProperty.id === null) return
  listError.value = ''
  const params: Record<string, string> = {}
  if (search.value.trim()) params.search = search.value.trim()
  if (statusFilter.value !== 'all') params.status = statusFilter.value
  if (arrivalFrom.value) params.arrival_from = arrivalFrom.value
  if (arrivalTo.value) params.arrival_to = arrivalTo.value
  try {
    const res = await api.get<{ data: GroupRow[] }>(`${base()}/group-bookings`, { params })
    groups.value = res.data.data
  } catch (e) {
    listError.value = errorMessage(e)
  }
}

watch(() => workingProperty.id, loadGroups, { immediate: true })
watch([search, statusFilter, arrivalFrom, arrivalTo], loadGroups)

// Wizard -----------------------------------------------------------------

const showForm = ref(false)
const step = ref(0)
const attempted = ref(false)
const formError = ref('')
const submitting = ref(false)
const roomTypes = ref<RoomType[]>([])
const quantities = ref<Record<number, number>>({})
const guestsByType = ref<Record<number, RoomGuest[]>>({})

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
  }
}

const form = ref(blankGroup())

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
  showForm.value = true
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
      adults: Math.min(2, type.adults_capacity ?? 2),
      children: 0,
    })
  }
  guestsByType.value = next
}, { deep: true })

const roomsInOrder = computed(() =>
  roomTypes.value.flatMap((type) =>
    (guestsByType.value[type.id] ?? []).map((guest, index) => ({ type, guest, number: index + 1 })),
  ),
)

const stepTwoError = computed(() => (totalRooms.value === 0 ? 'Choose at least one room.' : ''))

const stepThreeError = computed(() => {
  for (const { type, guest } of roomsInOrder.value) {
    if (!guest.guest_name.trim()) return 'Enter a guest name for every room.'
    if (guest.adults < 1) return `${type.name} needs at least one adult.`
    if (type.adults_capacity !== null && guest.adults > type.adults_capacity) {
      return `${type.name} holds up to ${type.adults_capacity} adults.`
    }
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

function nextStep() {
  attempted.value = true
  if (currentError.value) return
  attempted.value = false
  step.value++
}

async function confirmGroup() {
  attempted.value = true
  if (workingProperty.id === null || stepOneError.value || stepTwoError.value || stepThreeError.value) return
  submitting.value = true
  formError.value = ''
  try {
    const res = await api.post<{ data: { id: number } }>(`${base()}/group-bookings`, {
      name: form.value.name.trim(),
      type: form.value.type,
      arrival: form.value.arrival,
      departure: form.value.departure,
      payer: form.value.payer,
      main_guest: form.value.mainGuest.trim(),
      phone_code: form.value.phoneCode,
      phone: form.value.phone.trim(),
      rooms: roomsInOrder.value.map(({ type, guest }) => ({
        room_type_id: type.id,
        guest_name: guest.guest_name.trim(),
        adults: guest.adults,
        children: guest.children,
      })),
    })
    showForm.value = false
    await loadGroups()
    await openDetail(res.data.data.id)
  } catch (e) {
    formError.value = errorMessage(e)
  } finally {
    submitting.value = false
  }
}

// Detail -----------------------------------------------------------------

const selectedId = ref<number | null>(null)
const detail = ref<GroupDetail | null>(null)
const detailError = ref('')
const checkingIn = ref(false)
const checkInMessage = ref('')

async function openDetail(id: number) {
  selectedId.value = id
  detail.value = null
  detailError.value = ''
  checkInMessage.value = ''
  try {
    const res = await api.get<{ data: GroupDetail }>(`${base()}/group-bookings/${id}`)
    detail.value = res.data.data
  } catch (e) {
    detailError.value = errorMessage(e)
  }
}

async function checkInGroup() {
  if (detail.value === null) return
  checkingIn.value = true
  detailError.value = ''
  checkInMessage.value = ''
  try {
    const res = await api.post<{ data: { checked_in: number } }>(`${base()}/group-bookings/${detail.value.id}/check-in`)
    checkInMessage.value = `${res.data.data.checked_in} room(s) checked in.`
    await openDetail(detail.value.id)
    await loadGroups()
  } catch (e) {
    detailError.value = errorMessage(e)
  } finally {
    checkingIn.value = false
  }
}

const roomingUnassigned = computed(() => detail.value?.rooming.filter((row) => row.room === null).length ?? 0)
</script>

<template>
  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Groups &amp; Blocks</h1>
        <p class="mt-1 text-sm text-muted">Group Rooms Control - blocks, pickup and rooming lists.</p>
      </div>
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
        @click="openForm"
      >
        <Icon name="plus" /> New group booking
      </button>
    </div>

    <Alert :message="listError" />

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-72">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input
          v-model="search"
          type="search"
          placeholder="Search..."
          aria-label="Search groups"
          class="w-full rounded-xs bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
      <select
        v-model="statusFilter"
        aria-label="Status"
        class="rounded-xs bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">Status: all</option>
        <option v-for="status in statuses" :key="status" :value="status">{{ status }}</option>
      </select>
      <div class="flex items-center gap-2 text-sm text-muted">
        <span>Arrival</span>
        <input v-model="arrivalFrom" type="date" aria-label="Arrival from" class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <span>to</span>
        <input v-model="arrivalTo" type="date" aria-label="Arrival to" class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </div>
      <div class="ml-auto flex gap-2">
        <button
          type="button"
          disabled
          title="Export is not built yet"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="download" /> Export
        </button>
        <button
          type="button"
          disabled
          title="Choosing columns is not built yet"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="table-columns" /> Columns
        </button>
      </div>
    </div>

    <div class="mt-6 overflow-x-auto">
      <table class="w-full min-w-[48rem] text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-3 py-3 font-medium">Group</th>
            <th scope="col" class="px-3 py-3 font-medium">Company</th>
            <th scope="col" class="px-3 py-3 font-medium">Arrive</th>
            <th scope="col" class="px-3 py-3 font-medium">Depart</th>
            <th scope="col" class="px-3 py-3 font-medium">Cutoff</th>
            <th scope="col" class="px-3 py-3 font-medium">Status</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="group in groups"
            :key="group.id"
            class="cursor-pointer border-b border-brand-line last:border-0 hover:bg-brand-soft"
            tabindex="0"
            @click="openDetail(group.id)"
            @keydown.enter="openDetail(group.id)"
          >
            <td class="px-3 py-3 font-semibold text-ink">{{ group.name }}</td>
            <td class="px-3 py-3 text-ink/80">{{ group.company ?? '—' }}</td>
            <td class="px-3 py-3 text-ink/80">{{ shortDate(group.arrival) }}</td>
            <td class="px-3 py-3 text-ink/80">{{ shortDate(group.departure) }}</td>
            <td class="px-3 py-3 text-ink/80">{{ group.cutoff ? shortDate(group.cutoff) : '—' }}</td>
            <td class="px-3 py-3 text-ink/80">{{ group.status }}</td>
          </tr>
          <tr v-if="!groups.length">
            <td colspan="6" class="px-3 py-12 text-center text-sm text-muted">
              {{ search || statusFilter !== 'all' || arrivalFrom || arrivalTo ? 'No groups match these filters.' : 'Nothing here yet.' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <!-- New group wizard -->
  <div v-if="showForm" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" @click="showForm = false" />
  <aside
    v-if="showForm"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl ring-1 ring-brand-line"
    role="dialog"
    aria-labelledby="group-booking-title"
    @keydown.esc="showForm = false"
  >
    <header class="border-b border-brand-line px-6 py-4">
      <div class="flex items-start justify-between gap-4">
        <h2 id="group-booking-title" class="text-lg font-semibold text-ink">New group booking</h2>
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
          @click="showForm = false"
        >
          <Icon name="xmark" />
        </button>
      </div>
      <ol class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
        <li v-for="(label, index) in steps" :key="label" :class="index === step ? 'font-semibold text-brand' : 'text-muted'">
          {{ index + 1 }}. {{ label }}
        </li>
      </ol>
    </header>

    <div class="flex-1 overflow-y-auto p-6">
      <Alert :message="formError" />

      <!-- 1. Group -->
      <template v-if="step === 0">
        <div class="space-y-6">
          <label class="block text-sm font-medium text-ink">
            Group name <span class="text-rose-600">*</span>
            <input v-model="form.name" maxlength="255" placeholder="e.g. Sharma Wedding" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>

          <label class="block text-sm font-medium text-ink">
            Group type
            <select v-model="form.type" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option v-for="type in groupTypes" :key="type" :value="type">{{ type }}</option>
            </select>
          </label>

          <div class="grid gap-6 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              Arrival <span class="text-rose-600">*</span>
              <input v-model="form.arrival" type="date" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
            </label>
            <label class="block text-sm font-medium text-ink">
              Departure <span class="text-rose-600">*</span>
              <input v-model="form.departure" type="date" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
            </label>
          </div>

          <fieldset>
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
              <input v-model="form.mainGuest" maxlength="255" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
            </label>
            <div class="block text-sm font-medium text-ink">
              Phone
              <div class="mt-1 flex rounded-xs bg-white ring-1 ring-brand-line focus-within:ring-2 focus-within:ring-brand/30">
                <select v-model="form.phoneCode" aria-label="Country code" class="rounded-l-xs bg-transparent py-2 pl-3 pr-2 text-sm font-normal text-ink focus:outline-none">
                  <option value="">Select</option>
                  <option v-for="code in phoneCodes" :key="code" :value="code">{{ code }}</option>
                </select>
                <input v-model="form.phone" type="tel" maxlength="15" placeholder="Mobile number" class="w-full rounded-r-xs bg-transparent px-3 py-2 text-sm font-normal text-ink placeholder:text-muted focus:outline-none" />
              </div>
            </div>
          </div>
        </div>
      </template>

      <!-- 2. Rooms -->
      <template v-else-if="step === 1">
        <p class="text-sm text-muted">
          {{ nights }} night{{ nights === 1 ? '' : 's' }} · choose how many rooms of each type. Rooms are checked against what is free on those dates when you confirm.
        </p>
        <ul class="mt-4 divide-y divide-brand-line rounded-sm ring-1 ring-brand-line">
          <li v-for="type in roomTypes" :key="type.id" class="flex flex-wrap items-center justify-between gap-4 px-4 py-3">
            <div>
              <p class="text-sm font-semibold text-ink">{{ type.name }}</p>
              <p class="text-xs text-muted">
                {{ money(type.base_price) }} per night · up to {{ type.adults_capacity ?? '—' }} adults
              </p>
            </div>
            <div class="flex items-center gap-2">
              <button
                type="button"
                :aria-label="`Fewer ${type.name} rooms`"
                class="flex h-8 w-8 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line disabled:opacity-40"
                :disabled="(quantities[type.id] ?? 0) === 0"
                @click="quantities[type.id] = (quantities[type.id] ?? 0) - 1"
              >
                −
              </button>
              <span class="w-8 text-center text-sm font-semibold text-ink">{{ quantities[type.id] ?? 0 }}</span>
              <button
                type="button"
                :aria-label="`More ${type.name} rooms`"
                class="flex h-8 w-8 items-center justify-center rounded-xs bg-white text-ink ring-1 ring-brand-line"
                @click="quantities[type.id] = (quantities[type.id] ?? 0) + 1"
              >
                +
              </button>
            </div>
          </li>
          <li v-if="!roomTypes.length" class="px-4 py-6 text-sm text-muted">No room types yet. Add them under hotel configuration first.</li>
        </ul>
        <p class="mt-4 text-sm text-ink">Total rooms: <span class="font-semibold">{{ totalRooms }}</span></p>
      </template>

      <!-- 3. Guest names -->
      <template v-else-if="step === 2">
        <p class="text-sm text-muted">One guest name for each room. The adults and children set the room's occupancy.</p>
        <div v-for="type in roomTypes.filter((item) => (guestsByType[item.id]?.length ?? 0) > 0)" :key="type.id" class="mt-4">
          <h3 class="text-sm font-semibold text-ink">{{ type.name }}</h3>
          <div class="mt-2 space-y-3">
            <div
              v-for="(guest, index) in guestsByType[type.id]"
              :key="index"
              class="grid gap-3 rounded-sm bg-white p-4 ring-1 ring-brand-line sm:grid-cols-[1fr_6rem_6rem]"
            >
              <label class="block text-xs font-medium text-muted">
                Room {{ index + 1 }} guest
                <input
                  v-model="guest.guest_name"
                  maxlength="255"
                  class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                />
              </label>
              <label class="block text-xs font-medium text-muted">
                Adults
                <input
                  v-model.number="guest.adults"
                  type="number"
                  min="1"
                  :max="type.adults_capacity ?? 20"
                  class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                />
              </label>
              <label class="block text-xs font-medium text-muted">
                Children
                <input
                  v-model.number="guest.children"
                  type="number"
                  min="0"
                  :max="type.children_capacity ?? 10"
                  class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
                />
              </label>
            </div>
          </div>
        </div>
      </template>

      <!-- 4. Price and confirm -->
      <template v-else>
        <p class="text-sm text-muted">Rates come from the room types. Each room becomes its own reservation under this group.</p>
        <table class="mt-4 w-full text-left text-sm">
          <thead class="text-xs uppercase tracking-wider text-muted">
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
              <td colspan="3" class="py-3 text-right font-semibold text-ink">Group total (incl. tax)</td>
              <td class="py-3 text-right font-semibold text-ink">{{ money(priceTotal) }}</td>
            </tr>
          </tfoot>
        </table>
        <p class="mt-4 text-xs text-muted">Changing a rate for this group is not built yet.</p>
      </template>
    </div>

    <footer class="flex items-center justify-between gap-4 border-t border-brand-line bg-gray-50 px-6 py-4">
      <p v-if="attempted && currentError" class="text-sm text-rose-700">{{ currentError }}</p>
      <span v-else />
      <div class="flex gap-2">
        <button v-if="step > 0" type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="step--">
          Back
        </button>
        <button
          v-if="step < steps.length - 1"
          type="button"
          class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
          @click="nextStep"
        >
          Next
        </button>
        <button
          v-else
          type="button"
          :disabled="submitting"
          class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
          @click="confirmGroup"
        >
          {{ submitting ? 'Booking…' : 'Confirm group' }}
        </button>
      </div>
    </footer>
  </aside>

  <!-- Group detail: rooming list, movement sheet, group check-in -->
  <div v-if="selectedId !== null" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" @click="selectedId = null" />
  <aside
    v-if="selectedId !== null"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl ring-1 ring-brand-line"
    role="dialog"
    aria-labelledby="group-detail-title"
    @keydown.esc="selectedId = null"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div>
        <h2 id="group-detail-title" class="text-lg font-semibold text-ink">{{ detail?.name ?? 'Group' }}</h2>
        <p v-if="detail" class="text-sm text-muted">
          {{ detail.code }} · {{ detail.type ?? 'Group' }} · {{ shortDate(detail.arrival) }} → {{ shortDate(detail.departure) }}
        </p>
      </div>
      <button
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="selectedId = null"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 space-y-6 overflow-y-auto p-6">
      <Alert :message="detailError" />
      <p v-if="checkInMessage" class="rounded-xs bg-emerald-50 p-3 text-sm text-emerald-800">{{ checkInMessage }}</p>
      <p v-if="!detail && !detailError" class="text-sm text-muted">Loading group…</p>

      <template v-if="detail">
        <section class="rounded-sm bg-white p-4 ring-1 ring-brand-line">
          <dl class="grid grid-cols-2 gap-3 text-sm">
            <div>
              <dt class="text-xs text-muted">Status</dt>
              <dd class="text-ink">{{ detail.status }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Who pays</dt>
              <dd class="text-ink">{{ detail.payer === 'company' ? detail.payer_name : 'Main guest' }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Main guest</dt>
              <dd class="text-ink">{{ detail.main_guest ?? '—' }}<span v-if="detail.main_guest_phone" class="text-muted"> · {{ detail.main_guest_phone }}</span></dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Rooms</dt>
              <dd class="text-ink">{{ detail.rooming.length }}</dd>
            </div>
          </dl>
          <ul class="mt-3 divide-y divide-brand-line text-sm">
            <li v-for="block in detail.blocks" :key="block.room_type" class="flex justify-between py-2">
              <span class="text-ink">{{ block.room_type }} · {{ block.rooms }} room{{ block.rooms === 1 ? '' : 's' }}</span>
              <span class="text-muted">{{ money(block.rate) }} / night</span>
            </li>
          </ul>
        </section>

        <section>
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-ink">Rooming list</h3>
            <span v-if="roomingUnassigned" class="text-xs text-amber-700">{{ roomingUnassigned }} room(s) without a room number</span>
          </div>
          <div class="mt-2 overflow-x-auto rounded-sm ring-1 ring-brand-line">
            <table class="w-full min-w-[32rem] text-left text-sm">
              <thead class="bg-gray-50 text-xs uppercase tracking-wider text-muted">
                <tr>
                  <th class="px-3 py-2 font-medium">Room</th>
                  <th class="px-3 py-2 font-medium">Guest</th>
                  <th class="px-3 py-2 font-medium">Type</th>
                  <th class="px-3 py-2 font-medium">Guests</th>
                  <th class="px-3 py-2 font-medium">Status</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in detail.rooming" :key="row.id" class="border-t border-brand-line">
                  <td class="px-3 py-2 text-ink">{{ row.room ?? 'Not assigned' }}</td>
                  <td class="px-3 py-2 text-ink">{{ row.guest }}</td>
                  <td class="px-3 py-2 text-ink/80">{{ row.room_type }}</td>
                  <td class="px-3 py-2 text-ink/80">{{ row.adults }}A{{ row.children ? ` ${row.children}C` : '' }}</td>
                  <td class="px-3 py-2 text-ink/80">{{ row.status }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="mt-2 text-xs text-muted">Assign rooms on the tape chart. Changing a room from here is not built yet.</p>
        </section>

        <section>
          <h3 class="text-sm font-semibold text-ink">Movement sheet</h3>
          <div class="mt-2 overflow-x-auto rounded-sm ring-1 ring-brand-line">
            <table class="w-full min-w-[24rem] text-left text-sm">
              <thead class="bg-gray-50 text-xs uppercase tracking-wider text-muted">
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
        </section>
      </template>
    </div>

    <footer class="flex items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
      <p class="text-xs text-muted">Check-in moves every room due on or before the business date.</p>
      <div class="flex gap-2">
        <button
          v-if="detail?.status === 'Confirmed'"
          type="button"
          :disabled="checkingIn"
          class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
          @click="checkInGroup"
        >
          {{ checkingIn ? 'Checking in…' : 'Check in group' }}
        </button>
        <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="selectedId = null">
          Close
        </button>
      </div>
    </footer>
  </aside>
</template>
