<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { formatMoney, shortDate } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const props = defineProps<{ propertyId: number; folioId: number; currency: string }>()
const emit = defineEmits<{ close: [] }>()

// The folio as the folio detail endpoint returns it. Voided lines never happened; reversed lines stay,
// marked as reversed, so the lines still add up to the server's totals.
interface FolioCharge {
  id: number
  date: string
  type: string
  description: string
  total: number
  voided: boolean
  undone: boolean
}

interface FolioPayment {
  id: number
  date: string
  kind: string
  mode: string
  reference: string
  amount: number
  voided: boolean
  undone: boolean
}

interface FolioDetail {
  id: number
  number: string
  status: string
  guest: string
  reservation: { ref: string; room: string; arrival: string; departure: string; nights: number; adults: number } | null
  charges: FolioCharge[]
  payments: FolioPayment[]
  totals: { charges: number; tax: number; grand_total: number; payments: number; balance: number }
}

const folio = ref<FolioDetail | null>(null)
const error = ref('')
const loading = ref(true)

const charges = computed(() => (folio.value?.charges ?? []).filter((charge) => !charge.voided))
const payments = computed(() => (folio.value?.payments ?? []).filter((payment) => !payment.voided))
const money = (amount: number) => formatMoney(amount, props.currency)
const printReceipt = () => window.print()

async function load() {
  loading.value = true
  error.value = ''
  try {
    const res = await api.get<{ data: FolioDetail }>(`/properties/${props.propertyId}/folios/${props.folioId}`)
    folio.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

// Take focus when opened, so Esc closes this dialog and not the one behind it.
const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => {
  dialogEl.value?.focus()
  load()
})
</script>

<template>
  <div
    ref="dialogEl"
    class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 outline-none print:static print:block print:bg-white print:p-0"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="folio-receipt-title"
    @keydown.esc.stop="emit('close')"
  >
    <div data-tour="fd.receipt" class="flex max-h-full w-full max-w-2xl flex-col overflow-hidden rounded-xl bg-white shadow-xl print:max-h-none print:max-w-none print:overflow-visible print:shadow-none">
      <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4 print:hidden">
        <div>
          <h2 id="folio-receipt-title" class="text-lg font-semibold text-ink">Receipt</h2>
          <p class="text-sm text-muted">{{ folio ? `Folio ${folio.number}` : 'Loading…' }}</p>
        </div>
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="emit('close')"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="flex-1 overflow-y-auto p-6 print:overflow-visible print:p-0">
        <Alert class="rounded-lg!" :message="error" />

        <div v-if="folio" id="folio-receipt" class="space-y-6 text-sm text-ink">
          <div>
            <h3 class="text-base font-semibold text-ink">{{ folio.guest }}</h3>
            <p class="text-muted">Folio {{ folio.number }}<span v-if="folio.reservation"> · Booking {{ folio.reservation.ref }}</span></p>
            <p v-if="folio.reservation" class="mt-1 text-muted">
              Room {{ folio.reservation.room }} · {{ shortDate(folio.reservation.arrival) }} to {{ shortDate(folio.reservation.departure) }}
              · {{ folio.reservation.nights }} {{ folio.reservation.nights === 1 ? 'night' : 'nights' }} · {{ folio.reservation.adults }} adult{{ folio.reservation.adults === 1 ? '' : 's' }}
            </p>
          </div>

          <section>
            <h4 class="text-xs text-muted">Charges</h4>
            <table class="mt-2 w-full text-left">
              <thead class="text-xs text-muted">
                <tr class="border-b border-brand-line">
                  <th scope="col" class="py-2 font-medium">Date</th>
                  <th scope="col" class="py-2 font-medium">Description</th>
                  <th scope="col" class="py-2 text-right font-medium">Amount</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="charge in charges" :key="charge.id" class="border-b border-brand-line last:border-0">
                  <td class="py-2 text-ink/80">{{ shortDate(charge.date) }}</td>
                  <td class="py-2 text-ink">
                    {{ charge.description || charge.type }}
                    <span v-if="charge.undone" class="ml-2 text-xs text-muted">(reversed)</span>
                  </td>
                  <td class="py-2 text-right text-ink">{{ money(charge.total) }}</td>
                </tr>
                <tr v-if="!charges.length">
                  <td colspan="3" class="py-4 text-center text-muted">No charges.</td>
                </tr>
              </tbody>
            </table>
          </section>

          <section>
            <h4 class="text-xs text-muted">Payments</h4>
            <table class="mt-2 w-full text-left">
              <thead class="text-xs text-muted">
                <tr class="border-b border-brand-line">
                  <th scope="col" class="py-2 font-medium">Date</th>
                  <th scope="col" class="py-2 font-medium">Mode</th>
                  <th scope="col" class="py-2 font-medium">Reference</th>
                  <th scope="col" class="py-2 text-right font-medium">Amount</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="payment in payments" :key="payment.id" class="border-b border-brand-line last:border-0">
                  <td class="py-2 text-ink/80">{{ shortDate(payment.date) }}</td>
                  <td class="py-2 text-ink">
                    {{ payment.kind === 'Billed to Account' ? `Billed to ${payment.mode}` : payment.mode }}
                    <span v-if="payment.undone" class="ml-2 text-xs text-muted">(reversed)</span>
                  </td>
                  <td class="py-2 text-muted">{{ payment.reference || '—' }}</td>
                  <td class="py-2 text-right text-ink">{{ money(payment.amount) }}</td>
                </tr>
                <tr v-if="!payments.length">
                  <td colspan="4" class="py-4 text-center text-muted">No payments.</td>
                </tr>
              </tbody>
            </table>
          </section>

          <dl class="ml-auto grid max-w-xs grid-cols-2 gap-x-6 gap-y-2">
            <dt class="text-muted">Charges</dt>
            <dd class="text-right text-ink">{{ money(folio.totals.charges) }}</dd>
            <dt class="text-muted">Tax included</dt>
            <dd class="text-right text-ink">{{ money(folio.totals.tax) }}</dd>
            <dt class="font-semibold text-ink">Total</dt>
            <dd class="text-right font-semibold text-ink">{{ money(folio.totals.grand_total) }}</dd>
            <dt class="text-muted">Paid</dt>
            <dd class="text-right text-ink">{{ money(folio.totals.payments) }}</dd>
            <dt class="font-semibold text-ink">{{ folio.totals.balance < 0 ? 'Owed to guest' : 'Balance' }}</dt>
            <dd class="text-right font-semibold" :class="folio.totals.balance > 0 ? 'text-red-700' : 'text-ink'">
              {{ money(Math.abs(folio.totals.balance)) }}
            </dd>
          </dl>
        </div>

        <p v-else-if="loading" class="py-12 text-center text-sm text-muted">Loading receipt…</p>
      </div>

      <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4 print:hidden">
        <button
          type="button"
          :disabled="!folio"
          class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
          @click="printReceipt"
        >
          <Icon name="print" /> Print
        </button>
        <button data-tour="fd.receipt.close" type="button" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark" @click="emit('close')">Close</button>
      </footer>
    </div>
  </div>
</template>

<style>
/* Only while a receipt is open: this style stays loaded, and other pages must still print. */
@media print {
  body:has(#folio-receipt) * {
    visibility: hidden;
  }

  body #folio-receipt,
  body #folio-receipt * {
    visibility: visible;
  }

  #folio-receipt {
    position: absolute;
    left: 0;
    top: 0;
    width: 100%;
  }
}
</style>
