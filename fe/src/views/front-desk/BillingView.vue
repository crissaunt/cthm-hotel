<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { can } from '@/lib/session'
import { MODES_NEEDING_REFERENCE, PAYMENT_MODES, requestKey, type DepositSummary } from '@/lib/reservation-detail'
import type { StayPayer } from '@/lib/billing-accounts'
import Icon from '@/components/Icon.vue'
import Spinner from '@/components/Spinner.vue'
import TablePager from '@/components/TablePager.vue'
import CashboxNotice from '@/components/CashboxNotice.vue'

interface FolioRow {
  id: number
  number: string
  guest: string
  status: string
  reservation_id: number | null
  stay_status: string | null
  arrival: string | null
  departure: string | null
  room_number: string | null
  room_type: string | null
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
  payer: StayPayer | null
  /** What the guest still has to pay for the whole stay, nights not yet on the bill included. */
  left_to_pay?: number
}

// Charge types and payment choices the server accepts.
const CHARGE_TYPES = ['Food & Beverage', 'Minibar', 'Laundry', 'Spa', 'Taxi', 'Early Check-in', 'Late Checkout', 'Early Departure', 'Cleaning Fee', 'Extra Guests', 'Pet Charge', 'Stolen / Damaged Items', 'Misc']
// Security deposits are not payments: they are collected and settled from the reservation's deposit panel.
const PAYMENT_KINDS = ['Payment', 'Advance']

const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30'
const primaryButton =
  'rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50'

const route = useRoute()
const router = useRouter()

const folios = ref<FolioRow[]>([])
const detail = ref<FolioDetail | null>(null)
const currency = computed(() => workingProperty.list.find((property) => property.id === workingProperty.id)?.currency ?? 'PHP')
// True once the list has been read, so a failed load does not show every group as zero.
const loaded = ref(false)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})

const emptyCharge = () => ({ charge_type: 'Food & Beverage', description: '', amount: '', is_alcohol: false })
const emptyPayment = () => ({ mode: 'Cash', payment_kind: 'Payment', amount: '', reference: '' })
const emptyRefund = () => ({ mode: 'Cash', amount: '', reference: '', reason: '', money_returned: false })
const chargeForm = ref(emptyCharge())
const paymentForm = ref(emptyPayment())
const refundForm = ref(emptyRefund())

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
// An account that pays for the room settles its share at check-out, so the guest owes the rest.
const accountPays = computed(() => {
  const payer = detail.value?.payer
  return payer != null && payer.kind !== 'guest' && !payer.billed
})
const guestOwes = computed(() => (accountPays.value ? (detail.value?.payer?.guest_owes ?? 0) : (detail.value?.totals.balance ?? 0)))

// One form at a time beside the bill.
type Action = 'payment' | 'charge' | 'refund'
// A link from another screen can open the bill on the charge form with ?action=charge.
const firstAction = (): Action => (route.query.action === 'charge' ? 'charge' : 'payment')
const action = ref<Action>(firstAction())
const actions = computed(() => {
  const list: { key: Action; label: string }[] = []
  if (canPost.value) list.push({ key: 'payment', label: 'Take payment' }, { key: 'charge', label: 'Add charge' })
  if (canRefund.value && owedToGuest.value > 0) list.push({ key: 'refund', label: 'Refund' })
  return list
})
// The refund form goes away once nothing is owed to the guest, and staff who may only refund start on it.
watch(actions, (list) => {
  if (!list.some((item) => item.key === action.value)) action.value = list[0]?.key ?? 'payment'
})

function chooseAction(key: Action) {
  action.value = key
  error.value = ''
  errors.value = {}
}

interface LedgerLine {
  key: string
  date: string
  firstOfDay: boolean
  title: string
  text: string
  label: string
  vat: string
  reason: string | null
  struck: boolean
  charge: Charge | null
  payment: Payment | null
  balance: number
}

function vatText(charge: Charge): string {
  if (charge.gst === 0) return ''
  const rate = charge.vat_rate !== null ? ` (${charge.vat_rate}%)` : ''
  return `${money(charge.amount)} plus ${money(charge.gst)} VAT${rate}${charge.tax_inclusive ? ', included in the price' : ''}`
}

// Every line of the bill in date order, charges before payments on the same day, with the balance after each one.
// Corrected lines still count, because the correction below them takes the amount off again. A deposit moved to its own
// ledger does not count. If the sum ever differs from the server's balance, the running balance is not shown.
const ledger = computed<{ lines: LedgerLine[]; hasBalance: boolean }>(() => {
  const bill = detail.value
  if (!bill) return { lines: [], hasBalance: false }

  const entries = [
    ...bill.charges.map((charge) => ({ date: charge.date, charge, payment: null })),
    ...bill.payments.map((payment) => ({ date: payment.date, charge: null, payment })),
  ].sort((a, b) => a.date.localeCompare(b.date))

  let cents = 0
  let day = ''
  const lines = entries.map(({ date, charge, payment }): LedgerLine => {
    if (charge) cents += Math.round(charge.total * 100)
    if (payment && !payment.moved_to_deposit) cents -= Math.round(payment.amount * 100)
    const firstOfDay = date !== day
    day = date
    const line = { date, firstOfDay, balance: cents / 100 }
    if (charge) {
      return { ...line, key: `charge-${charge.id}`, title: charge.type, text: readableText(charge.description), label: chargeLabel(charge), vat: vatText(charge), reason: charge.reason, struck: isStruck(charge), charge, payment: null }
    }
    const paid = payment as Payment
    return { ...line, key: `payment-${paid.id}`, title: `${paid.kind}, ${paid.mode}`, text: paid.reference ? `Reference ${paid.reference}` : '', label: paymentLabel(paid), vat: '', reason: paid.reason, struck: isStruck(paid), charge: null, payment: paid }
  })

  return { lines, hasBalance: cents === Math.round(bill.totals.balance * 100) }
})

