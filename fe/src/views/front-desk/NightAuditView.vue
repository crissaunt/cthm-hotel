<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, RouterLink, useRoute, useRouter } from 'vue-router'
import { isAxiosError } from 'axios'
import { api, errorMessage } from '@/lib/api'
import type { AuditJournalRow } from '@/lib/night-audit'
import { newestLoad } from '@/lib/page-data'
import { loadProperties, workingProperty } from '@/lib/properties'
import { can } from '@/lib/session'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import AuditHistory from '@/components/AuditHistory.vue'
import AuditPackDialog from '@/components/AuditPackDialog.vue'
import type { Property } from '@/types'
import CheckInSidebar from '@/components/CheckInSidebar.vue'
import { clockTime, formatMoney, readableText, requestKey, type ReservationDetail } from '@/lib/reservation-detail'

// The night-audit checks endpoint is the only source for this screen. The server decides what blocks the close.
type Severity = 'blocker' | 'warning' | 'recoverable' | 'passed' | 'not_implemented'

interface CheckItem {
  id?: number
  ref?: string
  guest?: string
  room?: string
  issue?: string
}

interface AuditCheck {
  key: string
  department: string
  label: string
  severity: Severity
  count: number
  items: CheckItem[]
  resolve: { label: string; route?: string } | null
  message: string | null
}

// Advisory only: the server never refuses a close for timing. Times are ISO 8601 with the property's offset.
interface AuditTiming {
  timezone: string
  current_time: string
  recommended_at: string
  overdue_at: string
  is_early: boolean
  is_overdue: boolean
  warnings: string[]
}

interface AuditChecks {
  business_date: string
  next_business_date: string
  can_close: boolean
  summary: { blocking_categories: number; blocking_records: number; warnings: number }
  timing: AuditTiming
  /** The notes for the manager saved so far on the open day. */
  notes?: string
  checks: AuditCheck[]
}

interface PropertyAudit {
  id: number
  name: string
  currency: string
  checks: AuditChecks | null
  error: string | null
}

interface CloseResult {
  closed_date: string
  next_business_date: string
  room_nights: number
  room_nights_total: number
  journal: AuditJournalRow[]
  totals: { debit: number; credit: number }
}

const route = useRoute()
const router = useRouter()

const audits = ref<PropertyAudit[]>([])
const loaded = ref(false)
const loadingList = ref(false)
const error = ref('')

const detail = ref<AuditChecks | null>(null)
const detailError = ref('')
const loadingDetail = ref(false)
const closing = ref(false)
const busyAction = ref<string | null>(null)
const closeResult = ref<CloseResult | null>(null)

// Notes for the manager. What is typed stays when the checks are read again; closing the day sends it along.
const notes = ref('')
const savedNotes = ref('')
const savingNotes = ref(false)
const notesError = ref('')
const notesNotice = ref('')
const notesChanged = computed(() => notes.value !== savedNotes.value)
const packOpen = ref(false)

function showNotes(saved: string) {
  if (!notesChanged.value) notes.value = saved
  savedNotes.value = saved
}

function clearNotes() {
  notes.value = ''
  savedNotes.value = ''
  notesError.value = ''
  notesNotice.value = ''
}

async function saveNotes() {
  if (!detail.value || savingNotes.value || closing.value) return
  const propertyId = selectedId.value
  const text = notes.value
  savingNotes.value = true
  notesError.value = ''
  notesNotice.value = ''
  try {
    await api.put(`/properties/${propertyId}/night-audit/notes`, { business_date: detail.value.business_date, notes: text })
    if (selectedId.value !== propertyId) return
    savedNotes.value = text
    notesNotice.value = 'Notes saved.'
  } catch (e) {
    if (selectedId.value === propertyId) notesError.value = errorMessage(e)
  } finally {
    savingNotes.value = false
  }
}

const mayLeave = () => !notesChanged.value || window.confirm('Your notes for the manager are not saved. Leave without saving them?')
onBeforeRouteLeave(mayLeave)
onBeforeRouteUpdate((to, from) => to.query.property === from.query.property || mayLeave())

// Closing before the recommended audit time needs an explicit acknowledgement in a dialog first.
const earlyConfirmOpen = ref(false)
const earlyAcknowledged = ref(false)
const earlyDialog = ref<HTMLElement | null>(null)

