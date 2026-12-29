<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { clockTime, BOOKING_FILE_LABELS, dateTime, formatMoney, isUnconfirmed, shortDate, type Instruction, type ReservationDetail } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import CheckInSidebar from '@/components/CheckInSidebar.vue'
import RoomTransferDialog from '@/components/RoomTransferDialog.vue'
import CheckOutDialog from '@/components/CheckOutDialog.vue'
import RegistrationCardDialog from '@/components/RegistrationCardDialog.vue'
import DepositPanel from '@/components/DepositPanel.vue'
import BookingConfirmationDialog from '@/components/BookingConfirmationDialog.vue'
import CancelBookingDialog from '@/components/CancelBookingDialog.vue'
import ReservationHistory from '@/components/ReservationHistory.vue'
import AmendBookingDialog from '@/components/AmendBookingDialog.vue'
import BookingGuarantee from '@/components/BookingGuarantee.vue'
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { can } from '@/lib/session'

type Detail = ReservationDetail

const props = defineProps<{ propertyId: number | null; reservationId: number | null; currency: string }>()
const emit = defineEmits<{ close: []; changed: [] }>()

const detail = ref<Detail | null>(null)
const loading = ref(false)
const error = ref('')
const requests = ref('')
const requestsReviewed = ref(false)
const requestsGuaranteed = ref(false)
const saving = ref(false)
const checkInOpen = ref(false)
// Before arrival no room night is on the bill, so the billing figures come from the booked price of the whole stay.
const notArrived = computed(() => detail.value !== null && (detail.value.status === 'Confirmed' || isUnconfirmed(detail.value.status)))
const leftToPay = computed(() => detail.value?.payer.expected.guest ?? 0)
const transferOpen = ref(false)
const checkOutOpen = ref(false)
const registrationOpen = ref(false)
const confirmationOpen = ref(false)
const cancelOpen = ref(false)
const amendOpen = ref(false)
const historyKey = ref(0)

// Focus stays in the panel, also after a dialog on top of it closes, so Esc keeps working.
const panelEl = ref<HTMLElement | null>(null)
// The panel stays mounted while closed, so it takes focus each time a booking opens. Escape needs that to close it.
watch(
  () => props.reservationId,
  (id) => {
    if (id !== null) nextTick(() => panelEl.value?.focus())
  },
  { immediate: true },
)
watch([registrationOpen, transferOpen, checkInOpen, checkOutOpen, confirmationOpen, cancelOpen, amendOpen], (open) => {
  if (!open.some(Boolean)) nextTick(() => panelEl.value?.focus())
})
const savingInstruction = ref(false)
const instructionDepartments = ['Front Desk', 'Housekeeping', 'F&B', 'Concierge', 'Transport', 'Maintenance', 'Security']
const instructionDepartment = ref(instructionDepartments[0])
const instructionText = ref('')

const disabledButton =
  'rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

function money(amount: number): string {
  return formatMoney(amount, props.currency)
}

async function fetchDetail(): Promise<Detail | null> {
  if (props.propertyId === null || props.reservationId === null) return null
  const res = await api.get<{ data: Detail }>(`/properties/${props.propertyId}/reservations/${props.reservationId}`)
  detail.value = res.data.data
  return res.data.data
}