// An open bill with no lines owes nothing yet, which is not the same as being paid.
const nothingPosted = computed(() => isOpen.value && ledger.value.lines.length === 0)
const hasLegacyDeposit = computed(() => detail.value?.payments.some((p) => p.legacy_deposit) ?? false)

const selectedFolioId = computed(() => (typeof route.query.folio === 'string' ? Number(route.query.folio) : null))

const canPostCharge = computed(() => chargeForm.value.description.trim() !== '' && Number(chargeForm.value.amount) > 0)
// How much of the typed amount is more than the guest has left to pay for the whole stay.
const paymentExtra = computed(() => {
  const left = detail.value?.left_to_pay
  return left === undefined ? 0 : Math.max(Math.round((Number(paymentForm.value.amount) - Math.max(left, 0)) * 100) / 100, 0)
})
const extraOnPurpose = ref(false)
watch(
  () => paymentForm.value.amount,
  () => {
    extraOnPurpose.value = false
  },
)
const canRecordPayment = computed(
  () => Number(paymentForm.value.amount) > 0 && (paymentExtra.value === 0 || extraOnPurpose.value) && (!paymentNeedsReference.value || paymentForm.value.reference.trim() !== ''),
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
  nextTick(() => document.getElementById(kind === 'adjust' ? 'correction-amount' : 'correction-reason')?.focus())
}

async function saveCorrection() {
  const c = correction.value
  if (!detail.value || workingProperty.id === null || c === null || c.reason.trim() === '') return
  if (c.kind === 'adjust' && !(Number(c.amount) > 0)) return
  const folioId = detail.value.id
  saving.value = true
  error.value = ''
  errors.value = {}
  const base = `/properties/${workingProperty.id}/folios/${folioId}`
  try {
    const url =
      c.kind === 'payment'
        ? `${base}/payments/${c.id}/reverse`
        : c.kind === 'charge'
          ? `${base}/charges/${c.id}/reverse`
          : `${base}/charges/${c.id}/adjust`
    const body = c.kind === 'adjust' ? { amount: Number(c.amount), reason: c.reason.trim() } : { reason: c.reason.trim() }
    const res = await api.post<{ data: FolioDetail }>(url, body)
    if (showSaved(folioId, res.data.data)) correction.value = null
    await refreshList()
  } catch (e) {
    showFailed(folioId, e)
  } finally {
    saving.value = false
  }
}

async function recordRefund() {
  if (!detail.value || workingProperty.id === null || !canRecordRefund.value) return
  const folioId = detail.value.id
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: FolioDetail }>(
      `/properties/${workingProperty.id}/folios/${folioId}/refunds`,
      {
        mode: refundForm.value.mode,
        amount: Number(refundForm.value.amount),
        reference: refundForm.value.reference.trim() || null,
        reason: refundForm.value.reason.trim(),
        money_returned: refundForm.value.money_returned,
      },
      { headers: { 'Idempotency-Key': refundKey.value } },
    )
    if (showSaved(folioId, res.data.data)) {
      refundForm.value = { ...refundForm.value, amount: '', reference: '', reason: '', money_returned: false }
      refundKey.value = requestKey()
    }
    await refreshList()
  } catch (e) {
    showFailed(folioId, e)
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

// The night audit writes the date into a room night's description as 2026-11-27.
function readableText(text: string): string {
  return text.replace(/\d{4}-\d{2}-\d{2}/g, (date) => shortDate(date))
}

function plural(count: number, word: string): string {
  return `${count} ${word}${count === 1 ? '' : 's'}`
}

// Bill list -----------------------------------------------------------------

type Tab = 'all' | 'to-pay' | 'credit' | 'open' | 'closed'
const tab = ref<Tab>('all')
const search = ref('')

const TABS: { key: Tab; label: string; match: (folio: FolioRow) => boolean }[] = [
  { key: 'all', label: 'All bills', match: () => true },
  { key: 'to-pay', label: 'To pay', match: (folio) => folio.balance > 0 },
  { key: 'credit', label: 'In credit', match: (folio) => folio.balance < 0 },
  { key: 'open', label: 'Open', match: (folio) => folio.status === 'Open' },
  { key: 'closed', label: 'Closed', match: (folio) => folio.status !== 'Open' },
]

const found = computed(() => {
  const term = search.value.trim().toLowerCase()
  if (!term) return folios.value
  return folios.value.filter((folio) => [folio.guest, folio.number, folio.room_number ?? ''].some((field) => field.toLowerCase().includes(term)))
})

const tabs = computed(() => TABS.map((item) => ({ ...item, count: found.value.filter(item.match).length })))

// Open bills first, then the newest bill number.
const rows = computed(() => {
  const match = TABS.find((item) => item.key === tab.value)?.match ?? (() => true)
  return found.value.filter(match).sort((a, b) => Number(b.status === 'Open') - Number(a.status === 'Open') || b.number.localeCompare(a.number))
})

const PAGE_SIZE = 10
const page = ref(1)
const pageRows = computed(() => rows.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE))
watch([search, tab, () => workingProperty.id], () => {
  page.value = 1
})
watch(
  () => rows.value.length,
  (count) => {
    page.value = Math.min(page.value, Math.max(1, Math.ceil(count / PAGE_SIZE)))
  },
)

