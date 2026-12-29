<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import { MODES_NEEDING_REFERENCE, PAYMENT_MODES, formatMoney, requestKey, type CheckOutAction, type ReservationDetail } from '@/lib/reservation-detail'
import CashboxNotice from '@/components/CashboxNotice.vue'
import PayerForm from '@/components/PayerForm.vue'
import DepositPanel from '@/components/DepositPanel.vue'
import FolioReceiptDialog from '@/components/FolioReceiptDialog.vue'
import Icon from '@/components/Icon.vue'
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import Alert from '@/components/Alert.vue'

const props = defineProps<{ propertyId: number; detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: []; 'checked-out': [] }>()

type Step = 'bill' | 'payment' | 'checkout' | 'done'

const steps: { key: Exclude<Step, 'done'>; label: string }[] = [
  { key: 'bill', label: 'Bill' },
  { key: 'payment', label: 'Payment' },
  { key: 'checkout', label: 'Check out' },
]

// The stay as it will be after the actions below. The server works it out; nothing is saved until the last step.
const current = ref<ReservationDetail>(props.detail)
const step = ref<Step>('bill')
const error = ref('')
const busy = ref(false)
const showReceipt = ref(false)
const paymentAmount = ref('')
const paymentMode = ref(PAYMENT_MODES[0])
const paymentReference = ref('')
const paymentKey = ref(requestKey())

// What was done to the bill in this dialog, in order. All of it is saved with the check-out, or none of it.
const actions = ref<CheckOutAction[]>([])
const savedDepositIds = props.detail.security_deposit.transactions.map((entry) => entry.id)
const closeWarning = ref(false)

// What the guest owes: the folio balance less the room, when a company or travel agent pays for it.
const balance = computed(() => current.value.payer.guest_owes)
const changingPayer = ref(false)
const guestOwes = computed(() => Math.max(balance.value, 0))
const owedToGuest = computed(() => Math.max(-balance.value, 0))
const depositHeld = computed(() => current.value.security_deposit.held)
const needsReference = computed(() => MODES_NEEDING_REFERENCE.includes(paymentMode.value ?? ''))
const activeIndex = computed(() => (step.value === 'done' ? steps.length : steps.findIndex((item) => item.key === step.value)))

// A guest leaving before the day is closed has no room night on the bill: charge it, or a supervisor says why not.
const nightDue = computed(() => current.value.room_night_due)
const canWaiveNight = computed(() => can('folio.waive_room_charge'))
const noChargeReason = ref('')
const nightUnsettled = computed(() => nightDue.value !== null && !(canWaiveNight.value && noChargeReason.value.trim() !== ''))

const money = (amount: number) => formatMoney(amount, props.currency)
const primaryButton =
  'rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50'
const secondaryButton =
  'rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

const stayUrl = `/properties/${props.propertyId}/reservations/${props.detail.id}`
const sendable = (list: CheckOutAction[]) => list.map(({ type, data }) => ({ type, data: data ?? {} }))

/** Asks the server for the bill with these actions on it. They are kept only when the server accepts all of them. */
async function tryActions(next: CheckOutAction[]) {
  busy.value = true
  error.value = ''
  closeWarning.value = false
  try {
    const res = await api.post<{ data: ReservationDetail }>(`${stayUrl}/check-out-preview`, { actions: sendable(next) })
    current.value = res.data.data
    actions.value = next
    paymentAmount.value = guestOwes.value.toFixed(2)
  } finally {
    busy.value = false
  }
}

/** Used by the forms here and in the panels below, which show their own errors. */
const hold = (action: CheckOutAction) =>
  // Only the last choice of who pays counts.
  tryActions([...actions.value.filter((item) => action.type !== 'payer' || item.type !== 'payer'), action])

