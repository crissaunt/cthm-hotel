<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, RouterLink, useRoute } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import { clockTime, formatMoney, GENDERS, ID_TYPES, shortDate, type ReservationDetail, type SignatureDraft } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import CardSignature from '@/components/CardSignature.vue'
import RoomTransferDialog from '@/components/RoomTransferDialog.vue'

/** The server keeps at most 19 other guests per stay. Keep in step with CheckInDetailsController. */
const MAX_OCCUPANTS = 19
/** The printed card always has room to write in at least this many other guests. */
const CARD_OCCUPANT_LINES = 3

interface OccupantRow {
  full_name: string
  age: number | null
  gender: string
  nationality: string
  id_type: string
  id_number: string
}

const route = useRoute()
const reservationId = computed(() => Number(route.params.id))

const detail = ref<ReservationDetail | null>(null)
const currency = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.currency ?? 'PHP')
const loadError = ref('')
const error = ref('')
const notice = ref('')
const saving = ref(false)
const moveOpen = ref(false)

const identity = ref({ phone: '', email: '', nationality: '', id_type: '', id_number: '' })
const rows = ref<OccupantRow[]>([])

const base = () => `/properties/${workingProperty.id}/reservations/${reservationId.value}`
const money = (amount: number) => formatMoney(amount, currency.value)

const propertyName = computed(
  () => detail.value?.document.property.name || workingProperty.list.find((item) => item.id === workingProperty.id)?.property_name || 'Hotel',
)
const propertyInitials = computed(() =>
  propertyName.value
    .split(/\s+/)
    .map((word) => word.charAt(0))
    .slice(0, 2)
    .join('')
    .toUpperCase(),
)

const guestCount = computed(() => {
  if (!detail.value) return ''
  const { adults, children } = detail.value.stay
  return `${adults} adult${adults === 1 ? '' : 's'}${children ? `, ${children} child${children === 1 ? '' : 'ren'}` : ''}`
})

const idLabel = computed(() => {
  const value = detail.value?.identity
  if (!value?.id_number) return ''
  return value.id_type ? `${value.id_type} ${value.id_number}` : value.id_number
})

/** Everyone in the room apart from the main guest. */
const expectedOccupants = computed(() => (detail.value ? Math.max(detail.value.stay.adults + detail.value.stay.children - 1, 0) : 0))
const savedOccupants = computed(() => detail.value?.occupants ?? [])
const cardBlankLines = computed(() => Math.max(Math.max(CARD_OCCUPANT_LINES, expectedOccupants.value) - savedOccupants.value.length, 0))

/** A stay that can still change: the room can be moved and the card signed. */
const canMoveRoom = computed(() => ['Confirmed', 'Checked In'].includes(detail.value?.status ?? ''))

const checklist = computed(() => {
  const value = detail.value
  if (!value) return []
  return [
    { label: 'Guest ID on file', done: value.id_on_file, note: value.id_on_file ? '' : 'Add it under Guest details' },
    { label: 'Room assigned', done: Boolean(value.room.number), note: value.room.number ? '' : 'Assign a room before check-in' },
    {
      label: `Other guests registered (${savedOccupants.value.length} of ${expectedOccupants.value})`,
      done: savedOccupants.value.length >= expectedOccupants.value,
      note: savedOccupants.value.length >= expectedOccupants.value ? '' : 'Add them in the guest register below',
    },
    {
      label: 'Guest signature',
      done: value.card_signature !== null,
      note: value.card_signature !== null ? '' : canMoveRoom.value ? 'Sign on this page, or print the card and have the guest sign it' : 'No signature was recorded for this stay',
    },
  ]
})

const statusClass = computed(() => {
  switch (detail.value?.status) {
    case 'Checked In':
      return 'bg-emerald-50 text-emerald-800 ring-emerald-200'
    case 'Confirmed':
      return 'bg-sky-50 text-sky-800 ring-sky-200'
    case 'Checked Out':
      return 'bg-gray-100 text-ink/80 ring-brand-line'
    default:
      return 'bg-amber-50 text-amber-800 ring-amber-200'
  }
})