const emptyText = computed(() => {
  if (search.value.trim()) return 'No bill matches this search. Try the guest, the room number or the bill number.'
  if (tab.value !== 'all') return 'No bills in this group.'
  return 'No bills yet. A bill opens when a guest books a stay.'
})

function openFolio(folio: FolioRow) {
  router.push({ query: { folio: String(folio.id) } })
}

function closeFolio() {
  router.push({ query: {} })
}

async function loadFolioList() {
  const propertyId = workingProperty.id
  if (propertyId === null) return
  await readPage<{ data: FolioRow[] }>(`/properties/${propertyId}/folios`, (body) => {
    if (propertyId !== workingProperty.id) return
    folios.value = body.data
    // The list can show while an open bill, always read fresh, is still loading.
    loaded.value = true
    if (selectedFolioId.value === null) loading.value = false
  })
}

// After something is saved. The save itself worked, so a list that does not refresh must not look like a failed payment:
// staff would take it twice. The list is read again when they go back to it.
async function refreshList() {
  try {
    await loadFolioList()
  } catch {
    // Read again by the watcher on the open bill.
  }
}

/** Puts a saved bill on screen, unless staff have opened another one while it was saving. */
function showSaved(id: number, bill: FolioDetail): boolean {
  if (id !== selectedFolioId.value) return false
  detail.value = bill
  return true
}

// A save that failed after staff left the bill. Without it they would think the payment or charge went through.
const leftUnsaved = ref('')

/** Shows why a save failed: on the bill, or above the page when staff have left that bill since. */
function showFailed(id: number, e: unknown) {
  if (id !== selectedFolioId.value) {
    const bill = folios.value.find((folio) => folio.id === id)
    leftUnsaved.value = `Not saved on the bill of ${bill?.guest || 'the last guest'}${bill ? ` (${bill.number})` : ''}: ${errorMessage(e)}`
    return
  }
  errors.value = fieldErrors(e)
  error.value = errorMessage(e)
}

async function loadDetail(id: number) {
  if (workingProperty.id === null) return
  const res = await api.get<{ data: FolioDetail }>(`/properties/${workingProperty.id}/folios/${id}`)
  // Another bill may have been opened while this one was loading.
  if (id === selectedFolioId.value) detail.value = res.data.data
}

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  error.value = ''

  try {
    // Loading the list also opens a bill for a booking that has none yet, so the open bill is read after it.
    try {
      await loadFolioList()
    } catch (e) {
      // An open bill does not need the list, so it still loads.
      if (selectedFolioId.value === null) throw e
    }
    if (selectedFolioId.value !== null) await loadDetail(selectedFolioId.value)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

// Posting returns the updated folio. The list is refreshed so the table totals match.
async function postCharge() {
  if (!detail.value || workingProperty.id === null || !canPostCharge.value) return
  const folioId = detail.value.id
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: FolioDetail }>(
      `/properties/${workingProperty.id}/folios/${folioId}/charges`,
      {
        charge_type: chargeForm.value.charge_type,
        description: chargeForm.value.description.trim(),
        amount: Number(chargeForm.value.amount),
        is_alcohol: chargeForm.value.is_alcohol,
      },
      { headers: { 'Idempotency-Key': chargeKey.value } },
    )
    if (showSaved(folioId, res.data.data)) {
      chargeForm.value = { ...chargeForm.value, description: '', amount: '', is_alcohol: false }
      chargeKey.value = requestKey()
    }
    await refreshList()
  } catch (e) {
    showFailed(folioId, e)
  } finally {
    saving.value = false
  }
}

async function recordPayment() {
  if (!detail.value || workingProperty.id === null || !canRecordPayment.value) return
  const folioId = detail.value.id
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: FolioDetail }>(
      `/properties/${workingProperty.id}/folios/${folioId}/payments`,
      {
        mode: paymentForm.value.mode,
        payment_kind: paymentForm.value.payment_kind,
        amount: Number(paymentForm.value.amount),
        reference: paymentForm.value.reference.trim() || null,
        allow_overpayment: paymentExtra.value > 0 && extraOnPurpose.value,
      },
      { headers: { 'Idempotency-Key': paymentKey.value } },
    )
    if (showSaved(folioId, res.data.data)) {
      paymentForm.value = { ...paymentForm.value, amount: '', reference: '' }
      paymentKey.value = requestKey()
    }
    await refreshList()
  } catch (e) {
    showFailed(folioId, e)
  } finally {
    saving.value = false
  }
}

