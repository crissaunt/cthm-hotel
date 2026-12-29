<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can } from '@/lib/session'
import {
  GENDERS,
  ID_TYPES,
  MODES_NEEDING_REFERENCE,
  PAYMENT_MODES,
  formatMoney,
  requestKey,
  shortDate,
  type MoneyDraft,
  type ReservationDetail,
  type SignatureDraft,
} from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import CardSignature from '@/components/CardSignature.vue'
import MoneyFields from '@/components/MoneyFields.vue'
import PayerForm from '@/components/PayerForm.vue'
import RegistrationCardDialog from '@/components/RegistrationCardDialog.vue'
import PageTutorialButton from '@/components/PageTutorialButton.vue'

const props = defineProps<{ propertyId: number; detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: []; changed: []; 'checked-in': [] }>()

/** Keep in step with CheckInDetailsController::syncOccupants: used when the room type has no limit set. */
const MAX_OCCUPANTS = 19
/** Children are not asked for an ID. Keep in step with StayGuests::ADULT_AGE. */
const ADULT_AGE = 18

interface OccupantRow {
  full_name: string
  age: number | null
  gender: string
  nationality: string
  id_type: string
  id_number: string
  /** Opened for a child on the booking, until an age says otherwise. Not saved. */
  child: boolean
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
const furthest = ref(0)
watch(stepIndex, (index) => {
  furthest.value = Math.max(furthest.value, index)
})
const busy = ref(false)
const error = ref('')
const notice = ref('')
const cardOpen = ref(false)
const signature = ref<SignatureDraft | null>(null)
// Set when the guests or the room changed after signing, so the signature no longer covers what the card says.
const signatureDropped = ref(false)
const signed = computed(() => signature.value !== null || current.value.card_signature !== null)

// Focus stays in the sidebar, also after a dialog on top of it closes, so Esc keeps working.
const panelEl = ref<HTMLElement | null>(null)
onMounted(() => panelEl.value?.focus())
watch(cardOpen, (open) => {
  if (!open) nextTick(() => panelEl.value?.focus())
})

const identity = ref({ phone: '', email: '', nationality: '', id_type: '', id_number: '' })
const rows = ref<OccupantRow[]>([])
const chargesAllowed = ref(true)

const base = () => `/properties/${props.propertyId}/reservations/${current.value.id}`
const money = (amount: number) => formatMoney(amount, props.currency)
const currentKey = computed<StepKey>(() => steps[stepIndex.value]?.key ?? 'guest')
const isLast = computed(() => stepIndex.value === steps.length - 1)
const hasRoom = computed(() => chosenRoom.value !== null)

const inputClass = 'w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line'
const primaryButton =
  'rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50'
const secondaryButton =
  'rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

function ageOrNull(value: number | null): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null
}

const blankRow = (child = false): OccupantRow => ({ full_name: '', age: null, gender: '', nationality: '', id_type: '', id_number: '', child })
const isChild = (row: OccupantRow) => (ageOrNull(row.age) === null ? row.child : Number(row.age) < ADULT_AGE)
/** A card nobody typed in is not a guest yet: it is not saved, and an adult it stands for still needs a reason. */
const isFilled = (row: OccupantRow) =>
  ageOrNull(row.age) !== null || [row.full_name, row.gender, row.nationality, row.id_type, row.id_number].some((value) => value.trim() !== '')

// The main guest takes one of the room's places.
const maxOccupants = computed(() =>
  current.value.room.capacity === null ? MAX_OCCUPANTS : Math.max(Math.min(current.value.room.capacity - 1, MAX_OCCUPANTS), 0),
)

// The guests are kept here while the check-in is filled in, and saved with it at the end. They are read from the booking
// once, so saving another step never clears what has been typed.
function syncGuests() {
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
    child: false,
  }))
  // One card for everyone booked: those named at booking are filled in, the rest are empty.
  const children = rows.value.filter(isChild).length
  const adults = rows.value.length - children
  const open = (count: number, child: boolean) => {
    for (let i = 0; i < count && rows.value.length < maxOccupants.value; i++) rows.value.push(blankRow(child))
  }
  open(detail.stay.adults - 1 - adults, false)
  open(detail.stay.children - children, true)
  savedGuests = JSON.stringify([identity.value, rows.value])
}

let savedGuests = ''
const guestsChanged = () => JSON.stringify([identity.value, rows.value]) !== savedGuests

function syncForms() {
  const detail = current.value
  chargesAllowed.value = detail.room_charges_allowed
}

watch(
  () => props.detail,
  (value) => {
    const sameStay = value.id === current.value.id
    current.value = value
    if (!sameStay) syncGuests()
    syncForms()
  },
)
syncGuests()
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

