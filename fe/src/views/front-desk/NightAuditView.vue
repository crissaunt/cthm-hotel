<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import { can } from '@/lib/session'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import { clockTime, formatMoney, requestKey } from '@/lib/reservation-detail'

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
  checks: AuditCheck[]
}

interface PropertyAudit {
  id: number
  name: string
  currency: string
  checks: AuditChecks | null
  error: string | null
}

interface JournalRow {
  time: string
  room: string
  guest: string
  code: string
  description: string
  debit: number
  credit: number
}

interface CloseResult {
  closed_date: string
  next_business_date: string
  room_nights: number
  room_nights_total: number
  journal: JournalRow[]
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
  if (!iso) return 'unavailable'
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

async function loadList() {
  if (!workingProperty.list.length) {
    loaded.value = true
    return
  }
  loadingList.value = true
  error.value = ''
  audits.value = await Promise.all(
    workingProperty.list.map(async (property): Promise<PropertyAudit> => {
      try {
        return { id: property.id, name: property.property_name, currency: property.currency ?? 'PHP', checks: await fetchChecks(property.id), error: null }
      } catch (e) {
        return { id: property.id, name: property.property_name, currency: property.currency ?? 'PHP', checks: null, error: errorMessage(e) }
      }
    }),
  )
  loadingList.value = false
  loaded.value = true
}

async function loadDetail() {
  if (selectedId.value === null) return
  loadingDetail.value = true
  detailError.value = ''
  try {
    detail.value = await fetchChecks(selectedId.value)
  } catch (e) {
    detail.value = null
    detailError.value = errorMessage(e)
  } finally {
    loadingDetail.value = false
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

// Posts the room nights for the business date the screen shows. A 409 or 422 reloads the checks so the reasons are current.
async function closeDay() {
  if (!detail.value || !canCloseNow.value) return
  earlyConfirmOpen.value = false
  closing.value = true
  error.value = ''
  try {
    const res = await api.post<{ data: CloseResult }>(`/properties/${selectedId.value}/night-audit/close`, {
      business_date: detail.value.business_date,
    })
    closeResult.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    closing.value = false
    await loadDetail()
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

async function arrivalAction(action: 'check-in' | 'no-show', item: CheckItem) {
  if (selectedId.value === null || item.id === undefined || busyAction.value !== null) return
  busyAction.value = `${action}:${item.id}`
  error.value = ''
  noShowConfirm.value = null
  try {
    if (action === 'no-show') {
      const quote = (await api.get<{ data: NoShowQuote }>(`/properties/${selectedId.value}/reservations/${item.id}/no-show-quote`)).data.data
      if (quote.fee.total > 0) {
        noShowConfirm.value = { item, quote, key: requestKey() }
        return
      }
      await api.post(`/properties/${selectedId.value}/reservations/${item.id}/no-show`, { quote_token: quote.quote_token }, { headers: { 'Idempotency-Key': requestKey() } })
    } else {
      await api.post(`/properties/${selectedId.value}/reservations/${item.id}/${action}`)
    }
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busyAction.value = null
    if (noShowConfirm.value === null) await loadDetail()
  }
}

async function confirmNoShow() {
  const pending = noShowConfirm.value
  if (selectedId.value === null || pending === null || pending.item.id === undefined) return
  busyAction.value = `no-show:${pending.item.id}`
  error.value = ''
  try {
    await api.post(
      `/properties/${selectedId.value}/reservations/${pending.item.id}/no-show`,
      { quote_token: pending.quote.quote_token },
      { headers: { 'Idempotency-Key': pending.key } },
    )
    noShowConfirm.value = null
  } catch (e) {
    error.value = errorMessage(e)
    noShowConfirm.value = null
  } finally {
    busyAction.value = null
    await loadDetail()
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
  earlyConfirmOpen.value = false
  refresh()
})
watch(() => workingProperty.list.length, loadList)
onMounted(() => {
  refresh()
  loaded.value = true
})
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
          {{ closeResult ? `${formatDate(closeResult.closed_date)} closed` : `Close ${formatDate(detail?.business_date)}` }}
        </h1>
        <p class="mt-1 text-sm text-muted">{{ selectedProperty?.property_name }}</p>
      </div>
      <div class="flex items-center gap-3">
        <span
          v-if="detail && detail.summary.blocking_categories > 0"
          class="inline-flex items-center gap-2 rounded-full bg-rose-50 px-2 py-1 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
        >
          <Icon name="triangle-exclamation" /> {{ detail.summary.blocking_categories }} to resolve
        </span>
        <button data-tour="fd.audit.close"
          type="button"
          :disabled="!canCloseNow"
          :title="!canClose ? 'You need permission to run the night audit' : detail && !detail.can_close ? 'Resolve the checks below first' : undefined"
          class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
          @click="requestClose"
        >
          <Icon name="moon" /> {{ closing ? 'Closing…' : `Close ${formatDate(detail?.business_date)}` }}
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
        {{ message }}
      </p>
    </section>

    <section v-if="closeResult" class="mt-6 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800 ring-1 ring-emerald-200">
      Posted {{ closeResult.room_nights }} room {{ closeResult.room_nights === 1 ? 'night' : 'nights' }}
      ({{ money(closeResult.room_nights_total) }}). The business date is now {{ formatDate(closeResult.next_business_date) }}.
    </section>

    <section v-if="closeResult" class="mt-4 rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-baseline justify-between gap-4">
        <h2 class="text-lg font-semibold text-ink">Journal for {{ formatDate(closeResult.closed_date) }}</h2>
        <span class="text-xs text-muted">Charges and payments posted on this date</span>
      </div>
      <div class="mt-4 overflow-x-auto">
        <table class="w-full min-w-[40rem] text-left text-sm">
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
              <td class="px-3 py-2 text-muted">{{ row.description }}</td>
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

            <p v-if="check.message" class="mt-1 text-xs text-muted">{{ check.message }}</p>
            <p v-else-if="check.severity === 'not_implemented'" class="mt-1 text-xs text-muted">This check is not available yet, so it is not counted.</p>
            <p v-else-if="check.severity === 'passed'" class="mt-1 text-xs text-muted">Nothing to resolve.</p>

            <ul v-if="check.items.length" class="mt-4 divide-y divide-brand-line">
              <li v-for="(item, index) in check.items" :key="index" class="flex flex-wrap items-center justify-between gap-4 py-3 text-sm">
                <div>
                  <p class="font-medium text-ink">{{ item.guest || item.ref }}</p>
                  <p class="text-xs text-muted">{{ [item.ref, item.room, item.issue].filter(Boolean).join(' · ') }}</p>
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
                    <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line" @click="noShowConfirm = null">Keep arrival</button>
                    <button
                      type="button"
                      :disabled="busyAction !== null"
                      class="rounded-lg bg-red-700 px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50"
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
        <p class="mt-1 text-xs text-muted">Weather, incidents, hand-over. They print on the audit pack.</p>
        <textarea disabled rows="4" class="mt-4 w-full rounded-lg bg-gray-50 px-3 py-2 text-sm text-ink ring-1 ring-brand-line" />
        <p class="mt-2 text-xs text-muted">Saving notes is not built yet.</p>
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
      <p class="mt-1 text-sm text-muted">Close each property's business date. Nothing closes on its own: a manager or front desk closes the day from here.</p>

      <div class="mt-6 grid gap-4 md:grid-cols-2">
        <article data-tour="fd.audit.card"
          v-for="audit in audits"
          :key="audit.id"
          class="cursor-pointer rounded-xl p-6 ring-1 ring-brand-line hover:ring-brand"
          role="button"
          tabindex="0"
          @click="openAudit(audit)"
          @keydown.enter="openAudit(audit)"
        >
          <div class="flex items-start justify-between gap-4">
            <div>
              <h2 class="text-lg font-semibold text-ink">{{ audit.name }}</h2>
              <p class="mt-1 text-xs text-muted">
                <template v-if="audit.checks">Business date {{ formatDate(audit.checks.business_date) }}</template>
                <template v-else-if="audit.error">{{ audit.error }}</template>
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
            <span class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark">
              <Icon name="moon" /> {{ audit.checks && audit.checks.summary.blocking_categories > 0 ? 'Review and close' : 'Close the day' }}
            </span>
          </div>
        </article>

        <p v-if="!audits.length" class="py-10 text-center text-sm text-muted md:col-span-2">
          {{ !loaded || loadingList ? 'Loading properties…' : 'No properties yet. Add one under Hotel configuration first.' }}
        </p>
      </div>
    </section>

    <section class="mt-6 rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-center justify-between gap-4">
        <h2 data-tour="fd.audit.history" class="text-lg font-semibold text-ink">Audit history</h2>
        <div class="flex flex-wrap items-center gap-2 text-sm text-muted">
          <select disabled title="Audit history is not built yet" class="rounded-lg bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line disabled:cursor-not-allowed">
            <option v-for="audit in audits" :key="audit.id">{{ audit.name }}</option>
          </select>
          <span>From</span>
          <input type="date" disabled class="rounded-lg bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line disabled:cursor-not-allowed" />
          <span>To</span>
          <input type="date" disabled class="rounded-lg bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line disabled:cursor-not-allowed" />
          <button
            type="button"
            disabled
            title="Export is not built yet"
            class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
          >
            <Icon name="download" /> Export CSV
          </button>
        </div>
      </div>

      <div class="mt-6 overflow-x-auto">
        <table data-tour="fd.audit.table" class="w-full min-w-4xl text-left text-sm">
          <thead class="text-xs text-muted">
            <tr class="border-b border-brand-line">
              <th scope="col" class="px-3 py-3 font-medium">Business date</th>
              <th scope="col" class="px-3 py-3 font-medium">Status</th>
              <th scope="col" class="px-3 py-3 font-medium">Trigger</th>
              <th scope="col" class="px-3 py-3 font-medium">Room nights</th>
              <th scope="col" class="px-3 py-3 text-right font-medium">Posted</th>
              <th scope="col" class="px-3 py-3 font-medium">No-shows</th>
              <th scope="col" class="px-3 py-3 font-medium">Exceptions</th>
              <th scope="col" class="px-3 py-3 text-right font-medium">Audit pack</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td colspan="8" class="px-3 py-12 text-center text-sm text-muted">No audits found.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </template>
</template>
