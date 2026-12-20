<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import {
  GENDERS,
  ID_TYPES,
  MODES_NEEDING_REFERENCE,
  PAYMENT_MODES,
  formatMoney,
  requestKey,
  shortDate,
  type ReservationDetail,
} from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import RegistrationCardDialog from '@/components/RegistrationCardDialog.vue'
import RoomTransferDialog from '@/components/RoomTransferDialog.vue'

const props = defineProps<{ propertyId: number; detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: []; changed: []; 'checked-in': [] }>()

/** Keep in step with CheckInDetailsController::syncOccupants (max 19 extra guests). */
const MAX_OCCUPANTS = 19

interface OccupantRow {
  full_name: string
  age: number | null
  gender: string
  nationality: string
  id_type: string
  id_number: string
}

type StepKey = 'guest' | 'pays' | 'room' | 'deposit' | 'card' | 'charges' | 'summary'

const steps: { key: StepKey; label: string }[] = [
  { key: 'guest', label: 'Guest and IDs' },
  { key: 'pays', label: 'Who pays' },
  { key: 'room', label: 'Room' },
  { key: 'deposit', label: 'Deposit and advance' },
  { key: 'card', label: 'Registration card' },
  { key: 'charges', label: 'Charges to the room' },
  { key: 'summary', label: 'Check-in summary' },
]

const current = ref<ReservationDetail>(props.detail)
const stepIndex = ref(0)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const cardOpen = ref(false)
const cardViewed = ref(false)
const transferOpen = ref(false)

// Focus stays in the sidebar, also after a dialog on top of it closes, so Esc keeps working.
const panelEl = ref<HTMLElement | null>(null)
onMounted(() => panelEl.value?.focus())
watch([cardOpen, transferOpen], ([card, transfer]) => {
  if (!card && !transfer) nextTick(() => panelEl.value?.focus())
})

const identity = ref({ phone: '', email: '', nationality: '', id_type: '', id_number: '' })
const rows = ref<OccupantRow[]>([])
const chargesAllowed = ref(true)
const depositAmount = ref(0)
const depositMode = ref<string>(PAYMENT_MODES[0] ?? 'Cash')
const depositReference = ref('')
const depositNeedsReference = computed(() => MODES_NEEDING_REFERENCE.includes(depositMode.value))

const base = () => `/properties/${props.propertyId}/reservations/${current.value.id}`
const money = (amount: number) => formatMoney(amount, props.currency)
const currentKey = computed<StepKey>(() => steps[stepIndex.value]?.key ?? 'guest')
const isLast = computed(() => stepIndex.value === steps.length - 1)
const hasRoom = computed(() => Boolean(current.value.room.number))
const balance = computed(() => current.value.folio?.balance ?? 0)

const inputClass = 'w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line'
const primaryButton =
  'rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50'
const secondaryButton =
  'rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

function ageOrNull(value: number | null): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null
}

function syncForms() {
  const detail = current.value
  identity.value = {
    phone: detail.guest.phone ?? '',
    email: detail.guest.email ?? '',
    nationality: detail.identity.nationality ?? '',
    id_type: detail.identity.id_type ?? '',
    id_number: detail.identity.id_number ?? '',
  }
  rows.value = detail.occupants.map((occupant) => ({
    full_name: occupant.full_name,
    age: occupant.age,
    gender: occupant.gender ?? '',
    nationality: occupant.nationality ?? '',
    id_type: occupant.id_type ?? '',
    id_number: occupant.id_number ?? '',
  }))
  chargesAllowed.value = detail.room_charges_allowed
  depositAmount.value = Math.max(detail.required_deposit - detail.security_deposit.held, 0)
}

watch(
  () => props.detail,
  (value) => {
    current.value = value
    syncForms()
  },
)
syncForms()

async function reload() {
  const res = await api.get<{ data: ReservationDetail }>(base())
  current.value = res.data.data
  syncForms()
  emit('changed')
}