const selectedId = computed<number | null>(() => {
  if (typeof route.query.property !== 'string') return null
  const id = Number(route.query.property)
  return Number.isFinite(id) ? id : null
})

const selectedProperty = computed(() => workingProperty.list.find((property) => property.id === selectedId.value) ?? null)

// Closing the day needs its own permission; staff without it can still review the checks.
const canClose = computed(() => can('night_audit.close'))

const canCloseNow = computed(() =>
  canClose.value
  && detail.value !== null
  && detail.value.can_close
  && !loadingDetail.value
  && !detailError.value
  && !closing.value
  && !savingNotes.value
  && busyAction.value === null
  && closeResult.value === null,
)

const groups = computed(() => {
  if (!detail.value) return []
  const byDepartment = new Map<string, AuditCheck[]>()
  for (const check of detail.value.checks) {
    byDepartment.set(check.department, [...(byDepartment.get(check.department) ?? []), check])
  }
  return [...byDepartment].map(([department, checks]) => ({ department, checks }))
})

const badgeClass: Record<Severity, string> = {
  blocker: 'bg-rose-50 text-rose-700 ring-rose-200',
  warning: 'bg-amber-50 text-amber-800 ring-amber-200',
  recoverable: 'bg-brand-soft text-brand ring-brand-line',
  passed: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  not_implemented: 'bg-gray-100 text-muted ring-brand-line',
}

const badgeLabel: Record<Severity, string> = {
  blocker: 'Blocks the close',
  warning: 'Warning',
  recoverable: 'Opened when you close',
  passed: 'Clear',
  not_implemented: 'Not built yet',
}

function formatDate(iso: string | null | undefined): string {
  if (!iso) return '—'
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

function money(amount: number): string {
  const currency = selectedProperty.value?.currency ?? 'PHP'
  return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(amount)
}

// A server timestamp shown in the property's own timezone, so the hotel's clock is what staff see.
function formatTime(iso: string, timezone: string): string {
  const at = new Date(iso)
  const day = at.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: timezone })
  return `${day}, ${at.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', timeZone: timezone })}`
}

function countOf(checks: AuditChecks, key: string): number {
  return checks.checks.find((check) => check.key === key)?.count ?? 0
}

function openAudit(audit: PropertyAudit) {
  router.push({ query: { property: String(audit.id) } })
}

function closeAudit() {
  router.push({ query: {} })
}

async function fetchChecks(propertyId: number): Promise<AuditChecks> {
  const res = await api.get<{ data: AuditChecks }>(`/properties/${propertyId}/night-audit/checks`)
  return res.data.data
}

async function auditOf(property: Property): Promise<PropertyAudit> {
  const audit = { id: property.id, name: property.property_name, currency: property.currency ?? 'PHP' }
  try {
    return { ...audit, checks: await fetchChecks(property.id), error: null }
  } catch (e) {
    return { ...audit, checks: null, error: errorMessage(e) }
  }
}

// A late answer for a list or a hotel that is no longer on screen is ignored.
const startList = newestLoad()
const startDetail = newestLoad()

async function loadList() {
  if (!workingProperty.loaded) return
  const isNewest = startList()
  loadingList.value = true
  error.value = ''
  audits.value = []
  const list = await Promise.all(workingProperty.list.map(auditOf))
  if (!isNewest()) return
  audits.value = list
  loadingList.value = false
  loaded.value = true
}

const retryingId = ref<number | null>(null)

// Reads one hotel again after its card failed to load.
async function retryAudit(audit: PropertyAudit) {
  const property = workingProperty.list.find((item) => item.id === audit.id)
  if (!property || retryingId.value !== null) return
  retryingId.value = audit.id
  const fresh = await auditOf(property)
  audits.value = audits.value.map((item) => (item.id === fresh.id ? fresh : item))
  retryingId.value = null
}

async function loadDetail() {
  const isNewest = startDetail()
  if (selectedId.value === null) return
  loadingDetail.value = true
  detailError.value = ''
  try {
    const checks = await fetchChecks(selectedId.value)
    if (!isNewest()) return
    detail.value = checks
    showNotes(checks.notes ?? '')
  } catch (e) {
    if (!isNewest()) return
    detail.value = null
    detailError.value = errorMessage(e)
  } finally {
    if (isNewest()) loadingDetail.value = false
  }
}

