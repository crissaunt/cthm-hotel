<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can } from '@/lib/session'
import { formatMoney, requestKey, shortDate, type ReservationDetail } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

/**
 * Cancels a booking before arrival. The charge comes from the booking's cancellation policy and is checked again by
 * the server when the cancellation is saved. Cancelling never refunds: any credit stays on the bill for a refund.
 */
const props = defineProps<{ propertyId: number; detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: []; cancelled: [] }>()

interface Quote {
  policy: { version: string; source: 'booking' | 'current'; rule: string }
  days_before_arrival: number
  basis: string
  fee: { net: number; vat: number; total: number }
  vat_rate: string | null
  vat_inclusive: boolean | null
  paid: number
  balance_after: number
  refund_due: number
  still_owed: number
  deposit_held: number
  quote_token: string
  reasons: string[]
  channels: string[]
}

interface Result {
  status: string
  cancellation_number: string
  fee: number
  folio: { id: number; code: string; status: string; balance: number } | null
  deposit_held: number
}

const quote = ref<Quote | null>(null)
const result = ref<Result | null>(null)
const loading = ref(true)
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})
const form = ref({ reason: '', note: '', requested_by: props.detail.guest.name, channel: 'Phone', override: false, override_fee: '', override_reason: '' })
const key = ref(requestKey())

const money = (amount: number) => formatMoney(amount, props.currency)
const canOverride = computed(() => can('reservations.override_fee'))
const ready = computed(
  () =>
    quote.value !== null &&
    form.value.reason !== '' &&
    form.value.requested_by.trim() !== '' &&
    (form.value.reason !== 'Other' || form.value.note.trim() !== '') &&
    (!form.value.override || (form.value.override_fee !== '' && form.value.override_reason.trim() !== '')),
)

async function loadQuote() {
  loading.value = true
  error.value = ''
  try {
    const res = await api.get<{ data: Quote }>(`/properties/${props.propertyId}/reservations/${props.detail.id}/cancellation-quote`)
    quote.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

async function cancel() {
  if (!ready.value || quote.value === null) return
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: Result }>(
      `/properties/${props.propertyId}/reservations/${props.detail.id}/cancel`,
      {
        quote_token: quote.value.quote_token,
        reason: form.value.reason,
        note: form.value.note.trim() || null,
        requested_by: form.value.requested_by.trim(),
        channel: form.value.channel,
        override_fee: form.value.override ? Number(form.value.override_fee) : null,
        override_reason: form.value.override ? form.value.override_reason.trim() : null,
      },
      { headers: { 'Idempotency-Key': key.value } },
    )
    result.value = res.data.data
    emit('cancelled')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
    // A changed charge needs a fresh look; the desk confirms again against the new quote.
    if (errors.value.quote_token) {
      key.value = requestKey()
      await loadQuote()
    }
  } finally {
    saving.value = false
  }
}

const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => {
  dialogEl.value?.focus()
  loadQuote()
})

const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30'
</script>