watch(selectedFolioId, (id) => {
  errors.value = {}
  correction.value = null
  error.value = ''
  // Nothing typed for one guest may carry over to the next bill.
  detail.value = null
  action.value = firstAction()
  chargeForm.value = emptyCharge()
  paymentForm.value = emptyPayment()
  refundForm.value = emptyRefund()
  chargeKey.value = requestKey()
  paymentKey.value = requestKey()
  refundKey.value = requestKey()
  // Back on the list: what was saved on the bill shows in it.
  if (id === null) void load()
  else void openDetail(id)
})

async function openDetail(id: number) {
  error.value = ''
  try {
    await loadDetail(id)
  } catch (e) {
    if (id === selectedFolioId.value) error.value = errorMessage(e)
  }
}

// Another hotel: the open bill and the list belong to the last one.
watch(
  () => workingProperty.id,
  () => {
    folios.value = []
    loaded.value = false
    detail.value = null
    leftUnsaved.value = ''
    if (selectedFolioId.value !== null) void router.replace({ query: {} })
    else void load()
  },
)
onMounted(load)
</script>

<template>
  <div v-if="leftUnsaved" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
    <p>{{ leftUnsaved }}</p>
    <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="leftUnsaved = ''">Dismiss</button>
  </div>

  <!-- One bill -->
  <template v-if="selectedFolioId !== null">
    <button data-tour="fd.bill.back" type="button" class="mb-3 inline-flex items-center gap-2 rounded-lg text-sm text-muted hover:text-brand" @click="closeFolio">
      <Icon name="chevron-left" /> All bills
    </button>

    <div v-if="!detail" class="rounded-xl bg-white p-14 text-center text-sm text-muted ring-1 ring-brand-line">
      <template v-if="error">
        <p class="font-semibold text-red-800" role="alert">This bill did not load. <span class="font-normal">{{ error }}</span></p>
        <button type="button" class="mt-3 rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
      </template>
      <div v-else class="flex justify-center"><Spinner /></div>
    </div>

    <div v-else class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_22rem]">
      <section class="min-w-0 rounded-xl bg-white ring-1 ring-brand-line" aria-labelledby="bill-title">
        <header data-tour="fd.bill.head" class="flex flex-wrap items-start justify-between gap-4 px-6 py-5">
          <div>
            <h1 id="bill-title" class="text-2xl font-semibold tracking-tight text-ink">{{ detail.guest || 'No name' }}</h1>
            <p class="mt-1 text-sm text-muted">
              Bill {{ detail.number }}
              <span v-if="!isOpen" class="ml-1 rounded-md bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-ink">{{ detail.status }}</span>
            </p>
          </div>
          <dl v-if="detail.reservation" class="flex flex-wrap gap-x-8 gap-y-2 text-sm">
            <div>
              <dt class="text-xs text-muted">Room</dt>
              <dd class="text-ink">{{ detail.reservation.room }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Stay</dt>
              <dd class="text-ink">{{ shortDate(detail.reservation.arrival) }} to {{ shortDate(detail.reservation.departure) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Booking</dt>
              <dd class="text-ink">{{ plural(detail.reservation.nights, 'night') }}, {{ plural(detail.reservation.adults, 'adult') }}</dd>
            </div>
          </dl>
        </header>

        <p v-if="hasLegacyDeposit" class="mx-6 mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
          This bill has a security deposit recorded as a payment before deposits had their own ledger. It still counts toward the balance until it is reviewed
          and moved to the deposit ledger.
        </p>

        <!-- The bill as a hotel keeps it: every line in date order, charges and payments side by side, and the balance after each one. -->
        <div class="relative overflow-x-auto border-t border-brand-line">
          <table data-tour="fd.bill.lines" class="w-full min-w-[44rem] text-left text-sm">
            <thead class="text-xs text-muted">
              <tr class="h-10 border-b border-brand-line">
                <th scope="col" class="w-28 pl-6 pr-3 font-semibold">Date</th>
                <th scope="col" class="px-3 font-semibold">Item</th>
                <th scope="col" class="px-3 text-right font-semibold">Charge</th>
                <th scope="col" class="px-3 text-right font-semibold">Payment</th>
                <th v-if="ledger.hasBalance" scope="col" class="pl-3 pr-6 text-right font-semibold">Balance</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="line in ledger.lines" :key="line.key">
                <tr class="border-b border-brand-line align-top">
                  <td class="whitespace-nowrap py-3 pl-6 pr-3 text-muted">
                    <span :class="{ 'sr-only': !line.firstOfDay }">{{ shortDate(line.date) }}</span>
                  </td>
                  <td class="px-3 py-3">
                    <p>
                      <span class="font-semibold" :class="line.struck ? 'text-muted line-through' : 'text-ink'">{{ line.title }}</span>
                      <span v-if="line.label" class="ml-2 whitespace-nowrap rounded-md bg-gray-100 px-1.5 py-0.5 text-xs text-ink">{{ line.label }}</span>
                    </p>
                    <p v-if="line.text" class="text-ink" :class="{ 'text-muted line-through': line.struck }">{{ line.text }}</p>
                    <p v-if="line.vat" class="text-xs text-muted">{{ line.vat }}</p>
                    <p v-if="line.reason" class="text-xs text-muted">Reason: {{ line.reason }}</p>
                    <div v-if="line.charge && canUndoCharge(line.charge)" class="mt-1 flex gap-4 text-xs">
                      <button data-tour="fd.bill.undo"
                        type="button"
                        class="rounded-lg text-brand underline underline-offset-2 hover:no-underline"
                        @click="startCorrection('charge', line.charge.id, `${line.charge.type} ${money(line.charge.total)}`)"
                      >
                        Undo<span class="sr-only"> {{ line.title }}</span>
                      </button>
                      <button data-tour="fd.bill.adjust"
                        type="button"
                        class="rounded-lg text-brand underline underline-offset-2 hover:no-underline"
                        @click="startCorrection('adjust', line.charge.id, `${line.charge.type} ${money(line.charge.total)}`)"
                      >
                        Take off part<span class="sr-only"> of {{ line.title }}</span>
                      </button>
                    </div>
                    <button
                      v-if="line.payment && canUndoPayment(line.payment)"
                      type="button"
                      class="mt-1 block rounded-lg text-xs text-brand underline underline-offset-2 hover:no-underline"
                      @click="startCorrection('payment', line.payment.id, `${line.payment.kind} ${money(line.payment.amount)}`)"
                    >
                      Undo<span class="sr-only"> {{ line.title }}</span>
                    </button>
                  </td>
                  <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums" :class="line.struck ? 'text-muted line-through' : 'text-ink'">
                    {{ line.charge ? money(line.charge.total) : '' }}
                  </td>
                  <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums" :class="line.struck ? 'text-muted line-through' : 'text-emerald-800'">
                    {{ line.payment ? money(line.payment.amount) : '' }}
                  </td>
                  <td v-if="ledger.hasBalance" class="whitespace-nowrap py-3 pl-3 pr-6 text-right tabular-nums text-muted">{{ money(line.balance) }}</td>
                </tr>

                <!-- The correction opens under the line it is about. -->
                <tr v-if="correction && line.key === `${correction.kind === 'payment' ? 'payment' : 'charge'}-${correction.id}`" class="border-b border-brand-line">
                  <td :colspan="ledger.hasBalance ? 5 : 4" class="bg-brand-soft/50 px-6 py-4">
                    <form class="grid gap-3 sm:grid-cols-3" @submit.prevent="saveCorrection">
                      <p class="font-semibold text-ink sm:col-span-3">
                        {{ correction.kind === 'adjust' ? 'Take off part of' : 'Undo' }} {{ correction.label }}
                        <span class="mt-0.5 block max-w-prose text-xs font-normal text-muted">
                          {{
                            correction.kind === 'adjust'
                              ? 'This adds a credit at the VAT rate of the charge, which hotels call an allowance. The charge itself stays on the bill.'
                              : 'This adds a line that cancels the first one, which stays on the bill. On the same business day it is called a void, later a reversal.'
                          }}
                        </span>
                      </p>
                      <label v-if="correction.kind === 'adjust'" class="block text-sm font-medium text-ink">
                        Amount to take off
                        <input id="correction-amount" v-model="correction.amount" type="number" min="0.01" step="0.01" :class="inputClass" />
                        <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
                      </label>
                      <label class="block text-sm font-medium text-ink" :class="correction.kind === 'adjust' ? 'sm:col-span-2' : 'sm:col-span-3'">
                        Reason
                        <input id="correction-reason" v-model="correction.reason" maxlength="500" :class="inputClass" />
                        <span v-if="errors.reason" class="mt-1 block text-xs text-red-700">{{ errors.reason }}</span>
                      </label>
                      <p v-if="error" class="text-sm text-red-700 sm:col-span-3" role="alert">{{ error }}</p>
                      <div class="flex gap-2 sm:col-span-3">
                        <button
                          type="submit"
                          :disabled="saving || correction.reason.trim() === '' || (correction.kind === 'adjust' && !(Number(correction.amount) > 0))"
                          :class="primaryButton"
                        >
                          {{ saving ? 'Saving…' : 'Save correction' }}
                        </button>
                        <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="correction = null">
                          Cancel
                        </button>
                      </div>
                    </form>
                  </td>
                </tr>
              </template>

              <tr v-if="!ledger.lines.length">
                <td colspan="5" class="px-6 py-14 text-center text-muted">Nothing on this bill yet. Room nights are added when each day is closed.</td>
              </tr>
            </tbody>
            <tfoot data-tour="fd.bill.total" v-if="ledger.lines.length" class="border-t border-ink">
              <tr class="font-semibold tabular-nums text-ink">
                <th scope="row" colspan="2" class="py-3 pl-6 pr-3 text-left">Total</th>
                <td class="whitespace-nowrap px-3 py-3 text-right">{{ money(detail.totals.grand_total) }}</td>
                <td class="whitespace-nowrap px-3 py-3 text-right">{{ money(detail.totals.payments) }}</td>
                <td v-if="ledger.hasBalance" class="whitespace-nowrap py-3 pl-3 pr-6 text-right">
                  <!-- The double line an accountant draws under a finished sum. -->
                  <span class="border-b-4 border-double border-ink pb-0.5">{{ money(detail.totals.balance) }}</span>
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
        <p v-if="ledger.lines.length" class="px-6 pb-5 pt-3 text-xs text-muted">
          Charges of {{ money(detail.totals.charges) }} before tax, plus {{ money(detail.totals.tax) }} tax.
        </p>
      </section>

      <!-- What is owed, and one thing to do about it at a time. -->
      <aside data-tour="fd.bill.side" class="min-w-0 rounded-xl bg-white ring-1 ring-brand-line xl:sticky xl:top-20" aria-label="Balance and payments">
        <div data-tour="fd.bill.owes" class="border-b border-brand-line p-5">
          <p class="text-sm text-muted">{{ guestOwes > 0 ? 'Guest owes' : guestOwes < 0 ? 'Guest is in credit' : 'Balance' }}</p>
          <p class="font-bold tabular-nums" :class="nothingPosted ? 'text-ink' : guestOwes > 0 ? 'text-amber-800' : 'text-emerald-800'">
            {{ nothingPosted ? 'No charges yet' : guestOwes === 0 ? 'Nothing to pay' : money(Math.abs(guestOwes)) }}
          </p>
          <dl v-if="accountPays || (detail.deposit && detail.deposit.held > 0)" class="mt-3 space-y-1 text-xs">
            <div v-if="accountPays && detail.payer" class="flex justify-between gap-4">
              <dt class="text-muted">{{ detail.payer.name }} pays at check-out</dt>
              <dd class="tabular-nums text-ink">{{ money(detail.payer.covered) }}</dd>
            </div>
            <div v-if="detail.deposit && detail.deposit.held > 0" class="flex justify-between gap-4">
              <dt class="text-muted">Security deposit, held separately</dt>
              <dd class="tabular-nums text-ink">{{ money(detail.deposit.held) }}</dd>
            </div>
          </dl>
        </div>

        <p v-if="!isOpen" class="p-5 text-sm text-muted">This bill is closed. Nothing more can be added to it.</p>
        <p v-else-if="!actions.length" class="p-5 text-sm text-muted">You can view this bill. Adding charges and payments needs the folio posting permission.</p>

        <template v-else>
          <div data-tour="fd.bill.actions" class="flex border-b border-brand-line px-2" role="group" aria-label="What to do">
            <button :data-tour="`fd.bill.action.${item.key}`"
              v-for="item in actions"
              :key="item.key"
              type="button"
              :aria-pressed="action === item.key"
              class="h-11 flex-1 whitespace-nowrap border-b-2 px-2 text-sm transition-colors focus-visible:-outline-offset-2"
              :class="action === item.key ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted hover:border-brand/30 hover:text-brand'"
              @click="chooseAction(item.key)"
            >
              {{ item.label }}
            </button>
          </div>

          <div class="p-5">
            <p v-if="error && !correction" class="mb-4 rounded-lg bg-rose-50 p-3 text-sm text-rose-800" role="alert">{{ error }}</p>

            <form v-if="action === 'payment'" class="space-y-4" @submit.prevent="recordPayment">
              <div>
                <label class="block text-sm font-medium text-ink">
                  Amount
                  <input data-tour="fd.bill.pay.amount" v-model="paymentForm.amount" type="number" min="0.01" step="0.01" :class="inputClass" />
                </label>
                <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
                <button data-tour="fd.bill.pay.full"
                  v-if="guestOwes > 0"
                  type="button"
                  class="mt-1 rounded-lg text-xs text-brand underline underline-offset-2 hover:no-underline"
                  @click="paymentForm.amount = guestOwes.toFixed(2)"
                >
                  Use the full {{ money(guestOwes) }}
                </button>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <label class="block text-sm font-medium text-ink">
                  Paid by
                  <select data-tour="fd.bill.pay.mode" v-model="paymentForm.mode" :class="inputClass">
                    <option v-for="mode in PAYMENT_MODES" :key="mode">{{ mode }}</option>
                  </select>
                </label>
                <label class="block text-sm font-medium text-ink">
                  Kind
                  <select data-tour="fd.bill.pay.kind" v-model="paymentForm.payment_kind" :class="inputClass">
                    <option v-for="kind in PAYMENT_KINDS" :key="kind">{{ kind }}</option>
                  </select>
                </label>
              </div>
              <label class="block text-sm font-medium text-ink">
                Reference {{ paymentNeedsReference ? `(needed for ${paymentForm.mode})` : '(optional)' }}
                <input data-tour="fd.bill.pay.reference" v-model="paymentForm.reference" maxlength="255" :class="inputClass" />
                <span v-if="errors.reference" class="mt-1 block text-xs text-red-700">{{ errors.reference }}</span>
              </label>
              <CashboxNotice v-if="paymentForm.mode === 'Cash' && workingProperty.id !== null" :property-id="workingProperty.id" />
              <div data-tour="fd.bill.pay.extra" v-if="paymentExtra > 0" class="space-y-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-300" role="status">
                <p>
                  This is {{ money(paymentExtra) }} more than the guest has left to pay for the whole stay ({{ money(Math.max(detail.left_to_pay ?? 0, 0)) }}).
                  Check the amount.
                </p>
                <label class="flex items-start gap-2">
                  <input v-model="extraOnPurpose" type="checkbox" class="mt-0.5 h-4 w-4" />
                  The guest is paying extra on purpose
                </label>
              </div>
              <button data-tour="fd.bill.pay.save" type="submit" :disabled="saving || !canRecordPayment" class="w-full" :class="primaryButton">
                {{ saving ? 'Recording…' : 'Record payment' }}
              </button>
            </form>

            <form v-else-if="action === 'charge'" class="space-y-4" @submit.prevent="postCharge">
              <label class="block text-sm font-medium text-ink">
                Charge type
                <select data-tour="fd.bill.charge.type" v-model="chargeForm.charge_type" :class="inputClass">
                  <option v-for="type in CHARGE_TYPES" :key="type">{{ type }}</option>
                </select>
                <span v-if="errors.charge_type" class="mt-1 block text-xs text-red-700">{{ errors.charge_type }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Description
                <input data-tour="fd.bill.charge.description" v-model="chargeForm.description" maxlength="255" placeholder="Dinner for two" :class="inputClass" />
                <span v-if="errors.description" class="mt-1 block text-xs text-red-700">{{ errors.description }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Amount
                <input data-tour="fd.bill.charge.amount" v-model="chargeForm.amount" type="number" min="0.01" step="0.01" :class="inputClass" />
                <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
              </label>
              <label class="flex items-center gap-2 text-sm text-ink">
                <input data-tour="fd.bill.charge.alcohol" v-model="chargeForm.is_alcohol" type="checkbox" class="h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30" />
                Contains alcohol
              </label>
              <button data-tour="fd.bill.charge.save" type="submit" :disabled="saving || !canPostCharge" class="w-full" :class="primaryButton">
                {{ saving ? 'Posting…' : 'Post charge' }}
              </button>
            </form>

            <form v-else class="space-y-4" @submit.prevent="recordRefund">
              <p class="text-xs text-muted">
                The guest has paid {{ money(owedToGuest) }} more than the bill. Record the refund only after you have given the money back. Nothing is refunded
                automatically.
              </p>
              <label class="block text-sm font-medium text-ink">
                Amount
                <input data-tour="fd.bill.refund.amount" v-model="refundForm.amount" type="number" min="0.01" :max="owedToGuest" step="0.01" :class="inputClass" />
                <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Returned by
                <select data-tour="fd.bill.refund.mode" v-model="refundForm.mode" :class="inputClass">
                  <option v-for="mode in PAYMENT_MODES" :key="mode">{{ mode }}</option>
                </select>
              </label>
              <label class="block text-sm font-medium text-ink">
                Reference {{ refundNeedsReference ? `(needed for ${refundForm.mode})` : '(optional)' }}
                <input data-tour="fd.bill.refund.reference" v-model="refundForm.reference" maxlength="255" :class="inputClass" />
                <span v-if="errors.reference" class="mt-1 block text-xs text-red-700">{{ errors.reference }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Reason
                <input data-tour="fd.bill.refund.reason" v-model="refundForm.reason" maxlength="500" :class="inputClass" />
                <span v-if="errors.reason" class="mt-1 block text-xs text-red-700">{{ errors.reason }}</span>
              </label>
              <CashboxNotice v-if="refundForm.mode === 'Cash' && workingProperty.id !== null" :property-id="workingProperty.id" taking-out />
              <label class="flex items-start gap-2 text-sm text-ink">
                <input data-tour="fd.bill.refund.returned" v-model="refundForm.money_returned" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30" />
                The money has been returned to the guest
              </label>
              <span v-if="errors.money_returned" class="block text-xs text-red-700">{{ errors.money_returned }}</span>
              <button data-tour="fd.bill.refund.save" type="submit" :disabled="saving || !canRecordRefund" class="w-full" :class="primaryButton">
                {{ saving ? 'Recording…' : 'Record refund' }}
              </button>
            </form>
          </div>
        </template>

        <p class="border-t border-brand-line p-5 text-xs text-muted">
          Not built yet: splitting a bill, a bill for each guest, proforma and advance bills, and the final invoice.
        </p>
      </aside>
    </div>
  </template>

  <!-- All bills -->
  <template v-else>
    <div v-if="error" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The bills did not load.</span> {{ error }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
    </div>

    <section class="flex flex-col overflow-hidden rounded-xl border border-brand-line bg-white md:h-[calc(100dvh-6rem)]" :aria-busy="loading">
      <div class="flex shrink-0 flex-wrap items-center justify-between gap-x-3 gap-y-2 px-6 pb-1 pt-3">
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Bills &amp; Payments</h1>
          <PageTutorialButton lesson="fd-billing" />
        </div>
        <div class="flex w-full flex-wrap items-center gap-3 sm:w-auto">
          <div class="relative w-full sm:w-80">
            <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
            <input data-tour="fd.bill.search"
              v-model="search"
              type="search"
              placeholder="Guest, room or bill number"
              aria-label="Search bills"
              class="w-full rounded-lg bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
            />
          </div>
          <RouterLink data-tour="fd.bill.cashbox" to="/front-desk/cashbox" class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100">
            <Icon name="cash-register" /> Cashbox
          </RouterLink>
          <RouterLink data-tour="fd.bill.night-audit" to="/front-desk/night-audit" class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100">
            <Icon name="moon" /> End of Day
          </RouterLink>
        </div>
      </div>

      <div data-tour="fd.bill.tabs" class="flex shrink-0 overflow-x-auto border-b border-brand-line px-2" role="group" aria-label="Bill groups">
        <button :data-tour="`fd.bill.tab.${item.key}`"
          v-for="item in tabs"
          :key="item.key"
          type="button"
          class="flex h-10 shrink-0 items-center gap-2.5 border-b-2 px-4 text-sm transition-colors focus-visible:-outline-offset-2"
          :class="item.key === tab ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted hover:border-brand/30 hover:text-brand'"
          :aria-pressed="item.key === tab"
          @click="tab = item.key"
        >
          {{ item.label }}
          <span
            v-if="loaded"
            class="min-w-6 rounded-md px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums"
            :class="item.key === tab ? 'bg-brand-soft text-brand' : 'bg-gray-100 text-muted'"
          >
            {{ item.count }}
          </span>
        </button>
      </div>

      <div class="fit-table relative overflow-x-auto transition-opacity" :class="{ 'opacity-60': loading && folios.length }">
        <table data-tour="fd.bill.table" class="w-full min-w-[64rem] table-fixed text-left text-sm">
          <thead class="sticky top-0 z-10 bg-white text-xs text-muted">
            <tr class="h-8 border-b border-brand-line">
              <th scope="col" class="sticky left-0 z-10 w-32 bg-white pl-4 pr-2 font-semibold sm:w-52 sm:pl-6 sm:pr-4">Room</th>
              <th scope="col" class="px-4 font-semibold">Guest</th>
              <th scope="col" class="px-4 font-semibold">Stay</th>
              <th scope="col" class="w-32 px-4 text-right font-semibold">Charges</th>
              <th scope="col" class="w-32 px-4 text-right font-semibold">Paid</th>
              <th scope="col" class="w-40 pl-4 pr-6 text-right font-semibold">Balance</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="folio in pageRows"
              :key="folio.id"
              class="group fit-row cursor-pointer border-b border-brand-line transition-colors hover:bg-gray-100"
              @click="openFolio(folio)"
            >
              <td class="sticky left-0 bg-white py-1 pl-4 pr-2 transition-colors group-hover:bg-gray-100 sm:pl-6 sm:pr-4">
                <div class="flex items-center gap-3">
                <span
                  v-if="folio.room_number"
                  class="inline-flex h-7 min-w-18 shrink-0 items-center gap-2.5 rounded-l-xl rounded-r-md bg-brand pl-2.5 pr-3 font-semibold tabular-nums text-white"
                >
                  <span class="size-2 shrink-0 rounded-full bg-white" aria-hidden="true" />
                  {{ folio.room_number }}
                </span>
                <span v-else class="min-w-18 shrink-0 text-muted">No room</span>
                <span v-if="folio.room_type" class="hidden truncate text-xs text-muted sm:block" :title="folio.room_type">{{ folio.room_type }}</span>
                </div>
              </td>
              <td class="px-4 py-1">
                <button data-tour="fd.bill.open"
                  type="button"
                  class="block max-w-full truncate text-left font-semibold text-ink underline-offset-4 hover:text-brand hover:underline focus-visible:-outline-offset-2"
                  @click.stop="openFolio(folio)"
                >
                  {{ folio.guest || 'No name' }}
                </button>
                <p class="truncate text-xs text-muted">{{ folio.number }}{{ folio.status === 'Open' ? '' : `, ${folio.status.toLowerCase()}` }}</p>
              </td>
              <td class="px-4 py-1">
                <template v-if="folio.arrival && folio.departure">
                  <p class="truncate text-ink">{{ shortDate(folio.arrival) }} to {{ shortDate(folio.departure) }}</p>
                  <p class="text-xs text-muted">{{ folio.stay_status }}</p>
                </template>
                <span v-else class="text-muted">No stay</span>
              </td>
              <td class="px-4 py-1 text-right tabular-nums" :class="folio.total ? 'text-ink' : 'text-muted'">{{ money(folio.total) }}</td>
              <td class="px-4 py-1 text-right tabular-nums" :class="folio.paid ? 'text-ink' : 'text-muted'">{{ money(folio.paid) }}</td>
              <td class="py-1 pl-4 pr-6 text-right tabular-nums">
                <template v-if="folio.balance > 0">
                  <p class="font-semibold text-amber-800">{{ money(folio.balance) }}</p>
                  <p class="text-xs text-muted">to pay</p>
                </template>
                <template v-else-if="folio.balance < 0">
                  <p class="font-semibold text-emerald-700">{{ money(-folio.balance) }}</p>
                  <p class="text-xs text-muted">in credit</p>
                </template>
                <p v-else class="text-muted">{{ folio.total || folio.paid ? 'Paid' : 'Nothing yet' }}</p>
              </td>
            </tr>
            <tr v-if="!pageRows.length">
              <td colspan="6" class="fit-empty px-6 text-center text-muted">
                <div v-if="loading" class="flex justify-center"><Spinner /></div>
                <template v-else-if="loaded && !error">{{ emptyText }}</template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <TablePager data-tour="fd.bill.pager" v-if="rows.length" v-model:page="page" class="mt-auto shrink-0 px-6 py-1.5" label="Bill pages" :page-size="PAGE_SIZE" :total="rows.length" />
    </section>
  </template>
</template>