async function removeAction(action: CheckOutAction) {
  try {
    await tryActions(actions.value.filter((item) => item !== action))
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Closing with unsaved changes only warns, however often it is pressed. "Leave without saving" is the way out.
function requestClose() {
  if (busy.value) return
  if (step.value !== 'done' && actions.value.length > 0) {
    closeWarning.value = true
    return
  }
  emit('close')
}

function goToPayment() {
  paymentAmount.value = guestOwes.value.toFixed(2)
  error.value = ''
  step.value = 'payment'
}

async function addPayment() {
  const amount = Number(paymentAmount.value)
  try {
    await hold({
      type: 'payment',
      data: {
        mode: paymentMode.value,
        amount,
        reference: paymentReference.value.trim() || null,
        payment_kind: 'Payment',
        idempotency_key: paymentKey.value,
      },
      label: `${paymentMode.value} payment of ${money(amount)}`,
    })
    paymentReference.value = ''
    paymentKey.value = requestKey()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function chargeNight() {
  if (!nightDue.value) return
  try {
    await hold({ type: 'room_night', label: `Charge one night, ${money(nightDue.value.total)}` })
    noChargeReason.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function checkOut() {
  busy.value = true
  error.value = ''
  try {
    await api.post(`${stayUrl}/check-out`, {
      actions: sendable(actions.value),
      no_room_charge_reason: nightDue.value === null ? null : noChargeReason.value.trim(),
    })
    step.value = 'done'
    emit('checked-out')
    // The receipt needs the saved bill, not the preview. A failure here does not undo the check-out.
    try {
      const res = await api.get<{ data: ReservationDetail }>(stayUrl)
      current.value = res.data.data
    } catch {
      current.value = { ...current.value, folio: props.detail.folio }
    }
  } catch (e) {
    // The bill may have changed since the preview, such as a restaurant charge, so show it as it is now.
    const refusal = errorMessage(e)
    try {
      await tryActions(actions.value)
      if (guestOwes.value > 0) step.value = 'payment'
    } catch {
      // The refusal says what is wrong.
    }
    error.value = refusal
  } finally {
    busy.value = false
  }
}

// Take focus when opened, so Esc closes this dialog and not the panel behind it.
const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => dialogEl.value?.focus())

// A button that goes away or is turned off takes the focus with it. Bring it back, so Esc keeps working.
watch([busy, step, changingPayer, closeWarning, showReceipt, () => actions.value.length], async () => {
  await nextTick()
  if (!showReceipt.value && !dialogEl.value?.contains(document.activeElement)) dialogEl.value?.focus()
})
</script>

<template>
  <div
    class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 outline-none"
    ref="dialogEl"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="check-out-title"
    @keydown.esc.stop="requestClose"
  >
    <div data-tour="fd.co" class="flex max-h-full w-full max-w-2xl flex-col overflow-hidden rounded-xl bg-white shadow-xl">
      <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 data-tour="fd.co.title" id="check-out-title" class="text-lg font-semibold text-ink">Check out {{ current.guest.name }}</h2>
          <p class="text-sm text-muted">
            {{ current.room.number ? `Room ${current.room.number}` : 'Room not assigned' }} · {{ current.room.type }}
          </p>
        </div>
        <PageTutorialButton v-if="step !== 'done' && actions.length === 0" lesson="fd-check-out" label="Panel tutorial" class="ml-auto shrink-0" />
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="requestClose"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <ol data-tour="fd.co.steps" class="flex flex-wrap items-center gap-2 border-b border-brand-line px-6 py-3 text-sm">
        <li v-for="(item, index) in steps" :key="item.key">
          <span
            class="flex items-center gap-2 rounded-full px-3 py-1 ring-1"
            :class="
              index === activeIndex
                ? 'bg-brand text-white ring-brand'
                : index < activeIndex
                  ? 'bg-brand-soft text-brand ring-brand-line'
                  : 'text-muted ring-brand-line'
            "
          >
            <span class="text-xs font-semibold">{{ index + 1 }}</span>
            {{ item.label }}
          </span>
        </li>
      </ol>

      <div class="flex-1 space-y-4 overflow-y-auto p-6">
        <Alert class="rounded-lg!" :message="error" />

        <section data-tour="fd.co.pending" v-if="step !== 'done' && actions.length" class="rounded-xl bg-brand-soft p-4 text-sm" aria-labelledby="check-out-pending">
          <h3 id="check-out-pending" class="font-semibold text-ink">Not saved yet</h3>
          <p class="text-xs text-muted">These are saved when you press Check out guest on the last step.</p>
          <ul class="mt-2 space-y-1">
            <li v-for="(item, index) in actions" :key="index" class="flex items-center justify-between gap-3">
              <span class="text-ink">{{ item.label }}</span>
              <button v-if="(item.type === 'payment') === (step === 'payment') && step !== 'checkout'" type="button" :disabled="busy" class="text-brand hover:underline disabled:opacity-50" @click="removeAction(item)">
                Remove
              </button>
            </li>
          </ul>
        </section>

        <!-- Bill -->
        <template v-if="step === 'bill'">
          <section data-tour="fd.co.night" v-if="nightDue" class="space-y-3 rounded-xl bg-amber-50 p-4 ring-1 ring-amber-300">
            <div>
              <h3 class="text-sm font-semibold text-amber-900">No room night has been charged</h3>
              <p class="mt-1 text-sm text-amber-800">
                Room nights are added at End of Day, and this guest is leaving before that. Charge the first night to continue.
              </p>
            </div>
            <button v-if="can('folio.post')" type="button" :disabled="busy" :class="primaryButton" @click="chargeNight">
              Charge one night, {{ money(nightDue.total) }}
            </button>
            <label v-if="canWaiveNight" class="block text-sm text-amber-900">
              Or give a reason for no charge
              <input
                v-model="noChargeReason"
                type="text"
                maxlength="255"
                class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              />
              <span class="mt-1 block text-xs text-amber-800">Kept on the booking with your name and the time.</span>
            </label>
            <p v-else class="text-sm text-amber-800">If there should be no charge, a supervisor has to check this guest out.</p>
          </section>
          <p v-if="owedToGuest > 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            Owed to guest {{ money(owedToGuest) }}. After check-out, the bill stays open: give the money back, then record the refund on Bills &amp; Payments.
          </p>
          <p v-else-if="guestOwes > 0" class="rounded-lg bg-red-50 p-3 text-sm text-red-700">
            Guest owes {{ money(guestOwes) }}. Collect it before check-out.
          </p>
          <p v-else-if="!nightDue" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">The bill is settled.</p>

          <section data-tour="fd.co.summary" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <h3 class="text-sm font-semibold text-ink">Stay summary</h3>
            <dl class="mt-3 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
              <div>
                <dt class="text-xs text-muted">Charges</dt>
                <dd class="font-semibold text-ink">{{ money(current.folio?.total ?? 0) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Paid</dt>
                <dd class="font-semibold text-ink">{{ money(current.folio?.paid ?? 0) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Guest owes</dt>
                <dd class="font-semibold text-red-700">{{ money(guestOwes) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Owed to guest</dt>
                <dd class="font-semibold text-amber-700">{{ money(owedToGuest) }}</dd>
              </div>
            </dl>
          </section>

          <section data-tour="fd.co.payer" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
            <div class="flex items-start justify-between gap-4">
              <div>
                <h3 class="text-sm font-semibold text-ink">Who pays</h3>
                <p class="mt-1 text-sm text-ink">
                  <template v-if="current.payer.kind === 'guest'">The guest pays the whole bill.</template>
                  <template v-else>
                    {{ current.payer.name }} pays {{ money(current.payer.covered) }} for the room. It is billed to them at check-out.
                  </template>
                </p>
                <p v-if="current.payer.suggested" class="mt-1 text-sm text-amber-800">
                  The booking names {{ current.payer.suggested.name }}. Check who pays before you collect money.
                </p>
              </div>
              <button type="button" :class="secondaryButton" @click="changingPayer = !changingPayer">
                {{ changingPayer ? 'Cancel' : 'Change' }}
              </button>
            </div>
            <PayerForm
              v-if="changingPayer"
              class="mt-4"
              hide-expected
              :property-id="propertyId"
              :reservation-id="current.id"
              :payer="current.payer"
              :currency="currency"
              :hold="hold"
              @saved="changingPayer = false"
            />
          </section>

          <DepositPanel
            data-tour="fd.co.deposit"
            :property-id="propertyId"
            :reservation-id="current.id"
            :currency="currency"
            :deposit="current.security_deposit"
            :folio-balance="current.payer.guest_owes"
            :can-collect="false"
            :hold="hold"
            :saved-ids="savedDepositIds"
          />
          <p v-if="depositHeld > 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            Settle the security deposit before check-out: return it, put it toward the bill or withhold it for damage.
          </p>
        </template>

        <!-- Payment -->
        <template v-else-if="step === 'payment'">
          <p data-tour="fd.co.settled" v-if="guestOwes === 0" class="text-sm text-muted">Nothing to collect. The bill is settled.</p>
          <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="addPayment">
            <label class="block text-sm font-medium text-ink">
              Amount
              <input
                data-tour="fd.co.amount"
                v-model="paymentAmount"
                type="number"
                min="0.01"
                :max="guestOwes"
                step="0.01"
                class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              />
            </label>
            <label class="block text-sm font-medium text-ink">
              Mode
              <select
                data-tour="fd.co.mode"
                v-model="paymentMode"
                class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              >
                <option v-for="mode in PAYMENT_MODES" :key="mode">{{ mode }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Reference<span v-if="needsReference" class="text-red-700"> (required for {{ paymentMode }})</span>
              <input
                data-tour="fd.co.reference"
                v-model="paymentReference"
                type="text"
                maxlength="255"
                class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              />
            </label>
            <CashboxNotice v-if="paymentMode === 'Cash'" class="sm:col-span-2" :property-id="propertyId" />
            <div class="flex items-center justify-between gap-3 sm:col-span-2">
              <p class="text-sm text-muted">Still owed {{ money(guestOwes) }}</p>
              <button data-tour="fd.co.add-payment" type="submit" :disabled="busy || !(Number(paymentAmount) > 0) || (needsReference && paymentReference.trim() === '')" :class="primaryButton">
                {{ busy ? 'Checking…' : 'Add payment' }}
              </button>
            </div>
          </form>
        </template>

        <!-- Check out -->
        <template v-else-if="step === 'checkout'">
          <p data-tour="fd.co.last" class="text-sm text-ink">
            Check {{ current.guest.name }} out of {{ current.room.number ? `room ${current.room.number}` : 'the room' }}. The room will be
            marked Vacant and Dirty for housekeeping.
          </p>
          <p v-if="current.payer.covered > 0" class="rounded-lg bg-brand-soft p-3 text-sm text-brand">
            {{ money(current.payer.covered) }} for the room will be billed to {{ current.payer.name }}. This cannot be changed after check-out.
          </p>
          <p v-if="owedToGuest > 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            Owed to guest {{ money(owedToGuest) }} stays on the folio. Record a refund on the bill once the money is returned.
          </p>
          <p v-if="nightDue" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            No room night is charged. Reason: {{ noChargeReason.trim() }}
          </p>
          <p v-if="depositHeld > 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            A security deposit of {{ money(depositHeld) }} is still held. Go back to the bill and settle it first.
          </p>
        </template>

        <!-- Done -->
        <div data-tour="fd.co.done" v-else class="py-6 text-center">
          <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-700">
            <Icon name="check" />
          </span>
          <h3 class="mt-4 text-lg font-semibold text-ink">{{ current.guest.name }} is checked out</h3>
          <p class="mt-1 text-sm text-muted">The room is Vacant and Dirty. Close this to return to the reservation.</p>
          <button
            data-tour="fd.co.receipt"
            v-if="current.folio"
            type="button"
            class="mt-4 rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100"
            @click="showReceipt = true"
          >
            View receipt
          </button>
        </div>
      </div>

      <div v-if="closeWarning" class="flex flex-wrap items-center justify-between gap-3 border-t border-amber-300 bg-amber-50 px-6 py-3 text-sm text-amber-900" role="alert">
        <p class="min-w-0 flex-1">Leave without checking out? Nothing listed above will be saved. If the guest already gave you money, hand it back.</p>
        <div class="flex gap-2">
          <button type="button" :class="secondaryButton" @click="closeWarning = false">Stay here</button>
          <button type="button" :class="secondaryButton" @click="emit('close')">Leave without saving</button>
        </div>
      </div>

      <footer data-tour="fd.co.footer" class="flex items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
        <button v-if="step === 'bill'" type="button" :class="secondaryButton" @click="requestClose">Cancel</button>
        <button v-else-if="step === 'payment'" type="button" :class="secondaryButton" @click="step = 'bill'">Back</button>
        <button v-else-if="step === 'checkout'" type="button" :class="secondaryButton" @click="step = 'payment'">Back</button>
        <span v-else />

        <div class="flex gap-2">
          <button data-tour="fd.co.to-payment" v-if="step === 'bill'" type="button" :disabled="busy || nightUnsettled" :class="primaryButton" @click="goToPayment">Continue</button>
          <button data-tour="fd.co.to-last" v-else-if="step === 'payment'" type="button" :disabled="busy || guestOwes > 0" :class="primaryButton" @click="step = 'checkout'">
            Continue
          </button>
          <button data-tour="fd.co.finish" v-else-if="step === 'checkout'" type="button" :disabled="busy || guestOwes > 0 || depositHeld > 0 || nightUnsettled" :class="primaryButton" @click="checkOut">
            {{ busy ? 'Checking out…' : 'Check out guest' }}
          </button>
          <button data-tour="fd.co.close" v-else type="button" :class="primaryButton" @click="emit('close')">Close</button>
        </div>
      </footer>
    </div>

    <FolioReceiptDialog
      v-if="showReceipt && current.folio"
      :property-id="propertyId"
      :folio-id="current.folio.id"
      :currency="currency"
      @close="showReceipt = false"
    />
  </div>
</template>
