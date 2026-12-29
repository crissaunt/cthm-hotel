<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import {
  CONFIRMATION_METHODS,
  formatMoney,
  clockTime,
  dateTime,
  shortDate,
  type BookingFileState,
  type ReservationDetail,
} from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import StatusBadge from '@/components/StatusBadge.vue'

const props = defineProps<{ propertyId: number; detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: []; recorded: [file: BookingFileState | null] }>()

const doc = computed(() => props.detail.document)
const money = (amount: number) => formatMoney(amount, props.currency)
const closed = computed(() => ['Cancelled', 'No Show'].includes(props.detail.status))
const guestCount = computed(() => {
  const { adults, children } = doc.value.room
  return `${adults} adult${adults === 1 ? '' : 's'}${children ? `, ${children} child${children === 1 ? '' : 'ren'}` : ''}`
})

const nights = computed(() => Math.max(0, Math.round((Date.parse(doc.value.departure) - Date.parse(doc.value.arrival)) / 86_400_000)))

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
  <!-- Placed directly in the page body, so printing can leave out everything else and a long stay runs onto more pages. -->
  <Teleport to="body">
    <div
      ref="dialogEl"
      tabindex="-1"
      role="dialog"
      aria-modal="true"
      aria-labelledby="booking-confirmation-title"
      class="confirmation-dialog fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 text-ink accent-brand outline-none print:static print:block print:bg-white print:p-0"
      @keydown.esc.stop="emit('close')"
    >
      <div class="flex max-h-full w-full max-w-5xl flex-col overflow-hidden rounded-xl bg-white shadow-xl print:block print:max-w-none print:overflow-visible print:rounded-none print:shadow-none">
        <header class="flex shrink-0 items-center justify-between gap-4 border-b border-brand-line px-6 py-4 print:hidden">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <h2 id="booking-confirmation-title" class="text-lg font-semibold text-ink">Booking confirmation</h2>
              <StatusBadge :status="detail.status" />
            </div>
            <p class="text-sm text-muted">Check the letter, give it to the guest, then record how you gave it.</p>
          </div>
          <div class="flex shrink-0 items-center gap-2">
            <button
              type="button"
              class="inline-flex h-9 items-center gap-2 rounded-lg bg-white px-3.5 text-sm font-medium text-ink ring-1 ring-brand-line transition-colors hover:bg-gray-100"
              @click="printConfirmation"
            >
              <Icon name="print" /> Print
            </button>
            <button
              type="button"
              aria-label="Close"
              class="flex h-9 w-9 items-center justify-center rounded-lg text-muted transition-colors hover:bg-gray-100 hover:text-ink"
              @click="emit('close')"
            >
              <Icon name="xmark" />
            </button>
          </div>
        </header>

        <!-- Wide: the letter and the record scroll on their own. Narrow: they stack and scroll together. The footer stays in view. -->
        <div class="min-h-0 flex-1 overflow-y-auto lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:grid-rows-[minmax(0,1fr)] lg:overflow-hidden print:block print:overflow-visible">
          <div class="bg-canvas p-4 sm:p-6 lg:overflow-y-auto print:overflow-visible print:bg-white print:p-0" tabindex="0" role="region" aria-label="Confirmation letter">
            <article class="mx-auto max-w-2xl rounded-xl border border-brand-line bg-white p-6 sm:p-8 print:max-w-none print:rounded-none print:border-0 print:p-0">
              <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
                <div class="min-w-0 flex-1 basis-60">
                  <p class="text-xl font-semibold text-ink">{{ doc.property.name || 'Hotel' }}</p>
                  <p v-if="doc.property.address" class="mt-0.5 text-xs text-muted">{{ doc.property.address }}</p>
                </div>
                <div class="sm:text-right">
                  <p class="text-xs text-muted">Booking confirmation</p>
                  <p class="text-base font-semibold text-brand tabular-nums">{{ doc.confirmation_number }}</p>
                </div>
              </div>

              <dl class="mt-6 grid grid-cols-[1fr_auto_1fr] rounded-lg border border-brand-line bg-brand-subtle">
                <div class="p-4">
                  <dt class="text-xs text-muted">Arrival</dt>
                  <dd class="mt-0.5 text-base font-semibold text-ink">{{ shortDate(doc.arrival) }}</dd>
                  <dd class="text-xs text-muted">from {{ clockTime(doc.check_in_time) }}</dd>
                </div>
                <div class="border-x border-brand-line p-4 text-center">
                  <dt class="text-xs text-muted">{{ nights === 1 ? 'Night' : 'Nights' }}</dt>
                  <dd class="mt-0.5 text-base font-semibold text-ink">{{ nights }}</dd>
                </div>
                <div class="p-4 text-right">
                  <dt class="text-xs text-muted">Departure</dt>
                  <dd class="mt-0.5 text-base font-semibold text-ink">{{ shortDate(doc.departure) }}</dd>
                  <dd class="text-xs text-muted">by {{ clockTime(doc.check_out_time) }}</dd>
                </div>
              </dl>

              <div class="mt-6 grid gap-6 sm:grid-cols-2">
                <section>
                  <h3 class="text-sm font-semibold text-ink">Guest</h3>
                  <p class="mt-2 text-sm break-words text-ink">{{ doc.guest.name }}</p>
                  <p class="text-sm break-words text-muted">{{ doc.guest.phone || 'No phone number' }}</p>
                  <p class="text-sm break-words text-muted">{{ doc.guest.email || 'No email' }}</p>
                </section>
                <section>
                  <h3 class="text-sm font-semibold text-ink">Room</h3>
                  <p class="mt-2 text-sm text-ink">{{ doc.room.type }} × {{ doc.room.quantity }}</p>
                  <p class="text-sm text-muted">{{ guestCount }}</p>
                </section>
              </div>

              <section class="mt-6">
                <h3 class="text-sm font-semibold text-ink">Price</h3>
                <table v-if="doc.nightly_rates.length" class="mt-2 w-full text-left text-sm">
                  <thead class="text-xs text-muted">
                    <tr class="border-b border-brand-line">
                      <th scope="col" class="py-2 font-medium">Night of</th>
                      <th scope="col" class="py-2 text-right font-medium">Rate before tax</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="night in doc.nightly_rates" :key="night.date" class="break-inside-avoid border-b border-brand-line">
                      <td class="py-2 text-ink">{{ shortDate(night.date) }}</td>
                      <td class="py-2 text-right text-ink tabular-nums">{{ money(night.rate) }}</td>
                    </tr>
                  </tbody>
                </table>
                <dl class="mt-3 ml-auto max-w-72 break-inside-avoid space-y-1.5 text-sm tabular-nums">
                  <div class="flex justify-between gap-4"><dt class="text-muted">Taxes</dt><dd class="text-ink">{{ money(doc.taxes) }}</dd></div>
                  <div v-if="doc.discount" class="flex justify-between gap-4"><dt class="text-muted">Discount</dt><dd class="text-ink">−{{ money(doc.discount) }}</dd></div>
                  <div class="flex justify-between gap-4 font-semibold text-ink"><dt>Total</dt><dd>{{ money(doc.total) }}</dd></div>
                  <div class="flex justify-between gap-4"><dt class="text-muted">Advance paid</dt><dd class="text-ink">{{ money(doc.advance_paid) }}</dd></div>
                  <div class="flex items-baseline justify-between gap-4 border-t border-brand-line pt-2 font-semibold text-brand">
                    <dt>Balance on arrival</dt>
                    <dd class="text-lg">{{ money(doc.balance) }}</dd>
                  </div>
                </dl>
              </section>

              <section class="mt-6 break-inside-avoid border-t border-brand-line pt-4">
                <h3 class="text-sm font-semibold text-ink">Special requests</h3>
                <p class="mt-1 text-sm break-words text-ink">{{ doc.special_requests || 'None recorded' }}</p>
                <p class="mt-1 text-xs text-muted">{{ doc.special_requests_note }}</p>
              </section>

              <section class="mt-4 break-inside-avoid">
                <h3 class="text-sm font-semibold text-ink">Booking conditions</h3>
                <p class="mt-1 text-xs text-muted">{{ doc.conditions }}</p>
              </section>

              <p class="mt-6 text-xs text-muted">Issued by {{ doc.issued_by || '-' }} on {{ shortDate(doc.issued_on) }}.</p>
            </article>
          </div>

          <!-- Recording the confirmation is kept off the printed copy. -->
          <div class="space-y-5 border-t border-brand-line p-6 lg:overflow-y-auto lg:border-t-0 lg:border-l print:hidden">
            <section>
              <h3 class="text-base font-semibold text-ink">Given to the guest</h3>
              <ul v-if="detail.confirmations.length" class="mt-2 divide-y divide-brand-line text-sm">
                <li v-for="(item, index) in detail.confirmations" :key="index" class="flex gap-2 py-2">
                  <Icon name="circle-check" class="mt-0.5 shrink-0 text-green-700" />
                  <span class="min-w-0">
                    <span class="block font-medium text-ink">{{ item.method }}</span>
                    <span class="block text-xs text-muted">{{ dateTime(item.confirmed_at) }}<template v-if="item.by"> · {{ item.by }}</template></span>
                    <span v-if="item.note" class="block text-xs break-words text-muted">{{ item.note }}</span>
                  </span>
                </li>
              </ul>
              <p v-else class="mt-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">Not recorded yet. Printing or opening this letter does not record it.</p>
            </section>

            <p v-if="closed" class="text-sm text-muted">A cancelled or no-show booking cannot be confirmed.</p>
            <form v-else id="booking-confirmation-form" class="space-y-4" @submit.prevent="record">
              <label class="block text-sm font-medium text-ink">
                How it was given
                <select
                  v-model="method"
                  :disabled="saving"
                  required
                  aria-describedby="confirmation-method-note"
                  class="mt-1 h-10 w-full rounded-lg bg-white px-3 text-sm font-normal text-ink ring-1 ring-brand-line focus:ring-2 focus:ring-brand/30 focus:outline-none disabled:opacity-50"
                >
                  <option value="" disabled>Choose a method</option>
                  <option v-for="option in CONFIRMATION_METHODS" :key="option" :value="option">{{ option }}</option>
                </select>
              </label>
              <p id="confirmation-method-note" class="-mt-2 text-xs text-muted">The system does not send email. "Email sent by staff" records only that you sent it.</p>
              <label class="block text-sm font-medium text-ink">
                Note (optional)
                <input
                  v-model="note"
                  type="text"
                  maxlength="500"
                  :disabled="saving"
                  class="mt-1 h-10 w-full rounded-lg bg-white px-3 text-sm font-normal text-ink ring-1 ring-brand-line focus:ring-2 focus:ring-brand/30 focus:outline-none disabled:opacity-50"
                />
              </label>
              <label class="flex items-start gap-2 text-sm text-ink">
                <input v-model="issued" type="checkbox" :disabled="saving" class="mt-0.5 h-4 w-4 shrink-0" />
                I have given these details to the guest.
              </label>
            </form>
          </div>
        </div>

        <footer class="shrink-0 border-t border-brand-line bg-white px-6 py-4 print:hidden">
          <Alert class="rounded-lg!" role="alert" :message="error" />
          <div class="flex justify-end gap-2">
            <button type="button" class="h-9 rounded-lg bg-white px-4 text-sm font-medium text-ink ring-1 ring-brand-line transition-colors hover:bg-gray-100" @click="emit('close')">Close</button>
            <button
              v-if="!closed"
              type="submit"
              form="booking-confirmation-form"
              :disabled="!canRecord"
              class="h-9 rounded-lg bg-brand px-4 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
            >
              {{ saving ? 'Recording…' : 'Record confirmation' }}
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style>
/* Only while this dialog is open, so printing any other page is left alone. */
@media print {
  body:has(> .confirmation-dialog) > :not(.confirmation-dialog) {
    display: none !important;
  }
  /* The receipt and registration card hide the whole page when printing, and their styles stay loaded. */
  .confirmation-dialog,
  .confirmation-dialog * {
    visibility: visible;
  }
}
</style>