function refresh() {
  if (selectedId.value !== null) loadDetail()
  else loadList()
}

// On time closes at once. Before the recommended time, the auditor must acknowledge the dialog first.
function requestClose() {
  if (!canCloseNow.value) return
  if (detail.value?.timing.is_early) {
    earlyAcknowledged.value = false
    earlyConfirmOpen.value = true
    return
  }
  closeDay()
}

// Posts the room nights for the business date the screen shows. A refused close reloads the checks so the reasons are current.
async function closeDay() {
  if (!detail.value || !canCloseNow.value) return
  const propertyId = selectedId.value
  const date = detail.value.business_date
  // Unchanged notes are left out, so the API keeps the saved ones, also when a colleague saved newer ones.
  const typedNotes = notesChanged.value ? { notes: notes.value } : {}
  const stillHere = () => selectedId.value === propertyId
  earlyConfirmOpen.value = false
  closing.value = true
  error.value = ''
  try {
    const res = await api.post<{ data: CloseResult }>(`/properties/${propertyId}/night-audit/close`, { business_date: date, ...typedNotes })
    if (stillHere()) {
      closeResult.value = res.data.data
      savedNotes.value = notes.value
    }
    // The header shows the business date. The day is closed even when this refresh fails.
    loadProperties().catch(() => undefined)
  } catch (e) {
    if (!stillHere()) return
    error.value = errorMessage(e)
    const noAnswer = isAxiosError(e) && !e.response
    await loadDetail()
    // The answer can be lost after the day has closed. Without this, a second press would close the next day too.
    if (stillHere() && detail.value && detail.value.business_date > date) {
      error.value = `${formatDate(date)} is already closed. The business date is now ${formatDate(detail.value.business_date)}. Check this before you close another day.`
      // The notes went with the close, so they must not carry over to the next day.
      if (noAnswer) notes.value = savedNotes.value
      loadProperties().catch(() => undefined)
    }
  } finally {
    closing.value = false
  }
}

interface NoShowQuote {
  guarantee: string | null
  rule: string
  fee: { net: number; vat: number; total: number }
  vat_rate: string | null
  still_owed: number
  refund_due: number
  quote_token: string
}

// A no-show that carries a charge is shown to the auditor first; the charge is posted only against that figure.
const noShowConfirm = ref<{ item: CheckItem; quote: NoShowQuote; key: string } | null>(null)
const auditMoney = (amount: number) => formatMoney(amount, selectedProperty.value?.currency ?? 'PHP')

// A refused arrival action shows beside its guest, where the button was pressed.
const arrivalError = ref<{ id: number; message: string } | null>(null)
// Check in opens the same steps as Guests in Hotel, so an ID, a deposit or another room can be added on the way.
const checkInDetail = ref<ReservationDetail | null>(null)
// A handled arrival leaves the list, so this says what happened to it.
const arrivalNotice = ref('')
const arrivalName = (item: CheckItem) => item.guest || item.ref || 'The guest'

function onCheckedIn() {
  arrivalNotice.value = `${checkInDetail.value?.guest.name ?? 'The guest'} is checked in.`
  onCheckInClosed()
}

function onCheckInClosed() {
  checkInDetail.value = null
  void loadDetail()
}

function clearArrival() {
  noShowConfirm.value = null
  arrivalError.value = null
  arrivalNotice.value = ''
  checkInDetail.value = null
}

async function sendNoShow(base: string, item: CheckItem, token: string, key: string, stillHere: () => boolean) {
  await api.post(`${base}/no-show`, { quote_token: token }, { headers: { 'Idempotency-Key': key } })
  if (stillHere()) arrivalNotice.value = `${arrivalName(item)} is marked as a no-show.`
}