async function load() {
  detail.value = null
  error.value = ''
  if (props.propertyId === null || props.reservationId === null) return

  loading.value = true
  try {
    const fetched = await fetchDetail()
    requests.value = fetched?.special_requests ?? ''
    requestsReviewed.value = fetched?.special_requests_reviewed ?? false
    requestsGuaranteed.value = fetched?.special_requests_guaranteed ?? false
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

// The requests are saved with the staff review and the guarantee flag. A changed text clears an earlier review on the server.
const requestsChanged = computed(
  () =>
    (requests.value.trim() || null) !== (detail.value?.special_requests ?? null) ||
    requestsReviewed.value !== (detail.value?.special_requests_reviewed ?? false) ||
    requestsGuaranteed.value !== (detail.value?.special_requests_guaranteed ?? false),
)

async function saveRequests() {
  if (detail.value === null || props.propertyId === null) return
  saving.value = true
  error.value = ''
  try {
    await api.patch(`/properties/${props.propertyId}/reservations/${detail.value.id}/special-requests`, {
      special_requests: requests.value.trim() || null,
      reviewed: requestsReviewed.value,
      guaranteed: requestsGuaranteed.value,
    })
    await fetchDetail()
    requestsReviewed.value = detail.value?.special_requests_reviewed ?? false
    emit('changed')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

// The check-in sidebar and checkout dialog do the posting. Once either finishes, reload this panel.
// After a room move the stay shows the new room; the list behind the panel reloads too.
async function onTransferred() {
  transferOpen.value = false
  await onCheckedOut()
}

// The confirmation dialog stays open after a record, so the history above it shows the new row.
async function onConfirmationRecorded() {
  await onCheckedOut()
}

async function onCheckedIn() {
  checkInOpen.value = false
  await onCheckedOut()
}

async function onCheckedOut() {
  error.value = ''
  try {
    await fetchDetail()
    emit('changed')
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// A booking that is requested, held or waiting for payment holds a room, but only a confirmed one can check in.
const confirming = ref(false)
async function confirmBooking() {
  if (detail.value === null || props.propertyId === null) return
  confirming.value = true
  error.value = ''
  try {
    await api.post(`/properties/${props.propertyId}/reservations/${detail.value.id}/confirm`)
    historyKey.value++
    await fetchDetail()
    emit('changed')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    confirming.value = false
  }
}

// Whether food, minibar and other guest spending can go on this room's bill. Set at check-in and changeable during the stay.
const savingCharges = ref(false)
async function setChargesAllowed(allowed: boolean) {
  if (detail.value === null || props.propertyId === null) return
  savingCharges.value = true
  error.value = ''
  try {
    await api.patch(`/properties/${props.propertyId}/reservations/${detail.value.id}/charges-allowed`, { allowed })
    await fetchDetail()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    savingCharges.value = false
  }
}

async function addInstruction() {
  if (detail.value === null || props.propertyId === null || instructionText.value.trim() === '') return
  savingInstruction.value = true
  error.value = ''
  try {
    await api.post(`/properties/${props.propertyId}/reservations/${detail.value.id}/instructions`, {
      department: instructionDepartment.value,
      instruction: instructionText.value.trim(),
    })
    instructionText.value = ''
    await fetchDetail()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    savingInstruction.value = false
  }
}

async function toggleInstruction(item: Instruction) {
  if (detail.value === null || props.propertyId === null) return
  error.value = ''
  try {
    await api.patch(`/properties/${props.propertyId}/reservations/${detail.value.id}/instructions/${item.id}`, { done: !item.done })
    await fetchDetail()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

watch(() => [props.propertyId, props.reservationId] as const, load, { immediate: true })
</script>

<template>
  <template v-if="reservationId !== null">
    <!-- A click outside does not close the panel, so a stray click cannot lose what was typed. -->
    <div class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" />

    <aside data-tour="fd.detail"
      ref="panelEl"
      tabindex="-1"
      class="fixed inset-y-0 right-0 z-40 flex w-full max-w-5xl flex-col bg-white shadow-xl outline-none"
      role="dialog"
      aria-modal="true"
      aria-labelledby="reservation-detail-title"
      @keydown.esc="!registrationOpen && !transferOpen && !checkInOpen && !checkOutOpen && !confirmationOpen && emit('close')"
    >
      <header class="flex items-center justify-between gap-4 border-b border-brand-line px-6 py-4">
        <h2 id="reservation-detail-title" class="text-lg font-semibold text-ink">{{ detail?.ref ?? 'Reservation' }}</h2>
        <PageTutorialButton lesson="fd-booking-details" label="Panel tutorial" class="ml-auto" />
        <button data-tour="fd.detail.close"
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="emit('close')"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="flex-1 space-y-4 overflow-y-auto p-6">
        <Alert class="rounded-lg!" :message="error" />
        <p v-if="loading && !detail" class="text-sm text-muted">Loading reservation…</p>

        <template v-if="detail">
          <div data-tour="fd.detail.chips" class="flex flex-wrap items-center gap-2 text-sm">
            <span class="rounded-full bg-brand-soft px-3 py-1 text-brand">{{ detail.guest.name }}</span>
            <span v-if="detail.folio" class="rounded-full bg-gray-100 px-3 py-1 text-ink">
              <template v-if="notArrived">{{ leftToPay < 0 ? 'Paid too much' : 'Left to pay' }} {{ money(Math.abs(leftToPay)) }}</template>
              <template v-else>Guest folio {{ money(detail.folio.balance) }}</template>
            </span>
            <span
              class="rounded-full px-3 py-1 ring-1"
              :class="isUnconfirmed(detail.status)
                ? 'bg-amber-50 text-amber-900 ring-amber-300'
                : detail.status === 'Checked In'
                  ? 'bg-green-50 text-green-800 ring-green-200'
                  : detail.status === 'Confirmed'
                    ? 'bg-sky-50 text-sky-800 ring-sky-200'
                    : 'bg-gray-50 text-gray-700 ring-gray-200'"
            >
              {{ detail.status }}
            </span>
            <span v-if="detail.security_deposit.held > 0" class="rounded-full bg-amber-50 px-3 py-1 text-amber-800 ring-1 ring-amber-300">
              Security deposit still held - withhold or refund it
            </span>
            <span class="rounded-full bg-gray-100 px-3 py-1 text-muted ring-1 ring-brand-line">{{ detail.source }}</span>
          </div>

          <p data-tour="fd.detail.unconfirmed" v-if="isUnconfirmed(detail.status)" class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-300">
            This booking holds a room but is not confirmed. Confirm it before giving it a room number or checking the guest in.
            <template v-if="detail.payment.advance <= 0"> No advance payment is recorded yet.</template>
          </p>

          <!-- Billing -->
          <section data-tour="fd.detail.billing" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-center justify-between">
              <h3 class="text-sm font-semibold text-ink">Billing</h3>
              <RouterLink
                v-if="detail.folio"
                :to="{ path: '/front-desk/billing', query: { folio: String(detail.folio.id) } }"
                class="text-sm text-brand hover:underline"
              >
                Open folio →
              </RouterLink>
            </div>
            <template v-if="detail.folio && notArrived">
              <dl class="mt-3 grid grid-cols-3 gap-4 text-sm">
                <div>
                  <dt class="text-xs text-muted">Stay total</dt>
                  <dd class="font-semibold text-ink">{{ money(detail.payer.expected.stay) }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Paid</dt>
                  <dd class="font-semibold text-emerald-700">{{ money(detail.payer.expected.paid) }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">{{ leftToPay < 0 ? 'Paid too much' : 'Guest left to pay' }}</dt>
                  <dd class="font-semibold" :class="leftToPay > 0 ? 'text-amber-700' : 'text-ink'">{{ money(Math.abs(leftToPay)) }}</dd>
                </div>
              </dl>
              <p class="mt-2 text-xs text-muted">Room nights go on the bill at each End of Day.</p>
            </template>
            <dl v-else-if="detail.folio" class="mt-3 grid grid-cols-3 gap-4 text-sm">
              <div>
                <dt class="text-xs text-muted">Total</dt>
                <dd class="font-semibold text-ink">{{ money(detail.folio.total) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Paid</dt>
                <dd class="font-semibold text-emerald-700">{{ money(detail.folio.paid) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">{{ detail.folio.balance < 0 ? 'Credit' : 'Balance due' }}</dt>
                <dd class="font-semibold" :class="detail.folio.balance > 0 ? 'text-amber-700' : 'text-ink'">
                  {{ money(Math.abs(detail.folio.balance)) }}
                </dd>
              </div>
            </dl>
            <p v-else class="mt-3 text-sm text-muted">No folio yet.</p>
            <p v-if="detail.payer.kind !== 'guest'" class="mt-3 text-sm text-ink">
              {{ detail.payer.name }} {{ detail.payer.billed ? 'was billed' : 'pays' }} {{ money(detail.payer.covered) }} for the room<template v-if="!detail.payer.billed">
                so far. The guest {{ detail.payer.guest_owes < 0 ? 'has a credit of' : 'owes' }} {{ money(Math.abs(detail.payer.guest_owes)) }}</template>.
            </p>
          </section>

          <BookingGuarantee data-tour="fd.detail.guarantee"
            v-if="propertyId !== null && ['Requested', 'Held', 'Pending Payment', 'Confirmed'].includes(detail.status)"
            :property-id="propertyId"
            :reservation-id="detail.id"
            :guarantee="detail.guarantee ?? null"
            :advance="detail.payment.advance"
            :editable="true"
            @saved="historyKey++; fetchDetail()"
          />
          <ReservationHistory data-tour="fd.detail.history" v-if="propertyId !== null" :property-id="propertyId" :reservation-id="detail.id" :refresh-key="historyKey" />

          <!-- Security deposit -->
          <DepositPanel data-tour="fd.detail.deposit"
            v-if="propertyId !== null"
            :property-id="propertyId"
            :reservation-id="detail.id"
            :currency="currency"
            :deposit="detail.security_deposit"
            :folio-balance="detail.payer.guest_owes"
            :can-collect="['Confirmed', 'Checked In'].includes(detail.status)"
            @changed="onCheckedOut"
          />

          <div class="grid gap-4 sm:grid-cols-2">
            <!-- Stay -->
            <section data-tour="fd.detail.stay" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
              <h3 class="text-sm font-semibold text-ink">Stay</h3>
              <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                <div>
                  <dt class="text-xs text-muted">Check-in</dt>
                  <dd class="text-ink">{{ shortDate(detail.stay.arrival) }}{{ detail.stay.planned_check_in ? `, ${clockTime(detail.stay.planned_check_in)}` : '' }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Check-out</dt>
                  <dd class="text-ink">{{ shortDate(detail.stay.departure) }}{{ detail.stay.planned_check_out ? `, ${clockTime(detail.stay.planned_check_out)}` : '' }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Nights</dt>
                  <dd class="text-ink">{{ detail.stay.nights }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Guests</dt>
                  <dd class="text-ink">{{ detail.stay.adults }} adult{{ detail.stay.adults === 1 ? '' : 's' }}<template v-if="detail.stay.children">, {{ detail.stay.children }} child{{ detail.stay.children === 1 ? '' : 'ren' }}</template></dd>
                </div>
                <div class="col-span-2">
                  <dt class="text-xs text-muted">Rate per night (before tax)</dt>
                  <dd class="text-ink">{{ money(detail.stay.rate_per_night) }}</dd>
                </div>
              </dl>
            </section>

            <!-- Room and guest -->
            <section data-tour="fd.detail.room" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
              <h3 class="text-sm font-semibold text-ink">Room</h3>
              <p class="mt-3 text-sm text-ink">{{ detail.room.type }}</p>
              <p class="text-sm text-muted">{{ detail.room.number ? `Room ${detail.room.number}` : 'Not assigned yet' }}</p>
              <h3 class="mt-4 text-sm font-semibold text-ink">Guest</h3>
              <p class="mt-3 text-sm text-ink">{{ detail.guest.name }}</p>
              <p class="text-sm text-muted">{{ detail.guest.phone || 'Phone not recorded' }}</p>
              <p v-if="detail.guest.email" class="text-sm text-muted">{{ detail.guest.email }}</p>
              <p class="mt-2 text-xs text-muted">
                {{ detail.guest.stays }} stay{{ detail.guest.stays === 1 ? '' : 's' }}<template v-if="detail.guest.vip_level"> · VIP: {{ detail.guest.vip_level }}</template>
              </p>
            </section>
          </div>

          <!-- Special requests -->
          <section data-tour="fd.detail.requests" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <h3 class="text-sm font-semibold text-ink">Special requests</h3>
            <textarea data-tour="fd.detail.requests-text"
              v-model="requests"
              rows="3"
              maxlength="2000"
              placeholder="Late check-in, high floor, allergies…"
              class="mt-3 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
            />
            <div class="mt-3 flex flex-wrap gap-x-6 gap-y-2 text-sm text-ink">
              <label class="flex items-center gap-2">
                <input v-model="requestsReviewed" type="checkbox" :disabled="saving" />
                I have checked these requests with the guest or the booking
              </label>
              <label class="flex items-center gap-2">
                <input v-model="requestsGuaranteed" type="checkbox" :disabled="saving" />
                Guaranteed by the hotel (not subject to availability)
              </label>
            </div>
            <p v-if="!requestsReviewed && detail.special_requests" class="mt-2 text-xs text-amber-700">Not reviewed yet.</p>
            <div class="mt-2 flex justify-end">
              <button data-tour="fd.detail.requests-save"
                type="button"
                :disabled="saving || !requestsChanged"
                class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
                @click="saveRequests"
              >
                {{ saving ? 'Saving…' : 'Save requests' }}
              </button>
            </div>
          </section>

          <!-- Identity -->
          <section data-tour="fd.detail.identity" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-center justify-between">
              <h3 class="text-sm font-semibold text-ink">Identity</h3>
              <span
                class="rounded-full px-3 py-1 text-xs"
                :class="detail.id_on_file ? 'bg-emerald-50 text-emerald-800' : 'bg-gray-100 text-muted'"
              >
                {{ detail.id_on_file ? 'ID on file' : 'Pre-check-in: not started' }}
              </span>
            </div>
            <p v-if="!detail.id_on_file" class="mt-3 text-sm text-amber-700">No ID document on file.</p>
            <p v-if="detail.id_waiver" class="mt-2 text-sm text-ink">
              {{ detail.id_waiver.main_guest ? 'Checked in without ID' : 'Other guests checked in without ID' }}: {{ detail.id_waiver.reason }}
              <span class="block text-xs text-muted">
                {{ detail.id_waiver.by ?? 'Staff' }}, {{ dateTime(detail.id_waiver.at) }}<template v-if="detail.id_waiver.main_guest && detail.id_on_file">. The ID has been added since.</template>
              </span>
            </p>
            <button type="button" disabled title="Not built yet" :class="[disabledButton, 'mt-3']">Add photo</button>
          </section>

          <!-- Room charges -->
          <section data-tour="fd.detail.charges" v-if="['Confirmed', 'Checked In'].includes(detail.status)" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-center justify-between gap-4">
              <div>
                <h3 class="text-sm font-semibold text-ink">Charges to the room</h3>
                <p class="mt-1 text-sm text-muted">
                  {{ detail.room_charges_allowed ? 'Food, minibar, laundry, spa and taxi can go on the bill.' : 'Food, minibar, laundry, spa and taxi must be paid straight away.' }}
                </p>
              </div>
              <button type="button" :disabled="savingCharges" :class="[disabledButton, 'shrink-0']" @click="setChargesAllowed(!detail.room_charges_allowed)">
                {{ detail.room_charges_allowed ? 'Turn off' : 'Turn on' }}
              </button>
            </div>
          </section>

          <!-- Instructions -->
          <section data-tour="fd.detail.instructions" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <h3 class="text-sm font-semibold text-ink">Instructions</h3>
            <ul v-if="detail.instructions.length" class="mt-3 divide-y divide-brand-line text-sm">
              <li v-for="item in detail.instructions" :key="item.id" class="py-2">
                <label class="flex items-start gap-2">
                  <input type="checkbox" :checked="item.done" class="mt-1" @change="toggleInstruction(item)" />
                  <span :class="item.done ? 'text-muted line-through' : 'text-ink'">
                    <span class="text-xs text-muted">{{ item.department }}</span> · {{ item.instruction }}
                  </span>
                </label>
              </li>
            </ul>
            <p v-else class="mt-3 text-sm text-muted">No instructions yet.</p>
            <form class="mt-3 flex flex-wrap gap-2" @submit.prevent="addInstruction">
              <select
                v-model="instructionDepartment"
                aria-label="Department"
                class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line"
              >
                <option v-for="department in instructionDepartments" :key="department" :value="department">{{ department }}</option>
              </select>
              <input data-tour="fd.detail.instruction-text"
                v-model="instructionText"
                type="text"
                maxlength="500"
                placeholder="Add an instruction…"
                class="min-w-0 flex-1 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line"
              />
              <button
                type="submit"
                :disabled="savingInstruction || instructionText.trim() === ''"
                class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
              >
                {{ savingInstruction ? 'Adding…' : 'Add' }}
              </button>
            </form>
          </section>

          <!-- Booking file: what is on record for this booking. An incomplete file never blocks a stay. -->
          <section data-tour="fd.detail.file" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-center justify-between">
              <h3 class="text-sm font-semibold text-ink">Booking file</h3>
              <span
                class="rounded-full px-3 py-1 text-xs"
                :class="detail.booking_file?.complete ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800'"
              >
                {{ detail.booking_file?.complete ? 'Complete' : 'Incomplete' }}
              </span>
            </div>
            <ul v-if="detail.booking_file && !detail.booking_file.complete" class="mt-3 list-disc space-y-1 pl-5 text-sm text-ink">
              <li v-for="item in detail.booking_file.missing" :key="item">{{ BOOKING_FILE_LABELS[item] ?? item }}</li>
            </ul>
            <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
              <div>
                <dt class="text-xs text-muted">Payment arrangement</dt>
                <dd class="text-ink">{{ detail.payment.arrangement ?? 'Not recorded' }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Advance paid</dt>
                <dd class="text-ink">{{ money(detail.payment.advance) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Guest history</dt>
                <dd class="text-ink">{{ detail.guest_history_reviewed ? 'Reviewed' : 'Not reviewed' }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Confirmed to guest</dt>
                <dd class="text-ink">{{ detail.confirmations.length ? `${detail.confirmations.length} time${detail.confirmations.length === 1 ? '' : 's'}` : 'Not yet' }}</dd>
              </div>
            </dl>
            <button type="button" class="mt-4 text-sm text-brand hover:underline" @click="confirmationOpen = true">Booking confirmation →</button>
          </section>

          <!-- Registration card -->
          <section data-tour="fd.detail.card" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-center justify-between">
              <h3 class="text-sm font-semibold text-ink">Registration card</h3>
              <button type="button" :class="disabledButton" @click="registrationOpen = true">Print</button>
            </div>
          </section>
        </template>
      </div>

      <footer class="flex items-center justify-between gap-3 border-t border-brand-line px-6 py-4">
        <button data-tour="fd.detail.change-room"
          v-if="detail?.status === 'Checked In'"
          type="button"
          class="inline-flex items-center gap-2 text-sm text-brand hover:underline"
          @click="transferOpen = true"
        >
          <Icon name="bed" /> Change room
        </button>
        <span v-else />

        <div class="flex items-center gap-2">
          <button data-tour="fd.detail.amend"
            v-if="detail && can('reservations.amend') && ['Requested', 'Held', 'Pending Payment', 'Confirmed', 'Checked In'].includes(detail.status)"
            type="button"
            :class="disabledButton"
            @click="amendOpen = true"
          >
            Change booking
          </button>
          <button data-tour="fd.detail.cancel"
            v-if="detail && can('reservations.cancel') && ['Inquiry', 'Quoted', 'Requested', 'Held', 'Pending Payment', 'Confirmed'].includes(detail.status)"
            type="button"
            class="rounded-lg bg-white px-3 py-2 text-sm text-red-700 ring-1 ring-red-200 hover:bg-red-50"
            @click="cancelOpen = true"
          >
            Cancel booking
          </button>
          <button data-tour="fd.detail.confirmation" type="button" :class="disabledButton" :disabled="!detail" @click="confirmationOpen = true">Booking confirmation</button>
          <button type="button" :class="disabledButton" :disabled="!detail" @click="registrationOpen = true">Registration card</button>
          <button data-tour="fd.detail.confirm"
            v-if="detail && isUnconfirmed(detail.status) && can('reservations.amend')"
            type="button"
            :disabled="confirming"
            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
            @click="confirmBooking"
          >
            {{ confirming ? 'Confirming…' : 'Confirm booking' }}
          </button>
          <button data-tour="fd.detail.check-in"
            v-if="detail?.status === 'Confirmed'"
            type="button"
            :disabled="detail.stay.arrives_later"
            :title="detail.stay.arrives_later ? 'Check-in opens on the arrival date' : undefined"
            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
            @click="checkInOpen = true"
          >
            Check in
          </button>
          <button data-tour="fd.detail.check-out"
            v-if="detail?.status === 'Checked In'"
            type="button"
            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
            @click="checkOutOpen = true"
          >
            Check out
          </button>
          <button type="button" :class="disabledButton" @click="emit('close')">Close</button>
        </div>
      </footer>
    </aside>

    <CheckInSidebar
      v-if="checkInOpen && detail && propertyId !== null"
      :property-id="propertyId"
      :detail="detail"
      :currency="currency"
      @close="checkInOpen = false"
      @changed="fetchDetail"
      @checked-in="onCheckedIn"
    />
    <RoomTransferDialog
      v-if="transferOpen && detail && propertyId !== null"
      :property-id="propertyId"
      :reservation-id="detail.id"
      :current-room="detail.room.number"
      @close="transferOpen = false"
      @transferred="onTransferred"
    />
    <CheckOutDialog
      v-if="checkOutOpen && detail && propertyId !== null"
      :property-id="propertyId"
      :detail="detail"
      :currency="currency"
      @close="checkOutOpen = false"
      @checked-out="onCheckedOut"
    />
    <RegistrationCardDialog v-if="registrationOpen && detail" :detail="detail" :currency="currency" @close="registrationOpen = false" />
    <BookingConfirmationDialog
      v-if="confirmationOpen && detail && propertyId !== null"
      :property-id="propertyId"
      :detail="detail"
      :currency="currency"
      @close="confirmationOpen = false"
      @recorded="onConfirmationRecorded"
    />
    <AmendBookingDialog
      v-if="amendOpen && detail && propertyId !== null"
      :property-id="propertyId"
      :detail="detail"
      :currency="currency"
      @close="amendOpen = false"
      @amended="historyKey++; onCheckedOut()"
    />
    <CancelBookingDialog
      v-if="cancelOpen && detail && propertyId !== null"
      :property-id="propertyId"
      :detail="detail"
      :currency="currency"
      @close="cancelOpen = false"
      @cancelled="historyKey++; onCheckedOut()"
    />
  </template>
</template>
