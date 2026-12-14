<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import { can } from '@/lib/session'
import { MODES_NEEDING_REFERENCE, PAYMENT_MODES, requestKey, type DepositSummary } from '@/lib/reservation-detail'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface FolioRow {
  id: number
  number: string
  guest: string
  status: string
  reservation_id: number | null
  total: number
  paid: number
  balance: number
}

interface Charge {
  id: number
  date: string
  type: string
  /** Charge, or a correction: Void, Reversal or Adjustment. */
  entry: string
  description: string
  amount: number
  vat_rate: number | null
  gst: number
  total: number
  tax_inclusive: boolean
  voided: boolean
  undone: boolean
  corrects: number | null
  reason: string | null
}

interface Payment {
  id: number
  date: string
  kind: string
  mode: string
  reference: string
  amount: number
  voided: boolean
  undone: boolean
  corrects: number | null
  reason: string | null
  from_deposit: boolean
  legacy_deposit: boolean
  moved_to_deposit: boolean
}

interface FolioDetail {
  id: number
  number: string
  status: string
  guest: string
  reservation: {
    ref: string
    status: string
    room: string
    arrival: string
    departure: string
    nights: number
    adults: number
  } | null
  charges: Charge[]
  payments: Payment[]
  totals: { charges: number; tax: number; grand_total: number; payments: number; balance: number }
  deposit: DepositSummary | null
}

// Charge types and payment choices the server accepts.
const CHARGE_TYPES = ['Food & Beverage', 'Minibar', 'Laundry', 'Spa', 'Taxi', 'Early Check-in', 'Late Checkout', 'Early Departure', 'Cleaning Fee', 'Extra Guests', 'Pet Charge', 'Stolen / Damaged Items', 'Misc']
// Security deposits are not payments: they are collected and settled from the reservation's deposit panel.
const PAYMENT_KINDS = ['Payment', 'Advance']

const inputClass =
  'mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30'
const disabledButton =
  'rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

const route = useRoute()
const router = useRouter()

const folios = ref<FolioRow[]>([])
const detail = ref<FolioDetail | null>(null)
const currency = ref('PHP')
const loaded = ref(false)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})

const chargeForm = ref({ charge_type: 'Food & Beverage', description: '', amount: '', is_alcohol: false })
const paymentForm = ref({ mode: 'Cash', payment_kind: 'Payment', amount: '', reference: '' })
const refundForm = ref({ mode: 'Cash', amount: '', reference: '', reason: '', money_returned: false })

// One key per submission, renewed after success, so a double click or a retry after a timeout posts once.
const chargeKey = ref(requestKey())
const paymentKey = ref(requestKey())
const refundKey = ref(requestKey())

/** The correction being entered: undo a payment, undo a charge, or allow part of a charge. */
type Correction = { kind: 'payment' | 'charge' | 'adjust'; id: number; label: string; amount: string; reason: string }
const correction = ref<Correction | null>(null)

const canPost = computed(() => can('folio.post'))
const canRefund = computed(() => can('folio.refund'))
const canAdjust = computed(() => can('folio.adjust'))
const paymentNeedsReference = computed(() => MODES_NEEDING_REFERENCE.includes(paymentForm.value.mode))
const refundNeedsReference = computed(() => MODES_NEEDING_REFERENCE.includes(refundForm.value.mode))
const owedToGuest = computed(() => Math.max(-(detail.value?.totals.balance ?? 0), 0))
const isOpen = computed(() => detail.value?.status === 'Open')
const hasLegacyDeposit = computed(() => detail.value?.payments.some((p) => p.legacy_deposit) ?? false)

const selectedFolioId = computed(() => (typeof route.query.folio === 'string' ? Number(route.query.folio) : null))

