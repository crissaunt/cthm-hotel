<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import { MODES_NEEDING_REFERENCE, PAYMENT_MODES, formatMoney, requestKey, type ReservationDetail } from '@/lib/reservation-detail'
import CashboxNotice from '@/components/CashboxNotice.vue'
import PayerForm from '@/components/PayerForm.vue'
import DepositPanel from '@/components/DepositPanel.vue'
import FolioReceiptDialog from '@/components/FolioReceiptDialog.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const props = defineProps<{ propertyId: number; detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: []; 'checked-out': [] }>()

type Step = 'bill' | 'payment' | 'checkout' | 'done'

const steps: { key: Exclude<Step, 'done'>; label: string }[] = [
  { key: 'bill', label: 'Bill' },
  { key: 'payment', label: 'Payment' },
  { key: 'checkout', label: 'Check out' },
]

// The detail is copied once when the dialog opens; payments refresh this copy.
const current = ref<ReservationDetail>(props.detail)
const step = ref<Step>('bill')
const error = ref('')
const busy = ref(false)
const showReceipt = ref(false)
const paymentAmount = ref('')
const paymentMode = ref(PAYMENT_MODES[0])
const paymentReference = ref('')
const paymentKey = ref(requestKey())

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
  'rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50'
const secondaryButton =
  'rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

async function refresh() {
  const res = await api.get<{ data: ReservationDetail }>(`/properties/${props.propertyId}/reservations/${current.value.id}`)
  current.value = res.data.data
}

async function onPayerSaved() {
  changingPayer.value = false
  await refreshQuietly()
}