// The room is picked from a list and saved with the check-in at the end. The list is the room already assigned, if there is
// one, then every other free room of the booked type for the whole stay.
interface FreeRoom {
  id: number
  number: string
  housekeeping: string | null
}
const freeRooms = ref<FreeRoom[]>([])
const freeRoomsLoading = ref(false)
const pickedRoom = ref<number | 'assigned' | null>(props.detail.room.number ? 'assigned' : null)

const chosenRoom = computed<{ id: number | null; number: string; housekeeping: string | null } | null>(() => {
  const assigned = current.value.room
  if (pickedRoom.value === 'assigned') return assigned.number ? { id: null, number: assigned.number, housekeeping: assigned.housekeeping } : null
  return freeRooms.value.find((room) => room.id === pickedRoom.value) ?? null
})

/** Dirty rooms are listed so staff can see them, but a guest cannot move in. Keep in step with App\Support\RoomReadiness. */
const notReady = (housekeeping: string | null) => ['Dirty', 'Out of Order'].includes(housekeeping ?? '')

async function loadRooms() {
  freeRoomsLoading.value = true
  try {
    const [rooms] = await Promise.all([api.get<{ data: FreeRoom[] }>(`${base()}/room-transfer-options`), reload()])
    freeRooms.value = rooms.data.data
    // The picked room may have been taken by someone else since.
    if (chosenRoom.value === null) pickedRoom.value = current.value.room.number ? 'assigned' : null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    freeRoomsLoading.value = false
  }
}

watch(currentKey, (key) => {
  if (key === 'room') void loadRooms()
})

function next() {
  error.value = ''
  notice.value = ''
  if (stepIndex.value < steps.length - 1) stepIndex.value++
}

// Continue saves what the step holds, then opens the next one.
const payerForm = ref<InstanceType<typeof PayerForm> | null>(null)

async function continueStep() {
  if (currentKey.value === 'pays' && payerForm.value?.dirty) {
    if (!(await payerForm.value.save())) return
    try {
      // The next steps and the summary show the saved payer, so wait for it.
      await reload()
    } catch (e) {
      error.value = errorMessage(e)
      return
    }
  }
  if (currentKey.value === 'deposit' && !(await recordMoney())) return
  next()
}

function back() {
  error.value = ''
  notice.value = ''
  if (stepIndex.value > 0) stepIndex.value--
}

/** Every step up to the first unfinished one can be opened, and only once the steps before it have been seen. */
function canOpen(index: number): boolean {
  return index <= stepIndex.value || (index <= furthest.value && steps.slice(0, index).every((step) => missing.value[step.key].length === 0))
}

function goTo(index: number) {
  if (!canOpen(index)) return
  error.value = ''
  notice.value = ''
  stepIndex.value = index
}