const savedForms = ref('')
const signature = ref<SignatureDraft | null>(null)
const formsChanged = computed(() => savedForms.value !== '' && JSON.stringify([identity.value, rows.value]) !== savedForms.value)

const changed = computed(() => formsChanged.value || signature.value !== null)

function syncForms(value: ReservationDetail) {
  signature.value = null
  identity.value = {
    phone: value.guest.phone ?? '',
    email: value.guest.email ?? '',
    nationality: value.identity.nationality ?? '',
    id_type: value.identity.id_type ?? '',
    id_number: value.identity.id_number ?? '',
  }
  rows.value = value.occupants.map((occupant) => ({
    full_name: occupant.full_name,
    age: occupant.age,
    gender: occupant.gender ?? '',
    nationality: occupant.nationality ?? '',
    id_type: occupant.id_type ?? '',
    id_number: occupant.id_number ?? '',
  }))
  savedForms.value = JSON.stringify([identity.value, rows.value])
}

let requestId = 0

async function load(keepTyped = false) {
  if (workingProperty.id === null || !Number.isFinite(reservationId.value)) return
  const id = ++requestId
  loadError.value = ''
  try {
    const res = await api.get<{ data: ReservationDetail }>(base())
    if (id !== requestId) return
    detail.value = res.data.data
    if (!keepTyped) syncForms(res.data.data)
  } catch (e) {
    if (id !== requestId) return
    loadError.value = errorMessage(e)
  }
}

watch(
  [() => workingProperty.id, reservationId],
  () => {
    detail.value = null
    signature.value = null
    error.value = ''
    notice.value = ''
    void load()
  },
  { immediate: true },
)

function addOccupant() {
  if (rows.value.length >= MAX_OCCUPANTS) return
  rows.value.push({ full_name: '', age: null, gender: '', nationality: '', id_type: '', id_number: '' })
}

function removeOccupant(index: number) {
  rows.value.splice(index, 1)
}

// "Saved" would be wrong once something else is typed.
watch(changed, (value) => {
  if (value) notice.value = ''
})

const validAge = (age: unknown) => age === null || age === '' || (Number.isInteger(age) && Number(age) >= 0 && Number(age) <= 120)

let saveRunning: Promise<void> = Promise.resolve()

function saveGuests() {
  if (!changed.value || saving.value) return
  saveRunning = sendGuests()
}

// Leaving waits for a save that is on its way. If something is still not saved after that, ask first.
async function mayLeave(): Promise<boolean> {
  if (saving.value) await saveRunning
  return !changed.value || window.confirm('This card has changes that are not saved. Leave without saving them?')
}
onBeforeRouteLeave(mayLeave)
onBeforeRouteUpdate(async (to, from) => (to.params.id === from.params.id ? true : mayLeave()))