<template>
  <div
    ref="dialogEl"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="cancel-booking-title"
    class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ink/40 p-4 outline-none"
    @keydown.esc.stop="emit('close')"
  >
    <div class="my-4 w-full max-w-2xl rounded-xl bg-white shadow-xl">
      <header class="flex items-center justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="cancel-booking-title" class="text-lg font-semibold text-ink">Cancel booking</h2>
          <p class="text-sm text-muted">{{ detail.guest.name }} · arriving {{ shortDate(detail.stay.arrival) }}</p>
        </div>
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="emit('close')"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="space-y-4 px-6 py-5">
        <Alert class="rounded-lg!" :message="error" />

        <template v-if="result">
          <p class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">
            Cancelled as {{ result.cancellation_number }}. The room is free again for these dates.
          </p>
          <dl class="grid grid-cols-2 gap-3 text-sm">
            <div>
              <dt class="text-xs text-muted">Cancellation charge</dt>
              <dd class="font-semibold text-ink">{{ money(result.fee) }}</dd>
            </div>
            <div v-if="result.folio">
              <dt class="text-xs text-muted">Bill {{ result.folio.code }}</dt>
              <dd class="font-semibold text-ink">{{ result.folio.status }} · balance {{ money(result.folio.balance) }}</dd>
            </div>
          </dl>
          <p v-if="result.folio && result.folio.balance > 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            The guest still owes {{ money(result.folio.balance) }}. The bill stays open until it is paid.
          </p>
          <p v-if="result.folio && result.folio.balance < 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            {{ money(-result.folio.balance) }} is owed back to the guest. Record the refund on the bill once the money has been returned.
          </p>
          <p v-if="result.deposit_held > 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            A security deposit of {{ money(result.deposit_held) }} is still held. Return it from the reservation.
          </p>
          <RouterLink
            v-if="result.folio && result.folio.status === 'Open'"
            :to="{ path: '/front-desk/billing', query: { folio: String(result.folio.id) } }"
            class="inline-block text-sm text-brand hover:underline"
          >
            Open the bill →
          </RouterLink>
        </template>

        <p v-else-if="loading" class="text-sm text-muted">Working out the cancellation charge…</p>

        <template v-else-if="quote">
          <section class="rounded-lg bg-gray-50 p-4 text-sm ring-1 ring-brand-line">
            <p class="text-ink">{{ quote.policy.rule }}</p>
            <p class="mt-1 text-xs text-muted">
              {{ quote.days_before_arrival }} day{{ quote.days_before_arrival === 1 ? '' : 's' }} before arrival ·
              {{ quote.policy.source === 'booking' ? 'policy kept with the booking' : 'current hotel policy (the booking predates stored policies)' }}
            </p>
            <dl class="mt-3 grid grid-cols-3 gap-3">
              <div>
                <dt class="text-xs text-muted">Charge</dt>
                <dd class="text-ink">{{ money(quote.fee.net) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">VAT{{ quote.vat_rate !== null ? ` ${Number(quote.vat_rate)}%` : '' }}</dt>
                <dd class="text-ink">{{ money(quote.fee.vat) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Total</dt>
                <dd class="font-semibold text-ink">{{ money(quote.fee.total) }}</dd>
              </div>
              <div>
                <dt class="text-xs text-muted">Paid so far</dt>
                <dd class="text-ink">{{ money(quote.paid) }}</dd>
              </div>
              <div v-if="quote.still_owed > 0">
                <dt class="text-xs text-muted">Guest will owe</dt>
                <dd class="font-semibold text-red-700">{{ money(quote.still_owed) }}</dd>
              </div>
              <div v-if="quote.refund_due > 0">
                <dt class="text-xs text-muted">Owed back to guest</dt>
                <dd class="font-semibold text-amber-700">{{ money(quote.refund_due) }}</dd>
              </div>
            </dl>
            <p class="mt-3 text-xs text-muted">Cancelling does not refund anything. A refund is recorded on the bill after the money is returned.</p>
          </section>

          <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="cancel">
            <label class="block text-sm font-medium text-ink">
              Reason
              <select v-model="form.reason" :class="inputClass">
                <option value="" disabled>Choose a reason</option>
                <option v-for="reason in quote.reasons" :key="reason">{{ reason }}</option>
              </select>
              <span v-if="errors.reason" class="mt-1 block text-xs text-red-700">{{ errors.reason }}</span>
            </label>
            <label class="block text-sm font-medium text-ink">
              Received by
              <select v-model="form.channel" :class="inputClass">
                <option v-for="channel in quote.channels" :key="channel">{{ channel }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Requested by
              <input v-model="form.requested_by" maxlength="255" placeholder="Who asked for the cancellation" :class="inputClass" />
              <span v-if="errors.requested_by" class="mt-1 block text-xs text-red-700">{{ errors.requested_by }}</span>
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Note{{ form.reason === 'Other' ? '' : ' (optional)' }}
              <textarea v-model="form.note" rows="2" maxlength="2000" :class="inputClass" />
              <span v-if="errors.note" class="mt-1 block text-xs text-red-700">{{ errors.note }}</span>
            </label>

            <template v-if="canOverride">
              <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2">
                <input v-model="form.override" type="checkbox" class="h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30" />
                Change or waive the charge
              </label>
              <template v-if="form.override">
                <label class="block text-sm font-medium text-ink">
                  Charge before VAT
                  <input v-model="form.override_fee" type="number" min="0" step="0.01" :class="inputClass" />
                  <span v-if="errors.override_fee" class="mt-1 block text-xs text-red-700">{{ errors.override_fee }}</span>
                </label>
                <label class="block text-sm font-medium text-ink">
                  Reason for the change
                  <input v-model="form.override_reason" maxlength="500" :class="inputClass" />
                  <span v-if="errors.override_reason" class="mt-1 block text-xs text-red-700">{{ errors.override_reason }}</span>
                </label>
              </template>
            </template>

            <div class="flex justify-end gap-2 sm:col-span-2">
              <button type="button" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line" @click="emit('close')">Keep booking</button>
              <button
                type="submit"
                :disabled="saving || !ready"
                class="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
              >
                {{ saving ? 'Cancelling…' : 'Cancel booking' }}
              </button>
            </div>
          </form>
        </template>
      </div>
    </div>
  </div>
</template>