/** Runs a save, then reloads the reservation so every step shows the saved state. */
async function save(action: () => Promise<unknown>, done: string) {
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await action()
    await reload()
    notice.value = done
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

// Free rooms of the booked type for the whole stay, offered on the Room step while no room is assigned.
interface FreeRoom {
  id: number
  number: string
  housekeeping: string | null
}
const freeRooms = ref<FreeRoom[]>([])
const freeRoomsLoading = ref(false)
const pickedRoomId = ref<number | null>(null)

async function loadFreeRooms() {
  freeRoomsLoading.value = true
  try {
    const res = await api.get<{ data: FreeRoom[] }>(`${base()}/room-transfer-options`)
    freeRooms.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    freeRoomsLoading.value = false
  }
}

watch(
  [currentKey, hasRoom],
  ([key, room]) => {
    if (key === 'room' && !room) void loadFreeRooms()
  },
  { immediate: true },
)

async function assignPickedRoom() {
  const roomId = pickedRoomId.value
  if (roomId === null) return
  const room = freeRooms.value.find((option) => option.id === roomId)
  await save(
    () =>
      api.post(`/properties/${props.propertyId}/reservations/room-assignments`, {
        assignments: [{ reservation_id: current.value.id, room_id: roomId }],
      }),
    `Room ${room?.number ?? ''} assigned`,
  )
  pickedRoomId.value = null
}

function next() {
  error.value = ''
  notice.value = ''
  if (stepIndex.value < steps.length - 1) stepIndex.value++
}

function back() {
  error.value = ''
  notice.value = ''
  if (stepIndex.value > 0) stepIndex.value--
}

function goTo(index: number) {
  error.value = ''
  notice.value = ''
  stepIndex.value = index
}

// Guest and IDs
const listedPeople = computed(() => 1 + rows.value.length)
const unlistedAdults = computed(() => Math.max(current.value.stay.adults - listedPeople.value, 0))
const missingIdNames = computed(() => {
  const names: string[] = []
  if (!current.value.id_on_file) names.push(current.value.guest.name)
  for (const row of rows.value) {
    if (row.full_name.trim() !== '' && row.id_number.trim() === '') names.push(row.full_name.trim())
  }
  return names
})
const idWarning = computed(() => {
  const parts = [...missingIdNames.value]
  if (unlistedAdults.value > 0) {
    parts.push(`${unlistedAdults.value} more adult${unlistedAdults.value === 1 ? '' : 's'}`)
  }
  return parts.join(', ')
})
const idsDone = computed(() => idWarning.value === '')

function saveIdentity() {
  return save(
    () =>
      api.patch(`${base()}/identity`, {
        phone: identity.value.phone || null,
        email: identity.value.email || null,
        nationality: identity.value.nationality || null,
        id_type: identity.value.id_type || null,
        id_number: identity.value.id_number || null,
      }),
    'Guest details saved.',
  )
}

function addOccupant() {
  if (rows.value.length >= MAX_OCCUPANTS) return
  rows.value.push({ full_name: '', age: null, gender: '', nationality: '', id_type: '', id_number: '' })
}

function removeOccupant(index: number) {
  rows.value.splice(index, 1)
}

function saveOccupants() {
  if (rows.value.some((row) => row.full_name.trim() === '')) {
    error.value = 'Enter a name for every guest you added, or remove the empty row.'
    return
  }
  return save(
    () =>
      api.put(`${base()}/occupants`, {
        occupants: rows.value.map((row) => ({
          full_name: row.full_name.trim(),
          age: ageOrNull(row.age),
          gender: row.gender || null,
          nationality: row.nationality || null,
          id_type: row.id_type || null,
          id_number: row.id_number || null,
        })),
      }),
    'Guests saved.',
  )
}

// Room
const housekeepingLabel = computed(() => current.value.room.housekeeping ?? 'Status unknown')
const housekeepingClean = computed(() => current.value.room.housekeeping === 'Clean')
// Keep in step with App\Support\RoomReadiness: a guest cannot move into a dirty or out-of-order room.
const roomNotReady = computed(() => ['Dirty', 'Out of Order'].includes(current.value.room.housekeeping ?? ''))

// Deposit and advance
const requiredDeposit = computed(() => current.value.required_deposit)
const heldDeposit = computed(() => current.value.security_deposit.held)
const depositMet = computed(() => heldDeposit.value >= requiredDeposit.value)

// A retry of the same deposit reuses its key, so a double click or a lost reply cannot take the money twice.
// Changing the amount, mode or reference starts a new deposit with a new key.
let depositAttempt: { key: string; signature: string } | null = null

function collectDeposit() {
  const signature = [depositMode.value, depositAmount.value, depositReference.value.trim()].join('|')
  if (depositAttempt === null || depositAttempt.signature !== signature) {
    depositAttempt = { key: requestKey(), signature }
  }
  const key = depositAttempt.key

  return save(
    () =>
      api
        .post(
          `${base()}/security-deposit`,
          {
            mode: depositMode.value,
            amount: depositAmount.value,
            reference: depositReference.value.trim() || null,
          },
          { headers: { 'Idempotency-Key': key } },
        )
        .then((res) => {
          // Taken: the next deposit, even with the same figures, is a new one.
          depositAttempt = null
          depositReference.value = ''
          return res
        }),
    'Security deposit recorded.',
  )
}

// Charges to the room
function setCharges(allowed: boolean) {
  chargesAllowed.value = allowed
  return save(
    () => api.patch(`${base()}/charges-allowed`, { allowed }),
    allowed ? 'Charges to the room are allowed.' : 'Charges to the room are blocked.',
  )
}

// Summary
interface SummaryItem {
  key: StepKey
  label: string
  done: boolean
  note: string
  blocking: boolean
}

const summary = computed<SummaryItem[]>(() => [
  {
    key: 'guest',
    label: 'Guest and IDs',
    done: idsDone.value,
    note: idsDone.value ? 'IDs recorded' : `ID still needed for ${idWarning.value}`,
    blocking: false,
  },
  { key: 'pays', label: 'Who pays', done: true, note: 'Guest pays', blocking: false },
  {
    key: 'room',
    label: 'Room',
    done: hasRoom.value,
    note: hasRoom.value ? `Room ${current.value.room.number}` : 'No room assigned',
    blocking: true,
  },
  {
    key: 'deposit',
    label: 'Deposit and advance',
    done: depositMet.value,
    note: depositMet.value ? `Held ${money(heldDeposit.value)}` : 'Security deposit not collected',
    blocking: false,
  },
  {
    key: 'card',
    label: 'Registration card',
    done: cardViewed.value,
    note: cardViewed.value ? 'Card opened' : 'Card not opened yet',
    blocking: false,
  },
  {
    key: 'charges',
    label: 'Charges to the room',
    done: true,
    note: chargesAllowed.value ? 'Charges allowed' : 'Charges blocked',
    blocking: false,
  },
])

const itemsLeftForLater = computed(() => summary.value.filter((item) => !item.done && !item.blocking).length)

const checkInLabel = computed(() => {
  if (!hasRoom.value) return 'Assign a room to check in'
  if (roomNotReady.value) return `Room ${current.value.room.number} is not clean yet`
  const room = `Room ${current.value.room.number}`
  return itemsLeftForLater.value > 0 ? `Check in to ${room}, finish later` : `Check in to ${room}`
})

async function checkIn() {
  busy.value = true
  error.value = ''
  try {
    await api.post(`${base()}/check-in`)
    emit('checked-in')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

function openCard() {
  cardViewed.value = true
  cardOpen.value = true
}

function onTransferred() {
  transferOpen.value = false
  void reload()
}
</script>

<template>
  <div class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" @click="emit('close')" />

  <aside
    ref="panelEl"
    tabindex="-1"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-2xl flex-col bg-white shadow-xl outline-none"
    role="dialog"
    aria-modal="true"
    aria-labelledby="check-in-title"
    @keydown.esc="!cardOpen && !transferOpen && emit('close')"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div class="min-w-0">
        <h2 id="check-in-title" class="text-lg font-semibold text-ink">Check in {{ current.guest.name }}</h2>
        <p class="text-sm text-muted">
          {{ current.room.type }}{{ current.room.number ? ` · Room ${current.room.number}` : ' · no room yet' }} ·
          {{ shortDate(current.stay.arrival) }} → {{ shortDate(current.stay.departure) }} ·
          {{ current.stay.adults }} adult{{ current.stay.adults === 1 ? '' : 's' }}
        </p>
      </div>
      <button
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="emit('close')"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <ol class="flex flex-wrap items-center gap-2 border-b border-brand-line px-6 py-3 text-sm">
      <li v-for="(item, index) in steps" :key="item.key">
        <button
          type="button"
          class="flex items-center gap-2 rounded-full px-3 py-1 ring-1"
          :class="
            index === stepIndex
              ? 'bg-brand text-white ring-brand'
              : index < stepIndex
                ? 'bg-brand-soft text-brand ring-brand-line'
                : 'text-muted ring-brand-line'
          "
          :aria-current="index === stepIndex ? 'step' : undefined"
          @click="goTo(index)"
        >
          <span class="text-xs font-semibold">{{ index + 1 }}</span>
          {{ item.label }}
        </button>
      </li>
    </ol>

    <div class="flex-1 space-y-4 overflow-y-auto p-6">
      <Alert :message="error" />
      <p v-if="notice" class="rounded-xs bg-brand-soft p-3 text-sm text-brand">{{ notice }}</p>

      <!-- 1. Guest and IDs -->
      <template v-if="currentKey === 'guest'">
        <h3 class="text-base font-semibold text-ink">Guest and IDs</h3>
        <p class="text-sm text-muted">Record the guest's details and ID, then everyone else staying in the room.</p>

        <section class="space-y-3 rounded-sm bg-white p-4 ring-1 ring-brand-line">
          <div class="flex items-center justify-between gap-3">
            <p class="font-semibold text-ink">{{ current.guest.name }}</p>
            <span
              class="rounded-full px-2 py-0.5 text-xs font-semibold"
              :class="current.id_on_file ? 'bg-brand-soft text-brand' : 'bg-red-50 text-red-700'"
            >
              {{ current.id_on_file ? 'ID on file' : 'ID missing' }}
            </span>
          </div>
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="block text-sm">
              <span class="text-muted">Phone</span>
              <input v-model="identity.phone" type="text" :class="inputClass" />
            </label>
            <label class="block text-sm">
              <span class="text-muted">Email</span>
              <input v-model="identity.email" type="email" :class="inputClass" />
            </label>
            <label class="block text-sm">
              <span class="text-muted">Nationality</span>
              <input v-model="identity.nationality" type="text" :class="inputClass" />
            </label>
            <label class="block text-sm">
              <span class="text-muted">ID type</span>
              <select v-model="identity.id_type" :class="inputClass">
                <option value="">Choose</option>
                <option v-for="type in ID_TYPES" :key="type" :value="type">{{ type }}</option>
              </select>
            </label>
            <label class="block text-sm sm:col-span-2">
              <span class="text-muted">ID number</span>
              <input v-model="identity.id_number" type="text" :class="inputClass" />
            </label>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="primaryButton" :disabled="busy" @click="saveIdentity">Save guest details</button>
            <button type="button" disabled :class="secondaryButton">Add photo of ID (not built yet)</button>
          </div>
        </section>

        <section class="space-y-3">
          <div class="flex items-center justify-between gap-3">
            <h4 class="text-sm font-semibold text-ink">Everyone staying ({{ listedPeople }})</h4>
            <button
              type="button"
              :class="secondaryButton"
              :disabled="rows.length >= MAX_OCCUPANTS"
              @click="addOccupant"
            >
              Add a guest
            </button>
          </div>

          <div
            v-for="(row, index) in rows"
            :key="index"
            class="space-y-3 rounded-sm bg-white p-4 ring-1 ring-brand-line"
          >
            <div class="flex items-center justify-between gap-3">
              <p class="text-sm font-semibold text-ink">Guest {{ index + 2 }}</p>
              <button type="button" class="text-sm text-red-700 hover:underline" @click="removeOccupant(index)">
                Remove
              </button>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="block text-sm sm:col-span-2">
                <span class="text-muted">Full name</span>
                <input v-model="row.full_name" type="text" :class="inputClass" />
              </label>
              <label class="block text-sm">
                <span class="text-muted">Age</span>
                <input v-model.number="row.age" type="number" min="0" max="120" :class="inputClass" />
              </label>
              <label class="block text-sm">
                <span class="text-muted">Gender</span>
                <select v-model="row.gender" :class="inputClass">
                  <option value="">Choose</option>
                  <option v-for="gender in GENDERS" :key="gender" :value="gender">{{ gender }}</option>
                </select>
              </label>
              <label class="block text-sm">
                <span class="text-muted">Nationality</span>
                <input v-model="row.nationality" type="text" :class="inputClass" />
              </label>
              <label class="block text-sm">
                <span class="text-muted">ID type</span>
                <select v-model="row.id_type" :class="inputClass">
                  <option value="">Choose</option>
                  <option v-for="type in ID_TYPES" :key="type" :value="type">{{ type }}</option>
                </select>
              </label>
              <label class="block text-sm sm:col-span-2">
                <span class="text-muted">ID number</span>
                <input v-model="row.id_number" type="text" :class="inputClass" />
              </label>
            </div>
          </div>

          <button type="button" :class="primaryButton" :disabled="busy" @click="saveOccupants">Save guests</button>
        </section>

        <p v-if="!idsDone" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
          ID still needed for: {{ idWarning }}.
        </p>
      </template>

      <!-- 2. Who pays -->
      <template v-else-if="currentKey === 'pays'">
        <h3 class="text-base font-semibold text-ink">Who pays</h3>
        <div class="space-y-2 text-sm">
          <label class="flex items-center gap-3 rounded-sm bg-white p-3 ring-1 ring-brand-line">
            <input type="radio" name="payer" value="guest" checked class="accent-brand" />
            <span class="text-ink">Guest pays</span>
          </label>
          <label class="flex items-center gap-3 rounded-sm bg-white p-3 text-muted ring-1 ring-brand-line">
            <input type="radio" name="payer" value="company" disabled />
            <span>Company pays (not built yet)</span>
          </label>
          <label class="flex items-center gap-3 rounded-sm bg-white p-3 text-muted ring-1 ring-brand-line">
            <input type="radio" name="payer" value="ota" disabled />
            <span>Travel agent or OTA pays (not built yet)</span>
          </label>
        </div>
        <dl class="grid grid-cols-1 gap-4 rounded-sm bg-white p-4 text-sm ring-1 ring-brand-line sm:grid-cols-3">
          <div>
            <dt class="text-xs text-muted">Stay total</dt>
            <dd class="font-semibold text-ink">{{ money(current.folio?.total ?? 0) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Paid so far</dt>
            <dd class="font-semibold text-ink">{{ money(current.folio?.paid ?? 0) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Left to pay</dt>
            <dd class="font-semibold text-red-700">{{ money(Math.max(balance, 0)) }}</dd>
          </div>
        </dl>
      </template>

      <!-- 3. Room -->
      <template v-else-if="currentKey === 'room'">
        <h3 class="text-base font-semibold text-ink">Room</h3>
        <div v-if="hasRoom" class="flex flex-wrap items-center justify-between gap-3 rounded-sm bg-white p-4 ring-1 ring-brand-line">
          <div>
            <p class="text-sm text-muted">Assigned room</p>
            <p class="mt-1 text-base font-semibold text-ink">Room {{ current.room.number }}</p>
            <p class="text-sm text-muted">{{ current.room.type }}</p>
          </div>
          <span
            class="rounded-full px-2 py-0.5 text-xs font-semibold"
            :class="housekeepingClean ? 'bg-brand-soft text-brand' : 'bg-amber-50 text-amber-800'"
          >
            {{ housekeepingLabel }}
          </span>
        </div>
        <div v-else class="space-y-3">
          <p class="rounded-sm bg-red-50 p-4 text-sm text-red-700 ring-1 ring-red-200">
            No room is assigned yet. Check-in needs a room. Choose a free room of the booked type below.
          </p>
          <p v-if="freeRoomsLoading" class="text-sm text-muted">Loading free rooms…</p>
          <p v-else-if="!freeRooms.length" class="text-sm text-muted">
            No free room of this type for the whole stay.
            <RouterLink to="/front-desk/tape-chart" class="font-semibold text-brand underline">Open the tape chart</RouterLink>
          </p>
          <template v-else>
            <ul class="divide-y divide-brand-line rounded-sm bg-white ring-1 ring-brand-line">
              <li v-for="room in freeRooms" :key="room.id">
                <label class="flex cursor-pointer items-center justify-between gap-4 px-4 py-3 text-sm">
                  <span class="flex items-center gap-3">
                    <input v-model="pickedRoomId" type="radio" name="checkin-room" :value="room.id" class="h-4 w-4 text-brand focus:ring-brand/30" />
                    <span class="font-semibold text-ink">Room {{ room.number }}</span>
                  </span>
                  <span class="text-xs text-muted">{{ room.housekeeping ?? 'No status' }}</span>
                </label>
              </li>
            </ul>
            <div>
              <button type="button" :class="primaryButton" :disabled="busy || pickedRoomId === null" @click="assignPickedRoom">
                Assign room
              </button>
            </div>
          </template>
        </div>
        <p v-if="hasRoom && roomNotReady" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200">
          Room {{ current.room.number }} is {{ current.room.housekeeping }}. Mark it clean on Room Status, or change the room, before check-in.
        </p>
        <div class="flex flex-wrap gap-2">
          <button type="button" :class="secondaryButton" :disabled="!hasRoom" @click="transferOpen = true">
            Change room or upgrade
          </button>
        </div>
        <p class="text-sm text-muted">Changes are limited to a room of the same type. Upgrades need a rate change, which is not built yet.</p>
      </template>

      <!-- 4. Deposit and advance -->
      <template v-else-if="currentKey === 'deposit'">
        <h3 class="text-base font-semibold text-ink">Deposit and advance</h3>
        <dl class="grid grid-cols-2 gap-4 rounded-sm bg-white p-4 text-sm ring-1 ring-brand-line sm:grid-cols-4">
          <div>
            <dt class="text-xs text-muted">Required</dt>
            <dd class="font-semibold text-ink">{{ money(requiredDeposit) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Held</dt>
            <dd class="font-semibold text-ink">{{ money(heldDeposit) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Withheld</dt>
            <dd class="text-muted">Not built yet</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Refunded</dt>
            <dd class="text-muted">Not built yet</dd>
          </div>
        </dl>

        <section v-if="!depositMet" class="space-y-3 rounded-sm bg-white p-4 ring-1 ring-brand-line">
          <div class="grid gap-3 sm:grid-cols-3">
            <label class="block text-sm">
              <span class="text-muted">Amount</span>
              <input v-model.number="depositAmount" type="number" min="0" step="0.01" :class="inputClass" />
            </label>
            <label class="block text-sm">
              <span class="text-muted">Paid by</span>
              <select v-model="depositMode" :class="inputClass">
                <option v-for="mode in PAYMENT_MODES" :key="mode" :value="mode">{{ mode }}</option>
              </select>
            </label>
            <label class="block text-sm">
              <span class="text-muted">Reference<span v-if="depositNeedsReference" class="text-red-700"> (required for {{ depositMode }})</span></span>
              <input v-model="depositReference" type="text" :class="inputClass" />
            </label>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="primaryButton" :disabled="busy || depositAmount <= 0 || (depositNeedsReference && depositReference.trim() === '')" @click="collectDeposit">
              Collect deposit
            </button>
            <button type="button" disabled :class="secondaryButton">Waive (not built yet)</button>
          </div>
        </section>
        <p v-else class="rounded-xs bg-brand-soft p-3 text-sm text-brand">The security deposit is held.</p>

        <p class="text-sm text-muted">
          The cashier till is not built yet, so the deposit is recorded in the deposit ledger without a till. It is kept
          apart from the bill and does not count as payment. Advance paid so far: {{ money(current.folio?.paid ?? 0) }}.
        </p>
        <p v-if="!depositMet" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
          Take the security deposit to continue, or use Skip to move on.
        </p>
      </template>

      <!-- 5. Registration card -->
      <template v-else-if="currentKey === 'card'">
        <h3 class="text-base font-semibold text-ink">Registration card</h3>
        <p class="text-sm text-ink">Open the card to show or print it. The guest checks the details and signs.</p>
        <button type="button" :class="primaryButton" @click="openCard">
          Open the card to show or print
        </button>
        <div class="space-y-3 rounded-sm bg-white p-4 ring-1 ring-brand-line">
          <p class="text-sm text-muted">Guest signs here</p>
          <div class="flex h-24 items-center justify-center rounded-xs bg-gray-50 text-sm text-muted ring-1 ring-brand-line">
            Signature capture is not built yet
          </div>
          <label class="flex items-center gap-3 text-sm text-muted">
            <input type="checkbox" disabled />
            The guest signed the printed card (not built yet)
          </label>
        </div>
      </template>

      <!-- 6. Charges to the room -->
      <template v-else-if="currentKey === 'charges'">
        <h3 class="text-base font-semibold text-ink">Charges to the room</h3>
        <div class="space-y-2 text-sm">
          <label class="flex items-center gap-3 rounded-sm bg-white p-3 ring-1 ring-brand-line">
            <input
              type="radio"
              name="charges"
              :checked="chargesAllowed"
              :disabled="busy"
              class="accent-brand"
              @change="setCharges(true)"
            />
            <span class="text-ink">Allow charges to the room</span>
          </label>
          <label class="flex items-center gap-3 rounded-sm bg-white p-3 ring-1 ring-brand-line">
            <input
              type="radio"
              name="charges"
              :checked="!chargesAllowed"
              :disabled="busy"
              class="accent-brand"
              @change="setCharges(false)"
            />
            <span class="text-ink">Block charges to the room</span>
          </label>
        </div>
        <p class="text-sm text-muted">
          Room nights are posted to the folio by night audit ({{ current.stay.nights }}
          {{ current.stay.nights === 1 ? 'night' : 'nights' }}). Extra charges are posted from the billing screen.
        </p>
      </template>

      <!-- 7. Check-in summary -->
      <template v-else>
        <h3 class="text-base font-semibold text-ink">Check-in summary</h3>
        <ol class="divide-y divide-brand-line rounded-sm bg-white ring-1 ring-brand-line">
          <li v-for="item in summary" :key="item.key" class="flex items-center justify-between gap-3 px-4 py-3 text-sm">
            <div class="min-w-0">
              <p class="font-semibold text-ink">
                <span :class="item.done ? 'text-brand' : 'text-amber-700'">{{ item.done ? '✓' : '•' }}</span>
                {{ item.label }}
              </p>
              <p class="text-muted">{{ item.note }}</p>
            </div>
            <button type="button" class="shrink-0 text-sm font-semibold text-brand hover:underline" @click="goTo(steps.findIndex((s) => s.key === item.key))">
              Go to step
            </button>
          </li>
        </ol>
        <p class="text-sm text-ink">
          {{ itemsLeftForLater }} item{{ itemsLeftForLater === 1 ? '' : 's' }} left for after check-in.
        </p>
        <p v-if="!hasRoom" class="rounded-xs bg-red-50 p-3 text-sm text-red-700">
          Check-in needs a room. Go back to the Room step to assign one.
        </p>
      </template>
    </div>

    <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button v-if="stepIndex > 0" type="button" :class="secondaryButton" @click="back">Back</button>
      <button v-else type="button" :class="secondaryButton" @click="emit('close')">Close</button>

      <div v-if="!isLast" class="flex items-center gap-2">
        <button type="button" :class="secondaryButton" @click="goTo(steps.length - 1)">Skip to check-in</button>
        <button type="button" :class="secondaryButton" @click="next">Skip</button>
        <button
          type="button"
          :class="primaryButton"
          :disabled="currentKey === 'deposit' && !depositMet"
          @click="next"
        >
          Continue
        </button>
      </div>
      <button v-else type="button" :disabled="busy || !hasRoom || roomNotReady" :class="primaryButton" @click="checkIn">
        {{ busy ? 'Checking in…' : checkInLabel }}
      </button>
    </footer>

    <RegistrationCardDialog v-if="cardOpen" :detail="current" :currency="currency" @close="cardOpen = false" />
    <RoomTransferDialog
      v-if="transferOpen"
      :property-id="propertyId"
      :reservation-id="current.id"
      :current-room="current.room.number"
      @close="transferOpen = false"
      @transferred="onTransferred"
    />
  </aside>
</template>