// Guest and IDs
const listedPeople = computed(() => 1 + rows.value.length)
const filledRows = computed(() => rows.value.filter(isFilled))
const unlistedAdults = computed(() => Math.max(current.value.stay.adults - 1 - filledRows.value.filter((row) => !isChild(row)).length, 0))
const hasId = computed(() => identity.value.id_number.trim() !== '')
const missingIdNames = computed(() => {
  const names: string[] = []
  if (!hasId.value) names.push(current.value.guest.name)
  for (const row of rows.value) {
    if (!isChild(row) && row.full_name.trim() !== '' && row.id_number.trim() === '') names.push(row.full_name.trim())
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

// The card shows the guests and the room, so a change to either needs a new signature.
// Compared as text, because the booking is read again after other steps are saved and that alone changes nothing on the card.
watch(() => JSON.stringify([identity.value, rows.value, chosenRoom.value?.number ?? null]), () => {
  if (signature.value === null) return
  signature.value = null
  signatureDropped.value = true
})
watch(signature, (value) => {
  if (value !== null) signatureDropped.value = false
})

// What the registration card shows: the booking with the guests as typed, before they are saved.
const cardDetail = computed<ReservationDetail>(() => ({
  ...current.value,
  guest: { ...current.value.guest, phone: identity.value.phone || null, email: identity.value.email || null },
  id_on_file: hasId.value,
  occupants: typedOccupants(),
  room: { ...current.value.room, number: chosenRoom.value?.number ?? null, housekeeping: chosenRoom.value?.housekeeping ?? null },
  card_signature: signature.value ? { ...signature.value, by: null, at: '' } : current.value.card_signature,
}))

function typedOccupants() {
  return filledRows.value.map((row) => ({
    full_name: row.full_name.trim(),
    age: ageOrNull(row.age),
    gender: row.gender || null,
    nationality: row.nationality || null,
    id_type: row.id_type || null,
    id_number: row.id_number.trim() || null,
  }))
}

function typedIdentity() {
  return {
    phone: identity.value.phone.trim() || null,
    email: identity.value.email.trim() || null,
    nationality: identity.value.nationality.trim() || null,
    id_type: identity.value.id_type || null,
    id_number: identity.value.id_number.trim() || null,
  }
}

function addOccupant() {
  if (rows.value.length >= maxOccupants.value) return
  rows.value.push(blankRow())
}

function removeOccupant(index: number) {
  rows.value.splice(index, 1)
}


// Room
const roomNotReady = computed(() => notReady(chosenRoom.value?.housekeeping ?? null))
/** Someone else is still checked in to the assigned room. The other rooms listed are already free. */
const roomOccupied = computed(() => pickedRoom.value === 'assigned' && current.value.room.occupied === true)
/** Both are refused by the server at the end, so they are stopped here before any money is taken. */
const arrivesLater = computed(() => current.value.stay.arrives_later === true)

// Deposit and advance
const requiredDeposit = computed(() => current.value.required_deposit)
const heldDeposit = computed(() => current.value.security_deposit.held)
// Cash stays in the cashbox at the desk until the deposit is settled.
const cashTaken = computed(() =>
  current.value.security_deposit.transactions.some((entry) => entry.kind === 'Collect' && entry.mode === 'Cash' && !entry.reversed),
)
const depositMet = computed(() => heldDeposit.value >= requiredDeposit.value)

// The deposit and the advance are typed here and recorded together when staff press Continue.
const blankMoney = (amount: number | '' = ''): MoneyDraft => ({ amount, mode: PAYMENT_MODES[0] ?? 'Cash', reference: '' })
const deposit = ref<MoneyDraft>(blankMoney(can('deposits.collect') && !depositMet.value ? requiredDeposit.value - heldDeposit.value : ''))
const advance = ref<MoneyDraft>(blankMoney())

const typed = (draft: MoneyDraft) => Math.max(Number(draft.amount) || 0, 0)
const complete = (draft: MoneyDraft) => typed(draft) === 0 || !MODES_NEEDING_REFERENCE.includes(draft.mode) || draft.reference.trim() !== ''
const takingNow = computed(() => typed(deposit.value) + typed(advance.value))
/** Typed by staff and not recorded: the amount suggested for a missing deposit does not count. */
const moneyPending = computed(() => typed(advance.value) + (depositMet.value ? typed(deposit.value) : 0))
const stillToPay = computed(() => current.value.payer.expected.guest)

// A retry of the same amount reuses its key, so a double click or a lost reply cannot take the money twice.
const attempts: Record<string, { key: string; signature: string }> = {}

async function post(path: 'security-deposit' | 'advance', draft: MoneyDraft) {
  const body = { mode: draft.mode, amount: typed(draft), reference: draft.reference.trim() || null }
  const signature = JSON.stringify(body)
  const attempt = attempts[path]?.signature === signature ? attempts[path] : { key: requestKey(), signature }
  attempts[path] = attempt
  await api.post(`${base()}/${path}`, body, { headers: { 'Idempotency-Key': attempt.key } })
  delete attempts[path]
}

/** Records what was typed on the deposit step. Each amount is cleared once it is in, so a retry sends only the rest. */
async function recordMoney(): Promise<boolean> {
  if (takingNow.value === 0) return true
  busy.value = true
  error.value = ''
  try {
    if (typed(deposit.value) > 0) {
      await post('security-deposit', deposit.value)
      deposit.value = blankMoney()
    }
    if (typed(advance.value) > 0) {
      await post('advance', advance.value)
      advance.value = blankMoney()
    }
    await reload()
    if (depositMet.value) return true
    deposit.value = blankMoney(requiredDeposit.value - heldDeposit.value)
    notice.value = 'Recorded. The deposit is not complete yet: take the rest to go on.'
    return false
  } catch (e) {
    error.value = errorMessage(e)
    return false
  } finally {
    busy.value = false
  }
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
    note: idsDone.value ? 'IDs entered' : `No ID for ${idWarning.value}. Reason: ${idWaiverReason.value.trim() || 'none given'}`,
    blocking: false,
  },
  {
    key: 'pays',
    label: 'Who pays',
    done: current.value.payer.suggested === null,
    note:
      current.value.payer.suggested !== null
        ? `Booking names ${current.value.payer.suggested.name}, not confirmed yet`
        : current.value.payer.kind === 'guest'
          ? 'Guest pays'
          : `${current.value.payer.name} pays for the room`,
    blocking: false,
  },
  {
    key: 'room',
    label: 'Room',
    done: hasRoom.value,
    note: chosenRoom.value ? `Room ${chosenRoom.value.number}` : 'No room assigned',
    blocking: true,
  },
  {
    key: 'deposit',
    label: 'Deposit and advance',
    done: depositMet.value && moneyPending.value === 0,
    note:
      moneyPending.value > 0
        ? `${money(moneyPending.value)} typed but not recorded. Go to the step and press Continue`
        : depositMet.value
          ? `Held ${money(heldDeposit.value)}, advance ${money(current.value.payment.advance)}`
          : 'Security deposit not collected',
    blocking: false,
  },
  {
    key: 'card',
    label: 'Registration card',
    done: signed.value,
    note: signatureDropped.value
      ? 'Details changed after signing. Ask the guest to sign again'
      : !signed.value
        ? 'Not signed yet'
        : (signature.value ?? current.value.card_signature)?.method === 'screen'
          ? 'Signed on screen'
          : 'Signed on the printed card',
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

// A missing ID, or an adult who is not listed yet, needs a reason that stays on the booking.
const idWaiverReason = ref('')
const idReasonNeeded = computed(() => !idsDone.value && idWaiverReason.value.trim() === '')

/** What each step still needs before the next one opens, in the words shown to staff. */
const missing = computed<Record<StepKey, string[]>>(() => {
  const guest: string[] = []
  if (arrivesLater.value) guest.push('the arrival date')
  const email = identity.value.email.trim()
  if (identity.value.phone.trim() === '' && email === '') guest.push('phone or email')
  if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) guest.push('a valid email')
  if (identity.value.nationality.trim() === '') guest.push('nationality')
  if (hasId.value && identity.value.id_type === '') guest.push('ID type')
  rows.value.forEach((row, index) => {
    if (!isFilled(row)) return
    const who = `Guest ${index + 2}`
    if (row.full_name.trim() === '') guest.push(`${who}'s name`)
    if (ageOrNull(row.age) === null) guest.push(`${who}'s age`)
    if (row.id_number.trim() !== '' && row.id_type === '') guest.push(`${who}'s ID type`)
  })
  if (idReasonNeeded.value) guest.push(`ID for ${idWarning.value}, or a reason`)

  const room: string[] = []
  if (!hasRoom.value) room.push('a room')
  else if (roomOccupied.value) room.push('a free room')
  else if (roomNotReady.value) room.push('a clean room')

  // Staff who may not take deposits are not held up by one.
  const money: string[] = []
  if (!depositMet.value && can('deposits.collect')) money.push('the security deposit')
  if (moneyPending.value > 0) money.push('Continue pressed, to record the amount typed')

  return { guest, pays: [], room, deposit: money, card: signed.value ? [] : ['the guest\'s signature'], charges: [], summary: [] }
})

/** What stops the Continue button. The deposit step finishes by pressing it, so an amount typed there is enough. */
const neededNow = computed(() => {
  if (currentKey.value !== 'deposit') return missing.value[currentKey.value]
  const needed: string[] = []
  if (!depositMet.value && can('deposits.collect') && typed(deposit.value) === 0) needed.push('the security deposit')
  if (!complete(deposit.value) || !complete(advance.value)) needed.push('a reference number')
  return needed
})
const unfinished = computed(() => steps.find((step) => missing.value[step.key].length > 0) ?? null)

const checkInLabel = computed(() => {
  if (!hasRoom.value) return 'Choose a room to check in'
  if (roomOccupied.value) return `Room ${chosenRoom.value?.number} still has a guest`
  if (roomNotReady.value) return `Room ${chosenRoom.value?.number} is not clean yet`
  if (unfinished.value) return `Finish "${unfinished.value.label}" first`
  const room = `Room ${chosenRoom.value?.number}`
  return `Check in to ${room}`
})

// Closing drops the guests typed so far, so the first try only warns.
const closeWarning = ref(false)
const unsaved = () => guestsChanged() || moneyPending.value > 0 || signature.value !== null || typeof pickedRoom.value === 'number'
function requestClose() {
  if (unsaved()) {
    closeWarning.value = true
    return
  }
  emit('close')
}

async function checkIn() {
  if (unfinished.value) return
  busy.value = true
  error.value = ''
  try {
    await api.post(`${base()}/check-in`, {
      room_id: chosenRoom.value?.id ?? null,
      id_waiver_reason: idsDone.value ? null : idWaiverReason.value.trim(),
      identity: typedIdentity(),
      occupants: typedOccupants(),
      signature: signature.value,
    })
    emit('checked-in')
  } catch (e) {
    // A problem with the guests is fixed on their step.
    if (Object.keys(fieldErrors(e)).some((field) => /^(identity|occupants|guest$)/.test(field))) goTo(0)
    else if (fieldErrors(e).room_id) goTo(steps.findIndex((step) => step.key === 'room'))
    else if (fieldErrors(e)['signature.image']) goTo(steps.findIndex((step) => step.key === 'card'))
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

function openCard() {
  cardOpen.value = true
}

</script>

<template>
  <!-- A click outside does not close the check-in, so a stray click cannot lose what was typed. -->
  <div class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />

  <aside data-tour="fd.ci"
    ref="panelEl"
    tabindex="-1"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-6xl flex-col bg-white shadow-xl outline-none"
    role="dialog"
    aria-modal="true"
    aria-labelledby="check-in-title"
    @keydown.esc="!cardOpen && requestClose()"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div data-tour="fd.ci.header" class="min-w-0">
        <h2 id="check-in-title" class="text-lg font-semibold text-ink">Check in {{ current.guest.name }}</h2>
        <p class="text-sm text-muted">
          {{ current.room.type }}{{ chosenRoom ? ` · Room ${chosenRoom.number}` : ' · no room yet' }} ·
          {{ shortDate(current.stay.arrival) }} → {{ shortDate(current.stay.departure) }} ·
          {{ current.stay.adults }} adult{{ current.stay.adults === 1 ? '' : 's' }}
        </p>
      </div>
      <!-- Starting a lesson closes this panel, so the button goes once there is something to lose. -->
      <PageTutorialButton v-if="!unsaved()" lesson="fd-check-in" label="Panel tutorial" class="ml-auto shrink-0" />
      <button data-tour="fd.ci.close"
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-gray-100 cursor-pointer hover:text-ink"
        @click="requestClose"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <ol data-tour="fd.ci.steps" class="flex flex-wrap items-center gap-2 border-b border-brand-line px-6 py-3 text-sm">
      <li v-for="(item, index) in steps" :key="item.key">
        <button
          type="button"
          class="flex items-center gap-2 rounded-full px-3 py-1 ring-1 disabled:cursor-not-allowed disabled:opacity-60"
          :class="
            index === stepIndex
              ? 'bg-brand text-white ring-brand'
              : index < stepIndex
                ? 'bg-brand-soft text-brand ring-brand-line'
                : 'text-muted ring-brand-line'
          "
          :disabled="!canOpen(index)"
          :aria-current="index === stepIndex ? 'step' : undefined"
          @click="goTo(index)"
        >
          <span class="text-xs font-semibold">{{ index + 1 }}</span>
          {{ item.label }}
        </button>
      </li>
    </ol>

    <div class="flex-1 space-y-4 overflow-y-auto p-6">
      <Alert class="rounded-lg!" :message="error" />
      <p v-if="notice" class="rounded-lg bg-brand-soft p-3 text-sm text-brand">{{ notice }}</p>

      <p v-if="arrivesLater" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-300" role="status">
        This guest arrives on {{ shortDate(current.stay.arrival) }}. Check-in opens when the hotel's business date reaches that day.
      </p>

      <!-- 1. Guest and IDs -->
      <template v-if="currentKey === 'guest'">
        <h3 class="text-base font-semibold text-ink">Guest and IDs</h3>
        <p class="text-sm text-muted">Record the guest's details and ID, then everyone else staying in the room. They are saved when you finish the check-in.</p>

        <section data-tour="fd.ci.guest" class="space-y-3 rounded-xl bg-white p-4 ring-1 ring-brand-line">
          <div class="flex items-center justify-between gap-3">
            <p class="font-semibold text-ink">{{ current.guest.name }}</p>
            <span
              class="rounded-full px-2 py-0.5 text-xs font-semibold"
              :class="hasId ? 'bg-brand-soft text-brand' : 'bg-red-50 text-red-700'"
            >
              {{ hasId ? (current.id_on_file ? 'ID on file' : 'ID entered') : 'ID missing' }}
            </span>
          </div>
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="block text-sm">
              <span class="text-muted">Phone</span>
              <input data-tour="fd.ci.phone" v-model="identity.phone" type="text" :class="inputClass" />
            </label>
            <label class="block text-sm">
              <span class="text-muted">Email</span>
              <input data-tour="fd.ci.email" v-model="identity.email" type="email" :class="inputClass" />
            </label>
            <label class="block text-sm">
              <span class="text-muted">Nationality</span>
              <input data-tour="fd.ci.nationality" v-model="identity.nationality" type="text" :class="inputClass" />
            </label>
            <label class="block text-sm">
              <span class="text-muted">ID type</span>
              <select data-tour="fd.ci.id-type" v-model="identity.id_type" :class="inputClass">
                <option value="">Choose</option>
                <option v-for="type in ID_TYPES" :key="type" :value="type">{{ type }}</option>
              </select>
            </label>
            <label class="block text-sm sm:col-span-2">
              <span class="text-muted">ID number</span>
              <input data-tour="fd.ci.id-number" v-model="identity.id_number" type="text" :class="inputClass" />
            </label>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="button" disabled :class="secondaryButton">Add photo of ID (not built yet)</button>
          </div>
        </section>

        <section data-tour="fd.ci.everyone" class="space-y-3">
          <div class="flex items-center justify-between gap-3">
            <h4 class="text-sm font-semibold text-ink">Everyone staying ({{ listedPeople }})</h4>
            <button data-tour="fd.ci.add-guest"
              type="button"
              :class="secondaryButton"
              :disabled="rows.length >= maxOccupants"
              @click="addOccupant"
            >
              Add a guest
            </button>
          </div>
          <p v-if="current.room.capacity !== null" class="text-xs text-muted">
            This room type holds up to {{ current.room.capacity }} {{ current.room.capacity === 1 ? 'person' : 'people' }}.
          </p>

          <p v-if="rows.length" class="text-xs text-muted">Names given at booking are filled in. If an adult has not arrived, leave the card empty and give a reason below.</p>

          <div data-tour="fd.ci.other-guest"
            v-for="(row, index) in rows"
            :key="index"
            class="space-y-3 rounded-xl bg-white p-4 ring-1 ring-brand-line"
          >
            <div class="flex items-center justify-between gap-3">
              <p class="text-sm font-semibold text-ink">Guest {{ index + 2 }}<span v-if="isChild(row)" class="font-normal text-muted"> (child, no ID needed)</span></p>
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
        </section>

        <section data-tour="fd.ci.reason" v-if="!idsDone" class="space-y-2 rounded-xl bg-amber-50 p-4 ring-1 ring-amber-200">
          <p class="text-sm font-semibold text-amber-900">ID still needed for: {{ idWarning }}</p>
          <p class="text-sm text-amber-800">Enter it above, or say why the check-in goes ahead without it.</p>
          <label class="block text-sm">
            <span class="text-amber-900">Reason</span>
            <input v-model="idWaiverReason" type="text" maxlength="255" placeholder="Passport is with the embassy" :class="inputClass" />
          </label>
          <p class="text-xs text-amber-800">The reason is kept on the booking with your name and the time.</p>
        </section>
      </template>

      <!-- 2. Who pays -->
      <template v-else-if="currentKey === 'pays'">
        <h3 class="text-base font-semibold text-ink">Who pays</h3>
        <PayerForm data-tour="fd.ci.pays"
          ref="payerForm"
          :property-id="propertyId"
          :reservation-id="current.id"
          :payer="current.payer"
          :currency="currency"
          @saved="reload"
        />
      </template>

      <!-- 3. Room -->
      <template v-else-if="currentKey === 'room'">
        <h3 class="text-base font-semibold text-ink">Room</h3>
        <p class="text-sm text-muted">Choose a {{ current.room.type }} room. It is saved when you finish the check-in.</p>
        <ul data-tour="fd.ci.rooms" v-if="current.room.number || freeRooms.length" class="divide-y divide-brand-line rounded-xl bg-white ring-1 ring-brand-line">
          <li v-if="current.room.number">
            <label class="flex cursor-pointer items-center justify-between gap-4 px-4 py-3 text-sm" :class="{ 'bg-brand-soft': pickedRoom === 'assigned' }">
              <span class="flex items-center gap-3">
                <input v-model="pickedRoom" type="radio" name="checkin-room" value="assigned" class="h-4 w-4 accent-brand" />
                <span class="font-semibold text-ink">Room {{ current.room.number }}</span>
                <span class="text-xs text-muted">Already assigned</span>
              </span>
              <span class="text-xs" :class="current.room.occupied || notReady(current.room.housekeeping) ? 'font-semibold text-amber-800' : 'text-muted'">{{ current.room.occupied ? 'Still occupied' : (current.room.housekeeping ?? 'No status') }}</span>
            </label>
          </li>
          <li v-for="room in freeRooms" :key="room.id">
            <label
              class="flex items-center justify-between gap-4 px-4 py-3 text-sm"
              :class="[notReady(room.housekeeping) ? 'cursor-not-allowed opacity-70' : 'cursor-pointer', { 'bg-brand-soft': pickedRoom === room.id }]"
            >
              <span class="flex items-center gap-3">
                <input v-model="pickedRoom" type="radio" name="checkin-room" :value="room.id" :disabled="notReady(room.housekeeping)" class="h-4 w-4 accent-brand" />
                <span class="font-semibold text-ink">Room {{ room.number }}</span>
              </span>
              <span class="text-xs" :class="notReady(room.housekeeping) ? 'font-semibold text-amber-800' : 'text-muted'">{{ room.housekeeping ?? 'No status' }}</span>
            </label>
          </li>
        </ul>
        <p v-else-if="!freeRoomsLoading" class="rounded-xl bg-red-50 p-4 text-sm text-red-700 ring-1 ring-red-200">
          No {{ current.room.type }} room is free for the whole stay.
          <!-- A new tab, so the guests typed so far are kept. -->
          <RouterLink to="/front-desk/tape-chart" target="_blank" class="font-semibold underline">Open the Room Plan in a new tab</RouterLink>
        </p>
        <p v-if="roomOccupied" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200">
          Room {{ current.room.number }} still has a guest checked in. Choose another room, or check that guest out and refresh the list.
        </p>
        <p v-else-if="chosenRoom && roomNotReady" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200">
          Room {{ chosenRoom.number }} is {{ chosenRoom.housekeeping }}. Choose another room, or ask housekeeping to clean it and refresh the list.
        </p>
        <p class="text-sm text-muted">
          {{ freeRoomsLoading ? 'Loading free rooms…' : 'Only rooms of the booked type are listed.' }}
          <button data-tour="fd.ci.rooms-refresh" v-if="!freeRoomsLoading" type="button" class="font-semibold text-brand hover:underline" @click="loadRooms">Refresh the list</button>
        </p>
      </template>

      <!-- 4. Deposit and advance -->
      <template v-else-if="currentKey === 'deposit'">
        <h3 class="text-base font-semibold text-ink">Deposit and advance</h3>
        <dl data-tour="fd.ci.deposit-figures" class="grid grid-cols-2 gap-4 rounded-xl bg-white p-4 text-sm ring-1 ring-brand-line sm:grid-cols-4">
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
            <dd class="font-semibold text-ink">{{ money(current.security_deposit.withheld) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-muted">Refunded</dt>
            <dd class="font-semibold text-ink">{{ money(current.security_deposit.refunded) }}</dd>
          </div>
        </dl>

        <section data-tour="fd.ci.deposit" class="space-y-3 rounded-xl bg-white p-4 ring-1 ring-brand-line">
          <div>
            <h4 class="text-sm font-semibold text-ink">Security deposit</h4>
            <p class="text-sm text-muted">Held in case of damage or unpaid extras. It is kept apart from the bill and does not count as payment.</p>
          </div>
          <p v-if="depositMet" class="rounded-lg bg-brand-soft p-3 text-sm text-brand">
            {{ heldDeposit > 0 ? 'The security deposit is held.' : 'No security deposit is required.' }}<template v-if="cashTaken"> Keep the cash in the cashbox until check-out.</template>
          </p>
          <MoneyFields
            v-if="can('deposits.collect')"
            v-model="deposit"
            :property-id="propertyId"
            :amount-label="depositMet ? 'Extra deposit (optional)' : 'Deposit amount'"
          />
          <p v-else class="text-sm text-muted">Your account cannot take a deposit.</p>
          <p v-if="!depositMet" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            Continue records the deposit and opens the next step.
          </p>
        </section>

        <section data-tour="fd.ci.advance" class="space-y-3 rounded-xl bg-white p-4 ring-1 ring-brand-line">
          <div>
            <h4 class="text-sm font-semibold text-ink">Advance payment (optional)</h4>
            <p class="text-sm text-muted">Money toward the bill, paid before check-out.</p>
          </div>
          <dl class="grid grid-cols-3 gap-4 text-sm">
            <div>
              <dt class="text-xs text-muted">Stay total</dt>
              <dd class="font-semibold text-ink">{{ money(current.payer.expected.stay) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Advance paid</dt>
              <dd class="font-semibold text-ink">{{ money(current.payment.advance) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">{{ stillToPay < 0 ? 'Paid too much' : 'Guest still to pay' }}</dt>
              <dd class="font-semibold" :class="stillToPay < 0 ? 'text-amber-800' : 'text-ink'">{{ money(Math.abs(stillToPay)) }}</dd>
            </div>
          </dl>
          <MoneyFields v-if="can('folio.post')" v-model="advance" :property-id="propertyId" amount-label="Advance amount" />
          <p v-else class="text-sm text-muted">Your account cannot record payments.</p>
          <p v-if="typed(advance) > Math.max(stillToPay, 0)" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            This is more than the guest still has to pay. Check the amount before you continue.
          </p>
        </section>
      </template>

      <!-- 5. Registration card -->
      <template v-else-if="currentKey === 'card'">
        <h3 class="text-base font-semibold text-ink">Registration card</h3>
        <p class="text-sm text-ink">Open the card to show or print it. The guest checks the details and signs.</p>
        <button data-tour="fd.ci.card-open" type="button" :class="primaryButton" @click="openCard">
          Open the card to show or print
        </button>
        <div data-tour="fd.ci.signature" class="space-y-3 rounded-xl bg-white p-4 ring-1 ring-brand-line">
          <p class="text-sm font-semibold text-ink">Guest signature</p>
          <p v-if="signatureDropped" role="alert" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            The guest or room details changed after signing. Show the guest the card again and ask them to sign again.
          </p>
          <CardSignature v-model="signature" :saved="current.card_signature" />
          <p class="text-xs text-muted">The signature is saved when you finish the check-in.</p>
        </div>
      </template>

      <!-- 6. Charges to the room -->
      <template v-else-if="currentKey === 'charges'">
        <h3 class="text-base font-semibold text-ink">Charges to the room</h3>
        <div data-tour="fd.ci.charges" class="space-y-2 text-sm">
          <label class="flex items-center gap-3 rounded-xl bg-white p-3 ring-1 ring-brand-line">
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
          <label class="flex items-center gap-3 rounded-xl bg-white p-3 ring-1 ring-brand-line">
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
          When charges are blocked, food, minibar, laundry, spa and taxi cannot go on the bill. Hotel charges such as damage still can.
        </p>
        <p class="text-sm text-muted">
          Room nights are posted to the folio by night audit ({{ current.stay.nights }}
          {{ current.stay.nights === 1 ? 'night' : 'nights' }}). Extra charges are posted from the billing screen.
        </p>
      </template>

      <!-- 7. Check-in summary -->
      <template v-else>
        <h3 class="text-base font-semibold text-ink">Check-in summary</h3>
        <ol data-tour="fd.ci.summary" class="divide-y divide-brand-line rounded-xl bg-white ring-1 ring-brand-line">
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
        <p v-if="!hasRoom" class="rounded-lg bg-red-50 p-3 text-sm text-red-700">
          Check-in needs a room. Go back to the Room step to assign one.
        </p>
      </template>
    </div>

    <div data-tour="fd.ci.warning" v-if="closeWarning" role="alert" class="flex flex-wrap items-center justify-between gap-3 border-t border-amber-200 bg-amber-50 px-6 py-3 text-sm text-amber-900">
      <p>What you typed is not saved yet. It will be lost if you close.</p>
      <div class="flex gap-2">
        <button data-tour="fd.ci.discard" type="button" :class="secondaryButton" @click="emit('close')">Close without saving</button>
        <button type="button" :class="primaryButton" @click="closeWarning = false">Keep going</button>
      </div>
    </div>
    <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button data-tour="fd.ci.back" v-if="stepIndex > 0" type="button" :class="secondaryButton" @click="back">Back</button>
      <button v-else type="button" :class="secondaryButton" @click="requestClose">Close</button>

      <div data-tour="fd.ci.footer" v-if="!isLast" class="flex min-w-0 flex-1 flex-wrap items-center justify-end gap-3">
        <p v-if="neededNow.length" id="check-in-needed" class="text-right text-sm text-amber-800">Still needed: {{ neededNow.join('; ') }}</p>
        <button data-tour="fd.ci.next"
          type="button"
          :class="primaryButton"
          :disabled="busy || neededNow.length > 0"
          :aria-describedby="neededNow.length ? 'check-in-needed' : undefined"
          @click="continueStep"
        >
          {{ currentKey !== 'deposit' || takingNow === 0 ? 'Continue' : busy ? 'Recording…' : `Record ${money(takingNow)} and continue` }}
        </button>
      </div>
      <button data-tour="fd.ci.check-in" v-else type="button" :disabled="busy || !hasRoom || roomNotReady || unfinished !== null" :class="primaryButton" @click="checkIn">
        {{ busy ? 'Checking in…' : checkInLabel }}
      </button>
    </footer>

    <RegistrationCardDialog v-if="cardOpen" :detail="cardDetail" :currency="currency" @close="cardOpen = false" />
  </aside>
</template>
