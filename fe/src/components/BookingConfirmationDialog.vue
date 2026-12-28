<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import {
  CONFIRMATION_METHODS,
  formatMoney,
  clockTime,
  shortDate,
  type BookingFileState,
  type ReservationDetail,
} from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const props = defineProps<{ propertyId: number; detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: []; recorded: [file: BookingFileState | null] }>()

const doc = computed(() => props.detail.document)
const money = (amount: number) => formatMoney(amount, props.currency)
const closed = computed(() => ['Cancelled', 'No Show'].includes(props.detail.status))
const guestCount = computed(() => {
  const { adults, children } = doc.value.room
  return `${adults} adult${adults === 1 ? '' : 's'}${children ? `, ${children} child${children === 1 ? '' : 'ren'}` : ''}`
})

const method = ref('')
const issued = ref(false)
const note = ref('')
const saving = ref(false)
const error = ref('')

const canRecord = computed(() => !closed.value && method.value !== '' && issued.value && !saving.value)

// Recording a confirmation needs the staff member to tick that the details were given. Opening this does not.
async function record() {
  if (!canRecord.value) return
  saving.value = true
  error.value = ''
  try {
    const res = await api.post<{ data: { booking_file: BookingFileState | null } }>(
      `/properties/${props.propertyId}/reservations/${props.detail.id}/confirmations`,
      { method: method.value, issued: true, note: note.value.trim() || null },
    )
    emit('recorded', res.data.data.booking_file)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

function printConfirmation() {
  window.print()
}

// Take focus when opened, so Esc closes this dialog and not the panel behind it.
const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => dialogEl.value?.focus())
</script>

<template>
  <div
    ref="dialogEl"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="booking-confirmation-title"
    class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ink/40 p-4 outline-none"
    @keydown.esc.stop="emit('close')"
  >
    <div class="my-4 w-full max-w-3xl rounded-sm bg-white shadow-xl">
      <header class="print:hidden flex items-center justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="booking-confirmation-title" class="text-lg font-semibold text-ink">Booking confirmation</h2>
          <p class="text-sm text-muted">{{ doc.confirmation_number }} · {{ detail.status }}</p>
        </div>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white"
            @click="printConfirmation"
          >
            <Icon name="print" /> Print
          </button>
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

      <div class="confirmation-print p-6 sm:p-8">
        <div class="border-b border-brand-line pb-4">
          <p class="font-display text-lg font-semibold text-ink">{{ doc.property.name || 'Hotel' }}</p>
          <p v-if="doc.property.address" class="text-xs text-muted">{{ doc.property.address }}</p>
          <p class="mt-3 text-sm font-semibold text-ink">Booking confirmation · {{ doc.confirmation_number }}</p>
        </div>

        <div class="mt-6 grid gap-6 sm:grid-cols-2">
          <section>
            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">Guest</h3>
            <dl class="mt-3 space-y-2 text-sm">
              <div class="flex justify-between gap-4"><dt class="text-muted">Name</dt><dd class="text-ink">{{ doc.guest.name }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Phone</dt><dd class="text-ink">{{ doc.guest.phone || '-' }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Email</dt><dd class="text-ink">{{ doc.guest.email || '-' }}</dd></div>
            </dl>
          </section>

          <section>
            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">Stay</h3>
            <dl class="mt-3 space-y-2 text-sm">
              <div class="flex justify-between gap-4"><dt class="text-muted">Arrival</dt><dd class="text-ink">{{ shortDate(doc.arrival) }} from {{ clockTime(doc.check_in_time) }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Departure</dt><dd class="text-ink">{{ shortDate(doc.departure) }} by {{ clockTime(doc.check_out_time) }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Room</dt><dd class="text-ink">{{ doc.room.type }} × {{ doc.room.quantity }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Guests</dt><dd class="text-ink">{{ guestCount }}</dd></div>
            </dl>
          </section>
        </div>

        <section class="mt-6">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">Rates</h3>
          <table class="mt-3 w-full text-left text-sm">
            <thead class="text-xs text-muted">
              <tr>
                <th class="py-2 font-medium">Night of</th>
                <th class="py-2 text-right font-medium">Rate before tax</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="night in doc.nightly_rates" :key="night.date" class="border-t border-brand-line">
                <td class="py-2 text-ink">{{ shortDate(night.date) }}</td>
                <td class="py-2 text-right text-ink">{{ money(night.rate) }}</td>
              </tr>
            </tbody>
          </table>
          <dl class="mt-4 space-y-1 text-sm">
            <div class="flex justify-between gap-4"><dt class="text-muted">Taxes</dt><dd class="text-ink">{{ money(doc.taxes) }}</dd></div>
            <div v-if="doc.discount" class="flex justify-between gap-4"><dt class="text-muted">Discount</dt><dd class="text-ink">−{{ money(doc.discount) }}</dd></div>
            <div class="flex justify-between gap-4 font-semibold"><dt class="text-ink">Total</dt><dd class="text-ink">{{ money(doc.total) }}</dd></div>
            <div class="flex justify-between gap-4"><dt class="text-muted">Advance paid</dt><dd class="text-ink">{{ money(doc.advance_paid) }}</dd></div>
            <div class="flex justify-between gap-4"><dt class="text-muted">Balance on arrival</dt><dd class="text-ink">{{ money(doc.balance) }}</dd></div>
          </dl>
        </section>

        <section class="mt-6">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">Special requests</h3>
          <p class="mt-2 text-sm text-ink">{{ doc.special_requests || 'None recorded' }}</p>
          <p class="mt-1 text-xs text-muted">{{ doc.special_requests_note }}</p>
        </section>

        <section class="mt-6">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">Booking conditions</h3>
          <p class="mt-2 text-xs text-muted">{{ doc.conditions }}</p>
        </section>

        <p class="mt-8 text-xs text-muted">Issued by {{ doc.issued_by || '-' }} on {{ shortDate(doc.issued_on) }}.</p>
      </div>

      <!-- Recording the confirmation is kept off the printed copy. -->
      <div class="print:hidden space-y-4 border-t border-brand-line px-6 py-5 sm:px-8">
        <Alert :message="error" />

        <section>
          <h3 class="text-sm font-semibold text-ink">Given to the guest</h3>
          <ul v-if="detail.confirmations.length" class="mt-2 divide-y divide-brand-line text-sm">
            <li v-for="(item, index) in detail.confirmations" :key="index" class="py-2">
              <span class="text-ink">{{ item.method }}</span>
              <span class="text-muted"> · {{ item.confirmed_at.slice(0, 16) }}<template v-if="item.by"> · {{ item.by }}</template></span>
              <span v-if="item.note" class="block text-xs text-muted">{{ item.note }}</span>
            </li>
          </ul>
          <p v-else class="mt-2 text-sm text-muted">Not recorded yet. Printing or opening this document does not record it.</p>
        </section>

        <form class="space-y-3" @submit.prevent="record">
          <p v-if="closed" class="text-sm text-muted">A cancelled or no-show booking cannot be confirmed.</p>
          <label class="block text-sm text-ink">
            How it was given
            <select
              v-model="method"
              :disabled="closed || saving"
              required
              class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:opacity-50"
            >
              <option value="" disabled>Choose a method</option>
              <option v-for="option in CONFIRMATION_METHODS" :key="option" :value="option">{{ option }}</option>
            </select>
          </label>
          <p class="text-xs text-muted">The system does not send email. "Email sent by staff" records only that you sent it.</p>
          <label class="flex items-start gap-2 text-sm text-ink">
            <input v-model="issued" type="checkbox" :disabled="closed || saving" class="mt-1" />
            I have given these details to the guest.
          </label>
          <label class="block text-sm text-ink">
            Note (optional)
            <input
              v-model="note"
              type="text"
              maxlength="500"
              :disabled="closed || saving"
              class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:opacity-50"
            />
          </label>
          <div class="flex justify-end gap-2">
            <button type="button" class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line" @click="emit('close')">Close</button>
            <button
              type="submit"
              :disabled="!canRecord"
              class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
            >
              {{ saving ? 'Recording…' : 'Record confirmation' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<style>
@media print {
  body * {
    visibility: hidden;
  }
  .confirmation-print,
  .confirmation-print * {
    visibility: visible;
  }
  .confirmation-print {
    position: absolute;
    inset: 0;
  }
}
</style>