async function refreshQuietly() {
  error.value = ''
  try {
    await refresh()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function goToPayment() {
  paymentAmount.value = guestOwes.value.toFixed(2)
  error.value = ''
  step.value = 'payment'
}

async function recordPayment() {
  if (current.value.folio === null) return
  busy.value = true
  error.value = ''
  try {
    await api.post(
      `/properties/${props.propertyId}/folios/${current.value.folio.id}/payments`,
      {
        mode: paymentMode.value,
        amount: Number(paymentAmount.value),
        reference: paymentReference.value.trim() || null,
        payment_kind: 'Payment',
      },
      { headers: { 'Idempotency-Key': paymentKey.value } },
    )
    paymentReference.value = ''
    paymentKey.value = requestKey()
    await refresh()
    paymentAmount.value = guestOwes.value.toFixed(2)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function chargeNight() {
  busy.value = true
  error.value = ''
  try {
    await api.post(`/properties/${props.propertyId}/reservations/${current.value.id}/room-night`)
    noChargeReason.value = ''
    await refresh()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function checkOut() {
  busy.value = true
  error.value = ''
  try {
    await api.post(`/properties/${props.propertyId}/reservations/${current.value.id}/check-out`, {
      no_room_charge_reason: nightDue.value === null ? null : noChargeReason.value.trim(),
    })
    step.value = 'done'
    emit('checked-out')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

// Take focus when opened, so Esc closes this dialog and not the panel behind it.
const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => dialogEl.value?.focus())
</script>

<template>
  <div
    class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 outline-none"
    ref="dialogEl"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="check-out-title"
    @keydown.esc.stop="emit('close')"
  >
    <div class="flex max-h-full w-full max-w-2xl flex-col overflow-hidden rounded-sm bg-white shadow-xl">
      <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="check-out-title" class="text-lg font-semibold text-ink">Check out {{ current.guest.name }}</h2>
          <p class="text-sm text-muted">
            {{ current.room.number ? `Room ${current.room.number}` : 'Room not assigned' }} · {{ current.room.type }}
          </p>
        </div>
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xs text-muted hover:bg-gray-200 hover:text-ink"
          @click="emit('close')"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <ol class="flex flex-wrap items-center gap-2 border-b border-brand-line px-6 py-3 text-sm">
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
        <Alert :message="error" />

        <!-- Bill -->
        <template v-if="step === 'bill'">
          <section v-if="nightDue" class="space-y-3 rounded-sm bg-amber-50 p-4 ring-1 ring-amber-300">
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
                class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              />
              <span class="mt-1 block text-xs text-amber-800">Kept on the booking with your name and the time.</span>
            </label>
            <p v-else class="text-sm text-amber-800">If there should be no charge, a supervisor has to check this guest out.</p>
          </section>
          <p v-if="owedToGuest > 0" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
            Owed to guest {{ money(owedToGuest) }}. Refunds are not recorded here yet.
          </p>
          <p v-else-if="guestOwes > 0" class="rounded-xs bg-red-50 p-3 text-sm text-red-700">
            Guest owes {{ money(guestOwes) }}. Collect it before check-out.
          </p>
          <p v-else-if="!nightDue" class="rounded-xs bg-emerald-50 p-3 text-sm text-emerald-800">The bill is settled.</p>

          <section class="rounded-sm bg-white p-4 ring-1 ring-brand-line">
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

          <section class="rounded-sm bg-white p-4 ring-1 ring-brand-line">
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
              @saved="onPayerSaved"
            />
          </section>

          <DepositPanel
            :property-id="propertyId"
            :reservation-id="current.id"
            :currency="currency"
            :deposit="current.security_deposit"
            :folio-balance="current.payer.guest_owes"
            @changed="refreshQuietly"
          />
          <p v-if="depositHeld > 0" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
            Settle the security deposit before check-out: return it, put it toward the bill or withhold it for damage.
          </p>
        </template>

        <!-- Payment -->
        <template v-else-if="step === 'payment'">
          <p v-if="guestOwes === 0" class="text-sm text-muted">Nothing to collect. The bill is settled.</p>
          <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="recordPayment">
            <label class="block text-sm font-medium text-ink">
              Amount
              <input
                v-model="paymentAmount"
                type="number"
                min="0.01"
                step="0.01"
                class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              />
            </label>
            <label class="block text-sm font-medium text-ink">
              Mode
              <select
                v-model="paymentMode"
                class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              >
                <option v-for="mode in PAYMENT_MODES" :key="mode">{{ mode }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Reference<span v-if="needsReference" class="text-red-700"> (required for {{ paymentMode }})</span>
              <input
                v-model="paymentReference"
                type="text"
                maxlength="255"
                class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
              />
            </label>
            <CashboxNotice v-if="paymentMode === 'Cash'" class="sm:col-span-2" :property-id="propertyId" />
            <div class="flex items-center justify-between gap-3 sm:col-span-2">
              <p class="text-sm text-muted">Still owed {{ money(guestOwes) }}</p>
              <button type="submit" :disabled="busy || !(Number(paymentAmount) > 0) || (needsReference && paymentReference.trim() === '')" :class="primaryButton">
                {{ busy ? 'Recording…' : 'Record payment' }}
              </button>
            </div>
          </form>
        </template>

        <!-- Check out -->
        <template v-else-if="step === 'checkout'">
          <p class="text-sm text-ink">
            Check {{ current.guest.name }} out of {{ current.room.number ? `room ${current.room.number}` : 'the room' }}. The room will be
            marked Vacant and Dirty for housekeeping.
          </p>
          <p v-if="current.payer.covered > 0" class="rounded-xs bg-brand-soft p-3 text-sm text-brand">
            {{ money(current.payer.covered) }} for the room will be billed to {{ current.payer.name }}. This cannot be changed after check-out.
          </p>
          <p v-if="owedToGuest > 0" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
            Owed to guest {{ money(owedToGuest) }} stays on the folio. Record a refund on the bill once the money is returned.
          </p>
          <p v-if="nightDue" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
            No room night is charged. Reason: {{ noChargeReason.trim() }}
          </p>
          <p v-if="depositHeld > 0" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
            A security deposit of {{ money(depositHeld) }} is still held. Go back to the bill and settle it first.
          </p>
        </template>

        <!-- Done -->
        <div v-else class="py-6 text-center">
          <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-700">
            <Icon name="check" />
          </span>
          <h3 class="mt-4 text-lg font-semibold text-ink">{{ current.guest.name }} is checked out</h3>
          <p class="mt-1 text-sm text-muted">The room is Vacant and Dirty. Close this to return to the reservation.</p>
          <button
            v-if="current.folio"
            type="button"
            class="mt-4 rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200"
            @click="showReceipt = true"
          >
            View receipt
          </button>
        </div>
      </div>

      <footer class="flex items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
        <button v-if="step === 'bill'" type="button" :class="secondaryButton" @click="emit('close')">Cancel</button>
        <button v-else-if="step === 'payment'" type="button" :class="secondaryButton" @click="step = 'bill'">Back</button>
        <button v-else-if="step === 'checkout'" type="button" :class="secondaryButton" @click="step = 'payment'">Back</button>
        <span v-else />

        <div class="flex gap-2">
          <button v-if="step === 'bill'" type="button" :disabled="busy || nightUnsettled" :class="primaryButton" @click="goToPayment">Continue</button>
          <button v-else-if="step === 'payment'" type="button" :disabled="guestOwes > 0" :class="primaryButton" @click="step = 'checkout'">
            Continue
          </button>
          <button v-else-if="step === 'checkout'" type="button" :disabled="busy || guestOwes > 0 || depositHeld > 0 || nightUnsettled" :class="primaryButton" @click="checkOut">
            {{ busy ? 'Checking out…' : 'Check out guest' }}
          </button>
          <button v-else type="button" :class="primaryButton" @click="emit('close')">Close</button>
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