async function arrivalAction(action: 'check-in' | 'no-show', item: CheckItem) {
  if (selectedId.value === null || item.id === undefined || busyAction.value !== null) return
  // An answer that arrives after leaving this hotel changes nothing on screen.
  const propertyId = selectedId.value
  const stillHere = () => selectedId.value === propertyId
  const base = `/properties/${propertyId}/reservations/${item.id}`
  busyAction.value = `${action}:${item.id}`
  clearArrival()
  try {
    if (action === 'no-show') {
      const quote = (await api.get<{ data: NoShowQuote }>(`${base}/no-show-quote`)).data.data
      if (!stillHere()) return
      if (quote.fee.total > 0) {
        noShowConfirm.value = { item, quote, key: requestKey() }
        return
      }
      await sendNoShow(base, item, quote.quote_token, requestKey(), stillHere)
    } else {
      const stay = (await api.get<{ data: ReservationDetail }>(base)).data.data
      if (stillHere()) checkInDetail.value = stay
    }
  } catch (e) {
    if (stillHere()) arrivalError.value = { id: item.id, message: errorMessage(e) }
  } finally {
    busyAction.value = null
    if (stillHere() && noShowConfirm.value === null && checkInDetail.value === null) await loadDetail()
  }
}

async function confirmNoShow() {
  const pending = noShowConfirm.value
  if (selectedId.value === null || pending === null || pending.item.id === undefined) return
  const propertyId = selectedId.value
  const stillHere = () => selectedId.value === propertyId
  busyAction.value = `no-show:${pending.item.id}`
  arrivalError.value = null
  try {
    await sendNoShow(`/properties/${propertyId}/reservations/${pending.item.id}`, pending.item, pending.quote.quote_token, pending.key, stillHere)
  } catch (e) {
    if (stillHere()) arrivalError.value = { id: pending.item.id, message: errorMessage(e) }
  } finally {
    busyAction.value = null
    if (stillHere()) {
      noShowConfirm.value = null
      await loadDetail()
    }
  }
}

// The dialog takes focus when it opens so Escape closes it.
watch(earlyConfirmOpen, async (open) => {
  if (!open) return
  await nextTick()
  earlyDialog.value?.focus()
})

watch(selectedId, () => {
  closeResult.value = null
  packOpen.value = false
  clearNotes()
  earlyConfirmOpen.value = false
  detail.value = null
  detailError.value = ''
  error.value = ''
  clearArrival()
  refresh()
})
watch(
  () => [workingProperty.loaded, workingProperty.list.length],
  () => {
    if (selectedId.value === null) loadList()
  },
)
onMounted(refresh)
</script>