const canPostCharge = computed(() => chargeForm.value.description.trim() !== '' && Number(chargeForm.value.amount) > 0)
const canRecordPayment = computed(
  () => Number(paymentForm.value.amount) > 0 && (!paymentNeedsReference.value || paymentForm.value.reference.trim() !== ''),
)
const canRecordRefund = computed(
  () =>
    Number(refundForm.value.amount) > 0 &&
    Number(refundForm.value.amount) <= owedToGuest.value &&
    refundForm.value.reason.trim() !== '' &&
    refundForm.value.money_returned &&
    (!refundNeedsReference.value || refundForm.value.reference.trim() !== ''),
)

/** A struck-through row is one that no longer counts: voided, or undone by a later correction. */
function isStruck(row: { voided: boolean; undone: boolean }): boolean {
  return row.voided || row.undone
}

function chargeLabel(charge: Charge): string {
  if (charge.entry === 'Void') return 'Void'
  if (charge.entry === 'Reversal') return 'Reversal'
  if (charge.entry === 'Adjustment') return 'Allowance'
  if (charge.voided) return 'Voided'
  if (charge.undone) return 'Reversed'
  return ''
}

function paymentLabel(payment: Payment): string {
  if (payment.voided) return 'Voided'
  if (payment.undone) return 'Reversed'
  if (payment.legacy_deposit) return 'Old deposit entry'
  if (payment.moved_to_deposit) return 'Moved to deposit ledger'
  if (payment.from_deposit) return 'From deposit'
  return ''
}

function canUndoCharge(charge: Charge): boolean {
  return canAdjust.value && isOpen.value && charge.entry === 'Charge' && !isStruck(charge) && charge.total > 0
}

function canUndoPayment(payment: Payment): boolean {
  return (
    canAdjust.value &&
    isOpen.value &&
    !isStruck(payment) &&
    payment.corrects === null &&
    !payment.from_deposit &&
    !payment.legacy_deposit &&
    ['Payment', 'Advance', 'Refund'].includes(payment.kind)
  )
}

function startCorrection(kind: Correction['kind'], id: number, label: string) {
  correction.value = { kind, id, label, amount: '', reason: '' }
  error.value = ''
  errors.value = {}
}

async function saveCorrection() {
  const c = correction.value
  if (!detail.value || workingProperty.id === null || c === null || c.reason.trim() === '') return
  if (c.kind === 'adjust' && !(Number(c.amount) > 0)) return
  saving.value = true
  error.value = ''
  errors.value = {}
  const base = `/properties/${workingProperty.id}/folios/${detail.value.id}`
  try {
    const url =
      c.kind === 'payment'
        ? `${base}/payments/${c.id}/reverse`
        : c.kind === 'charge'
          ? `${base}/charges/${c.id}/reverse`
          : `${base}/charges/${c.id}/adjust`
    const body = c.kind === 'adjust' ? { amount: Number(c.amount), reason: c.reason.trim() } : { reason: c.reason.trim() }
    const res = await api.post<{ data: FolioDetail }>(url, body)
    detail.value = res.data.data
    correction.value = null
    await loadFolioList()
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function recordRefund() {
  if (!detail.value || workingProperty.id === null || !canRecordRefund.value) return
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: FolioDetail }>(
      `/properties/${workingProperty.id}/folios/${detail.value.id}/refunds`,
      {
        mode: refundForm.value.mode,
        amount: Number(refundForm.value.amount),
        reference: refundForm.value.reference.trim() || null,
        reason: refundForm.value.reason.trim(),
        money_returned: refundForm.value.money_returned,
      },
      { headers: { 'Idempotency-Key': refundKey.value } },
    )
    detail.value = res.data.data
    refundForm.value = { ...refundForm.value, amount: '', reference: '', reason: '', money_returned: false }
    refundKey.value = requestKey()
    await loadFolioList()
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

function money(amount: number): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency: currency.value }).format(amount)
}

function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

function openFolio(folio: FolioRow) {
  router.push({ query: { folio: String(folio.id) } })
}

function closeFolio() {
  router.push({ query: {} })
}

async function loadFolioList() {
  if (workingProperty.id === null) return
  const res = await api.get<{ data: FolioRow[] }>(`/properties/${workingProperty.id}/folios`)
  folios.value = res.data.data
}