// One save for the page: the main guest's details, the guest register and the signature. The forms count as saved only
// when all of them are in, so a refused save leaves everything as typed.
async function sendGuests() {
  error.value = ''
  notice.value = ''
  if (rows.value.some((row) => row.full_name.trim() === '')) {
    error.value = 'Enter a name for every guest you added, or remove the empty row.'
    return
  }
  if (rows.value.some((row) => !validAge(row.age))) {
    error.value = 'Enter each age as a whole number from 0 to 120, or leave it empty.'
    return
  }
  saving.value = true
  // The booking and the typing as they are now: both can change before the last answer arrives.
  const url = base()
  const sent = JSON.stringify([identity.value, rows.value])
  const signed = signature.value
  const contact = { ...identity.value }
  try {
    await api.put(`${url}/occupants`, {
      occupants: rows.value.map((row) => ({
        full_name: row.full_name.trim(),
        age: typeof row.age === 'number' && Number.isFinite(row.age) ? row.age : null,
        gender: row.gender || null,
        nationality: row.nationality || null,
        id_type: row.id_type || null,
        id_number: row.id_number || null,
      })),
    })
    await api.patch(`${url}/identity`, {
      phone: contact.phone || null,
      email: contact.email || null,
      nationality: contact.nationality || null,
      id_type: contact.id_type || null,
      id_number: contact.id_number || null,
    })
    if (signed !== null) await api.put(`${url}/card-signature`, { signature: signed })
    savedForms.value = sent
    if (JSON.stringify(signature.value) === JSON.stringify(signed)) signature.value = null
    // Anything typed while it was saving stays.
    await load(changed.value)
    notice.value = 'Saved.'
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function onRoomMoved(room: string) {
  moveOpen.value = false
  // A room move does not touch the guests, so anything typed but not saved stays.
  await load(changed.value)
  notice.value = `Moved to room ${room}.`
}

function printCard() {
  window.print()
}

const inputClass = 'h-9 w-full rounded-lg bg-white px-3 text-sm text-ink ring-1 ring-gray-300 focus:ring-brand'
const labelClass = 'block text-xs font-semibold text-ink/70'
</script>

<template>
  <div class="print:hidden">
    <Alert class="rounded-lg!" :message="error" />
    <p v-if="notice" role="status" class="mb-4 rounded-lg bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800 ring-1 ring-emerald-200">
      {{ notice }}
    </p>
    <div v-if="loadError && detail" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The card was not refreshed, so it may show old details.</span> {{ loadError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-2 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load(changed)">Try again</button>
    </div>

    <header class="flex flex-wrap items-center justify-between gap-4">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <RouterLink to="/front-desk/in-house" class="inline-flex items-center gap-2 text-sm text-muted hover:text-brand">
          <Icon name="arrow-left" />
          Guests in Hotel
        </RouterLink>
        <h1 class="text-2xl font-semibold tracking-tight text-ink">Registration card</h1>
        <template v-if="detail">
          <span class="text-sm tabular-nums text-muted">{{ detail.ref }}</span>
          <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1" :class="statusClass">{{ detail.status }}</span>
        </template>
      </div>

      <div v-if="detail" class="flex items-center gap-2">
        <button
          v-if="canMoveRoom"
          type="button"
          class="inline-flex h-9 items-center gap-2 rounded-lg bg-white px-4 text-sm font-semibold text-ink ring-1 ring-gray-300 hover:text-brand hover:ring-brand"
          @click="moveOpen = true"
        >
          <Icon name="bed" />
          Change room
        </button>
        <button
          type="button"
          class="inline-flex h-9 items-center gap-2 rounded-lg bg-white px-4 text-sm font-semibold text-brand ring-1 ring-brand hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
          :disabled="!changed || saving"
          @click="saveGuests"
        >
          {{ saving ? 'Saving…' : 'Save' }}
        </button>
        <button
          type="button"
          class="inline-flex h-9 items-center gap-2 rounded-lg bg-brand px-4 text-sm font-semibold text-white hover:bg-brand-dark"
          @click="printCard"
        >
          <Icon name="print" />
          Print card
        </button>
      </div>
    </header>
    <p v-if="changed" class="mt-3 text-sm text-amber-800">Changes are not saved yet. The printed card shows saved details only.</p>
  </div>

  <div v-if="loadError && !detail" class="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
    <p><span class="font-semibold">The registration card did not load.</span> {{ loadError }}</p>
    <button type="button" class="rounded-lg bg-white px-3 py-2 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load()">Try again</button>
  </div>
  <div v-else-if="!detail" class="mt-6 flex justify-center rounded-xl bg-white py-24 ring-1 ring-brand-line" aria-busy="true">
    <Spinner />
    <span class="sr-only" role="status">Loading the registration card</span>
  </div>

  <div v-else class="mt-6 grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
    <div class="space-y-6">
      <!-- The card itself: this is what prints. -->
      <article class="grc-print rounded-xl bg-white p-5 sm:p-8 ring-1 ring-brand-line print:p-0 print:ring-0">
        <div class="flex flex-wrap items-start justify-between gap-6 border-b border-gray-300 pb-5">
          <div class="flex items-center gap-4">
            <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-brand text-base font-semibold text-white" aria-hidden="true">
              {{ propertyInitials }}
            </span>
            <div>
              <p class="text-base font-semibold text-ink">{{ propertyName }}</p>
              <p v-if="detail.document.property.address" class="text-xs text-muted">{{ detail.document.property.address }}</p>
            </div>
          </div>
          <div class="text-right">
            <p class="text-sm font-semibold text-ink">Guest registration card</p>
            <p class="text-xs tabular-nums text-muted">{{ detail.ref }}</p>
          </div>
        </div>

        <div class="mt-6 grid gap-x-10 gap-y-6 md:grid-cols-2">
          <section aria-labelledby="grc-guest">
            <h2 id="grc-guest" class="text-xs font-semibold text-brand">Guest</h2>
            <dl class="mt-2 text-sm">
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Name</dt>
                <dd class="text-right font-semibold text-ink">{{ detail.guest.name }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Phone</dt>
                <dd class="text-right text-ink">{{ detail.guest.phone || '—' }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Email</dt>
                <dd class="truncate text-right text-ink">{{ detail.guest.email || '—' }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Nationality</dt>
                <dd class="text-right text-ink">{{ detail.identity.nationality || '—' }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">ID</dt>
                <dd class="text-right" :class="idLabel ? 'text-ink' : 'text-rose-700 print:text-ink'">{{ idLabel || 'Not on file' }}</dd>
              </div>
              <div v-if="detail.guest.vip_level" class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">VIP</dt>
                <dd class="text-right text-ink">{{ detail.guest.vip_level }}</dd>
              </div>
            </dl>
          </section>

          <section aria-labelledby="grc-stay">
            <h2 id="grc-stay" class="text-xs font-semibold text-brand">Stay</h2>
            <dl class="mt-2 text-sm">
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Room</dt>
                <dd class="text-right font-semibold text-ink">
                  {{ detail.room.number ? `${detail.room.number}, ${detail.room.type}` : `${detail.room.type}, not assigned` }}
                </dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Check-in</dt>
                <dd class="text-right tabular-nums text-ink">
                  {{ shortDate(detail.stay.arrival) }}{{ detail.stay.planned_check_in ? `, ${clockTime(detail.stay.planned_check_in)}` : '' }}
                </dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Check-out</dt>
                <dd class="text-right tabular-nums text-ink">
                  {{ shortDate(detail.stay.departure) }}{{ detail.stay.planned_check_out ? `, ${clockTime(detail.stay.planned_check_out)}` : '' }}
                </dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Nights</dt>
                <dd class="text-right tabular-nums text-ink">{{ detail.stay.nights }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Guests</dt>
                <dd class="text-right text-ink">{{ guestCount }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Stay total</dt>
                <dd class="text-right font-semibold tabular-nums text-ink">{{ money(detail.document.total) }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Advance paid</dt>
                <dd class="text-right tabular-nums text-ink">{{ money(detail.payment.advance) }}</dd>
              </div>
              <div class="flex justify-between gap-4 border-b border-brand-line py-2.5">
                <dt class="text-muted">Source</dt>
                <dd class="text-right text-ink">{{ detail.source }}</dd>
              </div>
            </dl>
          </section>
        </div>

        <section v-if="detail.special_requests" class="mt-6" aria-labelledby="grc-requests">
          <h2 id="grc-requests" class="text-xs font-semibold text-brand">Special requests</h2>
          <p class="mt-2 text-sm text-ink">{{ detail.special_requests }}</p>
        </section>

        <section class="mt-6" aria-labelledby="grc-occupants">
          <h2 id="grc-occupants" class="text-xs font-semibold text-brand">Other guests in the room</h2>
          <div class="relative mt-2 overflow-x-auto print:overflow-visible">
          <table class="w-full min-w-160 table-fixed text-left text-sm print:min-w-0">
            <thead class="text-xs text-muted">
              <tr class="border-b border-gray-300">
                <th scope="col" class="py-2 pr-3 font-semibold">Name</th>
                <th scope="col" class="w-16 py-2 pr-3 font-semibold">Age</th>
                <th scope="col" class="w-24 py-2 pr-3 font-semibold">Gender</th>
                <th scope="col" class="w-32 py-2 pr-3 font-semibold">Nationality</th>
                <th scope="col" class="w-44 py-2 font-semibold">ID</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(occupant, index) in savedOccupants" :key="index" class="h-10 border-b border-brand-line">
                <td class="truncate pr-3 text-ink">{{ occupant.full_name }}</td>
                <td class="pr-3 tabular-nums text-ink">{{ occupant.age ?? '' }}</td>
                <td class="pr-3 text-ink">{{ occupant.gender ?? '' }}</td>
                <td class="truncate pr-3 text-ink">{{ occupant.nationality ?? '' }}</td>
                <td class="truncate text-ink">{{ [occupant.id_type, occupant.id_number].filter(Boolean).join(' ') }}</td>
              </tr>
              <tr v-for="n in cardBlankLines" :key="`line-${n}`" class="h-10 border-b border-brand-line">
                <td colspan="5"></td>
              </tr>
            </tbody>
          </table>
          </div>
        </section>

        <p class="mt-8 text-xs text-muted">
          I certify that the details above are correct. I agree to the hotel's policies on check-out time, damage to property and
          applicable taxes, and I consent to my details being kept in the guest register as required by law.
        </p>
        <div class="mt-14 grid grid-cols-2 gap-10 text-center text-xs text-muted">
          <div class="flex flex-col justify-end">
            <img v-if="detail.card_signature?.image" :src="detail.card_signature.image" alt="The guest's signature" class="mx-auto h-16 max-w-full object-contain" />
            <div class="border-t border-ink/50 pt-2">Guest signature</div>
          </div>
          <div class="flex flex-col justify-end"><div class="border-t border-ink/50 pt-2">Front desk (name and signature)</div></div>
        </div>
      </article>

      <!-- Guest register: the other guests staying in the room. -->
      <section class="rounded-xl bg-white p-6 ring-1 ring-brand-line print:hidden" aria-labelledby="register-title">
        <h2 id="register-title" class="text-base font-semibold text-ink">Guest register</h2>
        <p class="mt-1 text-sm text-muted">
          Everyone else staying in the room. The hotel register needs each of them. Saved guests print on the card above.
        </p>

        <div v-if="rows.length" class="mt-4 space-y-3">
          <div
            v-for="(row, index) in rows"
            :key="index"
            class="grid items-end gap-3 rounded-lg bg-gray-50 p-3 ring-1 ring-brand-line sm:grid-cols-2 xl:grid-cols-[minmax(0,2fr)_5rem_7rem_minmax(0,1fr)_9rem_minmax(0,1fr)_auto]"
          >
            <label>
              <span :class="labelClass">Full name</span>
              <input v-model="row.full_name" type="text" :class="inputClass" class="mt-1" autocomplete="off" />
            </label>
            <label>
              <span :class="labelClass">Age</span>
              <input v-model.number="row.age" type="number" min="0" max="120" :class="inputClass" class="mt-1" />
            </label>
            <label>
              <span :class="labelClass">Gender</span>
              <select v-model="row.gender" :class="inputClass" class="mt-1">
                <option value="">—</option>
                <option v-for="option in GENDERS" :key="option" :value="option">{{ option }}</option>
              </select>
            </label>
            <label>
              <span :class="labelClass">Nationality</span>
              <input v-model="row.nationality" type="text" :class="inputClass" class="mt-1" />
            </label>
            <label>
              <span :class="labelClass">ID type</span>
              <select v-model="row.id_type" :class="inputClass" class="mt-1">
                <option value="">—</option>
                <option v-for="option in ID_TYPES" :key="option" :value="option">{{ option }}</option>
              </select>
            </label>
            <label>
              <span :class="labelClass">ID number</span>
              <input v-model="row.id_number" type="text" :class="inputClass" class="mt-1" autocomplete="off" />
            </label>
            <button
              type="button"
              class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-rose-50 hover:text-rose-700"
              :aria-label="`Remove ${row.full_name || 'this guest'}`"
              @click="removeOccupant(index)"
            >
              <Icon name="trash" />
            </button>
          </div>
        </div>
        <p v-else class="mt-4 rounded-lg bg-gray-50 px-4 py-3 text-sm text-muted ring-1 ring-brand-line">
          No other guests yet. {{ expectedOccupants ? `This booking is for ${guestCount}, so add ${expectedOccupants} more.` : '' }}
        </p>

        <div class="mt-4 flex flex-wrap items-center gap-2">
          <button
            type="button"
            class="inline-flex h-9 items-center gap-2 rounded-lg bg-white px-4 text-sm font-semibold text-ink ring-1 ring-gray-300 hover:text-brand hover:ring-brand disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="rows.length >= MAX_OCCUPANTS"
            @click="addOccupant"
          >
            <Icon name="plus" />
            Add guest
          </button>
        </div>
      </section>
    </div>

    <aside class="space-y-6 print:hidden">
      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line" aria-labelledby="checklist-title">
        <h2 id="checklist-title" class="text-sm font-semibold text-ink">Registration checklist</h2>
        <ul class="mt-3 space-y-3">
          <li v-for="item in checklist" :key="item.label" class="flex gap-3">
            <span
              class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs"
              :class="item.done ? 'bg-emerald-600 text-white' : 'bg-white text-gray-400 ring-1 ring-gray-300'"
              aria-hidden="true"
            >
              <Icon v-if="item.done" name="check" />
            </span>
            <div>
              <p class="text-sm" :class="item.done ? 'text-ink' : 'text-ink/80'">
                {{ item.label }}<span class="sr-only">{{ item.done ? ', done' : ', to do' }}</span>
              </p>
              <p v-if="item.note" class="text-xs text-muted">{{ item.note }}</p>
            </div>
          </li>
        </ul>
      </section>

      <section v-if="canMoveRoom" class="rounded-xl bg-white p-5 ring-1 ring-brand-line" aria-labelledby="signature-title">
        <h2 id="signature-title" class="mb-3 text-sm font-semibold text-ink">Guest signature</h2>
        <CardSignature v-model="signature" :saved="detail.card_signature" />
      </section>

      <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line" aria-labelledby="identity-title">
        <h2 id="identity-title" class="text-sm font-semibold text-ink">Guest details</h2>
        <p class="mt-1 text-xs text-muted">Contact and ID for {{ detail.guest.name }}.</p>
        <div class="mt-4 space-y-3">
          <label class="block">
            <span :class="labelClass">Phone</span>
            <input v-model="identity.phone" type="tel" :class="inputClass" class="mt-1" autocomplete="off" />
          </label>
          <label class="block">
            <span :class="labelClass">Email</span>
            <input v-model="identity.email" type="email" :class="inputClass" class="mt-1" autocomplete="off" />
          </label>
          <label class="block">
            <span :class="labelClass">Nationality</span>
            <input v-model="identity.nationality" type="text" :class="inputClass" class="mt-1" />
          </label>
          <label class="block">
            <span :class="labelClass">ID type</span>
            <select v-model="identity.id_type" :class="inputClass" class="mt-1">
              <option value="">—</option>
              <option v-for="option in ID_TYPES" :key="option" :value="option">{{ option }}</option>
            </select>
          </label>
          <label class="block">
            <span :class="labelClass">ID number</span>
            <input v-model="identity.id_number" type="text" :class="inputClass" class="mt-1" autocomplete="off" />
          </label>
        </div>
      </section>
    </aside>
  </div>

  <RoomTransferDialog
    v-if="moveOpen && detail && workingProperty.id !== null"
    :property-id="workingProperty.id"
    :reservation-id="detail.id"
    :current-room="detail.room.number"
    @close="moveOpen = false"
    @transferred="onRoomMoved"
  />
</template>

<style>
/* Only while a card is on screen: this style stays loaded, and other pages must still print. */
@media print {
  body:has(.grc-print) * {
    visibility: hidden;
  }
  body .grc-print,
  body .grc-print * {
    visibility: visible;
  }
  .grc-print {
    position: absolute;
    inset: 0;
  }
}
</style>