<template>
  <Alert class="rounded-lg!" :message="error" />

  <!-- Close the day for one property -->
  <template v-if="selectedId !== null">
    <button data-tour="fd.audit.back" type="button" class="mb-4 inline-flex items-center gap-2 text-sm text-muted hover:text-ink" @click="closeAudit">
      <Icon name="chevron-left" /> End of Day
    </button>

    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight text-ink">
          {{ closeResult ? `${formatDate(closeResult.closed_date)} closed` : detail ? `Close ${formatDate(detail.business_date)}` : 'Close the day' }}
        </h1>
        <p class="mt-1 text-sm text-muted">{{ selectedProperty?.property_name }}</p>
      </div>
      <div class="flex items-center gap-3">
        <span
          v-if="detail && !closeResult && detail.summary.blocking_categories > 0"
          class="inline-flex items-center gap-2 rounded-full bg-rose-50 px-2 py-1 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
        >
          <Icon name="triangle-exclamation" /> {{ detail.summary.blocking_categories }} to resolve
        </span>
        <button data-tour="fd.audit.close"
          v-if="!closeResult"
          type="button"
          :disabled="!canCloseNow"
          :title="!canClose ? 'You need permission to run the night audit' : detail && !detail.can_close ? 'Resolve the checks below first' : undefined"
          class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
          @click="requestClose"
        >
          <Icon name="moon" /> {{ closing ? 'Closing…' : detail ? `Close ${formatDate(detail.business_date)}` : 'Close the day' }}
        </button>
      </div>
    </div>

    <p v-if="!canClose && !closeResult" class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200">
      You can review these checks, but closing the day needs the night audit permission. Ask a manager to close it.
    </p>

    <section data-tour="fd.audit.timing" v-if="detail && !closeResult" class="mt-6 rounded-xl bg-white p-4 ring-1 ring-brand-line">
      <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
        <div>
          <dt class="text-xs text-muted">Business date</dt>
          <dd class="text-ink">{{ formatDate(detail.business_date) }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Next business date</dt>
          <dd class="text-ink">{{ formatDate(detail.next_business_date) }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Current time ({{ detail.timing.timezone }})</dt>
          <dd class="text-ink">{{ formatTime(detail.timing.current_time, detail.timing.timezone) }}</dd>
        </div>
        <div>
          <dt class="text-xs text-muted">Recommended audit time</dt>
          <dd class="text-ink">{{ formatTime(detail.timing.recommended_at, detail.timing.timezone) }}</dd>
        </div>
      </dl>
      <p
        v-for="message in detail.timing.warnings"
        :key="message"
        class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200"
      >
        {{ readableText(message) }}
      </p>
    </section>

    <section v-if="closeResult" class="mt-6 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800 ring-1 ring-emerald-200">
      Posted {{ closeResult.room_nights }} room {{ closeResult.room_nights === 1 ? 'night' : 'nights' }}
      ({{ money(closeResult.room_nights_total) }}). The business date is now {{ formatDate(closeResult.next_business_date) }}.
      <button
        type="button"
        class="mt-3 flex cursor-pointer items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100"
        @click="packOpen = true"
      >
        <Icon name="print" /> Open audit pack
      </button>
    </section>

    <section v-if="closeResult" class="mt-4 rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-baseline justify-between gap-4">
        <h2 class="text-lg font-semibold text-ink">Journal for {{ formatDate(closeResult.closed_date) }}</h2>
        <span class="text-xs text-muted">Charges and payments posted on this date</span>
      </div>
      <div class="relative mt-4 overflow-x-auto">
        <table class="w-full min-w-160 text-left text-sm">
          <thead class="text-xs text-muted">
            <tr class="border-b border-brand-line">
              <th scope="col" class="px-3 py-2 font-medium">Time</th>
              <th scope="col" class="px-3 py-2 font-medium">Room</th>
              <th scope="col" class="px-3 py-2 font-medium">Guest</th>
              <th scope="col" class="px-3 py-2 font-medium">Code</th>
              <th scope="col" class="px-3 py-2 font-medium">Description</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">Debit</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">Credit</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, index) in closeResult.journal" :key="index" class="border-b border-brand-line last:border-0">
              <td class="px-3 py-2 text-muted">{{ clockTime(row.time) }}</td>
              <td class="px-3 py-2 text-ink">{{ row.room }}</td>
              <td class="px-3 py-2 text-ink">{{ row.guest }}</td>
              <td class="px-3 py-2 text-ink">{{ row.code }}</td>
              <td class="px-3 py-2 text-muted">{{ readableText(row.description) }}</td>
              <td class="px-3 py-2 text-right text-ink">{{ row.debit ? money(row.debit) : '' }}</td>
              <td class="px-3 py-2 text-right text-ink">{{ row.credit ? money(row.credit) : '' }}</td>
            </tr>
            <tr v-if="!closeResult.journal.length">
              <td colspan="7" class="px-3 py-8 text-center text-sm text-muted">Nothing was posted on this date.</td>
            </tr>
          </tbody>
          <tfoot>
            <tr class="font-semibold text-ink">
              <td colspan="5" class="px-3 pt-3 text-right">Total</td>
              <td class="px-3 pt-3 text-right">{{ money(closeResult.totals.debit) }}</td>
              <td class="px-3 pt-3 text-right">{{ money(closeResult.totals.credit) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </section>

    <!-- Early close: the auditor acknowledges the recommended time before the day can be closed -->
    <template v-if="earlyConfirmOpen && detail">
      <div class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" @click="earlyConfirmOpen = false" />
      <div
        ref="earlyDialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="early-close-title"
        tabindex="-1"
        class="fixed left-1/2 top-1/2 z-50 w-[min(28rem,calc(100vw-2rem))] -translate-x-1/2 -translate-y-1/2 rounded-xl bg-white p-5 shadow-lg ring-1 ring-brand-line focus:outline-none"
        @keydown.esc="earlyConfirmOpen = false"
      >
        <h2 id="early-close-title" class="text-lg font-semibold text-ink">Close before the recommended audit time?</h2>
        <p class="mt-2 text-sm text-muted">
          It is {{ formatTime(detail.timing.current_time, detail.timing.timezone) }}. The recommended audit time is
          {{ formatTime(detail.timing.recommended_at, detail.timing.timezone) }}. Closing now posts the room nights for
          {{ formatDate(detail.business_date) }} and moves the business date to {{ formatDate(detail.next_business_date) }}.
        </p>
        <label class="mt-4 flex items-start gap-2 text-sm text-ink">
          <input v-model="earlyAcknowledged" type="checkbox" class="mt-1" />
          I understand this is before the recommended audit time and I want to close the day anyway.
        </label>
        <div class="mt-6 flex justify-end gap-2">
          <button type="button" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="earlyConfirmOpen = false">
            Keep the day open
          </button>
          <button
            type="button"
            :disabled="!earlyAcknowledged || closing"
            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
            @click="closeDay"
          >
            Close {{ formatDate(detail.business_date) }}
          </button>
        </div>
      </div>
    </template>

    <p v-if="loadingDetail && !detail" class="mt-6 text-sm text-muted">Loading checks…</p>

    <section v-if="detailError" class="mt-6 rounded-xl bg-rose-50 p-4 text-sm text-rose-800 ring-1 ring-rose-200">
      <p>The checks could not be loaded, so the night cannot be closed. {{ detailError }}</p>
      <button type="button" class="mt-3 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="loadDetail">
        Try again
      </button>
    </section>

    <template v-if="detail && !closeResult">
      <section data-tour="fd.audit.summary" class="mt-6 rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
          <span class="font-semibold text-ink">
            {{ detail.can_close ? 'Nothing blocks the close' : `${detail.summary.blocking_categories} check(s) block the close` }}
          </span>
          <span class="text-muted">
            {{ detail.summary.blocking_records }} blocking record(s) · {{ detail.summary.warnings }} warning(s)
          </span>
        </div>
      </section>

      <section data-tour="fd.audit.group" v-for="group in groups" :key="group.department" class="mt-8">
        <h2 class="text-lg font-semibold text-ink">{{ group.department }}</h2>

        <div class="mt-3 space-y-3">
          <article data-tour="fd.audit.check" v-for="check in group.checks" :key="check.key" class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
            <div class="flex items-center justify-between gap-4">
              <h3 class="text-sm font-semibold text-ink">{{ check.label }}</h3>
              <span :class="['shrink-0 rounded-full px-2 py-1 text-xs font-medium ring-1', badgeClass[check.severity]]">
                {{ badgeLabel[check.severity] }}
              </span>
            </div>

            <p v-if="check.message" class="mt-1 text-xs text-muted">{{ readableText(check.message) }}</p>
            <p v-else-if="check.severity === 'not_implemented'" class="mt-1 text-xs text-muted">This check is not available yet, so it is not counted.</p>
            <p v-else-if="check.severity === 'passed'" class="mt-1 text-xs text-muted">Nothing to resolve.</p>

            <p
              v-if="check.key === 'arrivals' && arrivalNotice"
              role="status"
              class="mt-3 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800 ring-1 ring-emerald-200"
            >
              {{ arrivalNotice }}
            </p>

            <p
              v-if="check.key === 'arrivals' && arrivalError && !check.items.some((item) => item.id === arrivalError?.id)"
              role="alert"
              class="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800"
            >
              {{ readableText(arrivalError.message) }}
            </p>

            <ul v-if="check.items.length" class="mt-4 divide-y divide-brand-line">
              <li v-for="(item, index) in check.items" :key="index" class="flex flex-wrap items-center justify-between gap-4 py-3 text-sm">
                <div>
                  <p class="font-medium text-ink">{{ item.guest || item.ref }}</p>
                  <p class="text-xs text-muted">{{ readableText([item.guest && item.ref, item.guest && item.room ? `Room ${item.room}` : item.room, item.issue].filter(Boolean).join(' · ')) }}</p>
                </div>
                <div v-if="check.key === 'arrivals' && item.id !== undefined" class="flex shrink-0 items-center gap-2">
                  <button data-tour="fd.audit.checkin"
                    type="button"
                    :disabled="busyAction !== null || !canClose"
                    :title="!canClose ? 'You need permission to change arrivals' : undefined"
                    class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="arrivalAction('check-in', item)"
                  >
                    Check in
                  </button>
                  <button data-tour="fd.audit.noshow"
                    type="button"
                    :disabled="busyAction !== null || !canClose"
                    :title="!canClose ? 'You need permission to change arrivals' : undefined"
                    class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="arrivalAction('no-show', item)"
                  >
                    Mark no-show
                  </button>
                </div>
                <p v-if="check.key === 'arrivals' && arrivalError && arrivalError.id === item.id" role="alert" class="basis-full rounded-lg bg-rose-50 p-3 text-sm text-rose-800">
                  {{ readableText(arrivalError.message) }}
                </p>
                <div
                  v-if="check.key === 'arrivals' && noShowConfirm && noShowConfirm.item.id === item.id"
                  class="basis-full rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200"
                >
                  <p>{{ noShowConfirm.quote.rule }}</p>
                  <p class="mt-1 font-semibold">
                    No-show charge {{ auditMoney(noShowConfirm.quote.fee.total) }}
                    <span class="font-normal">({{ auditMoney(noShowConfirm.quote.fee.net) }} + VAT {{ auditMoney(noShowConfirm.quote.fee.vat) }})</span>
                  </p>
                  <p v-if="noShowConfirm.quote.still_owed > 0" class="mt-1 text-xs">The guest will owe {{ auditMoney(noShowConfirm.quote.still_owed) }}; the bill stays open.</p>
                  <p v-if="noShowConfirm.quote.refund_due > 0" class="mt-1 text-xs">{{ auditMoney(noShowConfirm.quote.refund_due) }} will be owed back; nothing is refunded automatically.</p>
                  <div class="mt-2 flex justify-end gap-2">
                    <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="noShowConfirm = null">Keep arrival</button>
                    <button
                      type="button"
                      :disabled="busyAction !== null"
                      class="rounded-lg bg-red-700 px-3 py-1.5 text-sm font-semibold text-white hover:bg-red-800 disabled:cursor-not-allowed disabled:opacity-50"
                      @click="confirmNoShow"
                    >
                      Mark no-show and charge
                    </button>
                  </div>
                </div>
              </li>
            </ul>
            <p v-if="check.count > check.items.length" class="mt-3 text-xs text-muted">Showing {{ check.items.length }} of {{ check.count }}.</p>

            <RouterLink data-tour="fd.audit.resolve"
              v-if="check.resolve?.route && (check.severity === 'blocker' || check.severity === 'warning')"
              :to="check.resolve.route"
              class="mt-4 inline-flex rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:ring-brand"
            >
              {{ check.resolve.label }}
            </RouterLink>
          </article>
        </div>
      </section>

      <section class="mt-8 rounded-xl bg-white p-5 ring-1 ring-brand-line">
        <h2 data-tour="fd.audit.notes" class="text-lg font-semibold text-ink">Notes for the manager</h2>
        <p class="mt-1 text-xs text-muted">Weather, incidents, hand-over. They print on the audit pack and cannot be changed after the day is closed.</p>
        <textarea
          v-model="notes"
          rows="4"
          maxlength="5000"
          aria-label="Notes for the manager"
          :disabled="!canClose || closing"
          class="mt-4 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:bg-gray-50"
          @input="notesNotice = ''"
        />
        <p v-if="notesError" role="alert" class="mt-2 rounded-lg bg-rose-50 p-3 text-sm text-rose-800">The notes were not saved. {{ notesError }}</p>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
          <p role="status" class="text-xs text-muted">
            {{ !canClose ? 'Only staff with the night audit permission can write notes.' : notesChanged ? 'Not saved yet. Closing the day saves them too.' : notesNotice }}
          </p>
          <button
            v-if="canClose"
            type="button"
            :disabled="!notesChanged || savingNotes || closing"
            class="cursor-pointer rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
            @click="saveNotes"
          >
            {{ savingNotes ? 'Saving…' : 'Save notes' }}
          </button>
        </div>
      </section>
    </template>
  </template>

  <!-- Property list -->
  <template v-else>
    <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-semibold tracking-tight text-ink">End of Day</h1>
        <PageTutorialButton lesson="fd-night-audit" />
      </div>
      <p class="mt-1 text-sm text-muted">Close each property's business date. Nothing closes on its own: a manager or the night auditor closes the day from here.</p>

      <div class="mt-6 grid gap-4 md:grid-cols-2">
        <article data-tour="fd.audit.card"
          v-for="audit in audits"
          :key="audit.id"
          class="rounded-xl p-6 ring-1 ring-brand-line"
          :class="{ 'cursor-pointer hover:ring-brand': !audit.error }"
          :role="audit.error ? undefined : 'button'"
          :tabindex="audit.error ? undefined : 0"
          @click="!audit.error && openAudit(audit)"
          @keydown.enter="!audit.error && openAudit(audit)"
          @keydown.space="!audit.error && ($event.preventDefault(), openAudit(audit))"
        >
          <div class="flex items-start justify-between gap-4">
            <div>
              <h2 class="text-lg font-semibold text-ink">{{ audit.name }}</h2>
              <p class="mt-1 text-xs text-muted">
                <template v-if="audit.checks">Business date {{ formatDate(audit.checks.business_date) }}</template>
                <span v-else-if="audit.error" class="text-red-700" role="alert">The checks did not load. {{ audit.error }}</span>
                <template v-else>Business date unavailable</template>
              </p>
            </div>
            <span
              v-if="audit.checks && audit.checks.summary.blocking_categories > 0"
              class="inline-flex shrink-0 items-center gap-2 rounded-full bg-rose-50 px-2 py-1 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
            >
              <Icon name="triangle-exclamation" /> {{ audit.checks.summary.blocking_categories }} to resolve
            </span>
            <span
              v-else-if="audit.checks"
              class="inline-flex shrink-0 items-center gap-2 rounded-full bg-emerald-50 px-2 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200"
            >
              <Icon name="circle-check" /> Ready
            </span>
          </div>

          <div data-tour="fd.audit.counts" v-if="audit.checks" class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg p-3 ring-1 ring-brand-line">
              <p class="text-xs font-semibold text-muted">Arrivals pending</p>
              <p class="mt-1 font-semibold text-ink">{{ countOf(audit.checks, 'arrivals') }}</p>
            </div>
            <div class="rounded-lg p-3 ring-1 ring-brand-line">
              <p class="text-xs font-semibold text-muted">Departures pending</p>
              <p class="mt-1 font-semibold" :class="countOf(audit.checks, 'departures') ? 'text-rose-600' : 'text-ink'">
                {{ countOf(audit.checks, 'departures') }}
              </p>
            </div>
            <div class="rounded-lg p-3 ring-1 ring-brand-line">
              <p class="text-xs font-semibold text-muted">Open F&amp;B checks</p>
              <p class="mt-1 font-semibold text-ink">{{ countOf(audit.checks, 'fb_checks') }}</p>
            </div>
            <div class="rounded-lg p-3 ring-1 ring-brand-line">
              <p class="text-xs font-semibold text-muted">Warnings</p>
              <p class="mt-1 font-semibold text-ink">{{ audit.checks.summary.warnings }}</p>
            </div>
          </div>

          <div class="mt-4 flex items-center justify-between gap-3">
            <p class="text-xs text-muted">{{ audit.checks ? 'Checks read from the records' : 'Checks unavailable' }}</p>
            <button
              v-if="audit.error"
              type="button"
              :disabled="retryingId !== null"
              class="rounded-lg bg-white px-3 py-2 text-sm font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
              @click="retryAudit(audit)"
            >
              {{ retryingId === audit.id ? 'Trying…' : 'Try again' }}
            </button>
            <span v-else class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark">
              <Icon name="moon" /> {{ audit.checks && audit.checks.summary.blocking_categories > 0 ? 'Review and close' : 'Close the day' }}
            </span>
          </div>
        </article>

        <p v-if="!audits.length" class="py-10 text-center text-sm text-muted md:col-span-2">
          {{ !loaded || loadingList ? 'Loading properties…' : 'No properties yet. Add one under Hotel configuration first.' }}
        </p>
      </div>
    </section>

    <AuditHistory />
  </template>

  <AuditPackDialog
    v-if="packOpen && closeResult && selectedId !== null"
    :property-id="selectedId"
    :property-name="selectedProperty?.property_name ?? ''"
    :date="closeResult.closed_date"
    :currency="selectedProperty?.currency ?? 'PHP'"
    @close="packOpen = false"
  />

  <CheckInSidebar
    v-if="checkInDetail && selectedId !== null"
    :property-id="selectedId"
    :detail="checkInDetail"
    :currency="selectedProperty?.currency ?? 'PHP'"
    @close="onCheckInClosed"
    @checked-in="onCheckedIn"
  />
</template>