async function loadDetail(id: number) {
  if (workingProperty.id === null) return
  const res = await api.get<{ data: FolioDetail }>(`/properties/${workingProperty.id}/folios/${id}`)
  detail.value = res.data.data
}

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  error.value = ''

  try {
    const [, summaryRes] = await Promise.all([
      loadFolioList(),
      api.get<{ data: HotelSummary }>(`/properties/${workingProperty.id}/summary`),
    ])
    currency.value = summaryRes.data.data.property.currency
    if (selectedFolioId.value !== null) await loadDetail(selectedFolioId.value)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
    loaded.value = true
  }
}

// Posting returns the updated folio. The list is refreshed so the table totals match.
async function postCharge() {
  if (!detail.value || workingProperty.id === null || !canPostCharge.value) return
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: FolioDetail }>(
      `/properties/${workingProperty.id}/folios/${detail.value.id}/charges`,
      {
        charge_type: chargeForm.value.charge_type,
        description: chargeForm.value.description.trim(),
        amount: Number(chargeForm.value.amount),
        is_alcohol: chargeForm.value.is_alcohol,
      },
      { headers: { 'Idempotency-Key': chargeKey.value } },
    )
    detail.value = res.data.data
    chargeForm.value = { ...chargeForm.value, description: '', amount: '', is_alcohol: false }
    chargeKey.value = requestKey()
    await loadFolioList()
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function recordPayment() {
  if (!detail.value || workingProperty.id === null || !canRecordPayment.value) return
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: FolioDetail }>(
      `/properties/${workingProperty.id}/folios/${detail.value.id}/payments`,
      {
        mode: paymentForm.value.mode,
        payment_kind: paymentForm.value.payment_kind,
        amount: Number(paymentForm.value.amount),
        reference: paymentForm.value.reference.trim() || null,
      },
      { headers: { 'Idempotency-Key': paymentKey.value } },
    )
    detail.value = res.data.data
    paymentForm.value = { ...paymentForm.value, amount: '', reference: '' }
    paymentKey.value = requestKey()
    await loadFolioList()
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

watch(selectedFolioId, (id) => {
  errors.value = {}
  correction.value = null
  error.value = ''
  if (id === null) {
    detail.value = null
    return
  }
  loadDetail(id).catch((e) => (error.value = errorMessage(e)))
})

watch(() => workingProperty.id, load)
onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <!-- Folio -->
  <template v-if="selectedFolioId !== null">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <button type="button" class="inline-flex items-center gap-2 text-sm text-muted hover:text-ink" @click="closeFolio">
        <Icon name="chevron-left" /> Billing
      </button>
      <div class="flex flex-wrap gap-2">
        <button
          v-for="action in ['Split folio', 'Bill each guest', 'Change company', 'Proforma', 'Advance bill']"
          :key="action"
          type="button"
          disabled
          title="Not built yet"
          :class="disabledButton"
        >
          {{ action }}
        </button>
        <button type="button" disabled title="Not built yet" class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
          Close &amp; generate invoice
        </button>
      </div>
    </div>

    <p v-if="!detail" class="mt-4 rounded-sm bg-white p-10 text-center text-sm text-muted ring-1 ring-brand-line">
      {{ loaded && !loading ? 'This folio was not found.' : 'Loading folio…' }}
    </p>

    <template v-else>
      <section class="mt-4 rounded-sm bg-white p-6 ring-1 ring-brand-line">
        <div class="flex flex-wrap items-start justify-between gap-6">
          <div>
            <p class="text-xs uppercase tracking-wider text-muted">Guest folio</p>
            <h1 class="mt-1 text-lg font-semibold text-ink">{{ detail.guest }}</h1>
            <p class="mt-1 font-mono text-sm text-muted">{{ detail.number }}</p>
            <span class="mt-2 inline-block rounded-full bg-amber-50 px-2 py-1 text-xs font-medium text-amber-800 ring-1 ring-amber-200">
              {{ detail.status }}
            </span>
          </div>

          <dl v-if="detail.reservation" class="grid grid-cols-2 gap-x-8 gap-y-2 text-sm sm:grid-cols-3">
            <div>
              <dt class="text-xs text-muted">Room</dt>
              <dd class="text-ink">{{ detail.reservation.room }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Stay</dt>
              <dd class="text-ink">{{ shortDate(detail.reservation.arrival) }} → {{ shortDate(detail.reservation.departure) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Nights · adults</dt>
              <dd class="text-ink">{{ detail.reservation.nights }} · {{ detail.reservation.adults }}</dd>
            </div>
          </dl>
        </div>

        <div class="mt-6 overflow-x-auto">
          <table class="w-full min-w-[40rem] text-left text-sm">
            <thead class="text-xs uppercase tracking-wider text-muted">
              <tr class="border-b border-brand-line">
                <th scope="col" class="px-3 py-2 font-medium">Date</th>
                <th scope="col" class="px-3 py-2 font-medium">Item</th>
                <th scope="col" class="px-3 py-2 text-right font-medium">Amount</th>
                <th scope="col" class="px-3 py-2 text-right font-medium">VAT</th>
                <th scope="col" class="px-3 py-2 text-right font-medium">Total</th>
                <th v-if="canAdjust" scope="col" class="px-3 py-2"><span class="sr-only">Corrections</span></th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="charge in detail.charges"
                :key="charge.id"
                class="border-b border-brand-line last:border-0"
                :class="isStruck(charge) ? 'text-muted line-through' : ''"
              >
                <td class="px-3 py-2 text-muted">{{ shortDate(charge.date) }}</td>
                <td class="px-3 py-2 text-ink">
                  <span class="font-medium">{{ charge.type }}</span>
                  <span v-if="charge.description" class="text-muted"> · {{ charge.description }}</span>
                  <span v-if="chargeLabel(charge)" class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700 no-underline">
                    {{ chargeLabel(charge) }}
                  </span>
                  <span v-if="charge.reason" class="block text-xs text-muted">Reason: {{ charge.reason }}</span>
                </td>
                <td class="px-3 py-2 text-right text-ink">{{ money(charge.amount) }}</td>
                <td class="px-3 py-2 text-right text-muted">
                  {{ money(charge.gst) }}
                  <span v-if="charge.vat_rate !== null" class="block text-xs">{{ charge.vat_rate }}%{{ charge.tax_inclusive ? ' incl.' : '' }}</span>
                </td>
                <td class="px-3 py-2 text-right font-semibold text-ink">{{ money(charge.total) }}</td>
                <td v-if="canAdjust" class="px-3 py-2 text-right whitespace-nowrap">
                  <template v-if="canUndoCharge(charge)">
                    <button type="button" class="text-xs text-brand hover:underline" @click="startCorrection('charge', charge.id, `${charge.type} ${money(charge.total)}`)">Undo</button>
                    <button type="button" class="ml-2 text-xs text-brand hover:underline" @click="startCorrection('adjust', charge.id, `${charge.type} ${money(charge.total)}`)">Allow part</button>
                  </template>
                </td>
              </tr>
              <tr v-if="!detail.charges.length">
                <td :colspan="canAdjust ? 6 : 5" class="px-3 py-8 text-center text-sm text-muted">No charges yet.</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="mt-6 flex flex-col items-end gap-1 text-sm">
          <p class="text-muted">Charges: <span class="text-ink">{{ money(detail.totals.charges) }}</span></p>
          <p class="text-muted">Tax: <span class="text-ink">{{ money(detail.totals.tax) }}</span></p>
          <p class="text-base font-semibold text-ink">Grand total: {{ money(detail.totals.grand_total) }}</p>
          <p class="text-muted">Paid: <span class="text-ink">{{ money(detail.totals.payments) }}</span></p>
          <p class="font-semibold" :class="detail.totals.balance > 0 ? 'text-amber-700' : 'text-emerald-700'">
            Balance: {{ money(detail.totals.balance) }}
          </p>
          <p v-if="detail.deposit && detail.deposit.held > 0" class="text-muted">
            Security deposit held apart: <span class="text-ink">{{ money(detail.deposit.held) }}</span>
          </p>
        </div>

        <p v-if="hasLegacyDeposit" class="mt-4 rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
          This bill has a security deposit recorded as a payment before deposits had their own ledger. It still counts toward
          the balance until it is reviewed and moved to the deposit ledger.
        </p>

        <form
          v-if="correction"
          class="mt-6 grid gap-3 rounded-xs bg-gray-50 p-4 ring-1 ring-brand-line sm:grid-cols-3"
          @submit.prevent="saveCorrection"
        >
          <p class="text-sm font-medium text-ink sm:col-span-3">
            {{ correction.kind === 'adjust' ? 'Allow part of' : 'Undo' }} {{ correction.label }}
            <span class="block text-xs font-normal text-muted">
              {{
                correction.kind === 'adjust'
                  ? 'An allowance posts a credit against this charge at its original VAT rate. The charge itself stays on the bill.'
                  : 'A correction entry is added; the original stays on the bill, struck through. Same business day it is a void, later a reversal.'
              }}
            </span>
          </p>
          <label v-if="correction.kind === 'adjust'" class="block text-sm font-medium text-ink">
            Amount to allow
            <input v-model="correction.amount" type="number" min="0.01" step="0.01" :class="inputClass" />
            <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
          </label>
          <label class="block text-sm font-medium text-ink" :class="correction.kind === 'adjust' ? 'sm:col-span-2' : 'sm:col-span-3'">
            Reason
            <input v-model="correction.reason" maxlength="500" :class="inputClass" />
            <span v-if="errors.reason" class="mt-1 block text-xs text-red-700">{{ errors.reason }}</span>
          </label>
          <div class="flex gap-2 sm:col-span-3">
            <button
              type="submit"
              :disabled="saving || correction.reason.trim() === '' || (correction.kind === 'adjust' && !(Number(correction.amount) > 0))"
              class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
            >
              {{ saving ? 'Saving…' : 'Save correction' }}
            </button>
            <button type="button" :class="disabledButton" @click="correction = null">Cancel</button>
          </div>
        </form>

        <div v-if="detail.payments.length" class="mt-6">
          <h2 class="text-xs uppercase tracking-wider text-muted">Payments</h2>
          <ul class="mt-2 divide-y divide-brand-line text-sm">
            <li v-for="payment in detail.payments" :key="payment.id" class="flex items-center justify-between gap-4 py-2">
              <span class="text-muted" :class="isStruck(payment) ? 'line-through' : ''">
                {{ shortDate(payment.date) }} · <span class="text-ink">{{ payment.mode }}</span>
                <span class="ml-1 rounded-full bg-brand-soft px-2 py-0.5 text-xs text-brand">{{ payment.kind }}</span>
                <span v-if="paymentLabel(payment)" class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">{{ paymentLabel(payment) }}</span>
                <span v-if="payment.reference"> · {{ payment.reference }}</span>
                <span v-if="payment.reason" class="block text-xs">Reason: {{ payment.reason }}</span>
              </span>
              <span class="flex items-center gap-3">
                <button
                  v-if="canUndoPayment(payment)"
                  type="button"
                  class="text-xs text-brand hover:underline"
                  @click="startCorrection('payment', payment.id, `${payment.kind} ${money(payment.amount)}`)"
                >
                  Undo
                </button>
                <span class="font-semibold" :class="isStruck(payment) ? 'text-muted line-through' : 'text-ink'">{{ money(payment.amount) }}</span>
              </span>
            </li>
          </ul>
        </div>
      </section>

      <p v-if="isOpen && !canPost" class="mt-4 rounded-xs bg-gray-50 p-3 text-sm text-muted ring-1 ring-brand-line">
        You can view this bill. Posting charges and payments needs the folio posting permission.
      </p>

      <div v-if="isOpen && canPost" class="mt-4 grid gap-4 lg:grid-cols-2">
        <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <h2 class="text-sm font-semibold text-ink">Post a charge</h2>
          <form class="mt-4 grid gap-4 sm:grid-cols-2" @submit.prevent="postCharge">
            <label class="block text-sm font-medium text-ink">
              Charge type
              <select v-model="chargeForm.charge_type" :class="inputClass">
                <option v-for="type in CHARGE_TYPES" :key="type">{{ type }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink">
              Amount
              <input v-model="chargeForm.amount" type="number" min="0.01" step="0.01" :class="inputClass" />
              <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Description
              <input v-model="chargeForm.description" maxlength="255" placeholder="e.g. Dinner for two" :class="inputClass" />
              <span v-if="errors.description" class="mt-1 block text-xs text-red-700">{{ errors.description }}</span>
            </label>
            <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2">
              <input v-model="chargeForm.is_alcohol" type="checkbox" class="h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30" />
              Contains alcohol
            </label>
            <div class="sm:col-span-2">
              <button
                type="submit"
                :disabled="saving || !canPostCharge"
                class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
              >
                {{ saving ? 'Posting…' : 'Post charge' }}
              </button>
            </div>
          </form>
        </section>

        <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
          <h2 class="text-sm font-semibold text-ink">Record a payment</h2>
          <form class="mt-4 grid gap-4 sm:grid-cols-2" @submit.prevent="recordPayment">
            <label class="block text-sm font-medium text-ink">
              Mode
              <select v-model="paymentForm.mode" :class="inputClass">
                <option v-for="mode in PAYMENT_MODES" :key="mode">{{ mode }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink">
              Kind
              <select v-model="paymentForm.payment_kind" :class="inputClass">
                <option v-for="kind in PAYMENT_KINDS" :key="kind">{{ kind }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink">
              Amount
              <input v-model="paymentForm.amount" type="number" min="0.01" step="0.01" :class="inputClass" />
              <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
            </label>
            <label class="block text-sm font-medium text-ink">
              Reference {{ paymentNeedsReference ? `(required for ${paymentForm.mode})` : '(optional)' }}
              <input v-model="paymentForm.reference" maxlength="255" :class="inputClass" />
              <span v-if="errors.reference" class="mt-1 block text-xs text-red-700">{{ errors.reference }}</span>
            </label>
            <div class="sm:col-span-2">
              <button
                type="submit"
                :disabled="saving || !canRecordPayment"
                class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
              >
                {{ saving ? 'Recording…' : 'Record payment' }}
              </button>
            </div>
          </form>
        </section>
      </div>

      <section v-if="isOpen && canRefund && owedToGuest > 0" class="mt-4 rounded-sm bg-white p-6 ring-1 ring-brand-line">
        <h2 class="text-sm font-semibold text-ink">Refund the guest</h2>
        <p class="mt-1 text-xs text-muted">
          The guest has paid {{ money(owedToGuest) }} more than the bill. Record the refund only once the money has actually been
          returned. Nothing is refunded automatically.
        </p>
        <form class="mt-4 grid gap-4 sm:grid-cols-2" @submit.prevent="recordRefund">
          <label class="block text-sm font-medium text-ink">
            Returned by
            <select v-model="refundForm.mode" :class="inputClass">
              <option v-for="mode in PAYMENT_MODES" :key="mode">{{ mode }}</option>
            </select>
          </label>
          <label class="block text-sm font-medium text-ink">
            Amount
            <input v-model="refundForm.amount" type="number" min="0.01" :max="owedToGuest" step="0.01" :class="inputClass" />
            <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
          </label>
          <label class="block text-sm font-medium text-ink">
            Reference {{ refundNeedsReference ? `(required for ${refundForm.mode})` : '(optional)' }}
            <input v-model="refundForm.reference" maxlength="255" :class="inputClass" />
            <span v-if="errors.reference" class="mt-1 block text-xs text-red-700">{{ errors.reference }}</span>
          </label>
          <label class="block text-sm font-medium text-ink">
            Reason
            <input v-model="refundForm.reason" maxlength="500" :class="inputClass" />
            <span v-if="errors.reason" class="mt-1 block text-xs text-red-700">{{ errors.reason }}</span>
          </label>
          <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2">
            <input v-model="refundForm.money_returned" type="checkbox" class="h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30" />
            The money has been returned to the guest
          </label>
          <span v-if="errors.money_returned" class="block text-xs text-red-700 sm:col-span-2">{{ errors.money_returned }}</span>
          <div class="sm:col-span-2">
            <button
              type="submit"
              :disabled="saving || !canRecordRefund"
              class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
            >
              {{ saving ? 'Recording…' : 'Record refund' }}
            </button>
          </div>
        </form>
      </section>
    </template>
  </template>

  <!-- Billing overview -->
  <template v-else>
    <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h2 class="text-sm font-semibold text-ink">Night Audit</h2>
          <p class="mt-1 text-xs text-muted">
            Clear what is open, post room and tax, roll the business date and print the audit pack. Runs automatically every night at the time set in Settings.
          </p>
        </div>
        <RouterLink
          to="/front-desk/night-audit"
          class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
        >
          <Icon name="moon" /> Open Night Audit
        </RouterLink>
      </div>
    </section>

    <section class="mt-4 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h2 class="text-sm font-semibold text-ink">Cashier till</h2>
          <p class="mt-1 text-xs text-muted">Open your till, reconcile cash and close the session under Finance → Cashier. Collections live there now.</p>
        </div>
        <button type="button" disabled title="Cashier till is not built yet" :class="disabledButton">Open My Till</button>
      </div>
    </section>

    <section class="mt-4 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-baseline justify-between gap-4">
        <h2 class="text-sm font-semibold text-ink">Folios</h2>
        <p class="text-xs text-muted">Click a folio to post charges and record payments.</p>
      </div>

      <div class="mt-4 overflow-x-auto">
        <table class="w-full min-w-[44rem] text-left text-sm">
          <thead class="text-xs uppercase tracking-wider text-muted">
            <tr class="border-b border-brand-line">
              <th scope="col" class="px-3 py-3 font-medium">Folio</th>
              <th scope="col" class="px-3 py-3 font-medium">Guest</th>
              <th scope="col" class="px-3 py-3 font-medium">Status</th>
              <th scope="col" class="px-3 py-3 text-right font-medium">Total</th>
              <th scope="col" class="px-3 py-3 text-right font-medium">Paid</th>
              <th scope="col" class="px-3 py-3 text-right font-medium">Balance</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="folio in folios"
              :key="folio.id"
              class="cursor-pointer border-b border-brand-line last:border-0 hover:bg-brand-soft"
              tabindex="0"
              @click="openFolio(folio)"
              @keydown.enter="openFolio(folio)"
            >
              <td class="px-3 py-3 font-semibold text-ink">{{ folio.number }}</td>
              <td class="px-3 py-3 text-ink">{{ folio.guest }}</td>
              <td class="px-3 py-3">
                <span
                  class="rounded-full px-2 py-1 text-xs font-medium ring-1"
                  :class="folio.status === 'Open' ? 'bg-amber-50 text-amber-800 ring-amber-200' : 'bg-gray-100 text-gray-700 ring-gray-200'"
                >
                  {{ folio.status }}
                </span>
              </td>
              <td class="px-3 py-3 text-right text-ink">{{ money(folio.total) }}</td>
              <td class="px-3 py-3 text-right text-ink">{{ money(folio.paid) }}</td>
              <td class="px-3 py-3 text-right font-semibold" :class="folio.balance > 0 ? 'text-amber-700' : 'text-emerald-700'">
                {{ money(folio.balance) }}
              </td>
            </tr>
            <tr v-if="!folios.length">
              <td colspan="6" class="px-3 py-12 text-center text-sm text-muted">
                {{ !loaded || loading ? 'Loading folios…' : 'No folios yet. A folio opens when a guest books a stay.' }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </template>
</template>
